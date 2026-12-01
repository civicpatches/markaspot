<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Database\Connection;

/**
 * Gives the model-free cron services one rollback-only database scope.
 */
final class AgentCronTransaction {

  /**
   * Whether the timing command owns the open transaction.
   */
  private bool $active = FALSE;

  /**
   * Constructs the transaction scope.
   */
  public function __construct(private readonly Connection $database) {}

  /**
   * Runs the fixture and rolls back before returning or propagating an error.
   *
   * @param callable(): T $run
   *   The model-free cron run.
   *
   * @return T
   *   The measured result.
   *
   * @template T
   */
  public function run(callable $run): mixed {
    if ($this->database->inTransaction()) {
      throw new \LogicException('Cron timing requires its own transaction.');
    }
    $transaction = $this->database->startTransaction();
    $this->active = TRUE;
    try {
      return $run();
    }
    finally {
      $this->active = FALSE;
      $transaction->rollBack();
    }
  }

  /**
   * Confirms that a write uses the active rollback-only connection.
   */
  public function contains(Connection $database): bool {
    return $this->active && $database === $this->database && $database->inTransaction();
  }

}
