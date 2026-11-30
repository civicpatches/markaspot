<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Authentication\AuthenticationProviderInterface;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies cron recovery when the report saved and the proposal did not end.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentSaveRecoveryKernelTest extends AgentReportTestBase {

  /**
   * Revision seen on the last outer report update.
   */
  private ?int $outerRevision = NULL;

  /**
   * Whether the fixture should overwrite a revision in place.
   */
  private bool $overwriteRevision = FALSE;

  /**
   * Recovery candidates eligible for the one-shot fixture error.
   *
   * @var list<int>
   */
  private array $cronCandidates = [];

  /**
   * The candidate that threw during cron.
   */
  private ?int $failedCandidate = NULL;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->enableModules(['dblog']);
    $this->installSchema('dblog', ['watchdog']);
    $this->createReport();
  }

  /**
   * A failed proposal write signals, then cron ends and blocks it once.
   */
  public function testFailedSaveStepSignalsAndCronRecoversOnce(): void {
    $revision = $this->saveWithFailedEventInsert();
    $this->assertSignal($revision);
    $store = $this->container->get(ProposalStore::class);
    $nid = (int) $this->report->id();
    $this->assertFalse($store->isTargetBlocked($nid, (int) $this->target->id()));
    $stored = $this->assertStoredCategory($this->target);
    $this->assertSame('Fictional edited report text', $stored->get('body')->value);

    $this->runCron();
    $this->assertLateEnd($revision, (int) $this->target->id());
    $this->assertTrue($store->isTargetBlocked($nid, (int) $this->source->id()));
    $this->assertTrue($store->isTargetBlocked($nid, (int) $this->target->id()));
    $this->assertFalse($store->isTargetBlocked($nid, (int) $this->third->id()));
    $this->assertFalse($store->isTargetBlocked($nid + 1, (int) $this->target->id()));

    $end = $this->proposalRow();
    $events = $this->events();
    $this->runCron();
    $this->assertSame($end, $this->proposalRow());
    $this->assertSame($events, $this->events());
    $this->assertSignal($revision);
    $this->assertSame($stored->getRevisionId(), $this->assertStoredCategory($this->target)->getRevisionId());
  }

  /**
   * Later saves cannot claim the proposal or stand in for the deciding save.
   */
  public function testTwoLaterSavesRetainTheDecidingRevision(): void {
    $revision = $this->saveWithFailedEventInsert();
    $this->withCookieAccount(function (): void {
      $this->report->setNewRevision(TRUE);
      $this->report->set('body', ['value' => 'A later text edit', 'format' => 'plain_text'])->save();
      $this->report->setNewRevision(TRUE);
      $this->report->set('field_category', $this->third->id())->save();
    });
    $stored = $this->assertStoredCategory($this->third);
    $this->assertGreaterThan($revision + 1, (int) $stored->getRevisionId());
    $this->assertOpen();

    $this->runCron();
    $this->assertLateEnd($revision, (int) $this->target->id());
    $this->assertSame($stored->getRevisionId(), $this->assertStoredCategory($this->third)->getRevisionId());
  }

  /**
   * A return to the source before cron leaves no stored category mismatch.
   */
  public function testReturnToSourceLeavesProposalOpenAndUnblocked(): void {
    $this->saveWithFailedEventInsert();
    $this->withCookieAccount(function (): void {
      $this->report->setNewRevision(TRUE);
      $this->report->set('field_category', $this->source->id())->save();
    });
    $this->assertStoredCategory($this->source);
    $this->assertOpen();

    $this->runCron();
    $this->assertOpen();
    $this->assertSourceAndTargetUnblocked();
  }

  /**
   * An overwritten source revision gives cron no exact saving revision.
   */
  public function testInPlaceChangeEndsWithUnavailableRevision(): void {
    $sourceRevision = (int) $this->report->getRevisionId();
    $this->overwriteRevision = TRUE;
    $this->assertSame($sourceRevision, $this->saveWithFailedEventInsert());

    $this->runCron();
    $this->assertLateEnd(NULL, (int) $this->target->id());
  }

  /**
   * A text save after promotion cannot stand in for the older pending revision.
   */
  public function testPromotedOlderPendingRevisionIsUnavailable(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $pending = clone $this->report;
    $pending->setNewRevision(TRUE);
    $pending->isDefaultRevision(FALSE);
    $pending->set('field_category', $this->target->id())->save();
    $pendingRevision = (int) $pending->getRevisionId();
    $this->assertFalse($pending->isDefaultRevision());

    $this->report->setNewRevision(TRUE);
    $this->report->set('body', ['value' => 'Text before the proposal', 'format' => 'plain_text'])->save();
    $sourceRevision = (int) $this->report->getRevisionId();
    $this->assertGreaterThan($pendingRevision, $sourceRevision);
    $this->database->update('markaspot_agent_proposal')
      ->fields(['source_revision' => $sourceRevision])
      ->condition('id', $this->proposal)->execute();

    $this->report = $storage->loadRevision($pendingRevision);
    $this->assertFalse($this->report->isDefaultRevision());
    $this->overwriteRevision = TRUE;
    $this->report->isDefaultRevision(TRUE);
    $this->assertSame($pendingRevision, $this->saveWithFailedEventInsert());
    $this->assertSame($pendingRevision, (int) $this->assertStoredCategory($this->target)->getRevisionId());
    $this->overwriteRevision = FALSE;
    $this->report->setNewRevision(TRUE);
    $this->report->set('body', ['value' => 'Text after promotion', 'format' => 'plain_text'])->save();
    $this->assertGreaterThan($sourceRevision, (int) $this->report->getRevisionId());

    $this->runCron();
    $this->assertLateEnd(NULL, (int) $this->target->id());
  }

  /**
   * A PHP error in one candidate leaves the other decisions recoverable.
   */
  public function testCronContinuesAfterCandidateError(): void {
    $proposals = [];
    for ($index = 0; $index < 3; $index++) {
      if ($index > 0) {
        $this->createReport(['request_id' => '2026-00' . ($index + 1)]);
      }
      $this->saveWithFailedEventInsert();
      $proposals[(int) $this->report->id()] = $this->proposal;
    }
    $this->cronCandidates = array_keys($proposals);

    $this->runCron();

    $this->assertNotNull($this->failedCandidate);
    $failedProposal = $proposals[$this->failedCandidate];
    $open = $this->database->select('markaspot_agent_proposal', 'proposal')
      ->fields('proposal', ['id'])->condition('open_slot', 1)->execute()->fetchCol();
    $this->assertSame([$failedProposal], array_map('intval', $open));
    $ended = array_map('intval', array_column($this->events(), 'proposal_id'));
    $this->assertEqualsCanonicalizing(array_values(array_diff($proposals, [$failedProposal])), $ended);
  }

  /**
   * Throws on the first candidate loaded during the test's cron pass.
   *
   * @param \Drupal\node\NodeInterface[] $nodes
   *   The loaded nodes.
   */
  #[Hook('node_load')]
  public function failOneCronCandidate(array $nodes): void {
    if ($this->failedCandidate !== NULL) {
      return;
    }
    foreach ($this->cronCandidates as $nid) {
      if (isset($nodes[$nid])) {
        $this->failedCandidate = $nid;
        throw new \Error('Fictional recovery failure.');
      }
    }
  }

  /**
   * Deleting the deciding revision leaves later snapshots without provenance.
   */
  public function testDeletedDecidingRevisionIsUnavailable(): void {
    $revision = $this->saveWithFailedEventInsert();
    $this->report->setNewRevision(TRUE);
    $this->report->set('body', ['value' => 'Later text', 'format' => 'plain_text'])->save();
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->deleteRevision($revision);

    $this->runCron();
    $this->assertLateEnd(NULL, (int) $this->target->id());
  }

  /**
   * Capture failures signal before the outer revision ID is assigned.
   */
  public function testCaptureFailureSignalsWithoutRevision(): void {
    $this->withCookieAccount(function (): void {
      $provider = $this->createMock(AuthenticationProviderInterface::class);
      $provider->expects($this->once())->method('applies')->willThrowException(new \RuntimeException('Fictional exception text.'));
      $this->container->get('authentication_collector')->addProvider($provider, 'fixture_failure', 100);
      $this->report->setNewRevision(TRUE);
      $this->report->set('field_category', $this->target->id())->save();
    });
    $this->assertStoredCategory($this->target);
    $this->assertOpen();
    $this->assertSignal(0);

    $this->runCron();
    $this->assertNotNull($this->outerRevision);
    $this->assertLateEnd($this->outerRevision, (int) $this->target->id());
  }

  /**
   * An automatic category save noticed by proof 1a creates neither block.
   */
  public function testOrdinaryAutomaticEndLeavesSourceAndTargetUnblocked(): void {
    $this->report->set('field_category', $this->target->id())->save();
    $this->assertStoredCategory($this->target);
    $event = $this->assertDecision('obsolete', NULL, 'no_web_request');

    $this->runCron();
    $this->assertSourceAndTargetUnblocked();
    $this->assertSame([$event], $this->events());
  }

  /**
   * Observes the SQL-assigned revision before Group can re-save the report.
   */
  #[Hook('node_update')]
  public function observeOuterRevision(NodeInterface $node): void {
    if ($node->id() === $this->report->id() && !_markaspot_group_is_syncing()) {
      $this->outerRevision = (int) $node->getRevisionId();
    }
  }

  /**
   * Overrides the product revision policy to exercise overwritten history.
   */
  #[Hook('entity_presave', order: Order::Last)]
  public function overwriteRevisionInPlace(EntityInterface $entity): void {
    if ($this->overwriteRevision && $entity instanceof NodeInterface && $entity->id() === $this->report->id()) {
      $entity->setNewRevision(FALSE);
    }
  }

  /**
   * Injects a failed event write and verifies the report and proposal state.
   */
  private function saveWithFailedEventInsert(): int {
    $schema = $this->database->schema();
    $before = $this->proposalRow();
    $this->assertTrue($schema->dropField('markaspot_agent_event', 'kind'));
    $this->withCookieAccount(function (): void {
      $this->report->setNewRevision(TRUE);
      $this->report->set('body', ['value' => 'Fictional edited report text', 'format' => 'plain_text']);
      $this->report->set('field_category', $this->target->id())->save();
    });
    $schema->addField('markaspot_agent_event', 'kind', ['type' => 'varchar_ascii', 'length' => 32, 'not null' => TRUE]);
    $this->assertStoredCategory($this->target);
    $this->assertSame(
      array_diff_key($before, array_flip(['recovery_from_revision', 'recovery_revision'])),
      array_diff_key($this->proposalRow(), array_flip(['recovery_from_revision', 'recovery_revision'])),
    );
    $this->assertOpen();
    $this->assertNotNull($this->outerRevision);
    return $this->outerRevision;
  }

  /**
   * Checks the whole signal message and every substitution in the log.
   */
  private function assertSignal(int $revision): void {
    $logs = $this->database->select('watchdog', 'log')
      ->fields('log', ['message', 'variables', 'location', 'referer', 'hostname'])
      ->condition('type', 'markaspot_agent')->execute()->fetchAll(FetchAs::Associative);
    $this->assertCount(1, $logs);
    $this->assertSame('markaspot_agent.save_step_failed report=@report proposal=@proposal revision=@revision', $logs[0]['message']);
    $this->assertSame([
      '@report' => (int) $this->report->id(),
      '@proposal' => $this->proposal,
      '@revision' => $revision,
    ], unserialize($logs[0]['variables'], ['allowed_classes' => FALSE]));
    $this->assertSame('', $logs[0]['location']);
    $this->assertSame('', $logs[0]['referer']);
    $this->assertSame('', $logs[0]['hostname']);
  }

  /**
   * Runs the real cron hook through Drupal's cron service.
   */
  private function runCron(): void {
    $this->assertTrue($this->container->get('cron')->run());
  }

  /**
   * Verifies the sole late decision and its revision and category evidence.
   */
  private function assertLateEnd(?int $revision, int $category): void {
    $proposal = $this->proposalRow();
    $this->assertNull($proposal['open_slot']);
    $this->assertSame('obsolete', $proposal['end_kind']);
    $this->assertSame('category_change_detected_late', $proposal['end_cause']);
    $this->assertNull($proposal['chosen_category']);
    $this->assertGreaterThan(0, (int) $proposal['ended_at']);
    $events = $this->events();
    $this->assertCount(1, $events);
    $event = $events[0];
    $this->assertSame($this->proposal, (int) $event['proposal_id']);
    $this->assertSame('obsolete', $event['kind']);
    $this->assertSame('category_change_detected_late', $event['cause']);
    $this->assertSame('cron', $event['system_path']);
    $this->assertNull($event['actor_id']);
    $this->assertSame($revision, isset($event['revision_id']) ? (int) $event['revision_id'] : NULL);
    $this->assertSame((int) $this->source->id(), (int) $event['category_before']);
    $this->assertSame($category, (int) $event['category_after']);
  }

  /**
   * Verifies the absence of either category block for the report.
   */
  private function assertSourceAndTargetUnblocked(): void {
    $store = $this->container->get(ProposalStore::class);
    $nid = (int) $this->report->id();
    $this->assertFalse($store->isTargetBlocked($nid, (int) $this->source->id()));
    $this->assertFalse($store->isTargetBlocked($nid, (int) $this->target->id()));
  }

}
