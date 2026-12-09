<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Session;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\markaspot_agent\AgentDestinationGate;
use Drupal\markaspot_agent\AgentRecords;
use Drupal\markaspot_agent\AgentTextMask;
use Drupal\markaspot_agent\AgentTools;
use Drupal\markaspot_agent\Enum\AttemptError;
use Drupal\markaspot_agent\Loop\AgentLoopRegistry;
use Drupal\markaspot_agent\RunLock;

/**
 * Binds the registered loop and runs it within a caller-claimed attempt.
 */
final class AgentSessionRunner {

  /**
   * Constructs the public session entry point for an attempt owner.
   */
  public function __construct(
    private readonly AgentLoopRegistry $loops,
    private readonly AgentRecords $records,
    private readonly RunLock $lock,
    private readonly AgentDestinationGate $destination,
    private readonly AgentTools $tools,
    private readonly AgentTextMask $mask,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Runs the capability after version binding and a successful claim.
   *
   * @param int $check
   *   The pending check ID.
   * @param string $capability
   *   The capability that owns the check.
   * @param callable(int): ?int $claim
   *   The caller's check claim, returning a committed attempt ID or NULL.
   * @param bool $probe
   *   Whether the caller authorizes a recovery probe on the first request.
   *
   * @return \Drupal\markaspot_agent\Session\AgentSessionOutcome|null
   *   The finished attempt, or NULL if no session was started.
   */
  public function run(int $check, string $capability, callable $claim, bool $probe = FALSE): ?AgentSessionOutcome {
    $loop = $this->loops->find($capability);
    if ($loop === NULL || !$this->records->bindPromptVersion($check, $capability, AgentLoopRegistry::version($loop))) {
      return NULL;
    }
    $attempt = $claim($check);
    if ($attempt === NULL) {
      return NULL;
    }
    return $this->records->withBoundedLockWait(function () use ($check, $attempt, $loop, $capability, $probe): AgentSessionOutcome {
      $start = $this->time->getCurrentMicroTime();
      $outcome = $this->lock->during($attempt, function () use ($check, $attempt, $loop, $capability, $probe, $start): AgentSessionOutcome {
        $execute = $this->tools->tryBind($check, $attempt, $start);
        if ($execute === NULL) {
          return new AgentSessionOutcome(0, 0, 0, AttemptError::CheckUnavailable, NULL);
        }
        $session = new AgentSession($check, $attempt, $this->lock, $this->destination, $this->tools, $this->records, $this->mask, $probe, $execute, $start, $capability);
        $error = NULL;
        try {
          $loop->run($session);
        }
        catch (\Throwable) {
          $error = $this->tools->workError($check, $attempt) ?? AttemptError::Unexpected;
        }
        return $session->complete(AgentRecords::elapsedMs($start, $this->time->getCurrentMicroTime()), $error);
      });
      $this->tools->finishRun($check, $attempt, $outcome);
      return $outcome;
    });
  }

}
