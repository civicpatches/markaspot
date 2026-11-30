<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Session;

use Drupal\markaspot_agent\Enum\ToolName;

/**
 * An opaque, in-memory tool call issued to a loop for immediate execution.
 */
final readonly class AgentToolCall {

  /**
   * Captures only the tool identity and arguments needed by the validator.
   *
   * @internal
   */
  public function __construct(private object $issuer, private ToolName $tool, private ?string $arguments) {}

  /**
   * Returns the allowlisted name for the guard and conversation history.
   *
   * @internal
   */
  public function tool(): ToolName {
    return $this->tool;
  }

  /**
   * Invokes the bound validator and executor with the original arguments.
   *
   * @param object $issuer
   *   The private identity of the session that issued this call.
   * @param \Closure(string, mixed): array<mixed> $execute
   *   The executor bound to this check and attempt.
   *
   * @return array<mixed>
   *   The masked tool output or a fixed refusal.
   *
   * @internal
   */
  public function execute(object $issuer, \Closure $execute): array {
    if ($issuer !== $this->issuer) {
      throw new \LogicException('Only the issuing session can execute a tool call.');
    }
    return $execute($this->tool->value, $this->arguments);
  }

}
