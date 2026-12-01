<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\markaspot_agent\Enum\ActorKind;
use Drupal\markaspot_agent\Enum\Affiliation;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Enum\CheckTrigger;
use Drupal\markaspot_agent\Enum\EventKind;
use Drupal\markaspot_agent\Enum\ProposalEnd;
use Drupal\markaspot_agent\Enum\SystemPath;
use Drupal\markaspot_agent\EventStore;
use Drupal\markaspot_agent\Record\EventActor;
use Drupal\markaspot_agent\Record\ValueSnapshot;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies the audit vocabulary, snapshots and atomic event writes.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentEventSchemaKernelTest extends AgentRecordTestBase {

  /**
   * Every contract event stores its facts once, in sequence order.
   */
  public function testEveryEventKindStoresItsRequiredFacts(): void {
    $store = $this->container->get(EventStore::class);
    $person = $this->person();
    $cityPerson = new EventActor(ActorKind::Person, 18, Affiliation::Editorial);
    $system = new EventActor(ActorKind::System, path: SystemPath::Cron);
    $operator = new EventActor(ActorKind::Operator);
    $old = new ValueSnapshot(21, 'Fixture source');
    $new = new ValueSnapshot(22, 'Fixture target');
    $off = new ValueSnapshot(0, 'aus');
    $on = new ValueSnapshot(1, 'an');
    $up = ['before' => $off, 'after' => $on];
    $down = ['before' => $on, 'after' => $off];
    $report = ['report' => 4, 'check' => 2, 'officesBefore' => [8, 9], 'model' => $this->model()];
    $check = [
      'trigger' => CheckTrigger::TextChanged,
      'seenCategory' => 21,
      'seenStatus' => 10,
      'seenRevision' => 101,
    ] + $report;
    $agent = ['actor' => new EventActor(ActorKind::Agent)] + $check;
    $decision = ['proposal' => 3] + $report;
    $save = ['savingRevision' => 102, 'officesAfter' => [9], 'before' => $old, 'after' => $new] + $decision;
    $fixtures = [
      'proposed' => ['proposal' => 3, 'before' => $old, 'after' => $new] + $agent,
      'matches' => $agent,
      'no_target' => $agent,
      'failed' => ['cause' => Cause::ProviderUnavailable] + $agent,
      'not_checked' => ['cause' => Cause::NotPublic] + $agent,
      'accepted' => ['actor' => $person] + $save,
      'rejected' => ['actor' => $person] + $decision,
      'rejection_undone' => ['actor' => $person] + $decision,
      'set_manually' => ['actor' => $person] + $save,
      'started' => ['actor' => $cityPerson] + $down,
      'stopped' => ['actor' => $cityPerson] + $up,
      'resumed' => ['actor' => $cityPerson] + $down,
      'instruction_changed' => [
        'actor' => new EventActor(ActorKind::Person, 18, Affiliation::Editorial),
        'before' => new ValueSnapshot(6, '6'),
        'after' => new ValueSnapshot(7, '7'),
      ],
      'obsolete' => ['actor' => $system, 'cause' => Cause::LateCategoryChange, 'savingRevision' => NULL] + $save,
      'withdrawn' => ['actor' => $operator, 'cause' => Cause::OperatorDisabled] + $decision,
      'superseded' => ['actor' => $system, 'cause' => Cause::ReportClosed] + $check,
      'daily_limit_reached' => ['actor' => $system, 'cause' => Cause::DailyLimit] + $up,
      'disruption_started' => ['actor' => $system, 'model' => $this->model()] + $up,
      'disruption_ended' => ['actor' => $system, 'model' => $this->model()] + $down,
      'paused' => ['actor' => $system, 'model' => $this->model()] + $up,
      'pause_ended' => ['actor' => $system, 'model' => $this->model()] + $down,
      'city_ai_off' => ['actor' => $system] + $down,
      'city_ai_on' => ['actor' => $system] + $up,
      'enabled' => ['actor' => $operator] + $up,
      'disabled' => ['actor' => $operator] + $down,
      'daily_limit_changed' => [
        'actor' => $operator, 'before' => new ValueSnapshot(350000, '350000'), 'after' => new ValueSnapshot(500000, '500000'),
      ],
      'combination_entered' => [
        'actor' => $operator, 'before' => new ValueSnapshot(2, 'old-model'), 'after' => new ValueSnapshot(3, 'fixture-model'),
        'model' => $this->model(),
      ],
    ];
    $this->assertSame(array_keys($fixtures), array_column(EventKind::cases(), 'value'));
    $last = 0;
    $time = 1700000000;
    $expected = [];
    foreach ($fixtures as $code => $facts) {
      $kind = EventKind::from($code);
      $event = $store->append(...[
        'kind' => $kind,
        'city' => 44,
        'capability' => 'category',
        'recordedAt' => $time,
      ] + $facts);
      $this->assertGreaterThan($last, $event);
      $last = $event;
      $actor = $facts['actor'];
      $result = match (TRUE) {
        $kind === EventKind::Proposed => 'proposal_open',
        $kind === EventKind::Superseded => NULL,
        isset($facts['trigger']), ProposalEnd::tryFrom($code) !== NULL => $code,
        default => NULL,
      };
      $expected[] = [
        'id' => $event,
        'nid' => $facts['report'] ?? NULL,
        'root_jurisdiction' => 44,
        'capability' => 'category',
        'check_id' => $facts['check'] ?? NULL,
        'proposal_id' => $facts['proposal'] ?? NULL,
        'revision_id' => $facts['savingRevision'] ?? NULL,
        'actor_kind' => $actor->kind->value,
        'actor_id' => $actor->account,
        'system_path' => $actor->path?->value,
        'kind' => $code,
        'report_number' => NULL,
        'seen_category_name' => NULL,
        'result' => $result,
        'cause' => isset($facts['cause']) ? $facts['cause']->value : NULL,
        'recorded_at' => $time--,
        'category_before' => isset($facts['before']) ? $facts['before']->id : NULL,
        'value_before_name' => isset($facts['before']) ? $facts['before']->name : NULL,
        'category_after' => isset($facts['after']) ? $facts['after']->id : NULL,
        'value_after_name' => isset($facts['after']) ? $facts['after']->name : NULL,
        'trigger_code' => isset($facts['trigger']) ? $facts['trigger']->value : NULL,
        'seen_category' => $facts['seenCategory'] ?? NULL,
        'seen_status' => $facts['seenStatus'] ?? NULL,
        'seen_revision' => $facts['seenRevision'] ?? NULL,
        'offices_before' => isset($facts['officesBefore']) ? json_encode($facts['officesBefore'], JSON_THROW_ON_ERROR) : NULL,
        'offices_after' => isset($facts['officesAfter']) ? json_encode($facts['officesAfter'], JSON_THROW_ON_ERROR) : NULL,
        'affiliation' => $actor->affiliation?->value,
        'affiliation_office_id' => $actor->office?->id,
        'affiliation_office_name' => $actor->office?->name,
        'provider' => isset($facts['model']) ? 'azure' : NULL,
        'model' => isset($facts['model']) ? 'fixture-model' : NULL,
        'host' => isset($facts['model']) ? 'model.invalid' : NULL,
        'api_version' => isset($facts['model']) ? '2025-01-01' : NULL,
      ];
    }
    $rows = $this->events();
    $this->assertCount(27, $rows);
    foreach ($rows as $index => $row) {
      foreach ($expected[$index] as $field => $value) {
        if (is_int($value) && $row[$field] !== NULL) {
          $row[$field] = (int) $row[$field];
        }
      }
      $this->assertSame($expected[$index], $row);
    }
  }

  /**
   * Checks the German status and end words used to present retained records.
   */
  public function testStateAndEndLabelsMatchContract(): void {
    $this->assertSame([
      'wartet', 'wird geprüft', 'aufgeschoben', 'passt', 'passt nicht, kein Ziel',
      'Vorschlag offen', 'fehlgeschlagen', 'nicht geprüft', 'überholt',
    ], array_map(static fn (CheckState $state): string => $state->label(), CheckState::cases()));
    $this->assertSame([
      'übernommen', 'abgelehnt', 'von Hand anders gesetzt', 'hinfällig', 'zurückgezogen',
    ], array_map(static fn (ProposalEnd $end): string => $end->label(), ProposalEnd::cases()));
    $this->assertSame('Änderung nachträglich erkannt', Cause::LateCategoryChange->label());
    $this->assertSame('Kategorie automatisch geändert', Cause::AutomaticCategoryChange->label());
    $this->assertSame('Ablehnung zurückgenommen', EventKind::RejectionUndone->label());
  }

  /**
   * Failed event inserts undo the attempted record writes.
   */
  public function testResultSupersessionAndProposalAreAtomicWithTheirEvents(): void {
    $check = $this->records->createCheck($this->input());
    $before = $this->stored('markaspot_agent_check', $check);
    $schema = $this->database->schema();
    $this->assertTrue($schema->dropField('markaspot_agent_event', 'kind'));
    $writes = [
      fn () => $this->records->recordCheckResult($check, CheckState::Matches, [9]),
      fn () => $this->records->supersedeCheck($check, Cause::TextChanged, SystemPath::Cron, [10]),
      fn () => $this->records->openProposal(
        $check, new ValueSnapshot((int) $this->source->id(), 'Paving'), new ValueSnapshot((int) $this->target->id(), 'Trees'), [9],
      ),
    ];
    foreach ($writes as $write) {
      try {
        $write();
        $this->fail('The event insert should fail without committing its record.');
      }
      catch (DatabaseExceptionWrapper) {
        $this->assertSame($before, $this->stored('markaspot_agent_check', $check));
        $this->assertSame([], $this->events());
        $this->assertSame([], $this->rows('markaspot_agent_proposal'));
      }
    }

    $schema->addField('markaspot_agent_event', 'kind', [
      'type' => 'varchar_ascii',
      'length' => 48,
      'not null' => TRUE,
    ]);
    $this->assertTrue($this->records->recordCheckResult($check, CheckState::Matches, [9]));
    $this->assertTrue($this->records->supersedeCheck($check, Cause::TextChanged, SystemPath::Cron, [10]));
    $this->assertSame(['matches', 'superseded'], array_column($this->events(), 'kind'));
    $this->assertSame('matches', $this->stored('markaspot_agent_check', $check)['result']);
  }

  /**
   * Missing facts and mismatched actors are rejected before an insert.
   */
  public function testIncompleteOrInconsistentEventIsRefused(): void {
    $store = $this->container->get(EventStore::class);
    $invalid = [
      fn () => $store->append(EventKind::Matches, new EventActor(ActorKind::Agent), 4, 'category'),
      fn () => $store->append(EventKind::Accepted, new EventActor(ActorKind::System, path: SystemPath::Cron), 4, 'category'),
      fn () => $store->append(EventKind::Stopped, $this->person(), 4, 'category', before: new ValueSnapshot(0, 'aus')),
      fn () => $store->append(EventKind::InstructionChanged, $this->person(), 4, 'category', after: new ValueSnapshot(2, 'Fixture instruction prose')),
    ];
    foreach ($invalid as $write) {
      try {
        $write();
        $this->fail('An incomplete or invalid event must not be accepted.');
      }
      catch (\InvalidArgumentException) {
        $this->assertSame([], $this->events());
      }
    }
  }

  /**
   * Refuses otherwise complete events carrying facts for other kinds.
   */
  public function testInapplicableEventFieldsAreRefused(): void {
    $store = $this->container->get(EventStore::class);
    $report = [
      'city' => 4, 'capability' => 'category', 'report' => 10,
      'check' => 12, 'officesBefore' => [8], 'model' => $this->model(),
    ];
    $matches = [
      'kind' => EventKind::Matches, 'actor' => new EventActor(ActorKind::Agent),
      'trigger' => CheckTrigger::Published, 'seenRevision' => 20,
    ] + $report;
    $rejected = ['kind' => EventKind::Rejected, 'actor' => $this->person(), 'proposal' => 13] + $report;
    $stopped = [
      'kind' => EventKind::Stopped, 'actor' => new EventActor(ActorKind::Person, 18, Affiliation::Editorial),
      'city' => 4, 'capability' => 'category', 'before' => new ValueSnapshot(0, 'aus'), 'after' => new ValueSnapshot(1, 'an'),
    ];
    $sentence = new ValueSnapshot(21, 'A fictional sentence copied from the report.');
    foreach ([
      ['after' => $sentence] + $matches,
      ['before' => $sentence] + $matches,
      ['proposal' => 13] + $matches,
      ['savingRevision' => 21, 'officesAfter' => [9]] + $matches,
      ['trigger' => CheckTrigger::Published] + $rejected,
      ['after' => $sentence] + $rejected,
      ['savingRevision' => 21, 'officesAfter' => [9]] + $rejected,
      ['kind' => EventKind::Withdrawn, 'actor' => new EventActor(ActorKind::System, path: SystemPath::Cron),
        'cause' => Cause::TargetUnavailable, 'savingRevision' => 21, 'officesAfter' => [9]] + $rejected,
      ['model' => $this->model()] + $stopped,
      ['actor' => $this->person()] + $stopped,
    ] as $facts) {
      try {
        $store->append(...$facts);
        $this->fail('Inapplicable event facts must not be written.');
      }
      catch (\InvalidArgumentException) {
        $this->assertSame([], $this->events());
      }
    }
  }

  /**
   * Result and decision events retain the facts at their own event times.
   */
  public function testEventTimeFactsDoNotRewriteOpeningSnapshots(): void {
    $check = $this->records->createCheck($this->input());
    $this->assertTrue($this->records->recordCheckResult($check, CheckState::Matches, [10]));
    $this->assertSame('[8,9]', $this->stored('markaspot_agent_check', $check)['offices']);
    $this->assertSame('[10]', $this->events()[0]['offices_before']);

    $check = $this->records->createCheck($this->input());
    $source = (int) $this->source->id();
    $target = (int) $this->target->id();
    $proposal = $this->records->openProposal(
      $check, new ValueSnapshot($source, 'Paving at opening'), new ValueSnapshot($target, 'Trees at opening'), [11],
    );
    $this->assertNotNull($proposal);
    $this->source->setName('Paving at decision')->save();
    $this->target->setName('Trees at decision')->save();
    $this->assertTrue($this->records->decideProposal(
      $proposal, ProposalEnd::Accepted, $this->person(), [12],
      after: new ValueSnapshot($target, $this->target->getName()), revision: 124, officesAfter: [13],
      before: new ValueSnapshot($source, $this->source->getName()),
    ));
    $this->source->setName('Paving after decision')->save();
    $this->target->setName('Trees after decision')->save();

    $row = $this->stored('markaspot_agent_proposal', $proposal);
    $this->assertSame('Paving at opening', $row['source_category_name']);
    $this->assertSame('Trees at opening', $row['proposed_category_name']);
    $this->assertSame('[8,9]', $row['offices']);
    $this->assertSame('Trees at decision', $row['chosen_category_name']);
    [, $opening, $decision] = $this->events();
    $this->assertSame('[11]', $opening['offices_before']);
    $this->assertSame('Paving at opening', $opening['value_before_name']);
    $this->assertSame('Trees at opening', $opening['value_after_name']);
    $this->assertSame($source, (int) $decision['category_before']);
    $this->assertSame($target, (int) $decision['category_after']);
    $this->assertSame('Paving at decision', $decision['value_before_name']);
    $this->assertSame('Trees at decision', $decision['value_after_name']);
    $this->assertSame('[12]', $decision['offices_before']);
    $this->assertSame('[13]', $decision['offices_after']);
  }

  /**
   * Derived sentences stay outside events and the account can be erased alone.
   */
  public function testEventExcludesDerivedTextAndKeepsErasableAccountSeparate(): void {
    $reportBody = 'Fictional report body for storage test.';
    $reasoning = 'Fictional proposal reasoning.';
    $sentence = 'Fictional check result sentence.';
    $check = $this->records->createCheck($this->input(text: $reportBody));
    $proposal = $this->openProposal($check, $reasoning);
    $this->assertTrue($this->records->decideProposal($proposal, ProposalEnd::Rejected, $this->person(), [8]));
    $next = $this->records->createCheck($this->input(text: $reportBody));
    $this->assertTrue($this->records->recordCheckResult($next, CheckState::NoTarget, [9], sentence: $sentence));
    $events = $this->events();
    $this->assertCount(3, $events);
    $eventData = json_encode($events, JSON_THROW_ON_ERROR);
    foreach ([$reportBody, $reasoning, $sentence] as $text) {
      $this->assertStringNotContainsString($text, $eventData);
    }
    $this->assertSame($reasoning, $this->stored('markaspot_agent_proposal', $proposal)['reasoning']);
    $this->assertSame($sentence, $this->stored('markaspot_agent_check', $next)['result_sentence']);
    $this->assertSame(11, (int) $events[1]['actor_id']);
    $this->assertSame('Fixture office', $events[1]['affiliation_office_name']);

    $this->database->update('markaspot_agent_event')->fields(['actor_id' => NULL])->condition('id', $events[1]['id'])->execute();
    $events[1]['actor_id'] = NULL;
    $this->assertSame($events, $this->events());
    $proposalFacts = $this->stored('markaspot_agent_proposal', $proposal);
    $this->database->update('markaspot_agent_proposal')->fields(['end_actor_id' => NULL])->condition('id', $proposal)->execute();
    $proposalFacts['end_actor_id'] = NULL;
    $this->assertSame($proposalFacts, $this->stored('markaspot_agent_proposal', $proposal));
  }

}
