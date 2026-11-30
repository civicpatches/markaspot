<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_ai\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Site\Settings;
use Drupal\markaspot_ai\Service\AiClientService;
use Drupal\markaspot_ai\Service\TokenTrackingService;
use Drupal\markaspot_ai\Utility\SovereignPolicy;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;

/**
 * Rule 2.2: chatWithTools() resolves exactly like chat() without options.
 *
 * For every provider that carries tools, sovereign mode off, on through the
 * environment and on through settings.php, the address from the environment
 * and from configuration, and each key source, both methods are sent through
 * a recorded HTTP boundary and must agree on provider, address, model, auth
 * header and key. All values are offline placeholders.
 */
#[Group('markaspot_ai')]
class ChatWithToolsResolutionTest extends UnitTestCase {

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
   * Legacy variables in precedence order per configured provider.
   */
  private const LEGACY = [
    'openai' => ['OPENAI_API_KEY', 'MARKASPOT_AI_OPENAI_KEY'],
    'azure' => ['AZURE_OPENAI_API_KEY', 'MARKASPOT_AI_AZURE_KEY'],
    'ionos' => ['IONOS_AI_API_KEY', 'MARKASPOT_AI_IONOS_KEY'],
    'anthropic' => ['ANTHROPIC_API_KEY', 'MARKASPOT_AI_ANTHROPIC_KEY'],
  ];

  /**
   * Saved process environment.
   */
  private array $environment = [];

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
   * Every combination of provider, sovereign mode, address and key source.
   */
  public static function configurations(): \Generator {
    foreach (['off', 'env', 'settings'] as $sovereign) {
      // Under sovereign mode a configured Anthropic provider is forced to
      // IONOS by chat(); chatWithTools() must follow, not refuse.
      $providers = $sovereign === 'off' ? ['openai', 'azure', 'ionos'] : ['openai', 'azure', 'ionos', 'anthropic'];
      foreach ($providers as $provider) {
        foreach (['env', 'config'] as $address) {
          foreach ([
            'canonical env', 'first legacy env', 'second legacy env',
            'both legacy envs', 'all sources', 'config',
          ] as $key) {
            $label = "$provider, sovereign $sovereign, address from $address, key from $key";
            yield $label => [$provider, $sovereign, $address, $key];
          }
        }
      }
    }
    yield 'sovereign image uses the vision model' => ['ionos', 'settings', 'config', 'config', TRUE];
  }

  /**
   * Both methods send to the same place with the same credentials.
   */
  #[DataProvider('configurations')]
  public function testChatAndChatWithToolsResolveIdentically(string $provider, string $sovereign, string $address, string $key, bool $image = FALSE): void {
    if ($sovereign === 'env') {
      putenv('MARKASPOT_AI_SOVEREIGN=ionos');
    }
    elseif ($sovereign === 'settings') {
      new Settings(['markaspot_ai_sovereign' => 'ionos']);
    }
    if ($address === 'env') {
      putenv('MARKASPOT_AI_API_URL=https://env-address.example.test/v1');
      putenv('MARKASPOT_AI_API_VERSION=2025-01-01-envtest');
    }
    if (in_array($key, ['canonical env', 'all sources'], TRUE)) {
      putenv('MARKASPOT_AI_API_KEY=placeholder-canonical-env');
    }
    if (in_array($key, ['first legacy env', 'both legacy envs', 'all sources'], TRUE)) {
      putenv(self::LEGACY[$provider][0] . '=placeholder-first-legacy-' . $provider);
    }
    if (in_array($key, ['second legacy env', 'both legacy envs', 'all sources'], TRUE)) {
      putenv(self::LEGACY[$provider][1] . '=placeholder-second-legacy-' . $provider);
    }
    $factory = $this->factory($provider);
    $messages = [['role' => 'user', 'content' => 'Synthetic report']];
    if ($image) {
      $messages[0]['content'] = [
        ['type' => 'text', 'text' => 'Synthetic report'],
        ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,AA==']],
      ];
    }

    [$chat_client, $chat_history] = $this->recordedClient();
    $permissive = $this->createMock(TokenTrackingService::class);
    $permissive->method('checkLimit')->willReturn(TRUE);
    (new AiClientService($chat_client, $factory, $this->loggers(), $permissive))->chat($messages);

    [$tools_client, $tools_history] = $this->recordedClient();
    $untouched = $this->createMock(TokenTrackingService::class);
    $untouched->expects($this->never())->method($this->anything());
    $out = (new AiClientService($tools_client, $factory, $this->loggers(), $untouched))->chatWithTools($messages, [[
      'type' => 'function',
      'function' => ['name' => 'read_report', 'parameters' => ['type' => 'object']],
    ],
    ], ['provider' => 'anthropic', 'model' => 'caller-model']);

    $this->assertCount(1, $chat_history);
    $this->assertCount(1, $tools_history);
    $chat_request = $chat_history[0]['request'];
    $tools_request = $tools_history[0]['request'];

    // Address, auth header, key and model agree.
    $this->assertSame((string) $chat_request->getUri(), (string) $tools_request->getUri());
    foreach (['Authorization', 'api-key', 'x-api-key'] as $header) {
      $this->assertSame($chat_request->getHeaderLine($header), $tools_request->getHeaderLine($header), $header);
    }
    $chat_model = json_decode((string) $chat_request->getBody(), TRUE)['model'];
    $this->assertSame($chat_model, json_decode((string) $tools_request->getBody(), TRUE)['model']);

    // The returned facts are what was sent.
    $effective = $sovereign === 'off' ? $provider : 'ionos';
    $this->assertSame($effective, $out['provider']);
    $this->assertSame($chat_model, $out['model']);
    $this->assertSame($chat_request->getUri()->getHost(), $out['host']);
    parse_str($chat_request->getUri()->getQuery(), $query);
    $this->assertSame($query['api-version'] ?? NULL, $out['api_version']);

    // Not vacuous: the expected source supplied the key and the address.
    $expected_key = $this->expectedKey($provider, $sovereign, $key);
    if ($sovereign === 'off' && $provider !== 'openai') {
      $this->assertSame($expected_key, $tools_request->getHeaderLine('api-key'));
      $this->assertSame('', $tools_request->getHeaderLine('Authorization'));
    }
    else {
      $this->assertSame('Bearer ' . $expected_key, $tools_request->getHeaderLine('Authorization'));
      $this->assertSame('', $tools_request->getHeaderLine('api-key'));
    }
    $expected_host = $sovereign !== 'off' ? parse_url(SovereignPolicy::API_URL, PHP_URL_HOST) : ($address === 'env' ? 'env-address.example.test' : parse_url($this->configuredUrl($provider), PHP_URL_HOST));
    $this->assertSame($expected_host, $out['host']);
    $expected_model = $image ? 'sovereign-vision-model' : 'sovereign-chat-model';
    $this->assertSame($sovereign !== 'off' ? $expected_model : $provider . '-configured-model', $out['model']);
  }

