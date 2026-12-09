<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Record;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\markaspot_agent\Enum\ActorKind;
use Drupal\markaspot_agent\Enum\Affiliation;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Enum\CheckTrigger;
use Drupal\markaspot_agent\Enum\EventKind;
use Drupal\markaspot_agent\Enum\ProposalEnd;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\node\NodeInterface;

/**
 * Builds the dashboard's private activity and report audit projections.
 *
 * @phpstan-type ReportLink array{uuid: string, number: ?string}
 * @phpstan-type CityStatus array{state: \Drupal\markaspot_agent\Enum\CityState, word: string, changed_at: ?int, account: ?int}
 * @phpstan-import-type OpenProposal from \Drupal\markaspot_agent\ReportProposalEligibility
 */
final class DashboardActivityPayload {

  /**
   * Builds the fields added to the event page for the first load.
   *
   * Shape: cityState {code, word, changedAt, affiliation, stoppedBy},
   * waiting {count, oldestSince}, progress {checkedToday, proposedToday,
   * matchedToday, lastCheckedAt}, needsAttention [{capability, report,
   * sourceName, targetName, targetReport, distanceMeters, reason, offices,
   * targetOffices, proposedAt}]. stoppedBy is the permitted display name,
   * recorded affiliation or former account label for a stop, and null
   * otherwise. reason is the retained reason or null, offices are the
   * report's current [{id, name}], targetOffices are the proposed category's
   * routed [{id, name}], and proposedAt is the UTC ISO 8601 time the proposal
   * opened.
   * Use eventsOnly=1 for live search and cursor pages to omit these fields.
   *
   * @param CityStatus $status
   *   Current city state from AgentSettings.
   * @param string|null $stoppedBy
   *   The reader-specific label for a stop, if applicable.
   * @param array{count: int, oldest: ?int} $waiting
   *   Waiting report summary.
   * @param array<int, OpenProposal> $open
   *   Freshly eligible open category proposals.
   * @param array<int, list<array{id: int, name: string}>> $targetOffices
   *   Resolved target office labels keyed by report ID.
   * @param array{checked: int, proposed: int, matched: int, last_checked: ?int}|null $progress
   *   Today's check counts and latest completion timestamp.
   * @param array<int, OpenProposal> $openDuplicates
   *   Freshly eligible open duplicate proposals.
   *
   * @return array<string, mixed>
   *   The initial activity fields.
   */
  public static function activity(array $status, ?string $stoppedBy, array $waiting, array $open, array $targetOffices = [], ?array $progress = NULL, array $openDuplicates = []): array {
    $attention = [];
    foreach ($open as $reportId => $proposal) {
      $attention[] = [
        'capability' => ProposalStore::CATEGORY_CAPABILITY,
        'report' => self::link($proposal['report']),
        'sourceName' => $proposal['source_name'],
        'targetName' => $proposal['target_name'],
        'reason' => $proposal['reason'],
        'offices' => self::offices($proposal['report']),
        'targetOffices' => $targetOffices[$reportId] ?? [],
        'proposedAt' => self::time($proposal['proposed_at']),
      ];
    }
    foreach ($openDuplicates as $proposal) {
      if ($proposal['target_report'] === NULL) {
        continue;
      }
      $attention[] = [
        'capability' => ProposalStore::DUPLICATE_CAPABILITY,
        'report' => self::link($proposal['report']),
        'sourceName' => NULL,
        'targetName' => NULL,
        'targetReport' => self::link($proposal['target_report']),
        'distanceMeters' => $proposal['distance_meters'],
        'reason' => $proposal['reason'],
        'offices' => self::offices($proposal['report']),
        'targetOffices' => [],
        'proposedAt' => self::time($proposal['proposed_at']),
      ];
    }
    return [
      'cityState' => [
        'code' => $status['state']->value,
        'word' => $status['word'],
        'changedAt' => $stoppedBy !== NULL ? self::time($status['changed_at']) : NULL,
        'affiliation' => $stoppedBy !== NULL ? self::affiliation($status['account'], Affiliation::CityAdministration->value) : NULL,
        'stoppedBy' => $stoppedBy,
      ],
      'waiting' => ['count' => $waiting['count'], 'oldestSince' => self::time($waiting['oldest'])],
      'progress' => [
        'checkedToday' => $progress['checked'] ?? 0,
        'proposedToday' => $progress['proposed'] ?? 0,
        'matchedToday' => $progress['matched'] ?? 0,
        'lastCheckedAt' => self::time($progress['last_checked'] ?? NULL),
      ],
      'needsAttention' => $attention,
    ];
  }

