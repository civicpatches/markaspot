<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Loop;

use Drupal\markaspot_agent\Session\AgentSessionInterface;

/**
 * Supplies a capability's fixed prompt and its model and tool sequence.
 *
 * Register implementations with the markaspot_agent.loop service tag.
 * Implementations are first-party, are reviewed against sections 1.3 and 6.4,
 * and must use only the session.
 */
interface AgentLoopInterface {

  /**
   * Returns the public capability code this loop implements.
   */
  public function capability(): string;

  /**
   * Returns the version of the fixed prompt passed to the session.
   */
  public function promptVersion(): string;

  /**
   * Runs the sequence using only the session's model and tool entry points.
   */
  public function run(AgentSessionInterface $session): void;

}
