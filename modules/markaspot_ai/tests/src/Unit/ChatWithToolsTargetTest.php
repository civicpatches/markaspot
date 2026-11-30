<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_ai\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Site\Settings;
use Drupal\markaspot_ai\Exception\ToolChatException;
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
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;

/**
 * Covers the tool chat target and the guard against a stale target.
 */
#[Group('markaspot_ai')]
class ChatWithToolsTargetTest extends UnitTestCase {

  /**
   * The synthetic chat input.
   */
  private const MESSAGES = [['role' => 'user', 'content' => 'Synthetic report']];

  /**
   * The tool definition sent with the synthetic input.
   */
  private const TOOLS = [[
    'type' => 'function',
    'function' => ['name' => 'read_report', 'parameters' => ['type' => 'object']],
  ]];

  /**
   * Legacy credential sources used by the resolution matrix.
   */
  private const LEGACY_KEYS = [
    'openai' => ['OPENAI_API_KEY', 'MARKASPOT_AI_OPENAI_KEY'],
    'azure' => ['AZURE_OPENAI_API_KEY', 'MARKASPOT_AI_AZURE_KEY'],
    'ionos' => ['IONOS_AI_API_KEY', 'MARKASPOT_AI_IONOS_KEY'],
    'anthropic' => ['ANTHROPIC_API_KEY', 'MARKASPOT_AI_ANTHROPIC_KEY'],
  ];

  /**
   * Whether a test has reached the call that can access credentials.
   */
  private bool $sending = FALSE;

  /**
   * The offline request history.
   */
  private array $history = [];

  /**
   * Environment variables saved and restored around each test.
   */
  private array $saved = [];

