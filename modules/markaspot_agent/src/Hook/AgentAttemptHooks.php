<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Schedules the public check worker independently of the installed loop.
 */
final class AgentAttemptHooks {

  /**
   * Constructs the cron hook.
   *
   * @param \Closure(): \Drupal\markaspot_agent\AgentAttemptRunner $attempts
   *   Resolves the runner only when cron can handle construction failures.
   */
  public function __construct(private readonly \Closure $attempts) {}

  /**
   * Implements hook_cron().
   */
  #[Hook('cron')]
  public function cron(): void {
    try {
      ($this->attempts)()->schedule();
    }
    catch (\Throwable) {
      // The check table remains the work list for the next cron run.
    }
  }

}
