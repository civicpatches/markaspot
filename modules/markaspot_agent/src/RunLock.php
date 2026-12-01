<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Database\Connection;
use Drupal\markaspot_agent\Enum\ToolName;

/**
 * Holds the process-local entity and mail guard for one attempt.
 *
 * Entity methods and fields can run before the hooks. Capability review must
 * also cover revision deletion, other processes, outbound calls, files,
 * writes through State, key-value, queues, configuration or SQL, and any
 * work deferred until after the attempt.
 */
final class RunLock {

  /**
   * The active attempt, retained across container rebuilds in this process.
   */
  private static ?int $attempt = NULL;

  /**
   * The Fiber that entered the attempt, or NULL for the main context.
   */
  private static ?\Fiber $owner = NULL;

  /**
   * The tool currently executing, if any.
   */
  private static ToolName $tool = ToolName::Unknown;

  /**
   * Refusals waiting for the rejected operation's transaction to unwind.
   *
   * @var array<int, list<\Drupal\markaspot_agent\Enum\ToolName>>
   */
  private static array $refusals = [];

  /**
   * Constructs the guard and its work-log writer.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly AgentRecords $records,
    private readonly ?AgentCronTransaction $timing = NULL,
  ) {}

  /**
   * Runs an active attempt and flushes its refusals before it can be ended.
   *
   * Start the attempt first. Enter and exit with no open database
   * transaction. If flushing fails, retry flushRefusals() before finishing
   * the attempt.
   *
   * @param int $attempt
   *   The open work-log attempt ID.
   * @param callable(): T $run
   *   The attempt body, including its calls to tools.
   *
   * @return T
   *   The result of the attempt body.
   *
   * @template T
   */
  public function during(int $attempt, callable $run): mixed {
    if (self::$attempt !== NULL || ($this->database->inTransaction() && !$this->timing?->contains($this->database))) {
      throw new \LogicException('The run lock requires an independent attempt.');
    }
    self::$attempt = $attempt;
    self::$owner = \Fiber::getCurrent();
    try {
      return $run();
    }
    finally {
      self::$attempt = NULL;
      self::$owner = NULL;
      $this->flushRefusals($attempt);
    }
  }

  /**
   * Flushes an attempt's refusals after its operation transactions unwind.
   */
  public function flushRefusals(int $attempt): void {
    if (self::$attempt === $attempt) {
      throw new \LogicException('Release the run lock before flushing refusals.');
    }
    if (isset(self::$refusals[$attempt])) {
      $this->records->recordRunLockRefusals($attempt, self::$refusals[$attempt]);
      unset(self::$refusals[$attempt]);
    }
  }

  /**
   * Checks the attempt and execution context owning an active session.
   */
  public function owns(int $attempt): bool {
    return self::$attempt === $attempt && self::$owner === \Fiber::getCurrent();
  }

  /**
   * Attributes any guard refusal during a tool call to its validated name.
   *
   * @param \Drupal\markaspot_agent\Enum\ToolName $tool
   *   The tool being called.
   * @param callable(): T $call
   *   The tool invocation.
   *
   * @return T
   *   The result of the call.
   *
   * @template T
   */
  public function duringTool(ToolName $tool, callable $call): mixed {
    if (self::$attempt === NULL || self::$owner !== \Fiber::getCurrent()) {
      throw new \LogicException('The current execution context does not hold the run lock.');
    }
    $previous = self::$tool;
    self::$tool = $tool;
    try {
      return $call();
    }
    finally {
      self::$tool = $previous;
    }
  }

  /**
   * Buffers a refusal if an attempt is active.
   */
  public function refuseIfHeld(): bool {
    if (self::$attempt === NULL) {
      return FALSE;
    }
    self::$refusals[self::$attempt][] = self::$tool;
    return TRUE;
  }

}
