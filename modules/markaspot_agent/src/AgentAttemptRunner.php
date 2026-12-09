<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueInterface;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\SystemPath;
use Drupal\markaspot_agent\Exception\AgentRequestException;
use Drupal\markaspot_agent\Loop\AgentLoopRegistry;
use Drupal\markaspot_agent\Session\AgentSessionRunner;

/**
 * Finds due work in the check table and runs it through the public session.
 */
final class AgentAttemptRunner {

  public const QUEUE = 'markaspot_agent_due';

  /**
   * Constructs the runner with a queue for disposable wake-ups.
   */
  public function __construct(
    private readonly AgentRecords $records,
    private readonly AgentSettings $settings,
    private readonly AgentDestinationGate $destination,
    private readonly AgentTools $tools,
    private readonly AgentLoopRegistry $loops,
    private readonly AgentSessionRunner $sessions,
    private readonly QueueFactory $queues,
    private readonly AgentOperatorSignals $signals,
  ) {}

  /**
   * Recovers abandoned attempts and recreates wake-ups for all due work.
   *
   * @return int
   *   The number of due reports considered.
   */
  public function schedule(?int $cityScope = NULL, ?QueueInterface $queue = NULL): int {
    $age = $this->records->oldestWaitingAge($cityScope);
    if ($age !== NULL) {
      $this->signals->oldestWaiting($age);
    }
    $after = 0;
    while ($expired = $this->records->expiredAttempts($after, $cityScope)) {
      foreach ($expired as $attempt => $check) {
        $this->signals->hangingAttempt($check, $attempt);
        try {
          $this->tools->finishRun($check, $attempt, NULL);
        }
        catch (\Throwable) {
          // This recovery can be retried independently on the next cron run.
        }
      }
      $after = array_key_last($expired);
    }

    $capabilities = array_values(array_intersect(ProposalStore::CAPABILITIES, $this->loops->capabilities()));
    if ($capabilities === [] || $this->settings->requestInstallation()['paused']) {
      return 0;
    }
    $queue ??= $this->queues->get(self::QUEUE);
    $enabled = [];
    $after = 0;
    $considered = 0;
    while ($due = $this->records->dueChecks($after, $cityScope, $capabilities)) {
      $considered += count($due);
      foreach ($due as $check => $city) {
        $enabled[$city] ??= $this->settings->localRequestError($city) === NULL;
        if ($enabled[$city]) {
          $queue->createItem($check);
        }
      }
      $after = array_key_last($due);
    }
    return $considered;
  }

  /**
   * Treats a queue item only as a hint and rechecks all admission facts.
   *
   * @return bool
   *   Whether the worker handled a due check.
   */
  public function wake(int $check): bool {
    $due = $this->records->dueCheck($check);
    if ($due === NULL || $this->loops->find($due['capability']) === NULL) {
      return FALSE;
    }
    $city = $due['city'];
    $capability = $due['capability'];
    $installation = $this->settings->requestInstallation();
    $probe = $installation['disruption'] !== NULL;
    try {
      $this->destination->preflight($city, [], $probe, SystemPath::QueueWorker);
    }
    catch (AgentRequestException) {
      // The checks table will offer this check again when work is allowed.
      return FALSE;
    }
    if ($probe && !$installation['probe_due']) {
      return FALSE;
    }
    if (!$probe && ($cause = $this->records->pendingFailure($check)) !== NULL) {
      $this->tools->finishPendingCheck($check, $cause);
      return TRUE;
    }
    if (!$this->records->hasRequestAllowance($check)) {
      if ($probe) {
        try {
          $this->destination->probeInstallation($city);
        }
        catch (AgentRequestException) {
          return FALSE;
        }
      }
      $this->tools->finishPendingCheck($check, Cause::NoResult);
      return TRUE;
    }
    if ($this->tools->prepare($check, probe: $probe) === NULL) {
      $this->tools->finishPendingCheck($check, NULL);
      return TRUE;
    }
    return $this->sessions->run($check, $capability, $this->records->beginAttempt(...), $probe) !== NULL;
  }

}
