<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Http\ClientFactory;
use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Enum\ToolName;
use Drupal\markaspot_ai\Service\AiClientService;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use Psr\Http\Message\RequestInterface;

/**
 * Supplies a deterministic in-memory transport for the Stage 1 client.
 */
final class AgentCronClient extends AiClientService {

  /**
   * Creates the bounded HTTP stack with no network handler.
   */
  public static function httpClient(ClientFactory $factory): ClientInterface {
    return AgentRequestBound::client($factory, HandlerStack::create(self::respond(...)));
  }

  /**
   * {@inheritdoc}
   */
  protected function resolveApiKey(string $provider, array $providerConfig): string {
    return 'cron-fixture';
  }

  /**
   * Returns one choice for each step of the fixed script.
   */
  private static function respond(RequestInterface $request, array $options): FulfilledPromise {
    $payload = json_decode((string) $request->getBody(), TRUE, flags: JSON_THROW_ON_ERROR);
    $reads = count(array_keys(array_column($payload['messages'], 'role'), 'tool', TRUE));
    [$tool, $arguments] = match ($reads) {
      0 => [ToolName::ReadReport, '{}'],
      1 => [ToolName::ReadCategories, '{}'],
      2 => [ToolName::RecordResult, json_encode([
        'outcome' => CheckState::Matches->label(),
        'reason' => 'Fictional timing result.',
      ], JSON_THROW_ON_ERROR)],
      default => throw new \LogicException('Unexpected timing request.'),
    };
    $response = new Response(200, [], json_encode([
      'choices' => [['message' => [
        'role' => 'assistant',
        'tool_calls' => [['type' => 'function', 'function' => ['name' => $tool->value, 'arguments' => $arguments]]],
      ]]],
      'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
    ], JSON_THROW_ON_ERROR));
    $options['on_stats'](new TransferStats($request, $response, 0.0, NULL, ['url' => (string) $request->getUri()]));
    return new FulfilledPromise($response);
  }

}
