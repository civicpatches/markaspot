<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\markaspot_agent\Record\ModelIdentity;
use Drupal\markaspot_ai\Exception\ToolChatException;

/**
 * Checks the registered Stage 1 target without a city or a report.
 */
final class AgentConnectionProbe {

  /**
   * Makes at most one synthetic request and returns only operational facts.
   *
   * @param callable(array): array $resolveTarget
   *   The Stage 1 target resolver.
   * @param callable(array, array, array): array $send
   *   The destination gate's Stage 1 send.
   * @param \Drupal\markaspot_agent\Record\ModelIdentity|null $registered
   *   The operator's registered combination.
   *
   * @return array{provider: ?string, model: ?string, host: ?string, api_version?: ?string, outcome: string}
   *   The allowlisted destination fields and fixed outcome.
   */
  public static function check(callable $resolveTarget, callable $send, ?ModelIdentity $registered): array {
    $messages = [['role' => 'user', 'content' => 'Call health_check with no arguments.']];
    $tools = [['type' => 'function', 'function' => [
      'name' => 'health_check',
      'description' => 'Acknowledge this connection check.',
      'parameters' => ['type' => 'object', 'properties' => (object) [], 'additionalProperties' => FALSE],
    ]]];

    $target = $registered;
    $provider = $registered?->provider;
    try {
      $resolved = $resolveTarget($messages);
      $target = ModelIdentity::fromTarget($resolved);
      $provider = match ($resolved['provider']) {
        'openai', 'azure', 'ionos', 'anthropic' => $resolved['provider'],
        default => NULL,
      };
      if (!$resolved['supports_tools']) {
        throw new ToolChatException('provider_unsupported');
      }
      if ($registered === NULL) {
        throw new ToolChatException('target_mismatch');
      }
      $answer = $send($messages, $tools, [
        'expect_target' => $registered->fields(),
        'max_tokens' => AgentRequestBound::ANSWER_LIMIT,
      ]);
      $outcome = 'no_tools';
      foreach ($answer['tool_calls'] as $call) {
        if (is_array($call)
          && ($call['type'] ?? NULL) === 'function'
          && ($call['function']['name'] ?? NULL) === 'health_check'
          && is_string($call['function']['arguments'] ?? NULL)) {
          $arguments = json_decode($call['function']['arguments']);
          if ($arguments instanceof \stdClass && get_object_vars($arguments) === []) {
            $outcome = 'ok';
            break;
          }
        }
      }
    }
    catch (ToolChatException $exception) {
      $outcome = $exception->reason;
    }

    $result = ['provider' => $provider, 'model' => $target?->model, 'host' => $target?->host];
    if ($provider === 'azure') {
      $result['api_version'] = $target?->apiVersion;
    }
    return $result + ['outcome' => $outcome];
  }

}
