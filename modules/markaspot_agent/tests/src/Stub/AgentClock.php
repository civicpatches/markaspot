<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Stub;

use Drupal\Component\Datetime\Time;

/**
 * Supplies a wall clock that can cross an installation's local midnight.
 */
final class AgentClock extends Time {

  /**
   * The current fixture time.
   */
  public ?int $now = NULL;

  /**
   * The optional fixture time for subsecond attempt metrics.
   */
  public ?float $microTime = NULL;

  /**
   * {@inheritdoc}
   */
  public function getCurrentTime(): int {
    return $this->now ?? parent::getCurrentTime();
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentMicroTime(): float {
    return $this->microTime ?? parent::getCurrentMicroTime();
  }

}
