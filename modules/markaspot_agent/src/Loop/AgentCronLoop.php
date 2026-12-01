<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Loop;

use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\Session\AgentSessionInterface;

/**
 * Runs the fixed timing script through the production session.
 */
final class AgentCronLoop implements AgentLoopInterface {

  /**
   * Uses the installed capability version for checks that are already bound.
   */
  public function __construct(private readonly AgentLoopRegistry $installed) {}

  /**
   * {@inheritdoc}
   */
  public function capability(): string {
    return ProposalStore::CATEGORY_CAPABILITY;
  }

  /**
   * {@inheritdoc}
   */
  public function promptVersion(): string {
    $loop = $this->installed->find($this->capability());
    return $loop === NULL ? 'cron-timing.1' : AgentLoopRegistry::version($loop);
  }

  /**
   * {@inheritdoc}
   */
  public function run(AgentSessionInterface $session): void {
    $session->start('Follow the timing script.', 'Begin.');
    while (($calls = $session->ask()) !== NULL) {
      foreach ($calls as $call) {
        if (!$session->call($call)) {
          return;
        }
      }
    }
  }

}
