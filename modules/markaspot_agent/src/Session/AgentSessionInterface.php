<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Session;

/**
 * The only model and tool interface supplied to an agent loop.
 */
interface AgentSessionInterface {

  /**
   * Supplies the fixed prompt and first message once per attempt.
   */
  public function start(string $fixedPrompt, string $firstMessage): void;

  /**
   * Sends one request and returns its tool calls in execution order.
   *
   * @return list<\Drupal\markaspot_agent\Session\AgentToolCall>|null
   *   Opaque calls to pass to call(), or NULL when the attempt is over.
   */
  public function ask(): ?array;

  /**
   * Executes the next issued call and returns whether the attempt continues.
   */
  public function call(AgentToolCall $call): bool;

}
