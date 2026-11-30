<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Stub;

/**
 * Scripts the responses returned by the in-memory HTTP handler.
 */
final class ScriptedAgentTransport {

  /**
   * The index of the next scripted provider choice.
   */
  private int $next = 0;

  /**
   * Supplies one provider choice per request.
   */
  public function __construct(private readonly array $choices) {}

  /**
   * Returns the next choice, failing if another request was unexpected.
   */
  public function nextChoice(): array {
    return $this->choices[$this->next++] ?? throw new \LogicException('Unexpected scripted model request.');
  }

  /**
   * Provides only the fields that would appear in a fixture tool call.
   */
  public static function call(string $name, string $arguments = '{}', string $id = 'fixture-call'): array {
    return ['id' => $id, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => $arguments]];
  }

  /**
   * Builds one fixture answer containing the supplied tool calls.
   */
  public static function choice(array ...$calls): array {
    return ['finish_reason' => 'tool_calls', 'message' => [
      'role' => 'assistant', 'content' => 'Discard this assistant prose.', 'tool_calls' => $calls,
    ]];
  }

}