  /**
   * Projects current office references in report field order.
   *
   * @return list<array{id: int, name: string}>
   *   The existing office references and their labels.
   */
  private static function offices(NodeInterface $report): array {
    $field = $report->hasField('field_organisation') ? $report->get('field_organisation') : NULL;
    if (!$field instanceof EntityReferenceFieldItemListInterface) {
      return [];
    }
    return array_values(array_map(static fn (EntityInterface $office): array => [
      'id' => (int) $office->id(),
      'name' => (string) $office->label(),
    ], $field->referencedEntities()));
  }

  /**
   * Builds the event page returned in both activity modes.
   *
   * Shape: events [event], kindCounts [{kind, word, count}], nextCursor,
   * retentionHorizon (local YYYY-MM-DD). Timestamps are ISO 8601 UTC, and
   * cursors are opaque strings. Use the same filters for subsequent pages.
   *
   * @param list<array<string, mixed>> $events
   *   Projected events.
   * @param array<string, int> $counts
   *   Counts across all pages under the other filters.
   * @param int|null $cursor
   *   Exclusive sequence cursor for the next page, if any.
   * @param string $horizon
   *   Local calendar date of the earliest available event.
   *
   * @return array<string, mixed>
   *   The event page.
   */
  public static function events(array $events, array $counts, ?int $cursor, string $horizon): array {
    return [
      'events' => $events,
      'kindCounts' => array_map(static fn (EventKind $kind): array => [
        'kind' => $kind->value,
        'word' => $kind->label(),
        'count' => $counts[$kind->value] ?? 0,
      ], EventKind::cases()),
      'nextCursor' => $cursor === NULL ? NULL : (string) $cursor,
      'retentionHorizon' => $horizon,
    ];
  }

  /**
   * Builds an event JSON object.
   *
   * Shape: sequence (string), at, kind, word, actor, affiliation,
   * systemPath, capability, report (nullable link), reportNumber (nullable),
   * before and after (nullable {id, name}), result, cause ({code, word}),
   * checkId, proposalId, savingRevisionId, trigger, seenCategory ({id, name}),
   * seenStatusId, seenRevisionId, officesBefore, officesAfter (ID lists
   * or null), provider, model, host. Links, numbers and revision IDs require
   * a readable report in the addressed city. Move events omit destination
   * values.
   *
   * @param array<string, mixed> $row
   *   The stored event and its erasure markers.
   * @param \Drupal\node\NodeInterface|null $report
   *   The readable current report in the addressed city, if any.
   * @param bool $targetVisible
   *   Whether the duplicate target report is readable in the addressed city.
   *
   * @return array<string, mixed>
   *   The event document.
   */
  public static function event(array $row, ?NodeInterface $report, bool $targetVisible = TRUE): array {
    $kind = EventKind::from($row['kind']);
    $person = $row['actor_kind'] === ActorKind::Person->value;
    $cityMove = $row['cause'] === Cause::DifferentCity->value;
    if ($cityMove) {
      $report = NULL;
    }
    $hideAfter = $cityMove || ($row['capability'] === ProposalStore::DUPLICATE_CAPABILITY && (!$targetVisible || $report === NULL));
    return [
      'sequence' => (string) $row['id'],
      'at' => self::time($row['recorded_at']),
      'kind' => $kind->value,
      'word' => $kind->label(),
      'actor' => $row['actor_kind'],
      'affiliation' => $person ? self::affiliation($row['actor_id'], $row['affiliation'], $row['affiliation_office_name']) : NULL,
      'systemPath' => $row['system_path'],
      'capability' => $row['capability'],
      'report' => $report === NULL ? NULL : self::link($report),
      'reportNumber' => $report === NULL ? NULL : $row['report_number'],
      'before' => self::value($row['category_before'], $row['value_before_name']),
      'after' => $hideAfter ? NULL : self::value($row['category_after'], $row['value_after_name']),
      'result' => $row['result'],
      'cause' => self::cause($row['cause']),
      'checkId' => isset($row['check_id']) ? (int) $row['check_id'] : NULL,
      'proposalId' => isset($row['proposal_id']) ? (int) $row['proposal_id'] : NULL,
      'savingRevisionId' => $report !== NULL && isset($row['revision_id']) ? (int) $row['revision_id'] : NULL,
      'trigger' => $row['trigger_code'],
      'seenCategory' => self::value($row['seen_category'], $row['seen_category_name']),
      'seenStatusId' => isset($row['seen_status']) ? (int) $row['seen_status'] : NULL,
      'seenRevisionId' => $report !== NULL && isset($row['seen_revision']) ? (int) $row['seen_revision'] : NULL,
      // Recovered moves only have the current offices, in the before slot.
      'officesBefore' => $row['offices_before'] === NULL || ($cityMove && $row['revision_id'] === NULL)
        ? NULL : json_decode($row['offices_before'], TRUE, flags: JSON_THROW_ON_ERROR),
      'officesAfter' => $cityMove || $row['offices_after'] === NULL
        ? NULL : json_decode($row['offices_after'], TRUE, flags: JSON_THROW_ON_ERROR),
      'provider' => $row['provider'],
      'model' => $row['model'],
      'host' => $row['host'],
    ];
  }

