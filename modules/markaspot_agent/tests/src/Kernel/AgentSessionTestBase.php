<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\markaspot_agent\AgentRecords;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\Record\ModelIdentity;
use Drupal\markaspot_agent\Session\AgentSessionOutcome;
use Drupal\markaspot_agent\Session\AgentSessionRunner;
use Drupal\Tests\markaspot_agent\Stub\AgentClock;
use Drupal\Tests\markaspot_agent\Stub\ScriptedAgentLoop;
use Drupal\Tests\markaspot_agent\Stub\ScriptedAgentTransport;

/**
 * Supplies the public session with a tagged loop and scripted local transport.
 */
abstract class AgentSessionTestBase extends AgentRequestTestBase {

  /**
   * Number of calls to the caller's attempt claim.
   */
  protected int $claims = 0;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->getDefinition('datetime.time')->setClass(AgentClock::class);
    if ($this->name() !== 'testWithoutRegisteredLoop') {
      $container->register(ScriptedAgentLoop::class)->addTag('markaspot_agent.loop');
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Group fixture setup can rebuild the container. Claims and cron must
    // use the same clock as sessions in the rebuilt container.
    $this->records = $this->container->get(AgentRecords::class);
    $this->settings->enterCombination((int) $this->city->id(), new ModelIdentity('openai', 'save-fixture-model', 'save-fixture.invalid'));
  }

  /**
   * Supplies the registered fixture loop for this test case.
   */
  protected function loop(): ScriptedAgentLoop {
    return $this->container->get(ScriptedAgentLoop::class);
  }

  /**
   * Runs the production session using the existing attempt records primitive.
   */
  protected function runSession(int $check, ?\Closure $beforeClaim = NULL): ?AgentSessionOutcome {
    return $this->container->get(AgentSessionRunner::class)->run($check, ProposalStore::CATEGORY_CAPABILITY, function (int $id) use ($beforeClaim): ?int {
      $this->claims++;
      if ($beforeClaim !== NULL) {
        $beforeClaim();
      }
      return $this->records->beginAttempt($id);
    });
  }

  /**
   * Makes the transport return a predetermined set of model answers.
   */
  protected function script(array ...$choices): void {
    $this->scriptedTransport = new ScriptedAgentTransport($choices);
  }

  /**
   * Reads the fixture's persisted agent rows in ID order.
   */
  protected function agentRows(string $table): array {
    return $this->database->select('markaspot_agent_' . $table, 'agent')->fields('agent')->orderBy('id')
      ->execute()->fetchAll(FetchAs::Associative);
  }

}
