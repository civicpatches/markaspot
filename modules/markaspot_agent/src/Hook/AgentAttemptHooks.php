<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\markaspot_agent\AgentAttemptRunner;

/**
 * Schedules the public check worker independently of the installed loop.
 */
final class AgentAttemptHooks {

  /**
   * Constructs the cron hook.
   */
  public function __construct(private readonly AgentAttemptRunner $attempts) {}

  /**
   * Implements hook_cron().
   */
  #[Hook('cron')]
  public function cron(): void {
    try {
      $this->attempts->schedule();
    }
    catch (\Throwable) {
      // The check table remains the work list for the next cron run.
    }
  }

}