  /**
   * The target configuration in storage, which can change after preview.
   */
  private array $targetConfig = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach ([
      'MARKASPOT_AI_SOVEREIGN', 'MARKASPOT_AI_API_URL', 'MARKASPOT_AI_API_VERSION',
      'MARKASPOT_AI_API_KEY', ...array_merge(...array_values(self::LEGACY_KEYS)),
    ] as $name) {
      $this->saved[$name] = getenv($name);
      putenv($name);
    }
    new Settings([]);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->saved as $name => $value) {
      putenv($value === FALSE ? $name : "$name=$value");
    }
    new Settings([]);
    parent::tearDown();
  }

  /**
   * The preview matches the actual request across the existing matrix.
   */
  #[DataProviderExternal(ChatWithToolsResolutionTest::class, 'configurations')]
  public function testPreviewMatchesSend(string $provider, string $sovereign, string $address, string $key, bool $image = FALSE): void {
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
      putenv('MARKASPOT_AI_API_KEY=placeholder-canonical');
    }
    if (in_array($key, ['first legacy env', 'both legacy envs', 'all sources'], TRUE)) {
      putenv(self::LEGACY_KEYS[$provider][0] . '=placeholder-first-legacy');
    }
    if (in_array($key, ['second legacy env', 'both legacy envs', 'all sources'], TRUE)) {
      putenv(self::LEGACY_KEYS[$provider][1] . '=placeholder-second-legacy');
    }
    $messages = self::MESSAGES;
    if ($image) {
      $messages[0]['content'] = [['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,AA==']]];
    }
    $service = $this->service($provider);
    $target = $service->toolChatTarget($messages);
    $this->assertSame([], $this->history);

    $this->sending = TRUE;
    $result = $service->chatWithTools($messages, self::TOOLS, ['expect_target' => $target]);

    $this->assertSame(array_intersect_key($result, $target) + ['supports_tools' => TRUE], $target);
    $this->assertCount(1, $this->history);
    $request = $this->history[0]['request'];
    $this->assertSame($request->getUri()->getHost(), $target['host']);
    $payload = json_decode((string) $request->getBody(), TRUE);
    $this->assertSame($target['model'], $payload['model']);
    $this->assertSame(self::TOOLS, $payload['tools']);
    parse_str($request->getUri()->getQuery(), $query);
    $this->assertSame($query['api-version'] ?? NULL, $target['api_version']);
  }

  /**
   * An unsupported provider is reported by the read-only method.
   */
  public function testUnsupportedProvider(): void {
    $target = $this->service('anthropic')->toolChatTarget();
    $this->assertSame([
      'provider' => 'anthropic',
      'model' => NULL,
      'host' => NULL,
      'api_version' => NULL,
      'supports_tools' => FALSE,
    ], $target);
    $this->assertSame([], $this->history);
  }

  /**
   * The sender refuses a stale target without resolving a key.
   */
  #[DataProvider('targetChanges')]
  public function testRejectsFreshlyChangedTarget(string $field, string $value): void {
    // Make the host and model identical when only the provider changes.
    if ($field === 'provider') {
      putenv('MARKASPOT_AI_API_URL=https://common-address.example.test/v1');
    }
    $service = $this->service($field === 'provider' ? 'openai' : 'azure');
    $target = $service->toolChatTarget();
    match ($field) {
      'provider', 'model' => $this->targetConfig[$field] = $value,
      'host' => putenv("MARKASPOT_AI_API_URL=$value"),
      'api_version' => putenv("MARKASPOT_AI_API_VERSION=$value"),
    };
    $this->assertSame([$field], array_keys(array_diff_assoc($target, $service->toolChatTarget())));

    try {
      $service->chatWithTools(self::MESSAGES, self::TOOLS, ['expect_target' => $target]);
      $this->fail('The changed target was accepted.');
    }
    catch (ToolChatException $e) {
      $this->assertSame('target_mismatch', $e->reason);
    }
    $this->assertSame([], $this->history);
  }

  /**
   * Each target field can change after preview.
   */
  public static function targetChanges(): array {
    return [
      'provider' => ['provider', 'ionos'],
      'model' => ['model', 'other-deployment'],
      'host' => ['host', 'https://other-address.example.test'],
      'api_version' => ['api_version', '2025-04-01-preview'],
    ];
  }

  /**
   * A send refreshes the cached preview before reading credentials.
   */
  #[DataProvider('cachedTargetChanges')]
  public function testRejectsChangedCachedTarget(bool $sovereign, string $configKey, string $freshValue): void {
    if ($sovereign) {
      new Settings(['markaspot_ai_sovereign' => 'ionos']);
    }
    $service = $this->service('openai');
    $target = $service->toolChatTarget();
    $original = $this->targetConfig;
    $this->targetConfig[$configKey] = $freshValue;

    try {
      $service->chatWithTools(self::MESSAGES, self::TOOLS, ['expect_target' => $target]);
      $this->fail('The cached target was accepted.');
    }
    catch (ToolChatException $e) {
      $this->assertSame('target_mismatch', $e->reason);
    }
    $this->assertSame([], $this->history);

    $this->targetConfig = $original;
    $this->assertSame($target, $service->toolChatTarget());
  }

  /**
   * Changes can be saved in either of the two cached configurations.
   */
  public static function cachedTargetChanges(): array {
    return [
      'settings host' => [FALSE, 'address', 'https://changed.example.test/v1'],
      'sovereign model' => [TRUE, 'sovereign_model', 'changed-sovereign-model'],
    ];
  }

  /**
   * A hostless endpoint is rejected before the credential config is read.
   */
  public function testRejectsHostlessEndpointWithMatchingPreview(): void {
    $service = $this->service('openai');
    $this->targetConfig['address'] = '/relative';
    $target = $service->toolChatTarget();
    $this->assertTrue($target['supports_tools']);
    $this->assertNull($target['api_version']);
    $this->assertNull($target['host']);

    try {
      $service->chatWithTools(self::MESSAGES, self::TOOLS, ['expect_target' => $target]);
      $this->fail('The hostless endpoint was accepted.');
    }
    catch (ToolChatException $e) {
      $this->assertSame('host_mismatch', $e->reason);
    }
    $this->assertSame([], $this->history);
  }

  /**
   * Creates a client with an offline transport and guarded credential access.
   */
  private function service(string $provider): AiClientService {
    $this->targetConfig = [
      'provider' => $provider,
      'model' => "$provider-model",
      'sovereign_model' => 'sovereign-chat',
    ];
    $snapshots = [];
    $factory = $this->createMock(ConfigFactoryInterface::class);
    $factory->method('get')->willReturnCallback(function (string $name) use (&$snapshots): ImmutableConfig {
      return $snapshots[$name] ??= $this->configSnapshot($name);
    });
    $factory->method('reset')->willReturnCallback(function (string $name) use (&$snapshots, $factory): ConfigFactoryInterface {
      unset($snapshots[$name]);
      return $factory;
    });
    $stack = HandlerStack::create(function (RequestInterface $request, array $options) {
      $this->assertTrue($this->sending);
      $response = new Response(200, [], '{"choices":[{"message":{"content":"OK"}}]}');
      $options['on_stats'](new TransferStats($request, $response, 0.0, NULL, ['url' => (string) $request->getUri()]));
      return Create::promiseFor($response);
    });
    $stack->push(Middleware::history($this->history));
    $loggers = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggers->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $tracking = $this->createMock(TokenTrackingService::class);
    $tracking->expects($this->never())->method($this->anything());
    $assertSending = function (): void {
      $this->assertTrue($this->sending, 'Only the sender may resolve credentials.');
    };
    return new class(new Client(['handler' => $stack]), $factory, $loggers, $tracking, $assertSending) extends AiClientService {

      /**
       * Creates a client that checks when credential resolution is invoked.
       */
      public function __construct(Client $client, ConfigFactoryInterface $factory, LoggerChannelFactoryInterface $loggers, TokenTrackingService $tracking, private readonly \Closure $assertSending) {
        parent::__construct($client, $factory, $loggers, $tracking);
      }

      /**
       * {@inheritdoc}
       */
      protected function resolveApiKey(string $provider, array $providerConfig): string {
        ($this->assertSending)();
        return parent::resolveApiKey($provider, $providerConfig);
      }

    };
  }

  /**
   * Captures configuration as it was when the factory loaded it.
   */
  private function configSnapshot(string $name): ImmutableConfig {
    $snapshot = $this->targetConfig;
    $config = $this->createMock(ImmutableConfig::class);
    if ($name === 'markaspot_ai.sovereign') {
      $config->method('get')->willReturnMap([
        ['chat_model', $snapshot['sovereign_model']],
        ['vision_model', 'sovereign-vision'],
      ]);
      return $config;
    }
    $this->assertSame('markaspot_ai.settings', $name);
    $provider = $snapshot['provider'];
    $config->method('get')->willReturnCallback(fn (string $path) => match ($path) {
      'default_provider' => $provider,
      "providers.$provider.chat_model" => $snapshot['model'],
      'providers.ionos.api_url' => SovereignPolicy::API_URL,
      "providers.$provider.api_url" => $snapshot['address'] ?? "https://$provider-config.example.test/v1",
      'providers.azure.api_version' => '2024-12-01-preview',
      "providers.$provider.api_version", 'providers.ionos.api_version' => NULL,
      "providers.$provider", 'providers.ionos', 'providers.ionos.api_key' => $this->credentialConfig($path),
      default => $this->fail('Unexpected configuration access: ' . $path),
    });
    return $config;
  }

  /**
   * Protects the credential-bearing configuration until the send is allowed.
   */
  private function credentialConfig(string $path): array|string {
    $this->assertTrue($this->sending, 'Only the sender may read credential configuration.');
    return $path === 'providers.ionos.api_key' ? 'placeholder-config' : ['api_key' => 'placeholder-config'];
  }

}
