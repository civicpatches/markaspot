<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Stub;

use Drupal\markaspot_agent\Loop\AgentLoopInterface;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\Session\AgentSessionInterface;

/**
 * Supplies a test-only prompt and executes provider calls in order.
 */
final class ScriptedAgentLoop implements AgentLoopInterface {

  /**
   * The test version, adjustable between runs to simulate a new release.
   */
  public string $version = 'fixture.1';

  /**
   * Text supplied by the fixture before the first request.
   */
  public string $prompt = 'Fixture instructions.';

  /**
   * The fixture's initial user message.
   */
  public string $firstMessage = 'Begin the fixture.';

  /**
   * An optional interleaving immediately before each call is handed back.
   */
  public ?\Closure $beforeTool = NULL;

  /**
   * An optional replacement script for session boundary tests.
   */
  public ?\Closure $script = NULL;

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
    return $this->version;
  }

  /**
   * {@inheritdoc}
   */
  public function run(AgentSessionInterface $session): void {
    $session->start($this->prompt, $this->firstMessage);
    if ($this->script !== NULL) {
      ($this->script)($session);
      return;
    }
    $index = 0;
    while (($calls = $session->ask()) !== NULL) {
      foreach ($calls as $call) {
        if ($this->beforeTool !== NULL) {
          ($this->beforeTool)($index);
        }
        $index++;
        if (!$session->call($call)) {
          return;
        }
      }
    }
  }

}
