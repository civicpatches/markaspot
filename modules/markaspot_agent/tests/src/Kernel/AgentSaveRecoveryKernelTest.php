<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Authentication\AuthenticationProviderInterface;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\markaspot_agent\AgentOperatorSignals;
use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Enum\ProposalEnd;
use Drupal\markaspot_agent\Hook\AgentHooks;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies cron recovery when the report saved and the proposal did not end.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentSaveRecoveryKernelTest extends AgentRecordTestBase {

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
   * Revision whose reload will fail once, after the outer update.
   */
  private bool $failSaveReload = FALSE;

  /**
   * The revision selected by the reload fault fixture.
   */
  private ?int $failedReloadRevision = NULL;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->enableModules(['dblog']);
    $this->installSchema('dblog', ['watchdog']);
    $this->container->get('router.builder')->rebuild();
    $this->createReport(openProposal: FALSE);
  }

  /**
   * A failed proposal write signals, then cron ends and blocks it once.
   */
  public function testFailedSaveStepSignalsAndCronRecoversOnce(): void {
    $this->proposal = $this->propose($this->report);
    $revision = $this->saveWithFailedEventInsert();
    $this->assertSignal($revision);
    $store = $this->container->get(ProposalStore::class);
    $nid = (int) $this->report->id();
    $this->assertFalse($store->isTargetBlocked($nid, (int) $this->target->id(), ProposalStore::CATEGORY_CAPABILITY));
    $stored = $this->assertStoredCategory($this->target);
    $this->assertSame('Fictional edited report text', $stored->get('body')->value);
    $sourceRevision = (int) $this->proposalRow()['source_revision'];
    $revisions = $this->database->select('node_revision', 'revision')
      ->fields('revision', ['vid', 'revision_default'])->condition('nid', $nid)
      ->orderBy('vid')->execute()->fetchAllKeyed();
    $this->assertSame([$revision], array_map('intval', array_keys(array_filter($revisions, static fn ($vid): bool => $vid > $sourceRevision, ARRAY_FILTER_USE_KEY))));
    $this->assertNotContains(0, array_map('intval', $revisions));

    $this->runCron();
    $this->assertLateEnd($revision, (int) $this->target->id());
    $this->assertTrue($store->isTargetBlocked($nid, (int) $this->source->id(), ProposalStore::CATEGORY_CAPABILITY));
    $this->assertTrue($store->isTargetBlocked($nid, (int) $this->target->id(), ProposalStore::CATEGORY_CAPABILITY));
    $this->assertFalse($store->isTargetBlocked($nid, (int) $this->third->id(), ProposalStore::CATEGORY_CAPABILITY));
    $this->assertFalse($store->isTargetBlocked($nid + 1, (int) $this->target->id(), ProposalStore::CATEGORY_CAPABILITY));

    $end = $this->proposalRow();
    $events = $this->decisionEvents();
    $this->runCron();
    $this->assertSame($end, $this->proposalRow());
    $this->assertSame($events, $this->decisionEvents());
    $this->assertSignal($revision);
    $this->assertSame($stored->getRevisionId(), $this->assertStoredCategory($this->target)->getRevisionId());
  }

  /**
   * Two newer revisions leave the saving revision unavailable.
   */
  public function testLaterTextSaveLeavesRevisionUnavailable(): void {
    $this->proposal = $this->propose($this->report);
    $revision = $this->saveWithFailedEventInsert();
    $this->withCookieAccount(function (): void {
      $this->report->setNewRevision(TRUE);
      $this->report->set('body', ['value' => 'A later text edit', 'format' => 'plain_text'])->save();
    });
    $stored = $this->assertStoredCategory($this->target);
    $this->assertGreaterThan($revision, (int) $stored->getRevisionId());
    $this->assertOpen();

    $this->runCron();
    $this->assertLateEnd(NULL, (int) $this->target->id());
  }

  /**
   * Several category transitions cannot be attributed to a single save.
   */
  public function testLaterCategoryChangeLeavesRevisionUnavailable(): void {
    $this->proposal = $this->propose($this->report);
    $this->saveWithFailedEventInsert();
    $this->withCookieAccount(function (): void {
      $this->report->set('field_category', $this->third->id())->save();
    });
    $this->assertStoredCategory($this->third);
    $this->assertOpen();
    $this->runCron();
    $this->assertLateEnd(NULL, (int) $this->third->id());
  }

  /**
   * A failed reload after a return to the source cannot reuse old evidence.
   */
  public function testFailedReloadAfterReturnToSourceLeavesRevisionUnavailable(): void {
    $this->proposal = $this->propose($this->report);
    $this->saveWithFailedEventInsert();
    $this->withCookieAccount(function (): void {
      $this->report->set('field_category', $this->source->id())->save();
      $this->failSaveReload = TRUE;
      $this->report->set('field_category', $this->third->id())->save();
    });
    $this->assertNotNull($this->failedReloadRevision);
    $this->assertStoredCategory($this->third);
    $this->assertOpen();
    $this->runCron();
    $this->assertLateEnd(NULL, (int) $this->third->id());
  }

  /**
   * Two failed writes with the same predecessor leave attribution unavailable.
   */
  public function testFailedSavesWithSamePredecessorLeaveRevisionUnavailable(): void {
    $this->proposal = $this->propose($this->report);
    $original = clone $this->report;
    $second = clone $original;
    $second->setOriginal($original);
    $this->breakEventWrites();
    $this->withCookieAccount(function () use ($second): void {
      $this->report->set('field_category', $this->target->id())->save();
      $second->set('field_category', $this->target->id())->save();
    });
    $this->restoreEventWrites();
    $logs = $this->database->select('watchdog', 'log')
      ->condition('type', 'markaspot_agent')->countQuery()->execute()->fetchField();
    $this->assertSame(2, (int) $logs);
    $this->assertGreaterThan((int) $this->report->getRevisionId(), (int) $second->getRevisionId());
    $this->assertOpen();
    $this->runCron();
    $this->assertLateEnd(NULL, (int) $this->target->id());
  }

  /**
   * A retained departure is recovered even after a return to the source.
   */
  public function testReturnToSourceEndsAndBlocksOnce(): void {
    $this->proposal = $this->propose($this->report);
    $this->saveWithFailedEventInsert();
    $this->withCookieAccount(function (): void {
      $this->report->setNewRevision(TRUE);
      $this->report->set('field_category', $this->source->id())->save();
    });
    $this->assertStoredCategory($this->source);
    $this->assertOpen();

    $this->runCron();
    $this->assertLateEnd(NULL, (int) $this->target->id());
    $store = $this->container->get(ProposalStore::class);
    $nid = (int) $this->report->id();
    $this->assertTrue($store->isTargetBlocked($nid, (int) $this->source->id(), ProposalStore::CATEGORY_CAPABILITY));
    $this->assertTrue($store->isTargetBlocked($nid, (int) $this->target->id(), ProposalStore::CATEGORY_CAPABILITY));
    $this->runCron();
    $this->assertLateEnd(NULL, (int) $this->target->id());
  }

  /**
   * An overwritten source revision gives cron no exact saving revision.
   */
  public function testInPlaceChangeEndsWithUnavailableRevision(): void {
    $this->proposal = $this->propose($this->report);
    $sourceRevision = (int) $this->report->getRevisionId();
    $this->overwriteRevision = TRUE;
    $this->assertSame($sourceRevision, $this->saveWithFailedEventInsert());

    $this->runCron();
    $this->assertLateEnd(NULL, (int) $this->target->id());
    $this->assertNull($this->decisionEvents()[0]['offices_before']);
  }

  /**
   * Promoting an older revision in place leaves no newer saving revision.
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
    $this->proposal = $this->propose($this->report);

    $this->report = $storage->loadRevision($pendingRevision);
    $this->assertFalse($this->report->isDefaultRevision());
    $this->overwriteRevision = TRUE;
    $this->report->isDefaultRevision(TRUE);
    $this->assertSame($pendingRevision, $this->saveWithFailedEventInsert());
    $this->assertSame($pendingRevision, (int) $this->assertStoredCategory($this->target)->getRevisionId());
    $this->runCron();
    $this->assertLateEnd(NULL, (int) $this->target->id());
  }

  /**
   * An outstanding pending revision makes even one newer save ambiguous.
   */
  public function testPendingRevisionMakesLaterSaveUnavailable(): void {
    $pending = clone $this->report;
    $pending->setNewRevision(TRUE);
    $pending->isDefaultRevision(FALSE);
    $pending->set('body', ['value' => 'Pending text', 'format' => 'plain_text'])->save();
    $pendingRevision = (int) $pending->getRevisionId();
    $this->report->setNewRevision(TRUE);
    $this->report->save();
    $sourceRevision = (int) $this->report->getRevisionId();
    $this->assertGreaterThan($pendingRevision, $sourceRevision);
    $this->proposal = $this->propose($this->report);

    $this->saveWithFailedEventInsert();
    $this->runCron();
    $this->assertLateEnd(NULL, (int) $this->target->id());
  }

  /**
   * A post-proposal pending revision can be promoted after the missed save.
   */
  public function testPromotionAfterFailedSaveAndTextEditLeaveRevisionUnavailable(): void {
    $this->proposal = $this->propose($this->report);
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $sourceRevision = (int) $this->report->getRevisionId();
    $pending = clone $this->report;
    $pending->setNewRevision(TRUE);
    $pending->isDefaultRevision(FALSE);
    $pending->set('field_category', $this->target->id())->save();
    $pendingRevision = (int) $pending->getRevisionId();
    $this->assertFalse($pending->isDefaultRevision());
    $this->assertGreaterThan($sourceRevision, $pendingRevision);

    $savingRevision = $this->saveWithFailedEventInsert();
    $this->assertGreaterThan($pendingRevision, $savingRevision);
    $this->report = $storage->loadRevision($pendingRevision);
    $this->overwriteRevision = TRUE;
    $this->report->isDefaultRevision(TRUE);
    $this->report->save();
    $this->assertSame($pendingRevision, (int) $this->assertStoredCategory($this->target)->getRevisionId());

    $this->overwriteRevision = FALSE;
    $this->report->setNewRevision(TRUE);
    $this->report->set('body', ['value' => 'Text after promotion', 'format' => 'plain_text'])->save();
    $this->assertGreaterThan($savingRevision, (int) $this->report->getRevisionId());
    $this->assertOpen();

    $this->runCron();
    $this->assertLateEnd(NULL, (int) $this->target->id());
  }

  /**
   * A PHP error in one candidate leaves the other decisions recoverable.
   */
  public function testCronContinuesAfterCandidateError(): void {
    $this->proposal = $this->propose($this->report);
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
    $ended = array_map('intval', array_column($this->decisionEvents(), 'proposal_id'));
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
   * Fails the post-write reload after the third category has been saved.
   *
   * @param \Drupal\node\NodeInterface[] $nodes
   *   The loaded nodes.
   */
  #[Hook('node_load')]
  public function failOneSaveReload(array $nodes): void {
    if (!$this->failSaveReload) {
      return;
    }
    $stored = $nodes[$this->report->id()] ?? NULL;
    if (!$stored instanceof NodeInterface || (int) $stored->get('field_category')->target_id !== (int) $this->third->id()) {
      return;
    }
    // Group reloads the report before the final agent hook runs.
    foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
      if (($frame['class'] ?? NULL) === AgentHooks::class && $frame['function'] === 'finish') {
        $this->failSaveReload = FALSE;
        $this->failedReloadRevision = (int) $stored->getRevisionId();
        throw new \Error('Fictional reload failure.');
      }
    }
  }

  /**
   * Deleting the deciding revision leaves later snapshots without provenance.
   */
  public function testDeletedDecidingRevisionIsUnavailable(): void {
    $this->proposal = $this->propose($this->report);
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
    $input = $this->input(report: (int) $this->report->id(), text: 'Original text', revision: (int) $this->report->getRevisionId());
    $result = $this->records->createCheck($input);
    $this->assertTrue($this->records->recordCheckResult($result, CheckState::Matches, [8], sentence: 'Fictional result.'));
    $this->proposal = $this->openProposal($this->records->createCheck($input), 'Fictional reason.');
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
    $this->assertSame('Fictional reason.', $this->proposalRow()['reasoning']);
    $this->assertSame('Fictional result.', $this->stored('markaspot_agent_check', $result)['result_sentence']);

    $this->runCron();
    $this->assertNotNull($this->outerRevision);
    $this->assertLateEnd($this->outerRevision, (int) $this->target->id());
  }

  /**
   * Erases derived text immediately after a failed capture of an in-place edit.
   */
  public function testInPlaceBodyEditErasesResultTextAfterFailedCapture(): void {
    $nid = (int) $this->report->id();
    $revision = (int) $this->report->getRevisionId();
    $input = $this->input(report: $nid, text: 'Original text', revision: $revision);
    $ended = $this->openProposal($this->records->createCheck($input), 'Fictional reason.');
    $this->assertTrue($this->records->decideProposal($ended, ProposalEnd::Rejected, $this->person(), [8], lineRevision: $revision));
    $result = $this->records->createCheck($input);
    $this->assertTrue($this->records->recordCheckResult($result, CheckState::Matches, [8], sentence: 'Fictional result.'));
    $this->proposal = $this->propose($this->report, target: $this->third);
    $this->assertSame('Fictional reason.', $this->stored('markaspot_agent_proposal', $ended)['reasoning']);
    $this->assertSame('Fictional result.', $this->stored('markaspot_agent_check', $result)['result_sentence']);

    $this->overwriteRevision = TRUE;
    $this->withCookieAccount(function (): void {
      $provider = $this->createMock(AuthenticationProviderInterface::class);
      $provider->expects($this->once())->method('applies')->willThrowException(new \RuntimeException('Fictional capture failure.'));
      $this->container->get('authentication_collector')->addProvider($provider, 'fixture_failure', 100);
      $this->report->set('body', ['value' => 'Edited text', 'format' => 'plain_text']);
      $this->report->set('field_category', $this->target->id())->save();
    });

    $this->assertSame($revision, $this->outerRevision);
    $this->assertSame('Edited text', $this->assertStoredCategory($this->target)->get('body')->value);
    $this->assertSignal(0);
    $this->assertOpen();
    $this->assertNull($this->stored('markaspot_agent_proposal', $ended)['reasoning']);
    $this->assertNull($this->stored('markaspot_agent_check', $result)['result_sentence']);
  }

  /**
   * An automatic category save noticed by proof 1a creates neither block.
   */
  public function testOrdinaryAutomaticEndLeavesSourceAndTargetUnblocked(): void {
    $this->proposal = $this->propose($this->report);
    $this->report->set('field_category', $this->target->id())->save();
    $this->assertStoredCategory($this->target);
    $event = $this->assertDecision('obsolete', NULL, 'no_web_request');

    $this->runCron();
    $this->assertSourceAndTargetUnblocked();
    $this->assertSame([$event], $this->decisionEvents());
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
    $before = $this->proposalRow();
    $this->breakEventWrites();
    $this->withCookieAccount(function (): void {
      $this->report->setNewRevision(TRUE);
      $this->report->set('body', ['value' => 'Fictional edited report text', 'format' => 'plain_text']);
      $this->report->set('field_category', $this->target->id())->save();
    });
    $this->restoreEventWrites();
    $this->assertStoredCategory($this->target);
    $this->assertSame($before, $this->proposalRow());
    $this->assertOpen();
    $this->assertNotNull($this->outerRevision);
    return $this->outerRevision;
  }

  /**
   * Makes an event insert fail without failing the report write.
   */
  private function breakEventWrites(): void {
    $this->database->schema()->renameTable('markaspot_agent_event', 'fixture_agent_event');
  }

  /**
   * Restores event writes for cron after the injected save failure.
   */
  private function restoreEventWrites(): void {
    $this->database->schema()->renameTable('fixture_agent_event', 'markaspot_agent_event');
  }

  /**
   * Checks the whole signal message and every substitution in the log.
   */
  private function assertSignal(int $revision): void {
    $logs = $this->database->select('watchdog', 'log')
      ->fields('log', ['message', 'variables', 'location', 'referer', 'hostname'])
      ->condition('type', 'markaspot_agent')->execute()->fetchAll(FetchAs::Associative);
    $this->assertCount(1, $logs);
    $this->assertSame(AgentOperatorSignals::SAVE_STEP_FAILED . ' report=@report proposal=@proposal revision=@revision', $logs[0]['message']);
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
    $events = $this->decisionEvents();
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
    $this->assertFalse($store->isTargetBlocked($nid, (int) $this->source->id(), ProposalStore::CATEGORY_CAPABILITY));
    $this->assertFalse($store->isTargetBlocked($nid, (int) $this->target->id(), ProposalStore::CATEGORY_CAPABILITY));
  }

}
