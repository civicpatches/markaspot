<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Database\Statement\FetchAs;
use Drupal\markaspot_agent\AgentDestinationGate;
use Drupal\markaspot_agent\AgentRequestBound;
use Drupal\markaspot_agent\AgentToolContract;
use Drupal\markaspot_ai\Exception\ToolChatException;
use Drupal\markaspot_ai\Service\AiClientService;
use Drupal\Tests\markaspot_agent\Stub\ScriptedAgentTransport;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use Psr\Http\Message\RequestInterface;

/**
 * Supplies genuine Stage 1 requests with an in-memory HTTP handler.
 */
abstract class AgentRequestTestBase extends AgentSaveTriggerTestBase {

  /**
   * Provider requests that passed the serialization guard.
   *
   * @var list<array{host: string, body: string, timeout: float, connect_timeout: float}>
   */
  protected array $outgoing = [];

  /**
   * Stage 1 invocations and options, including pre-transport refusals.
   *
   * @var list<array<string, mixed>>
   */
  protected array $calls = [];

  /**
   * Runs immediately before the real transport method re-resolves its target.
   */
  protected ?\Closure $beforeResolution = NULL;

  /**
   * Runs after dispatch has been observed and before the fixture responds.
   */
  protected ?\Closure $beforeResponse = NULL;

  /**
   * Whether the synthetic provider access is present.
   */
  protected bool $hasFixtureAccess = TRUE;

  /**
   * Whether the fixture omits transport statistics.
   */
  protected bool $omitStats = FALSE;

  /**
   * Whether the fixture refuses target resolution under sovereign policy.
   */
  protected bool $blockTarget = FALSE;

  /**
   * Synthetic provider usage included in the fixture response if supplied.
   */
  protected ?array $usage = ['prompt_tokens' => 100, 'completion_tokens' => 20, 'total_tokens' => 120];

  /**
   * The synthetic HTTP response status, or zero to simulate a timeout.
   */
  protected int $status = 200;

  /**
   * Supplies a sequence of provider answers for session fixtures.
   */
  protected ?ScriptedAgentTransport $scriptedTransport = NULL;

  /**
   * The gate with the synthetic Stage 1 transport.
   */
  protected AgentDestinationGate $gate;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->assertInstanceOf(AiClientService::class, $this->container->get('markaspot_agent.tool_client'));
    $handler = function (RequestInterface $request, array $options): FulfilledPromise {
      $this->outgoing[] = [
        'host' => $request->getUri()->getHost(),
        'body' => (string) $request->getBody(),
        'timeout' => $options['timeout'],
        'connect_timeout' => $options['connect_timeout'],
      ];
      if ($this->beforeResponse !== NULL) {
        ($this->beforeResponse)();
      }
      if ($this->status === 0) {
        throw new ConnectException('Fixture timeout', $request, NULL, ['errno' => 28]);
      }
      $choice = $this->scriptedTransport?->nextChoice() ?? [
        'message' => ['role' => 'assistant', 'content' => 'Fixture answer'],
      ];
      $response = new Response($this->status, [], json_encode([
        'choices' => [$choice],
        'usage' => $this->usage,
      ], JSON_THROW_ON_ERROR));
      if (!$this->omitStats) {
        $options['on_stats'](new TransferStats($request, $response, 0.01, NULL, ['url' => (string) $request->getUri()]));
      }
      return new FulfilledPromise($response);
    };
    $http = AgentRequestBound::client($this->container->get('http_client_factory'), HandlerStack::create($handler));
    $before = function (array $options): void {
      $this->calls[] = $options;
      if ($this->beforeResolution !== NULL) {
        ($this->beforeResolution)();
      }
    };
    $client = new class (
      $http, $this->container->get('config.factory'), $this->container->get('logger.factory'),
      $this->container->get('markaspot_ai.token_tracking'),
    ) extends AiClientService {

      /**
       * Receives request options immediately before Stage 1's fresh lookup.
       */
      public \Closure $before;

      /**
       * Resolves whether this fixture has synthetic access.
       */
      public \Closure $hasAccess;

      /**
       * Indicates a synthetic policy block during target resolution.
       */
      public \Closure $blocked;

      /**
       * {@inheritdoc}
       */
      public function toolChatTarget(array $messages = []): array {
        if (($this->blocked)()) {
          throw new ToolChatException('sovereign_blocked');
        }
        return parent::toolChatTarget($messages);
      }

      /**
       * {@inheritdoc}
       */
      public function chatWithTools(array $messages, array $tools, array $options = []): array {
        ($this->before)($options);
        return parent::chatWithTools($messages, $tools, $options);
      }

      /**
       * {@inheritdoc}
       */
      protected function resolveApiKey(string $provider, array $providerConfig): string {
        return ($this->hasAccess)() ? 'isolated-fixture' : '';
      }

    };
    $client->before = $before;
    $client->hasAccess = fn (): bool => $this->hasFixtureAccess;
    $client->blocked = fn (): bool => $this->blockTarget;
    $this->container->set('markaspot_agent.tool_client', $client);
    $this->gate = $this->container->get(AgentDestinationGate::class);
    $this->createOffice('Fixture office', $this->target);
    $this->startCity();
  }

  /**
   * Sends a fictional request through the single-request gate.
   */
  protected function send(int $check, string $text = 'Fictional report', bool $probe = FALSE): array {
    return $this->gate->send($check, [['role' => 'user', 'content' => $text]], AgentToolContract::definitions(), probe: $probe);
  }

  /**
   * Creates a waiting report check through the production save hook.
   */
  protected function waitingCheck(): int {
    $report = $this->newReport(['changed' => 1000]);
    $report->save();
    $check = $this->checks($report)[0];
    $this->assertSame('waiting', $check['state']);
    return (int) $check['id'];
  }

  /**
   * Reads events of the requested kind in their immutable sequence.
   */
  protected function requestEvents(string $kind): array {
    return $this->database->select('markaspot_agent_event', 'e')->fields('e')
      ->condition('kind', $kind)->orderBy('id')->execute()->fetchAll(FetchAs::Associative);
  }

}
