<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_ai\Unit;

use GuzzleHttp\Psr7\Uri;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Site\Settings;
use Drupal\markaspot_ai\Exception\ToolChatException;
use Drupal\markaspot_ai\Service\AiClientService;
use Drupal\markaspot_ai\Service\TokenTrackingService;
use Drupal\markaspot_ai\Utility\SovereignPolicy;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Handler\EasyHandle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\TransferStats;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\RequestInterface;
use Psr\Log\AbstractLogger;

/**
 * AiClientService::chatWithTools(): one attempt, fixed reasons, own count.
 *
 * No test touches the network: every request ends in a mock handler.
 */
#[Group('markaspot_ai')]
class ChatWithToolsTest extends UnitTestCase {

  /**
   * Offline placeholder key; never a real credential.
   */
  private const KEY = 'offline-placeholder-7';

  /**
   * Marker standing in for provider response text.
   */
  private const PROVIDER_TEXT = 'PROVIDER-SAID-CITIZEN-TEXT';

  /**
   * Usage the default answer reports.
   */
  private const USAGE = ['prompt_tokens' => 120, 'completion_tokens' => 9, 'total_tokens' => 129];

  /**
   * Environment variables the resolution reads.
   */
  private const ENV = [
    'MARKASPOT_AI_SOVEREIGN', 'MARKASPOT_AI_API_URL', 'MARKASPOT_AI_API_KEY',
    'MARKASPOT_AI_API_VERSION', 'OPENAI_API_KEY', 'MARKASPOT_AI_OPENAI_KEY',
    'AZURE_OPENAI_API_KEY', 'MARKASPOT_AI_AZURE_KEY', 'IONOS_AI_API_KEY',
    'MARKASPOT_AI_IONOS_KEY', 'ANTHROPIC_API_KEY', 'MARKASPOT_AI_ANTHROPIC_KEY',
  ];

  /**
   * Saved process environment.
   */
  private array $environment = [];

  /**
   * Requests that reached the HTTP boundary.
   */
  private array $history = [];

