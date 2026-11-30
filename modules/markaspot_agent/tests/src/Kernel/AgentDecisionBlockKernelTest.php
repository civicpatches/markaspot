<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\markaspot_agent\AgentRecords;
use Drupal\markaspot_agent\Enum\ActorKind;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\ProposalEnd;
use Drupal\markaspot_agent\Enum\SystemPath;
use Drupal\markaspot_agent\EventStore;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\Record\EventActor;
use Drupal\markaspot_agent\Record\ValueSnapshot;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies which decisions permanently block a category for a report.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentDecisionBlockKernelTest extends AgentRecordTestBase {

  /**
   * All proposal ends produce exactly the blocks required by the contract.
   */
  public function testDecisionBlockMatrix(): void {
    $reader = $this->container->get(ProposalStore::class);
    $source = (int) $this->source->id();
    $target = (int) $this->target->id();
    $third = (int) $this->third->id();
    $targetSnapshot = new ValueSnapshot($target, 'Proposed tree category');
    $thirdSnapshot = new ValueSnapshot($third, 'Chosen third category');
    $person = $this->person();
    $system = new EventActor(ActorKind::System, path: SystemPath::Cron);
    $operator = new EventActor(ActorKind::Operator);
    $sourceAndTarget = [$source, $target];
    sort($sourceAndTarget, SORT_NUMERIC);
    $cases = [
      [ProposalEnd::Accepted, $person, NULL, $targetSnapshot, 115, [9], $sourceAndTarget],
      [ProposalEnd::Rejected, $person, NULL, NULL, NULL, NULL, [$target]],
      [ProposalEnd::SetManually, $person, NULL, $thirdSnapshot, 115, [9], $sourceAndTarget],
      [ProposalEnd::Obsolete, $system, Cause::LateCategoryChange, $thirdSnapshot, NULL, [9], $sourceAndTarget],
      [ProposalEnd::Obsolete, $system, Cause::AutomaticCategoryChange, $targetSnapshot, 115, [9], []],
      [ProposalEnd::Obsolete, $system, Cause::TextChanged, NULL, 115, [8], []],
      [ProposalEnd::Obsolete, $system, Cause::Unpublished, NULL, 115, [8], []],
      [ProposalEnd::Obsolete, $system, Cause::NoLongerVisible, NULL, NULL, NULL, []],
      [ProposalEnd::Obsolete, $system, Cause::DifferentCity, new ValueSnapshot(99, 'New city at save'), 115, [8], []],
      [ProposalEnd::Obsolete, $system, Cause::ReportClosed, NULL, 115, [8], []],
      [ProposalEnd::Withdrawn, $system, Cause::TargetWithoutOffice, NULL, NULL, NULL, []],
      [ProposalEnd::Withdrawn, $system, Cause::TargetUnavailable, NULL, NULL, NULL, []],
      [ProposalEnd::Withdrawn, $operator, Cause::OperatorDisabled, NULL, NULL, NULL, []],
    ];
    foreach ($cases as $index => [$end, $actor, $cause, $after, $revision, $offices, $expected]) {
      $report = 101 + $index;
      $check = $this->records->createCheck($this->input(report: $report));
      $proposal = $this->openProposal($check);
      $before = match ($cause) {
        Cause::DifferentCity => new ValueSnapshot((int) $this->city->id(), 'Old city at save'),
        Cause::LateCategoryChange, Cause::AutomaticCategoryChange => new ValueSnapshot($source, 'Paving at save'),
        default => $actor === $person && $after !== NULL ? new ValueSnapshot($source, 'Paving at save') : NULL,
      };
      $this->assertTrue($this->records->decideProposal($proposal, $end, $actor, [8], $cause, $after, $revision, $offices, $before));
      $stored = $this->database->select('markaspot_agent_decision_block', 'block')
        ->fields('block', ['category_id'])->condition('proposal_id', $proposal)->orderBy('category_id')->execute()->fetchCol();
      $this->assertSame($expected, array_map('intval', $stored), $end->name);
      foreach ([$source, $target, $third] as $category) {
        $this->assertSame(in_array($category, $expected, TRUE), $reader->isTargetBlocked($report, $category, ProposalStore::CATEGORY_CAPABILITY), $end->name);
      }
    }
    $this->assertFalse($reader->isTargetBlocked(999, $target, ProposalStore::CATEGORY_CAPABILITY));
    $events = $this->events();
    $this->assertCount(count($cases) * 2, $events);
    $moved = array_values(array_filter($events, static fn (array $event): bool => $event['cause'] === 'different_city'));
    $this->assertCount(1, $moved);
    $this->assertSame((int) $this->city->id(), (int) $moved[0]['root_jurisdiction']);
    $this->assertSame('Old city at save', $moved[0]['value_before_name']);
    $this->assertSame('New city at save', $moved[0]['value_after_name']);
  }

  /**
   * Report text edits and expiry do not remove the proposal facts or blocks.
   */
  public function testBlocksAndProposalSurviveReportEditAndExpiry(): void {
    $this->createReport(openProposal: FALSE);
    $report = (int) $this->report->id();
    $oldRevision = (int) $this->report->getRevisionId();

    $fixtureTime = $this->createStub(TimeInterface::class);
    $fixtureTime->method('getCurrentTime')->willReturn(1700000000);
    $store = new AgentRecords($this->database, $fixtureTime, new EventStore($this->database, $fixtureTime), new ProposalStore($this->database));
    $check = $store->createCheck($this->input(report: $report, text: 'Original text', revision: $oldRevision));
    $proposal = $store->openProposal(
      $check, new ValueSnapshot((int) $this->source->id(), 'Paving at capture'),
      new ValueSnapshot((int) $this->target->id(), 'Trees at capture'), [8, 9], 'Fictional reasoning.',
    );
    $this->assertNotNull($proposal);
    $this->assertTrue($store->decideProposal(
      $proposal, ProposalEnd::SetManually, $this->person(), [8],
      after: new ValueSnapshot((int) $this->third->id(), 'Third category at save'), revision: $oldRevision + 1, officesAfter: [9],
      before: new ValueSnapshot((int) $this->source->id(), 'Paving at save'),
    ));
    $this->report->set('field_category', $this->third->id())->save();
    $this->report->set('body', ['value' => 'New report text', 'format' => 'plain_text'])->save();
    $this->assertSame('New report text', $this->assertStoredCategory($this->third)->get('body')->value);
    $newRevision = (int) $this->report->getRevisionId();
    $this->assertGreaterThan($oldRevision, $newRevision);
    $newCheck = $this->records->createCheck($this->input(
      report: $report, text: 'New report text', revision: $newRevision, category: (int) $this->third->id(),
    ));

    // Simulate the later expiry slice deleting records older than 90 days.
    $cutoff = 1770000000 - 90 * 86400;
    $this->assertSame(2, $this->database->delete('markaspot_agent_event')->condition('recorded_at', $cutoff, '<')->execute());
    $this->assertSame(1, $this->database->delete('markaspot_agent_check')->condition('finished_at', $cutoff, '<')->execute());
    $checkRow = $this->stored('markaspot_agent_check', $newCheck);
    $this->assertNotSame(hash('sha256', 'Original text'), $checkRow['text_fingerprint']);
    $this->assertSame(['superseded'], array_column($this->events(), 'kind'));
    $this->assertSame(Cause::CategoryChanged->value, $this->events()[0]['cause']);

    $reader = $this->container->get(ProposalStore::class);
    $this->assertTrue($reader->isTargetBlocked($report, (int) $this->source->id(), ProposalStore::CATEGORY_CAPABILITY));
    $this->assertTrue($reader->isTargetBlocked($report, (int) $this->target->id(), ProposalStore::CATEGORY_CAPABILITY));
    $this->assertFalse($reader->isTargetBlocked($report, (int) $this->third->id(), ProposalStore::CATEGORY_CAPABILITY));
    $row = $this->stored('markaspot_agent_proposal', $proposal);
    $this->assertSame($check, (int) $row['check_id']);
    $this->assertSame($oldRevision, (int) $row['source_revision']);
    $this->assertSame('Paving at capture', $row['source_category_name']);
    $this->assertSame('Trees at capture', $row['proposed_category_name']);
    $this->assertNull($row['reasoning']);
    $this->assertSame('Third category at save', $row['chosen_category_name']);
    $this->assertSame('set_manually', $row['end_kind']);
    $this->assertSame(1700000000, (int) $row['ended_at']);
    $this->assertSame('Fixture office', $row['affiliation_office_name']);
  }

  /**
   * A missing block write rolls back the end and its event.
   */
  public function testDecisionAndBlocksCommitTogether(): void {
    $proposal = $this->openProposal($this->records->createCheck($this->input()));
    $before = $this->stored('markaspot_agent_proposal', $proposal);
    $schema = $this->database->schema();
    $schema->renameTable('markaspot_agent_decision_block', 'fixture_decision_block');
    try {
      $this->records->decideProposal($proposal, ProposalEnd::Rejected, $this->person(), [8]);
      $this->fail('The missing block table must fail the whole decision.');
    }
    catch (DatabaseExceptionWrapper) {
      $this->assertSame($before, $this->stored('markaspot_agent_proposal', $proposal));
      $this->assertSame(['proposed'], array_column($this->events(), 'kind'));
    }
    finally {
      $schema->renameTable('fixture_decision_block', 'markaspot_agent_decision_block');
    }
    $this->assertTrue($this->records->decideProposal($proposal, ProposalEnd::Rejected, $this->person(), [8]));
    $this->assertTrue($this->container->get(ProposalStore::class)->isTargetBlocked(101, (int) $this->target->id(), ProposalStore::CATEGORY_CAPABILITY));
  }

}