  /**
   * The key each configuration must resolve to.
   */
  private function expectedKey(string $provider, string $sovereign, string $key): string {
    if ($sovereign !== 'off') {
      // Sovereign mode reads only IONOS credentials.
      if ($provider !== 'ionos') {
        return 'placeholder-config-ionos';
      }
      return match ($key) {
        'first legacy env', 'both legacy envs', 'all sources' => 'placeholder-first-legacy-ionos',
        'second legacy env' => 'placeholder-second-legacy-ionos',
        default => 'placeholder-config-ionos',
      };
    }
    return match ($key) {
      'canonical env', 'all sources' => 'placeholder-canonical-env',
      'first legacy env', 'both legacy envs' => 'placeholder-first-legacy-' . $provider,
      'second legacy env' => 'placeholder-second-legacy-' . $provider,
      default => 'placeholder-config-' . $provider,
    };
  }

  /**
   * The configured address per provider.
   */
  private function configuredUrl(string $provider): string {
    return match ($provider) {
      'ionos' => SovereignPolicy::API_URL,
      'azure' => 'https://azure-config.example.test',
      default => "https://$provider-config.example.test/v1",
    };
  }

  /**
   * Configuration naming $provider as the installation's default.
   */
  private function factory(string $provider): ConfigFactoryInterface {
    $providers = [];
    foreach (['openai', 'azure', 'ionos', 'anthropic'] as $name) {
      $providers[$name] = [
        'api_url' => $this->configuredUrl($name),
        'api_key' => 'placeholder-config-' . $name,
        'auth_type' => match ($name) {
          // IONOS on a non-bearer header, so only sovereign mode's forced
          // bearer authentication can turn it into Authorization.
          'azure', 'ionos' => 'api_key_header',
          'anthropic' => 'x_api_key',
          default => 'bearer',
        },
        'chat_model' => $name . '-configured-model',
      ];
    }
    $providers['azure']['api_version'] = '2024-12-01-preview';
    return $this->getConfigFactoryStub([
      'markaspot_ai.settings' => [
        'default_provider' => $provider,
        'providers' => $providers,
      ],
      'markaspot_ai.sovereign' => [
        'chat_model' => 'sovereign-chat-model',
        'vision_model' => 'sovereign-vision-model',
      ],
    ]);
  }

  /**
   * A real HTTP client over one answer, with its request history.
   */
  private function recordedClient(): array {
    $history = new \ArrayObject();
    $stack = HandlerStack::create(static function (RequestInterface $request, array $options) {
      $response = new Response(200, ['Content-Type' => 'application/json'], '{"choices":[{"message":{"role":"assistant","content":"OK"},"finish_reason":"stop"}],"usage":{"prompt_tokens":3,"completion_tokens":1}}');
      if (isset($options['on_stats'])) {
        $options['on_stats'](new TransferStats($request, $response, 0.0, NULL, ['url' => (string) $request->getUri()]));
      }
      return Create::promiseFor($response);
    });
    $stack->push(Middleware::history($history));
    return [new Client(['handler' => $stack]), $history];
  }

  /**
   * A logger factory; log content is covered by ChatWithToolsTest.
   */
  private function loggers(): LoggerChannelFactoryInterface {
    $loggers = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggers->method('get')->willReturn($this->createMock(LoggerInterface::class));
    return $loggers;
  }

}
