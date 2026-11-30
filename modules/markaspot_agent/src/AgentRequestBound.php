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
   * The timeout, admission and work log callbacks for the current call.
   *
   * @var array{float, ?\Fiber, ?\Closure(): float, ?\Closure(int): void}|null
   */
  private static ?array $dispatch = NULL;

  /**
   * Adds the bound to an agent-only copy of Drupal's existing HTTP stack.
   */
  public static function client(ClientFactory $factory, HandlerStack $stack): ClientInterface {
    $stack = clone $stack;
    $stack->push(self::middleware(...), 'markaspot_agent_request_bound');
    return $factory->fromOptions(['handler' => $stack]);
  }

  /**
   * Carries the session's remaining subsecond allowance to the HTTP handler.
   *
   * Stage 1 accepts a minimum of one second. The agent-only middleware can
   * further lower the socket timeout without changing other Stage 1 callers.
   *
   * @param float $timeout
   *   The timeout in seconds.
   * @param callable(): array $send
   *   The synchronous Stage 1 call.
   * @param (\Closure(): float)|null $beforeTransport
   *   Final admission immediately before the HTTP handler, returning the time
   *   still available for this request in seconds.
   * @param (\Closure(int): void)|null $recordBound
   *   Records the numeric bound, including when the request is oversized.
   *
   * @return array
   *   The Stage 1 answer.
   */
  public static function withTransportTimeout(float $timeout, callable $send, ?\Closure $beforeTransport = NULL, ?\Closure $recordBound = NULL): array {
    if (($timeout >= 1.0 || $timeout <= 0.0) && $beforeTransport === NULL && $recordBound === NULL) {
      return $send();
    }
    $previous = self::$dispatch;
    self::$dispatch = [$timeout > 0.0 ? $timeout : 1.0, \Fiber::getCurrent(), $beforeTransport, $recordBound];
    try {
      return $send();
    }
    finally {
      self::$dispatch = $previous;
    }
  }

  /**
   * Refuses an unbounded or oversized request before entering transport.
   */
  public static function middleware(callable $next): callable {
    return static function (RequestInterface $request, array $options) use ($next): PromiseInterface {
      $dispatch = self::$dispatch;
      if ($dispatch !== NULL && $dispatch[1] !== \Fiber::getCurrent()) {
        $dispatch = NULL;
      }
      self::check((string) $request->getBody(), $dispatch[3] ?? NULL);
      if ($dispatch !== NULL) {
        [$timeout, , $beforeTransport] = $dispatch;
        if ($beforeTransport !== NULL) {
          $timeout = min($timeout, $beforeTransport());
        }
        $options['timeout'] = min($options['timeout'], $timeout);
        $options['connect_timeout'] = min($options['connect_timeout'], $timeout);
      }
      return $next($request, $options);
    };
  }

  /**
   * Counts the entire wire body and the fixed maximum completion.
   *
   * @param string $json
   *   The serialized payload.
   * @param (\Closure(int): void)|null $recordBound
   *   Receives the bound computed from the payload.
   *
   * @return int
   *   The bound in bytes plus the fixed completion limit.
   */
  public static function check(string $json, ?\Closure $recordBound = NULL): int {
    $bound = strlen($json) + self::ANSWER_LIMIT;
    $recordBound?->__invoke($bound);
    if ($bound > AgentBudget::REQUEST_LIMIT) {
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
    return $bound;
  }

}
