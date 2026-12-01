<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Unit;

use Drupal\Core\Logger\LoggerChannel;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Site\Settings;
use Drupal\markaspot_agent\AgentConnectionProbe;
use Drupal\markaspot_agent\Record\ModelIdentity;
use Drupal\markaspot_ai\Service\AiClientService;
use Drupal\markaspot_ai\Service\TokenTrackingService;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\RequestInterface;

/**
 * Exercises the operator probe on the real Stage 1 client with a fake handler.
 */
#[Group('markaspot_agent')]
final class AgentConnectionProbeUnitTest extends UnitTestCase {

  private const FIXTURE_CREDENTIAL = 'synthetic-connection-fixture';

  /**
   * The captured outbound JSON bodies.
   *
   * @var list<array<string, mixed>>
   */
  private array $requests = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    new Settings([]);
  }

  /**
   * Sends exactly the fixed request and discards all provider content.
   */
  public function testSyntheticToolRequestAndAllowlistedOutput(): void {
    $message = [
      'content' => self::FIXTURE_CREDENTIAL . ' response text',
      'tool_calls' => [['type' => 'function', 'function' => ['name' => 'health_check', 'arguments' => '{}']]],
    ];
    $result = $this->probe($this->client($message), $this->registered());
    $this->assertSame([[
      'model' => 'fixture-deployment',
      'messages' => [['role' => 'user', 'content' => 'Call health_check with no arguments.']],
      'tools' => [['type' => 'function', 'function' => [
        'name' => 'health_check',
        'description' => 'Acknowledge this connection check.',
        'parameters' => ['type' => 'object', 'properties' => [], 'additionalProperties' => FALSE],
      ]]],
      'tool_choice' => 'auto',
      'max_tokens' => 1000,
    ]], $this->requests);

    $this->assertSame([
      'provider' => 'azure',
      'model' => 'fixture-deployment',
      'host' => 'fixture.invalid',
      'api_version' => '2024-12-01-preview',
      'outcome' => 'ok',
    ], $result);
    $this->assertStringNotContainsString(self::FIXTURE_CREDENTIAL, json_encode($result, JSON_THROW_ON_ERROR));
  }

  /**
   * Requires a real tool reply and retains only a fixed Stage 1 failure code.
   */
  public function testFixedFailureOutcomes(): void {
    $message = [
      'content' => self::FIXTURE_CREDENTIAL,
      'tool_calls' => [['type' => 'function', 'function' => ['name' => 'other_tool']]],
    ];
    $this->assertSame('no_tools', $this->probe($this->client($message), $this->registered())['outcome']);
    $failure = $this->probe($this->client($message, 401), $this->registered());
    $this->assertSame('http:401', $failure['outcome']);
    $this->assertStringNotContainsString(self::FIXTURE_CREDENTIAL, json_encode($failure, JSON_THROW_ON_ERROR));
    $this->assertCount(2, $this->requests);
  }

  /**
   * Refuses missing or mismatched registration before entering the handler.
   */
  public function testRegistrationFencesDispatch(): void {
    $client = $this->client([]);
    $this->assertSame('target_mismatch', $this->probe($client, NULL)['outcome']);
    $different = new ModelIdentity('azure', 'other-model', 'fixture.invalid', '2024-12-01-preview');
    $this->assertSame('target_mismatch', $this->probe($client, $different)['outcome']);
    $this->assertSame([], $this->requests);
  }

  /**
   * Probes through the fixture client's real Stage 1 methods.
   */
  private function probe(AiClientService $client, ?ModelIdentity $registered): array {
    return AgentConnectionProbe::check($client->toolChatTarget(...), $client->chatWithTools(...), $registered);
  }

  /**
   * Returns the registered identity matching the real client's fixture config.
   */
  private function registered(): ModelIdentity {
    return new ModelIdentity('azure', 'fixture-deployment', 'fixture.invalid', '2024-12-01-preview');
  }

  /**
   * Builds a Stage 1 client backed exclusively by an in-memory handler.
   */
  private function client(array $message, int $status = 200): AiClientService {
    $handler = function (RequestInterface $request, array $options) use ($message, $status): FulfilledPromise {
      $this->requests[] = json_decode((string) $request->getBody(), TRUE, flags: JSON_THROW_ON_ERROR);
      $response = new Response($status, ['X-Fixture' => self::FIXTURE_CREDENTIAL], json_encode([
        'choices' => [['message' => $message]],
        'usage' => ['total_tokens' => 42],
      ], JSON_THROW_ON_ERROR));
      $options['on_stats'](new TransferStats($request, $response, 0.0, NULL, ['url' => (string) $request->getUri()]));
      return new FulfilledPromise($response);
    };
    $http = new Client(['handler' => $handler]);
    $config = $this->getConfigFactoryStub([
      'markaspot_ai.settings' => [
        'default_provider' => 'azure',
        'providers' => ['azure' => [
          'api_url' => 'https://fixture.invalid',
          'chat_model' => 'fixture-deployment',
          'api_version' => '2024-12-01-preview',
          'auth_type' => 'api_key_header',
        ]],
      ],
    ]);
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn(new LoggerChannel('fixture'));
    $tracking = $this->createMock(TokenTrackingService::class);
    $tracking->expects($this->never())->method($this->anything());
    return new class ($http, $config, $logger, $tracking) extends AiClientService {

      /**
       * {@inheritdoc}
       */
      protected function resolveApiKey(string $provider, array $providerConfig): string {
        return 'synthetic-connection-fixture';
      }

    };
  }

}
