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
   * The number of active answers that suppress diagnostics.
   */
  private static int $silenceDepth = 0;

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
    self::$silenceDepth++;
    try {
      return $calculate();
    }
    finally {
      self::$silenceDepth--;
    }
  }

  /**
   * Returns the usual logger outside a preview.
   */
  public static function channel(LoggerInterface $logger): LoggerInterface {
    return self::$silenceDepth > 0 ? new NullLogger() : $logger;
  }

}
