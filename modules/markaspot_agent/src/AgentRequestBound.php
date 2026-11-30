<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Http\ClientFactory;
use Drupal\markaspot_agent\Exception\AgentRequestPolicyException;
use Drupal\markaspot_agent\Exception\AgentRequestTooLargeException;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;

/**
 * Applies the token ceiling to the exact JSON produced by the Stage 1 client.
 */
final class AgentRequestBound {

  public const ANSWER_LIMIT = 1_000;
  public const REQUEST_TIMEOUT = 20;

  /**
   * Adds the bound to an agent-only copy of Drupal's existing HTTP stack.
   */
  public static function client(ClientFactory $factory, HandlerStack $stack): ClientInterface {
    $stack = clone $stack;
    $stack->push(self::middleware(...), 'markaspot_agent_request_bound');
    return $factory->fromOptions(['handler' => $stack]);
  }

  /**
   * Refuses an unbounded or oversized request before entering transport.
   */
  public static function middleware(callable $next): callable {
    return static function (RequestInterface $request, array $options) use ($next): PromiseInterface {
      self::check((string) $request->getBody());
      return $next($request, $options);
    };
  }

  /**
   * Counts the entire wire body and the fixed maximum completion.
   */
  public static function check(string $json): int {
    if (strlen($json) + self::ANSWER_LIMIT > AgentBudget::REQUEST_LIMIT) {
      throw new AgentRequestTooLargeException();
    }
    $payload = json_decode($json, TRUE);
    // Stage 1 supports both spellings, and can omit or raise the limit by
    // provider configuration. Only the fixed answer limit is budgeted here.
    $limits = is_array($payload) ? array_intersect_key($payload, ['max_tokens' => TRUE, 'max_completion_tokens' => TRUE]) : [];
    if (count($limits) !== 1 || reset($limits) !== self::ANSWER_LIMIT
      || !is_array($payload['messages'] ?? NULL) || !is_array($payload['tools'] ?? NULL)) {
      throw new AgentRequestPolicyException();
    }
    foreach ($payload['messages'] as $message) {
      // Vision can charge for image processing independently of wire size.
      if (!is_array($message) || (isset($message['content']) && !is_string($message['content']))) {
        throw new AgentRequestPolicyException();
      }
    }
    return strlen($json) + self::ANSWER_LIMIT;
  }

}
