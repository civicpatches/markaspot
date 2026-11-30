<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\taxonomy\Entity\Term;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Checks immediate suppression and idempotent retirement of invalid proposals.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentProposalRevalidationKernelTest extends AgentProposalDecisionTestBase {

  /**
   * Catalog drift suppresses an open proposal before cron can close it.
   */
  #[DataProvider('targetChanges')]
  public function testTargetRevalidation(string $change, string $cause): void {
    $this->seedProposal();
    $this->assertDelivered(TRUE);
    $this->invalidateTarget($change);
    $this->assertDelivered(FALSE);
    $this->assertOpen();
    $this->assertCronEnd('withdrawn', $cause);
  }

  /**
   * Provides changes to either office routing or category selectability.
   */
  public static function targetChanges(): iterable {
    yield 'lost office' => ['office', 'target_without_office'];
    yield 'became non-leaf' => ['leaf', 'target_unavailable'];
  }

  /**
   * Fresh delivery and cron recheck the current basis even after a missed save.
   */
  #[DataProvider('reportChanges')]
  public function testReportRevalidation(string $change, string $cause): void {
    $this->seedProposal();
    $this->assertDelivered(TRUE, $this->operator);
    $this->invalidateReport($change);
    $this->assertDelivered(FALSE, $this->operator);
    $this->assertOpen();
    $this->assertCronEnd('obsolete', $cause);
  }

  /**
   * Supplies every report-side invalidation checked during fresh delivery.
   */
  public static function reportChanges(): iterable {
    yield 'unpublished' => ['unpublished', 'unpublished'];
    yield 'no anonymous visibility' => ['restricted', 'no_longer_visible'];
    yield 'closed' => ['closed', 'report_closed'];
    yield 'moved' => ['moved', 'different_city'];
    yield 'text changed' => ['text', 'text_changed'];
  }

  /**
   * Undo reports the current refusal without removing its retained block.
   */
  #[DataProvider('undoChanges')]
  public function testUndoRevalidates(string $change, string $reason): void {
    $this->seedProposal();
    $this->assertDecisionState('reject', 'rejected', $this->operator);
    if ($change === 'office') {
      $this->invalidateTarget($change);
    }
    else {
      $this->invalidateReport($change);
    }
    $this->assertRefusal($reason, actor: $this->operator);
    $this->assertSame('rejected', $this->proposalRow()['end_kind']);
    $this->assertSame(['rejected'], array_column($this->decisionEvents(), 'kind'));
  }

  /**
   * Supplies fresh report and target checks independently of edit tracking.
   */
  public static function undoChanges(): iterable {
    yield 'report unpublished' => ['unpublished', 'report_not_visible'];
    yield 'report closed' => ['closed', 'report_closed'];
    yield 'target no longer routes' => ['office', 'target_not_proposable'];
  }

  /**
   * A new revision with the same basis leaves delivery and undo available.
   */
  public function testUnchangedBasisSurvivesNewRevision(): void {
    $this->seedProposal();
    $this->withCookieAccount(function (): void {
      $this->report->setNewRevision(TRUE);
      $this->report->setTitle('Edited title')->save();
    });
    $this->assertTrue($this->container->get('cron')->run());
    $this->assertOpen();
    $this->assertDelivered(TRUE);
    $this->assertDecisionState('reject', 'rejected');
    $this->withCookieAccount(function (): void {
      $this->report->setNewRevision(TRUE);
      $this->report->setTitle('Another title')->save();
    });
    $this->assertDecisionState('undo', 'open');
    $this->assertDelivered(TRUE);
  }

  /**
   * Changes the actual category routing and taxonomy used by the catalog.
   */
  private function invalidateTarget(string $change): void {
    $this->container->get('current_user')->setAccount($this->operator);
    if ($change === 'office') {
      $this->withCookieAccount(fn () => $this->officeA->set('field_service_categories', [])->save());
    }
    else {
      $this->third->set('parent', $this->target->id())->save();
    }
  }

  /**
   * Alters fixture storage independently of agent save hooks.
   */
  private function invalidateReport(string $change): void {
    $nid = (int) $this->report->id();
    if ($change === 'unpublished') {
      $this->database->update('node_field_data')->fields(['status' => 0])->condition('nid', $nid)->execute();
    }
    elseif ($change === 'restricted') {
      $this->field('group', 'jur', 'field_visibility', 'string');
      $city = $this->container->get('entity_type.manager')->getStorage('group')->loadUnchanged($this->city->id());
      $this->withCookieAccount(fn () => $city->set('field_visibility', 'authenticated')->save());
    }
    elseif ($change === 'closed') {
      $status = Term::create(['vid' => 'service_status', 'name' => 'Closed', 'field_open311_mapping' => 'closed']);
      $status->save();
      $this->database->insert('node__field_status')->fields([
        'bundle' => 'service_request',
        'entity_id' => $nid,
        'revision_id' => $this->report->getRevisionId(),
        'delta' => 0,
        'langcode' => $this->report->language()->getId(),
        'field_status_target_id' => $status->id(),
      ])->execute();
    }
    elseif ($change === 'moved') {
      $this->database->update('node__field_jurisdiction')
        ->fields(['field_jurisdiction_target_id' => $this->otherCity->id()])->condition('entity_id', $nid)->execute();
      $this->database->update('group_relationship_field_data')
        ->fields(['gid' => $this->otherCity->id()])->condition('entity_id', $nid)
        ->condition('plugin_id', 'group_node:service_request')->condition('group_type', 'jur')->execute();
    }
    else {
      $this->database->update('node__body')->fields(['body_value' => 'Edited fixture text'])->condition('entity_id', $nid)->execute();
    }
  }

  /**
   * Verifies one system end and event across two real cron passes.
   */
  private function assertCronEnd(string $end, string $cause): void {
    $this->assertTrue($this->container->get('cron')->run());
    $row = $this->proposalRow();
    $this->assertSame($end, $row['end_kind']);
    $this->assertSame($cause, $row['end_cause']);
    $this->assertNull($row['open_slot']);
    $events = $this->decisionEvents();
    $this->assertCount(1, $events);
    $this->assertSame($end, $events[0]['kind']);
    $this->assertSame($cause, $events[0]['cause']);
    $this->assertSame('system', $events[0]['actor_kind']);
    $this->assertSame('cron', $events[0]['system_path']);
    $this->assertSame((int) $this->city->id(), (int) $events[0]['root_jurisdiction']);
    $this->assertTrue($this->container->get('cron')->run());
    $this->assertSame($row, $this->proposalRow());
    $this->assertSame($events, $this->decisionEvents());
  }

}