  /**
   * Every log line written, with its interpolated context.
   */
  private AbstractLogger $logger;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (self::ENV as $name) {
      $this->environment[$name] = getenv($name);
      putenv($name);
    }
    new Settings([]);
    $this->logger = new class() extends AbstractLogger {

      /**
       * Recorded lines.
       */
      public array $lines = [];

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        $this->lines[] = strtr((string) $message, array_map('strval', $context));
      }

    };
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->environment as $name => $value) {
      putenv($value === FALSE ? $name : "$name=$value");
    }
    new Settings([]);
    parent::tearDown();
  }

  /**
   * Configuration with one entry per provider.
   */
  private function factory(string $provider = 'openai', array $override = []): ConfigFactoryInterface {
    $providers = [
      'openai' => [
        'api_url' => 'https://openai.example.test/v1',
        'api_key' => self::KEY,
        'auth_type' => 'bearer',
        'chat_model' => 'openai-test-model',
      ],
      'azure' => [
        'api_url' => 'https://azure.example.test',
        'api_key' => self::KEY,
        'auth_type' => 'api_key_header',
        'api_version' => '2024-12-01-preview',
        'chat_model' => 'azure-test-deployment',
        'max_tokens_param' => 'max_completion_tokens',
        'send_temperature' => FALSE,
      ],
      'ionos' => [
        'api_url' => SovereignPolicy::API_URL,
        'api_key' => self::KEY,
        'auth_type' => 'bearer',
        'chat_model' => 'ionos-test-model',
      ],
      'anthropic' => [
        'api_url' => 'https://anthropic.example.test/v1',
        'api_key' => self::KEY,
        'auth_type' => 'x_api_key',
        'chat_model' => 'anthropic-test-model',
      ],
      'mistral' => [
        'api_url' => 'https://mistral.example.test/v1',
        'api_key' => self::KEY,
        'chat_model' => 'mistral-test-model',
      ],
    ];
    foreach ($override as $name => $values) {
      $providers[$name] = $values + $providers[$name];
    }
    return $this->getConfigFactoryStub([
      'markaspot_ai.settings' => [
        'default_provider' => $provider,
        'providers' => $providers,
      ],
      'markaspot_ai.sovereign' => ['chat_model' => 'sovereign-chat-model'],
    ]);
  }

  /**
   * A token tracker that fails the test on any call.
   */
  private function untouchedTracking(): TokenTrackingService {
    $tracking = $this->createMock(TokenTrackingService::class);
    $tracking->expects($this->never())->method($this->anything());
    return $tracking;
  }

  /**
   * The real client over a handler, recording every request.
   */
  private function service(callable $handler, ?ConfigFactoryInterface $factory = NULL, array $defaults = []): AiClientService {
    if ($handler instanceof MockHandler) {
      $handler = self::withMockUrlStats($handler);
    }
    $stack = $handler instanceof HandlerStack ? $handler : HandlerStack::create($handler);
    $this->history = [];
    $stack->push(Middleware::history($this->history));
    $loggers = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggers->method('get')->willReturn($this->logger);
    return new AiClientService(new Client(['handler' => $stack] + $defaults), $factory ?? $this->factory(), $loggers, $this->untouchedTracking());
  }

  /**
   * Adds explicit final URL evidence to the mock handler's response stats.
   */
  private static function withMockUrlStats(MockHandler $handler): callable {
    return static function (RequestInterface $request, array $options) use ($handler) {
      $on_stats = $options['on_stats'];
      $options['on_stats'] = static function (TransferStats $stats) use ($on_stats, $request): void {
        $on_stats(new TransferStats($request, $stats->getResponse(), 0.0, $stats->getHandlerErrorData(), [
          'url' => (string) $request->getUri(),
        ]));
      };
      return $handler($request, $options);
    };
  }

  /**
   * A handler that fails the test if anything is sent.
   */
  private function nothingSent(): callable {
    return function (): never {
      $this->fail('chatWithTools() sent a request.');
    };
  }

  /**
   * A provider answer with one tool call.
   */
  private static function toolAnswer(?array $usage = self::USAGE): Response {
    $body = [
      'choices' => [[
        'message' => [
          'role' => 'assistant',
          'content' => NULL,
          'tool_calls' => [[
            'id' => 'call_1',
            'type' => 'function',
            'function' => ['name' => 'read_report', 'arguments' => '{}'],
          ],
          ],
        ],
        'finish_reason' => 'tool_calls',
      ],
      ],
    ];
    if ($usage !== NULL) {
      $body['usage'] = $usage;
    }
    return new Response(200, ['Content-Type' => 'application/json'], json_encode($body));
  }

  /**
   * One tool definition.
   */
  private static function tools(): array {
    return [[
      'type' => 'function',
      'function' => ['name' => 'read_report', 'parameters' => ['type' => 'object', 'properties' => []]],
    ],
    ];
  }

  /**
   * Calls chatWithTools() and returns the failure, or fails the test.
   */
  private function failure(AiClientService $service, array $options = []): ToolChatException {
    try {
      $service->chatWithTools([['role' => 'user', 'content' => 'Synthetic report']], self::tools(), $options);
    }
    catch (ToolChatException $e) {
      $this->assertMatchesRegularExpression('/^(provider_unsupported|sovereign_blocked|key_missing|key_invalid|host_mismatch|no_stats|no_message|http:\d{3}|transport:[A-Za-z0-9_]+:\d+)$/', $e->reason);
      $this->assertSame('chatWithTools() failed: ' . $e->reason, $e->getMessage());
      $this->assertNull($e->getPrevious(), 'No previous exception may carry provider or transport text.');
      return $e;
    }
    $this->fail('chatWithTools() did not fail.');
  }

  /**
   * Rule 2.3, 2.5, 2.7: tools go out, the documented shape comes back.
   */
  public function testSendsToolsAndReturnsTheDocumentedShape(): void {
    $service = $this->service(new MockHandler([self::toolAnswer()]));
    $messages = [['role' => 'user', 'content' => 'Synthetic report']];
    $options = ['max_tokens' => 1000, 'temperature' => 0.2];
    $out = $service->chatWithTools($messages, self::tools(), $options);

    $this->assertCount(1, $this->history);
    $request = $this->history[0]['request'];
    $this->assertSame('https://openai.example.test/v1/chat/completions', (string) $request->getUri());
    $this->assertSame('Bearer ' . self::KEY, $request->getHeaderLine('Authorization'));
    $body = json_decode((string) $request->getBody(), TRUE);
    $this->assertSame(['model', 'messages', 'tools', 'tool_choice', 'temperature', 'max_tokens'], array_keys($body));
    $this->assertSame('openai-test-model', $body['model']);
    $this->assertSame($messages, $body['messages']);
    $this->assertSame(self::tools(), $body['tools']);
    $this->assertSame('auto', $body['tool_choice']);
    $this->assertSame($options['temperature'], $body['temperature']);
    $this->assertSame(1000, $body['max_tokens']);

    $this->assertSame([
      'provider', 'model', 'host', 'api_version', 'message', 'tool_calls', 'finish_reason', 'usage',
    ], array_keys($out));
    $this->assertSame('openai', $out['provider']);
    $this->assertSame('openai-test-model', $out['model']);
    $this->assertSame('openai.example.test', $out['host']);
    $this->assertNull($out['api_version']);
    $this->assertSame('read_report', $out['tool_calls'][0]['function']['name']);
    $this->assertSame($out['message']['tool_calls'], $out['tool_calls']);
    $this->assertSame('tool_calls', $out['finish_reason']);
    $this->assertSame(['prompt_tokens' => 120, 'completion_tokens' => 9, 'total_tokens' => 129], $out['usage']);
  }

  /**
   * Confirms Drupal's bootstrap loaded the same profile as this test.
   */
  public function testClientComesFromTheTestedProfile(): void {
    $expected = dirname(__DIR__, 3) . '/src/Service/AiClientService.php';
    $this->assertSame(realpath($expected), realpath((new \ReflectionClass(AiClientService::class))->getFileName()));
  }

  /**
   * Rule 2.5: Azure reports the api-version it sent; config decides parameters.
   */
  public function testAzureReturnsTheApiVersionItSent(): void {
    $service = $this->service(new MockHandler([self::toolAnswer()]), $this->factory('azure'));
    $options = ['max_tokens' => 1000, 'temperature' => 0.2];
    $out = $service->chatWithTools([['role' => 'user', 'content' => 'x']], self::tools(), $options);

    $request = $this->history[0]['request'];
    $this->assertSame('https://azure.example.test/openai/deployments/azure-test-deployment/chat/completions?api-version=2024-12-01-preview', (string) $request->getUri());
    $this->assertSame(self::KEY, $request->getHeaderLine('api-key'));
    $body = json_decode((string) $request->getBody(), TRUE);
    // The exact key list: no reasoning setting and nothing Azure-only.
    $this->assertSame(['model', 'messages', 'tools', 'tool_choice', 'max_completion_tokens'], array_keys($body));
    $this->assertSame(1000, $body['max_completion_tokens']);
    $this->assertSame(['azure', 'azure-test-deployment', 'azure.example.test', '2024-12-01-preview'], [
      $out['provider'], $out['model'], $out['host'], $out['api_version'],
    ]);
  }

  /**
   * Build note 2.4: the answer limit follows the installation, as in chat().
   */
  #[DataProvider('answerLimits')]
  public function testAnswerLimitFollowsTheInstallation(string $provider, array $config, array $expected): void {
    $service = $this->service(new MockHandler([self::toolAnswer()]), $this->factory($provider, [$provider => $config]));
    $service->chatWithTools([['role' => 'user', 'content' => 'x']], self::tools(), ['max_tokens' => 1000]);

    $body = json_decode((string) $this->history[0]['request']->getBody(), TRUE);
    $this->assertSame(['model', 'messages', 'tools', 'tool_choice'], array_slice(array_keys($body), 0, 4));
    $this->assertSame($expected, array_slice($body, 4));
  }

  /**
   * Installation limit settings and the limit fields sent for 1000.
   */
  public static function answerLimits(): array {
    return [
      'max_tokens_param none sends no limit' => ['openai', ['max_tokens_param' => 'none', 'max_tokens_min' => 8000], []],
      'floor above the option is sent' => ['openai', ['max_tokens_min' => 8000], ['max_tokens' => 8000]],
      'floor under the configured name' => ['azure', ['max_tokens_min' => 8000], ['max_completion_tokens' => 8000]],
      'option above the floor is sent' => ['openai', ['max_tokens_min' => 500], ['max_tokens' => 1000]],
    ];
  }

  /**
   * Rule 2.7: missing usage is unknown, partial usage stays partial.
   */
  public function testUsageIsReportedOrUnknown(): void {
    $service = $this->service(new MockHandler([
      self::toolAnswer(NULL),
      self::toolAnswer(['total_tokens' => 50]),
      self::toolAnswer(['prompt_tokens' => 'n/a']),
    ]));
    $messages = [['role' => 'user', 'content' => 'x']];
    $this->assertNull($service->chatWithTools($messages, self::tools())['usage']);
    $this->assertSame(['prompt_tokens' => NULL, 'completion_tokens' => NULL, 'total_tokens' => 50], $service->chatWithTools($messages, self::tools())['usage']);
    $this->assertNull($service->chatWithTools($messages, self::tools())['usage']);
  }

  /**
   * Rule 2.7: nothing is booked and the daily limit is never asked.
   *
   * The tracker fails on any call, including checkLimit(), which chat() would
   * call first and which here would block the request.
   */
  public function testBooksNothingAndIgnoresTheDailyLimit(): void {
    $loggers = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggers->method('get')->willReturn($this->logger);

    // The same installation with the daily limit reached: chat() refuses.
    $exhausted = $this->createMock(TokenTrackingService::class);
    $exhausted->expects($this->once())->method('checkLimit')->willReturn(FALSE);
    $exhausted->expects($this->never())->method('logUsage');
    $chat = new AiClientService(new Client(['handler' => HandlerStack::create($this->nothingSent())]), $this->factory(), $loggers, $exhausted);
    try {
      $chat->chat([['role' => 'user', 'content' => 'x']]);
      $this->fail('chat() ignored the daily limit.');
    }
    catch (\Exception $e) {
      $this->assertStringContainsString('Daily token limit exceeded', $e->getMessage());
    }

    // chatWithTools() touches the tracker in no way and still sends.
    $out = $this->service(new MockHandler([self::toolAnswer()]))->chatWithTools([['role' => 'user', 'content' => 'x']], self::tools());
    $this->assertCount(1, $this->history);
    $this->assertSame(129, $out['usage']['total_tokens']);
  }

  /**
   * Rule 2.3: Anthropic and unknown providers are refused before sending.
   */
  #[DataProvider('unsupportedProviders')]
  public function testUnsupportedProviderIsRefusedWithoutRequest(string $provider): void {
    $e = $this->failure($this->service($this->nothingSent(), $this->factory($provider)));
    $this->assertSame('provider_unsupported', $e->reason);
    $this->assertSame([], $this->history);
  }

  /**
   * Providers that carry no tools here.
   */
  public static function unsupportedProviders(): array {
    return [
      'anthropic' => ['anthropic'],
      'unknown provider' => ['mistral'],
    ];
  }

  /**
   * Rule 2.2: call options never change provider or model.
   */
  public function testCallOptionsDoNotChangeProviderOrModel(): void {
    $service = $this->service(new MockHandler([self::toolAnswer()]));
    $out = $service->chatWithTools([['role' => 'user', 'content' => 'x']], self::tools(), [
      'provider' => 'anthropic',
      'model' => 'caller-model',
    ]);
    $this->assertSame(['openai', 'openai-test-model'], [$out['provider'], $out['model']]);
    $this->assertSame('openai-test-model', json_decode((string) $this->history[0]['request']->getBody(), TRUE)['model']);
  }

  /**
   * Rule 2.5: one attempt, no retry on 429/5xx, no repair retry on 400.
   */
  #[DataProvider('failingStatuses')]
  public function testOneAttemptOnly(int $status, string $body): void {
    $mock = new MockHandler([new Response($status, ['Content-Type' => 'application/json'], $body), self::toolAnswer()]);
    $e = $this->failure($this->service($mock), ['temperature' => 0.2, 'max_tokens' => 100]);

    $this->assertSame('http:' . $status, $e->reason);
    $this->assertSame($status, $e->getCode());
    $this->assertCount(1, $this->history);
    $this->assertCount(1, $mock, 'The second queued answer must stay unused.');
  }

  /**
   * Statuses chat() retries or repairs.
   */
  public static function failingStatuses(): array {
    $rejected = static fn (string $param): string => json_encode(['error' => [
      'message' => "Unsupported parameter: '$param' is not supported with this model.",
      'type' => 'invalid_request_error',
      'param' => $param,
      'code' => 'unsupported_parameter',
    ],
    ]);
    return [
      '429' => [429, '{"error":{"message":"Rate limit"}}'],
      '500' => [500, '{}'],
      '502' => [502, '{}'],
      '503' => [503, '{}'],
      '504' => [504, '{}'],
      '400 rejected temperature' => [400, $rejected('temperature')],
      '400 rejected max_tokens' => [400, $rejected('max_tokens')],
      '401' => [401, '{}'],
      '403' => [403, '{}'],
    ];
  }

  /**
   * Rule 2.5, 2.6: a transport failure is one attempt with a fixed reason.
   */
  public function testTransportFailureIsOneAttemptWithFixedReason(): void {
    $mock = new MockHandler([
      new ConnectException('cURL error 28: timed out; Authorization: Bearer ' . self::KEY . ' ' . self::PROVIDER_TEXT, new Request('POST', 'https://openai.example.test/v1/chat/completions'), NULL, ['errno' => 28]),
      self::toolAnswer(),
    ]);
    $e = $this->failure($this->service($mock));

    $this->assertSame('transport:ConnectException:28', $e->reason);
    $this->assertCount(1, $mock);
    $this->assertNoLeak($e);
  }

  /**
   * Runs cURL's real completion path without opening a connection.
   */
  #[DataProvider('curlRetryCompletions')]
  public function testCurlFactoryCannotReenterHandler(int $errno, bool $has_response, bool $wrong_host, string $reason): void {
    $attempts = 0;
    $handler = function (RequestInterface $request, array $options) use ($errno, $has_response, $wrong_host, &$attempts, &$handler) {
      if (++$attempts !== 1) {
        return Create::promiseFor(self::toolAnswer());
      }
      $easy = new EasyHandle();
      if ($wrong_host) {
        $request = $request->withUri(new Uri('https://elsewhere.example.test/v1/chat/completions'));
      }
      $easy->handle = curl_init((string) $request->getUri());
      $easy->request = $request;
      $easy->options = $options;
      $easy->errno = $errno;
      $easy->response = $has_response ? self::toolAnswer() : NULL;
      return CurlFactory::finish($handler, $easy, new CurlFactory(0));
    };
    $e = $this->failure($this->service($handler));
    $this->assertSame($reason, $e->reason);
    $this->assertSame(1, $attempts);
  }

  /**
   * Retry conditions in CurlFactory, including a known host mismatch.
   */
  public static function curlRetryCompletions(): array {
    return [
      'no response and errno zero' => [0, FALSE, FALSE, 'transport:CurlFactory:0'],
      'response and rewind failure' => [65, TRUE, FALSE, 'transport:CurlFactory:65'],
      'rewind failure on a wrong host' => [65, FALSE, TRUE, 'host_mismatch'],
    ];
  }

  /**
   * Rule 2.5: redirects are off, also outside sovereign mode.
   */
  public function testRedirectsAreOff(): void {
    $mock = new MockHandler([
      new Response(302, ['Location' => 'https://elsewhere.example.test/v1/chat/completions']),
      self::toolAnswer(),
    ]);
    $e = $this->failure($this->service($mock));

    $this->assertSame('http:302', $e->reason);
    $this->assertCount(1, $this->history);
    $this->assertFalse($this->history[0]['options']['allow_redirects']);
    $this->assertCount(1, $mock, 'The redirect target must not be requested.');
  }

  /**
   * Overrides inherited redirects and debug while keeping proxy and TLS.
   */
  public function testTransportDefaultsCannotEnableRedirectsOrDebug(): void {
    $debug = fopen('php://memory', 'w+');
    $proxy = 'http://proxy.example.test:8080';
    $service = $this->service(new MockHandler([self::toolAnswer()]), $this->factory('azure'), [
      'allow_redirects' => TRUE,
      'debug' => $debug,
      'proxy' => $proxy,
      'verify' => '/path/to/ca.pem',
      'curl' => [\CURLOPT_FOLLOWLOCATION => TRUE, \CURLOPT_VERBOSE => TRUE, \CURLOPT_PROXY => $proxy],
      'stream_context' => [
        'http' => ['follow_location' => 1, 'proxy' => $proxy],
        'ssl' => ['verify_peer' => TRUE],
      ],
    ]);
    $service->chatWithTools([['role' => 'user', 'content' => 'x']], self::tools());
    $options = $this->history[0]['options'];
    $this->assertFalse($options['allow_redirects']);
    $this->assertFalse($options['debug']);
    $this->assertSame([\CURLOPT_PROXY => $proxy], $options['curl']);
    $this->assertSame(['http' => ['proxy' => $proxy], 'ssl' => ['verify_peer' => TRUE]], $options['stream_context']);
    $this->assertSame($proxy, $options['proxy']);
    $this->assertSame('/path/to/ca.pem', $options['verify']);
    fclose($debug);
  }

  /**
   * Rule 2.5: the time limit is 20 seconds and an option can only lower it.
   */
  #[DataProvider('timeouts')]
  public function testTimeLimit(?float $option, float $expected): void {
    $service = $this->service(new MockHandler([self::toolAnswer()]));
    $service->chatWithTools([['role' => 'user', 'content' => 'x']], self::tools(), $option === NULL ? [] : ['timeout' => $option]);
    $this->assertEquals($expected, $this->history[0]['options']['timeout']);
    $this->assertLessThanOrEqual(20.0, $this->history[0]['options']['connect_timeout']);
  }

  /**
   * Timeout options and the limit sent.
   */
  public static function timeouts(): array {
    return [
      'default' => [NULL, 20.0],
      'lower' => [7.5, 7.5],
      'higher is capped' => [120.0, 20.0],
      'zero is raised' => [0.0, 1.0],
    ];
  }

  /**
   * A handler that reports a called URI and answers or fails with $answer.
   *
   * $handlerUrl stands in for the 'url' handler stat the cURL handler fills
   * from CURLINFO_EFFECTIVE_URL, the URL the transfer ended at.
   */
  private function reportingHandler(?string $calledUri, Response|\Throwable $answer, ?string $handlerUrl = NULL): callable {
    return static function (RequestInterface $request, array $options) use ($calledUri, $answer, $handlerUrl) {
      if ($calledUri !== NULL && isset($options['on_stats'])) {
        $response = $answer instanceof Response ? $answer : NULL;
        $handler_stats = $handlerUrl === NULL ? [] : ['url' => $handlerUrl];
        $options['on_stats'](new TransferStats($request->withUri(new Uri($calledUri)), $response, 0.0, NULL, $handler_stats));
      }
      return $answer instanceof Response ? Create::promiseFor($answer) : Create::rejectionFor($answer);
    };
  }

  /**
   * Rule 2.5: a transfer that ended at another host is an error.
   *
   * The request keeps the resolved host; only the handler reports that the
   * transfer ended elsewhere, as cURL does after following a redirect itself.
   */
  #[DataProvider('answers')]
  public function testTransferEndingAtAnotherHostIsAnError(Response $response): void {
    $own = 'https://openai.example.test/v1/chat/completions';
    $handler = $this->reportingHandler($own, $response, 'https://elsewhere.example.test/v1/chat/completions');
    $e = $this->failure($this->service($handler));
    $this->assertSame('host_mismatch', $e->reason);
    $this->assertCount(1, $this->history);
  }

  /**
   * Rule 2.5: the handler's URL counts when it names the resolved host.
   */
  public function testTransferEndingAtTheResolvedHostIsAccepted(): void {
    $own = 'https://openai.example.test/v1/chat/completions';
    $service = $this->service($this->reportingHandler($own, self::toolAnswer(), 'https://OpenAI.Example.Test/v1/chat/completions'));
    $out = $service->chatWithTools([['role' => 'user', 'content' => 'x']], self::tools());
    $this->assertSame('openai.example.test', $out['host']);
  }

  /**
   * Rule 2.5, 2.6: a known deviating host outranks a failed transfer.
   */
  #[DataProvider('failedTransfers')]
  public function testFailedTransferNamesDeviatingHost(?string $calledUri, ?string $handlerUrl, string $reason): void {
    $failure = new ConnectException('cURL error 28: timed out', new Request('POST', 'https://openai.example.test/v1/chat/completions'), NULL, ['errno' => 28]);
    $e = $this->failure($this->service($this->reportingHandler($calledUri, $failure, $handlerUrl)));
    $this->assertSame($reason, $e->reason);
    $this->assertCount(1, $this->history);
  }

  /**
   * Failed transfers with and without a deviating called host.
   */
  public static function failedTransfers(): array {
    $own = 'https://openai.example.test/v1/chat/completions';
    $other = 'https://other.example.test/v1/chat/completions';
    return [
      'request rewritten to another host' => [$other, NULL, 'host_mismatch'],
      'transfer ended at another host' => [$own, $other, 'host_mismatch'],
      'resolved host' => [$own, $own, 'transport:ConnectException:28'],
      'no stats' => [NULL, NULL, 'transport:ConnectException:28'],
    ];
  }

  /**
   * Rule 2.5: a different called host is an error, before status or body count.
   */
  #[DataProvider('answers')]
  public function testHostMismatchIsAnError(Response $response): void {
    $e = $this->failure($this->service($this->reportingHandler('https://other.example.test/v1/chat/completions', $response)));
    $this->assertSame('host_mismatch', $e->reason);
    $this->assertCount(1, $this->history);
  }

  /**
   * Rule 2.5: a missing called host is an error, before status or body count.
   */
  #[DataProvider('answers')]
  public function testMissingCalledHostIsAnError(Response $response): void {
    $e = $this->failure($this->service($this->reportingHandler(NULL, $response)));
    $this->assertSame('no_stats', $e->reason);

    $e = $this->failure($this->service($this->reportingHandler('/v1/chat/completions', $response)));
    $this->assertSame('no_stats', $e->reason);

    $e = $this->failure($this->service($this->reportingHandler('https://openai.example.test/v1/chat/completions', $response)));
    $this->assertSame('no_stats', $e->reason);
  }

  /**
   * Answers the host check must precede.
   */
  public static function answers(): array {
    return [
      'valid answer' => [self::toolAnswer()],
      'error status' => [new Response(401, [], '{}')],
    ];
  }

  /**
   * Rule 2.5: the host comparison ignores case, as hosts do.
   */
  public function testHostComparisonIgnoresCase(): void {
    $factory = $this->factory('openai', ['openai' => ['api_url' => 'https://OpenAI.Example.Test/v1']]);
    $service = $this->service(new MockHandler([self::toolAnswer()]), $factory);
    $out = $service->chatWithTools([['role' => 'user', 'content' => 'x']], self::tools());
    $this->assertSame('openai.example.test', $out['host']);
  }

  /**
   * Rule 2.5: a resolved address without a host is never sent.
   */
  public function testResolvedAddressWithoutHostIsNotSent(): void {
    $factory = $this->factory('openai', ['openai' => ['api_url' => 'not-an-address']]);
    $e = $this->failure($this->service($this->nothingSent(), $factory));
    $this->assertSame('host_mismatch', $e->reason);
    $this->assertSame([], $this->history);
  }

  /**
   * Rule 2.6: a missing key means no call and no fallback to another key.
   */
  public function testMissingKeySendsNothing(): void {
    // Keys exist for other providers and in sovereign-only variables; none
    // of them may stand in for the OpenAI key.
    putenv('IONOS_AI_API_KEY=offline-ionos-placeholder');
    putenv('MARKASPOT_AI_IONOS_KEY=offline-ionos-placeholder');
    putenv('AZURE_OPENAI_API_KEY=offline-azure-placeholder');
    $factory = $this->factory('openai', ['openai' => ['api_key' => '']]);
    $e = $this->failure($this->service($this->nothingSent(), $factory));
    $this->assertSame('key_missing', $e->reason);
    $this->assertSame([], $this->history);
  }

  /**
   * Rule 2.6: a key that is not printable ASCII is never put into a header.
   */
  #[DataProvider('invalidKeys')]
  public function testInvalidKeySendsNothing(string $key): void {
    $factory = $this->factory('openai', ['openai' => ['api_key' => $key]]);
    $e = $this->failure($this->service($this->nothingSent(), $factory));
    $this->assertSame('key_invalid', $e->reason);
    $this->assertSame([], $this->history);
    $this->assertStringNotContainsString($key, $e->getMessage());
  }

  /**
   * Keys with characters outside printable ASCII.
   */
  public static function invalidKeys(): array {
    return [
      'newline' => ["offline-placeholder\n"],
      'space' => ['offline placeholder'],
      'umlaut' => ['offline-plätzhalter'],
    ];
  }

  /**
   * Rule 2.6: an answer without a first choice message has a fixed reason.
   */
  #[DataProvider('messagelessBodies')]
  public function testAnswerWithoutMessage(string $body): void {
    $e = $this->failure($this->service(new MockHandler([new Response(200, [], $body)])));
    $this->assertSame('no_message', $e->reason);
    $this->assertNoLeak($e);
  }

  /**
   * Bodies without a usable message.
   */
  public static function messagelessBodies(): array {
    return [
      'not JSON' => [self::PROVIDER_TEXT . ' ' . self::KEY],
      'no choices' => ['{"error":"' . self::PROVIDER_TEXT . '"}'],
      'empty choices' => ['{"choices":[]}'],
      'string message' => ['{"choices":[{"message":"' . self::PROVIDER_TEXT . '"}]}'],
    ];
  }

  /**
   * Rule 2.2, 2.6: the sovereign-mode policy blocks with a fixed reason.
   */
  #[DataProvider('sovereignBlocks')]
  public function testSovereignPolicyBlocksWithFixedReason(string $mode, array $override, array $sovereign): void {
    putenv('MARKASPOT_AI_SOVEREIGN=' . $mode);
    $factory = $this->factory('openai', $override);
    if ($sovereign !== []) {
      $factory = $this->getConfigFactoryStub([
        'markaspot_ai.settings' => [
          'default_provider' => 'openai',
          'providers' => ['ionos' => ['api_url' => SovereignPolicy::API_URL, 'api_key' => self::KEY]],
        ],
        'markaspot_ai.sovereign' => $sovereign,
      ]);
    }
    $e = $this->failure($this->service($this->nothingSent(), $factory));
    $this->assertSame('sovereign_blocked', $e->reason);
    $this->assertSame([], $this->history);
  }

  /**
   * Sovereign-mode configurations that must not send.
   */
  public static function sovereignBlocks(): array {
    return [
      'unsupported mode value' => ['other', [], []],
      'ionos address not the permitted one' => [
        'ionos',
        ['ionos' => ['api_url' => 'https://ionos-proxy.example.test/v1']],
        [],
      ],
      'no sovereign chat model' => ['ionos', [], ['chat_model' => '']],
    ];
  }

  /**
   * Rule 2.2: the final address is checked once more right before sending.
   *
   * The address is changed after the sovereign resolution has passed, so
   * only the check directly before the request can block it.
   */
  #[DataProvider('finalAddresses')]
  public function testSovereignCheckRightBeforeSending(string $address, ?string $reason): void {
    putenv('MARKASPOT_AI_SOVEREIGN=ionos');
    putenv('IONOS_AI_API_KEY=' . self::KEY);
    $stack = HandlerStack::create($reason === NULL ? self::withMockUrlStats(new MockHandler([self::toolAnswer()])) : $this->nothingSent());
    $this->history = [];
    $stack->push(Middleware::history($this->history));
    $loggers = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggers->method('get')->willReturn($this->logger);
    $service = new class(new Client(['handler' => $stack]), $this->factory(), $loggers, $this->untouchedTracking(), $address) extends AiClientService {

      /**
       * The address buildEndpoint() hands out.
       */
      private string $address;

      /**
       * Constructs the client with a fixed final address.
       */
      public function __construct(ClientInterface $http_client, ConfigFactoryInterface $config_factory, LoggerChannelFactoryInterface $logger_factory, TokenTrackingService $token_tracking, string $address) {
        parent::__construct($http_client, $config_factory, $logger_factory, $token_tracking);
        $this->address = $address;
      }

      /**
       * {@inheritdoc}
       */
      protected function buildEndpoint(string $provider, array $providerConfig, string $model, string $operation): string {
        return $this->address;
      }

    };

    if ($reason === NULL) {
      $out = $service->chatWithTools([['role' => 'user', 'content' => 'x']], self::tools());
      $this->assertSame(['ionos', 'sovereign-chat-model'], [$out['provider'], $out['model']]);
      $this->assertCount(1, $this->history);
      return;
    }
    $e = $this->failure($service);
    $this->assertSame($reason, $e->reason);
    $this->assertSame([], $this->history);
  }

  /**
   * Final addresses under sovereign mode and the expected outcome.
   */
  public static function finalAddresses(): array {
    return [
      'other address is blocked' => ['https://ionos-proxy.example.test/v1/chat/completions', 'sovereign_blocked'],
      'permitted address is sent' => [SovereignPolicy::API_URL . '/chat/completions', NULL],
    ];
  }

  /**
   * Rule 2.6: no message or log line repeats the key or provider text.
   */
  #[DataProvider('leakyFailures')]
  public function testNoKeyOrProviderTextInMessagesOrLogs(Response|\Throwable $answer, string $reason): void {
    putenv('OPENAI_API_KEY=' . self::KEY);
    $e = $this->failure($this->service(new MockHandler([$answer])), ['temperature' => 0.2]);
    $this->assertSame($reason, $e->reason);
    $this->assertNoLeak($e);
  }

  /**
   * A stream read failure cannot leak its underlying exception.
   */
  public function testUnreadableResponseBodyHasFixedReason(): void {
    $answer = self::toolAnswer();
    $body = FnStream::decorate($answer->getBody(), [
      '__toString' => static function (): never {
        throw new \RuntimeException(self::PROVIDER_TEXT . ' ' . self::KEY);
      },
    ]);
    $e = $this->failure($this->service(new MockHandler([$answer->withBody($body)])));
    $this->assertSame('no_message', $e->reason);
    $this->assertNoLeak($e);
  }

  /**
   * Failures whose raw text carries the key and provider text.
   */
  public static function leakyFailures(): array {
    $text = self::PROVIDER_TEXT . ' ' . self::KEY;
    $error = json_encode(['error' => ['message' => $text, 'param' => 'temperature', 'code' => 'unsupported_parameter']]);
    return [
      '400' => [new Response(400, [], $error), 'http:400'],
      '401' => [new Response(401, [], $error), 'http:401'],
      '429' => [new Response(429, [], $error), 'http:429'],
      '500' => [new Response(500, [], $text), 'http:500'],
      'transport' => [
        new ConnectException($text, new Request('POST', 'https://openai.example.test/v1/chat/completions')),
        'transport:ConnectException:0',
      ],
      'runtime error' => [new \RuntimeException($text), 'transport:RuntimeException:0'],
    ];
  }

  /**
   * Asserts that no message or log line repeats the key or provider text.
   */
  private function assertNoLeak(ToolChatException $e): void {
    foreach (array_merge([$e->getMessage()], $this->logger->lines) as $line) {
      $this->assertStringNotContainsString(self::KEY, $line);
      $this->assertStringNotContainsString(self::PROVIDER_TEXT, $line);
    }
  }

}
