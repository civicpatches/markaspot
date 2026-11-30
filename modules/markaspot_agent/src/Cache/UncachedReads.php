<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Cache;

/**
 * Bypasses Drupal cache storage while the agent reads current product facts.
 */
final class UncachedReads {

  /**
   * Whether the current operation bypasses the Drupal cache backends.
   */
  private static bool $active = FALSE;

  /**
   * Indicates that the current operation must read without using cache bins.
   */
  public static function active(): bool {
    return self::$active;
  }

  /**
   * Runs a fresh read without evicting or filling shared cache entries.
   *
   * @param callable(): T $read
   *   The operation that reads from product storage.
   *
   * @return T
   *   The result of the operation.
   *
   * @template T
   */
  public static function run(callable $read): mixed {
    $previous = self::$active;
    self::$active = TRUE;
    try {
      return $read();
    }
    finally {
      self::$active = $previous;
    }
  }

}
