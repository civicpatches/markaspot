<?php

declare(strict_types=1);

namespace Drupal\markaspot_group\Service;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Silences routing and hierarchy diagnostics during a read-only answer.
 */
final class RoutingLog {

  /**
   * Whether an answer currently suppresses diagnostics.
   */
  private static bool $silenced = FALSE;

  /**
   * Runs the calculation with routing diagnostics silenced.
   *
   * @param callable(): T $calculate
   *   The routing calculation.
   *
   * @return T
   *   The result of the calculation.
   *
   * @template T
   */
  public static function whileSilenced(callable $calculate): mixed {
    $previous = self::$silenced;
    self::$silenced = TRUE;
    try {
      return $calculate();
    }
    finally {
      self::$silenced = $previous;
    }
  }

  /**
   * Returns the usual logger outside a preview.
   */
  public static function channel(LoggerInterface $logger): LoggerInterface {
    return self::$silenced ? new NullLogger() : $logger;
  }

}
