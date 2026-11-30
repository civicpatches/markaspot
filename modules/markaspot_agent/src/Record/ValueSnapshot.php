<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Record;

/**
 * A value's identifier and label from the product at the time of an event.
 */
final readonly class ValueSnapshot {

  /**
   * Constructs a value snapshot.
   */
  public function __construct(public int $id, public string $name) {
    if ($id < 0 || $name === '' || mb_strlen($name) > 255 || preg_match('/[\x00-\x1f\x7f]/', $name)) {
      throw new \InvalidArgumentException('Invalid value snapshot.');
    }
  }

}
