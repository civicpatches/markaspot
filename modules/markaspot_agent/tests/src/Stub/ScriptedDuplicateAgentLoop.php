<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Stub;

use Drupal\markaspot_agent\Loop\AgentLoopInterface;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\Session\AgentSessionInterface;

/**
 * Supplies a test-only duplicate loop executing scripted tool calls in order.
 */
final class ScriptedDuplicateAgentLoop implements AgentLoopInterface {

  /**
   * {@inheritdoc}
   */
  public function capability(): string {
    return ProposalStore::DUPLICATE_CAPABILITY;
  }

  /**
   * {@inheritdoc}
   */
  public function promptVersion(): string {
    return 'dup-fixture.1';
  }

  /**
   * {@inheritdoc}
   */
  public function run(AgentSessionInterface $session): void {
    $session->start('Duplicate fixture instructions.', 'Check duplicate.');
    while (($calls = $session->ask()) !== NULL) {
      foreach ($calls as $call) {
        if (!$session->call($call)) {
          return;
        }
      }
    }
  }

}
