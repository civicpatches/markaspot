<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Database\Connection;

/**
 * Keeps row lock waits short relative to the attempt lease.
 */
final class AgentLockWait {

  /**
   * Runs a phase with a five-second lock timeout, then restores the connection.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The connection doing attempt or admission work.
   * @param callable(): T $work
   *   The work with bounded lock waits.
   *
   * @return T
   *   The outcome of the work.
   *
   * @template T
   */
  public static function during(Connection $database, callable $work): mixed {
    [$read, $write, $limit] = match ($database->databaseType()) {
      'mysql' => ['SELECT @@SESSION.innodb_lock_wait_timeout', 'SET SESSION innodb_lock_wait_timeout = %d', 5],
      'pgsql' => ["SELECT current_setting('lock_timeout')", NULL, '5s'],
      'sqlite' => ['PRAGMA busy_timeout', 'PRAGMA busy_timeout = %d', 5_000],
      default => throw new \LogicException('Agent attempts require a database with bounded lock waits.'),
    };
    $previous = $database->query($read)->fetchField();
    $apply = static function (int|string $timeout) use ($database, $write): void {
      if ($write === NULL) {
        $database->query("SELECT set_config('lock_timeout', :limit, FALSE)", [':limit' => $timeout]);
      }
      else {
        // MariaDB rejects string-bound placeholders for integer settings.
        $database->query(sprintf($write, (int) $timeout));
      }
    };
    $apply($limit);
    try {
      return $work();
    }
    finally {
      $apply($previous);
    }
  }

}