  /**
   * Builds the report detail JSON document.
   *
   * Shape: report, state ({code, word, cause, nextAttemptAt}
   * or null), proposals [proposal], events [event], checks [check], and
   * retentionHorizon (local YYYY-MM-DD). A null state has no retained word.
   *
   * @param \Drupal\node\NodeInterface $report
   *   The report in the addressed city.
   * @param array<string, mixed>|null $state
   *   Latest available state.
   * @param list<array<string, mixed>> $proposals
   *   Retained proposals.
   * @param list<array<string, mixed>> $events
   *   Retained events.
   * @param list<array<string, mixed>> $checks
   *   Retained checks.
   * @param string $horizon
   *   Local calendar date of the earliest available event.
   *
   * @return array<string, mixed>
   *   The report detail document.
   */
  public static function detail(NodeInterface $report, ?array $state, array $proposals, array $events, array $checks, string $horizon): array {
    return [
      'report' => self::link($report),
      'state' => $state,
      'proposals' => $proposals,
      'events' => $events,
      'checks' => $checks,
      'retentionHorizon' => $horizon,
    ];
  }

  /**
   * Projects a state or ending using the contracted wording and date fields.
   *
   * @return array{code: string, word: string, cause: array{code: string, word: string}|null, nextAttemptAt: ?string}
   *   The state projection.
   */
  public static function state(CheckState|ProposalEnd $state, ?string $cause = NULL, int|string|null $due = NULL): array {
    return [
      'code' => $state->value,
      'word' => $state->label(),
      'cause' => self::cause($cause),
      'nextAttemptAt' => self::time($due),
    ];
  }

  /**
   * Builds a proposal JSON object.
   *
   * Shape: id, capability, source, target, chosen (value snapshots),
   * reason, createdAt, end, endCode, cause, endedAt, actor, affiliation.
   *
   * @param array<string, mixed> $row
   *   The retained proposal.
   *
   * @return array<string, mixed>
   *   The proposal document.
   */
  public static function proposal(array $row): array {
    $end = ProposalEnd::tryFrom($row['end_kind'] ?? '');
    $isDuplicate = $row['capability'] === ProposalStore::DUPLICATE_CAPABILITY;
    $target = $isDuplicate
      ? self::value($row['target_nid'] ?? NULL, isset($row['target_report_number']) ? '#' . ltrim((string) $row['target_report_number'], '#') : NULL)
      : self::value($row['proposed_category'], $row['proposed_category_name']);
    return [
      'id' => (int) $row['id'],
      'capability' => $row['capability'],
      'source' => $isDuplicate ? NULL : self::value($row['source_category'], $row['source_category_name']),
      'target' => $target,
      'chosen' => self::value($row['chosen_category'], $row['chosen_category_name']),
      'reason' => $row['reasoning'],
      'createdAt' => self::time($row['created_at']),
      'end' => $end?->label(),
      'endCode' => $end?->value,
      'cause' => self::cause($row['end_cause']),
      'endedAt' => self::time($row['ended_at']),
      'actor' => $row['end_actor'],
      'affiliation' => $row['end_actor'] === ActorKind::Person->value
        ? self::affiliation($row['end_actor_id'], $row['affiliation'], $row['affiliation_office_name'])
        : NULL,
    ];
  }

