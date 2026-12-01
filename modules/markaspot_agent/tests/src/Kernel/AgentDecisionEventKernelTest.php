<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\markaspot_agent\Enum\ActorKind;
use Drupal\markaspot_agent\Enum\Affiliation;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\ProposalEnd;
use Drupal\markaspot_agent\Enum\SystemPath;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\Record\EventActor;
use Drupal\markaspot_agent\Record\ValueSnapshot;
use Drupal\taxonomy\TermInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies complete, immutable events for each report save decision writer.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentDecisionEventKernelTest extends AgentReportTestBase {

  /**
   * A manual acceptance captures live names and retains the original proposal.
   */
  public function testAcceptedEventKeepsDecisionTimeNamesAfterRenames(): void {
    $this->createReport();
    $this->source->setName('Paving at decision')->save();
    $this->target->setName('Trees at decision')->save();
    $this->withCookieAccount(function (): void {
      $this->report->set('field_category', $this->target->id())->save();
    });
    $revision = (int) $this->assertStoredCategory($this->target)->getRevisionId();
    $before = new ValueSnapshot((int) $this->source->id(), 'Paving at decision');
    $after = new ValueSnapshot((int) $this->target->id(), 'Trees at decision');
    $actor = new EventActor(ActorKind::Person, (int) $this->operator->id(), Affiliation::CityAdministration);
    $this->assertCompleteDecision(ProposalEnd::Accepted, $actor, $before, $after, $revision);

    $events = $this->events();
    $proposal = $this->proposalRow();
    $this->assertSame('Paving', $proposal['source_category_name']);
    $this->assertSame('Trees', $proposal['proposed_category_name']);
    $this->assertSame('Trees at decision', $proposal['chosen_category_name']);
    $this->assertSame('Paving', $events[0]['value_before_name']);
    $this->assertSame('Trees', $events[0]['value_after_name']);
    $this->source->setName('Paving later')->save();
    $this->target->setName('Trees later')->save();
    $this->assertSame($events, $this->events());
    $this->assertSame($proposal, $this->proposalRow());
  }

  /**
   * A manual third category records the office change and blocks only S and T.
   */
  public function testManualThirdCategoryRecordsTheChosenValueAndOfficeChange(): void {
    $this->installOfficeFields();
    $paving = $this->createOffice('Paving office', $this->source);
    $waste = $this->createOffice('Waste office', $this->third);
    $paving->addMember($this->operator);
    $this->createReport(['field_organisation' => $paving->id()]);
    $this->withCookieAccount(function (): void {
      $this->report->set('field_category', $this->third->id())->save();
    });
    $stored = $this->assertStoredCategory($this->third);
    $this->assertSame((int) $waste->id(), (int) $stored->get('field_organisation')->target_id);
    $revisions = $this->database->select('node_revision', 'revision')->fields('revision', ['vid'])
      ->condition('nid', $this->report->id())->condition('vid', $this->proposalRow()['source_revision'], '>')
      ->orderBy('vid')->execute()->fetchCol();
    $this->assertGreaterThan(1, count($revisions), 'Group generated a later relationship revision.');
    $actor = new EventActor(ActorKind::Person, (int) $this->operator->id(), Affiliation::Office, new ValueSnapshot((int) $paving->id(), 'Paving office'));
    $this->assertCompleteDecision(ProposalEnd::SetManually, $actor, $this->value($this->source), $this->value($this->third), (int) $revisions[0],
      officesBefore: [(int) $paving->id()], officesAfter: [(int) $waste->id()],
    );
  }

  /**
   * A save without a web request creates a system event and no block.
   */
  public function testAutomaticCategoryChangeWritesNoBlocks(): void {
    $this->createReport();
    $this->report->set('field_category', $this->target->id())->save();
    $revision = (int) $this->assertStoredCategory($this->target)->getRevisionId();
    $this->assertCompleteDecision(ProposalEnd::Obsolete, new EventActor(ActorKind::System, path: SystemPath::NoWebRequest),
      $this->value($this->source), $this->value($this->target), $revision, Cause::AutomaticCategoryChange,
    );
  }

  /**
   * The save and recovery lookups leave another capability's proposal open.
   */
  public function testSaveAndCronOnlyDecideTheCategoryCapability(): void {
    $this->createReport(openProposal: FALSE);
    $other = $this->propose($this->report, target: $this->third, capability: 'another_capability');
    $this->proposal = $this->propose($this->report);
    $this->report->set('field_category', $this->target->id())->save();
    $this->assertDecision('obsolete', NULL, 'no_web_request');
    $this->assertTrue($this->container->get('cron')->run());
    $this->assertCount(1, $this->decisionEvents());
    $reader = $this->container->get(ProposalStore::class);
    $this->assertSame($other, $reader->findOpen((int) $this->report->id(), 'another_capability')['id'] ?? NULL);
  }

  /**
   * A failed event insert rolls back the end and leaves cron one revision.
   */
  public function testLateChangeWithOneRevisionWritesOneSystemDecision(): void {
    $this->createReport();
    $this->saveWithoutRecordingDecision($this->target);
    $revision = (int) $this->assertStoredCategory($this->target)->getRevisionId();
    $this->assertTrue($this->container->get('cron')->run());
    $this->assertCompleteDecision(ProposalEnd::Obsolete, new EventActor(ActorKind::System, path: SystemPath::Cron),
      $this->value($this->source), $this->value($this->target), $revision, Cause::LateCategoryChange,
    );
    $events = $this->events();
    $this->assertTrue($this->container->get('cron')->run());
    $this->assertSame($events, $this->events());
  }

  /**
   * Ambiguous recovery keeps both office snapshots and a nullable revision.
   */
  public function testLateChangeAfterOfficeReroutingLeavesSavingRevisionUnavailable(): void {
    $this->installOfficeFields();
    $openingOffice = $this->createOffice('Opening office');
    $paving = $this->createOffice('Paving office', $this->source);
    $waste = $this->createOffice('Waste office', $this->third);
    $this->createReport(['field_organisation' => $openingOffice->id()]);
    $this->report->setNewRevision(TRUE);
    $this->report->set('field_organisation', $paving->id())->save();
    $before = $this->assertStoredCategory($this->source);
    $this->assertSame((int) $paving->id(), (int) $before->get('field_organisation')->target_id);
    $this->saveWithoutRecordingDecision($this->third);
    $stored = $this->assertStoredCategory($this->third);
    $this->assertSame((int) $waste->id(), (int) $stored->get('field_organisation')->target_id);
    $this->assertTrue($this->container->get('cron')->run());
    $this->assertCompleteDecision(ProposalEnd::Obsolete, new EventActor(ActorKind::System, path: SystemPath::Cron),
      $this->value($this->source), $this->value($this->third), NULL, Cause::LateCategoryChange,
      [(int) $paving->id()], [(int) $waste->id()],
    );
    $this->assertSame('[' . $openingOffice->id() . ']', $this->events()[0]['offices_before']);
  }

  /**
   * Verifies all decision columns and the exact retained block set.
   *
   * @param \Drupal\markaspot_agent\Enum\ProposalEnd $end
   *   The end triggered by the report save or recovery.
   * @param \Drupal\markaspot_agent\Record\EventActor $actor
   *   The expected captured identity.
   * @param \Drupal\markaspot_agent\Record\ValueSnapshot $before
   *   The expected source category.
   * @param \Drupal\markaspot_agent\Record\ValueSnapshot $after
   *   The expected chosen or detected category.
   * @param int|null $revision
   *   The saving revision when available.
   * @param \Drupal\markaspot_agent\Enum\Cause|null $cause
   *   The cause of a system end.
   * @param list<int> $officesBefore
   *   The offices before the change.
   * @param list<int> $officesAfter
   *   The offices after the change.
   */
  private function assertCompleteDecision(ProposalEnd $end, EventActor $actor, ValueSnapshot $before, ValueSnapshot $after, ?int $revision, ?Cause $cause = NULL, array $officesBefore = [], array $officesAfter = []): void {
    $events = $this->events();
    $expectedKinds = $cause === Cause::LateCategoryChange
      ? ['proposed', $end->value]
      : ['proposed', 'superseded', $end->value];
    $this->assertSame($expectedKinds, array_column($events, 'kind'));
    $opening = $events[0];
    $event = $events[array_key_last($events)];
    $proposal = $this->proposalRow();
    $report = (int) $this->report->id();
    $city = (int) $this->city->id();
    $capability = ProposalStore::CATEGORY_CAPABILITY;
    $check = (int) $proposal['check_id'];
    $this->assertGreaterThan(0, $check);
    $this->assertSame($check, (int) $opening['check_id']);
    $this->assertSame($this->proposal, (int) $opening['proposal_id']);
    $this->assertSame($capability, $proposal['capability']);
    $this->assertSame($city, (int) $proposal['root_jurisdiction']);
    $this->assertGreaterThan((int) $opening['id'], (int) $event['id']);
    $this->assertGreaterThan(0, (int) $event['recorded_at']);
    $this->assertSame($proposal['ended_at'], $event['recorded_at']);
    $this->assertNull($proposal['open_slot']);
    $this->assertSame($end->value, $proposal['end_kind']);
    $this->assertSame($cause?->value, $proposal['end_cause']);
    $this->assertSame($actor->kind->value, $proposal['end_actor']);
    $this->assertSame($actor->account, isset($proposal['end_actor_id']) ? (int) $proposal['end_actor_id'] : NULL);
    $this->assertSame($actor->path?->value, $proposal['end_system_path']);
    $this->assertSame($revision, isset($proposal['end_revision']) ? (int) $proposal['end_revision'] : NULL);

    $system = $actor->kind === ActorKind::System;
    $this->assertSame($system ? NULL : $after->id, isset($proposal['chosen_category']) ? (int) $proposal['chosen_category'] : NULL);
    $this->assertSame($system ? NULL : $after->name, $proposal['chosen_category_name']);
    $expected = [
      'nid' => $report,
      'root_jurisdiction' => $city,
      'capability' => $capability,
      'check_id' => $check,
      'proposal_id' => $this->proposal,
      'revision_id' => $revision,
      'actor_kind' => $actor->kind->value,
      'actor_id' => $actor->account,
      'system_path' => $actor->path?->value,
      'kind' => $end->value,
      'report_number' => $this->report->get('request_id')->value,
      'seen_category_name' => NULL,
      'result' => $end->value,
      'cause' => $cause?->value,
      'category_before' => $before->id,
      'value_before_name' => $before->name,
      'category_after' => $after->id,
      'value_after_name' => $after->name,
      'trigger_code' => NULL,
      'seen_category' => NULL,
      'seen_status' => NULL,
      'seen_revision' => NULL,
      'offices_before' => json_encode($officesBefore, JSON_THROW_ON_ERROR),
      'offices_after' => json_encode($officesAfter, JSON_THROW_ON_ERROR),
      'affiliation' => $actor->affiliation?->value,
      'affiliation_office_id' => $actor->office?->id,
      'affiliation_office_name' => $actor->office?->name,
    ] + $this->model()->fields();
    unset($event['id'], $event['recorded_at']);
    foreach ($expected as $field => $value) {
      if (is_int($value) && $event[$field] !== NULL) {
        $event[$field] = (int) $event[$field];
      }
    }
    $this->assertSame($expected, $event);

    $blocks = $this->database->select('markaspot_agent_decision_block', 'block')
      ->fields('block', ['category_id'])->condition('proposal_id', $this->proposal)->execute()->fetchCol();
    $expectedBlocks = $cause === Cause::AutomaticCategoryChange
      ? [] : [(int) $this->source->id(), (int) $this->target->id()];
    $this->assertEqualsCanonicalizing($expectedBlocks, array_map('intval', $blocks));
    $reader = $this->container->get(ProposalStore::class);
    foreach ([$this->source, $this->target, $this->third] as $term) {
      $id = (int) $term->id();
      $this->assertSame(in_array($id, $expectedBlocks, TRUE), $reader->isTargetBlocked($report, $id, $capability));
      $this->assertFalse($reader->isTargetBlocked($report, $id, 'another_capability'));
    }
  }

  /**
   * Captures a fixture category as a value snapshot.
   */
  private function value(TermInterface $term): ValueSnapshot {
    return new ValueSnapshot((int) $term->id(), $term->getName());
  }

  /**
   * Forces the decision write to fail and checks the committed report save.
   */
  private function saveWithoutRecordingDecision(TermInterface $term): void {
    $schema = $this->database->schema();
    $schema->renameTable('markaspot_agent_event', 'fixture_agent_event');
    try {
      $this->withCookieAccount(function () use ($term): void {
        $this->report->set('field_category', $term->id())->save();
      });
    }
    finally {
      $schema->renameTable('fixture_agent_event', 'markaspot_agent_event');
    }
    $this->assertStoredCategory($term);
    $this->assertOpen();
  }

}
