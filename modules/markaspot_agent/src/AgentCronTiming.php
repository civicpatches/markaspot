<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Queue\Memory;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Core\Session\AnonymousUserSession;

/**
 * Times one city's existing due work through the agent's cron path.
 */
final class AgentCronTiming {

  /**
   * Constructs the runner with a transaction and model-free cron services.
   */
  public function __construct(
    private readonly AgentCronTransaction $transaction,
    private readonly AgentAttemptRunner $attempts,
    private readonly AgentReportVisibility $visibility,
    private readonly TimeInterface $time,
    private readonly AccountSwitcherInterface $accounts,
  ) {}

  /**
   * Times an agent cron pass and rolls back all database changes.
   *
   * @return array{reports_considered: int, checks_processed: int, duration_ms: int}
   *   The due reports scanned, checks handled by the worker and elapsed time.
   */
  public function run(int $city, bool $scrubbedCopy): array {
    if (!$scrubbedCopy || $city <= 0 || $this->visibility->rootOfArea($city) !== $city) {
      throw new \InvalidArgumentException('A scrubbed copy and existing root city are required.');
    }

    $this->accounts->switchTo(new AnonymousUserSession());
    try {
      return $this->transaction->run(fn (): array => $this->runQueue($city));
    }
    finally {
      $this->accounts->switchBack();
    }
  }

  /**
   * Schedules and drains the agent queue within its production time window.
   */
  private function runQueue(int $city): array {
    $queue = new Memory(AgentAttemptRunner::QUEUE);
    $start = hrtime(TRUE);
    $considered = $this->attempts->schedule($city, $queue);
    $processed = 0;
    $lease = AgentRecords::ATTEMPT_LEASE;
    $end = $this->time->getCurrentTime() + $lease;
    while ($this->time->getCurrentTime() < $end && ($item = $queue->claimItem($lease))) {
      if ($this->attempts->wake($item->data)) {
        $processed++;
      }
      $queue->deleteItem($item);
    }
    return [
      'reports_considered' => $considered,
      'checks_processed' => $processed,
      'duration_ms' => (int) ceil((hrtime(TRUE) - $start) / 1_000_000),
    ];
  }

}