  /**
   * Builds a check JSON object.
   *
   * Shape: id, capability, at, finishedAt, trigger ({code, word}),
   * provider, model, host, instructionVersion, state, supersededAt,
   * supersededCause, reason, resultSentence, attempts [attempt], and revision
   * {id, exists, canOpen}. The revision flag is for the product history path.
   *
   * @param array<string, mixed> $row
   *   The retained check.
   * @param list<array<string, mixed>> $attempts
   *   The retained attempt projections.
   * @param array<string, mixed>|null $state
   *   The projected check state.
   * @param string|null $reason
   *   The proposal reason, when still retained.
   * @param bool $exists
   *   Whether the observed revision still exists.
   * @param bool $canOpen
   *   Whether the observed text is accessible through the product history.
   *
   * @return array<string, mixed>
   *   The check document.
   */
  public static function check(array $row, array $attempts, ?array $state, ?string $reason, bool $exists, bool $canOpen): array {
    $trigger = CheckTrigger::from($row['trigger_code']);
    return [
      'id' => (int) $row['id'],
      'capability' => $row['capability'],
      'at' => self::time($row['created_at']),
      'finishedAt' => self::time($row['finished_at']),
      'trigger' => ['code' => $trigger->value, 'word' => $trigger->label()],
      'provider' => $row['provider'],
      'model' => $row['model'],
      'host' => $row['host'],
      'instructionVersion' => (int) $row['instruction_version'],
      'state' => $state,
      'supersededAt' => self::time($row['superseded_at']),
      'supersededCause' => self::cause($row['superseded_cause']),
      'reason' => $reason,
      'resultSentence' => $row['result_sentence'],
      'attempts' => $attempts,
      'revision' => ['id' => (int) $row['seen_revision'], 'exists' => $exists, 'canOpen' => $canOpen],
    ];
  }

  /**
   * Builds an attempt JSON object.
   *
   * Shape: id, startedAt, endedAt, requestCount, usage (tokens), error,
   * durationMs, toolCalls [{tool, valid, refusalCode}]. Unknown metrics
   * are null.
   *
   * @param array<string, mixed> $row
   *   The retained attempt.
   * @param list<array<string, mixed>> $tools
   *   The tool-call outcomes in sequence order.
   *
   * @return array<string, mixed>
   *   The attempt document.
   */
  public static function attempt(array $row, array $tools): array {
    return [
      'id' => (int) $row['id'],
      'startedAt' => self::time($row['started_at']),
      'endedAt' => self::time($row['ended_at']),
      'requestCount' => (int) $row['request_count'],
      'usage' => isset($row['usage']) ? (int) $row['usage'] : NULL,
      'error' => $row['error_code'],
      'durationMs' => isset($row['duration_ms']) ? (int) $row['duration_ms'] : NULL,
      'toolCalls' => array_map(static fn (array $tool): array => [
        'tool' => $tool['tool'],
        'valid' => (bool) $tool['valid'],
        'refusalCode' => $tool['refusal_code'],
      ], $tools),
    ];
  }

  /**
   * Report link JSON: {uuid, number} with the current product report number.
   *
   * @return ReportLink
   *   The UUID and human-readable number needed by the dashboard.
   */
  private static function link(NodeInterface $report): array {
    return [
      'uuid' => $report->uuid(),
      'number' => $report->hasField('request_id') ? $report->get('request_id')->value : NULL,
    ];
  }

  /**
   * Returns a value snapshot or null when no value was recorded.
   *
   * @return array{id: int, name: ?string}|null
   *   The stored ID and name.
   */
  private static function value(int|string|null $id, ?string $name): ?array {
    return $id === NULL ? NULL : ['id' => (int) $id, 'name' => $name];
  }

  /**
   * Returns a fixed cause as a code and display word.
   *
   * @return array{code: string, word: string}|null
   *   The known cause, if present.
   */
  private static function cause(?string $code): ?array {
    $cause = Cause::tryFrom($code ?? '');
    return $cause === NULL ? NULL : ['code' => $cause->value, 'word' => $cause->label()];
  }

  /**
   * Displays only the person's recorded affiliation or erasure marker.
   */
  public static function affiliation(int|string|null $account, ?string $code, ?string $office = NULL): string {
    if ($account === NULL) {
      return 'ehemaliges Konto';
    }
    return match ($code) {
      Affiliation::Office->value => $office ?? 'andere',
      Affiliation::Editorial->value => 'Redaktion',
      Affiliation::CityAdministration->value => 'Mandanten-Verwaltung',
      default => 'andere',
    };
  }

  /**
   * Serializes a stored Unix timestamp including its date and timezone.
   */
  public static function time(int|string|null $timestamp): ?string {
    return $timestamp === NULL ? NULL : gmdate('Y-m-d\TH:i:s\Z', (int) $timestamp);
  }

}
