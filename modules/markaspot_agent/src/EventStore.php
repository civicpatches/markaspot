<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\markaspot_agent\Enum\ActorKind;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Enum\CheckTrigger;
use Drupal\markaspot_agent\Enum\EventKind;
use Drupal\markaspot_agent\Enum\ProposalEnd;
use Drupal\markaspot_agent\Record\EventActor;
use Drupal\markaspot_agent\Record\ModelIdentity;
use Drupal\markaspot_agent\Record\ValueSnapshot;

/**
 * Appends the fixed audit vocabulary and its structured facts.
 */
final class EventStore {

  /**
   * Constructs the event store.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Appends one event in the caller's transaction, when there is one.
   *
   * Report lifecycle writers use AgentRecords to change their records and
   * append their event together. Names here are product value snapshots.
   *
   * @param \Drupal\markaspot_agent\Enum\EventKind $kind
   *   The fixed event kind.
   * @param \Drupal\markaspot_agent\Record\EventActor $actor
   *   The actor snapshot taken at event time.
   * @param int $city
   *   Root jurisdiction C, including the old city for a move.
   * @param string $capability
   *   The affected capability code.
   * @param int|null $report
   *   Report ID, empty for a city event.
   * @param int|null $check
   *   Check ID for a report event.
   * @param int|null $proposal
   *   Proposal ID for an opening, end or undo.
   * @param int|null $savingRevision
   *   The revision of the save that caused the event, when known.
   * @param \Drupal\markaspot_agent\Record\ValueSnapshot|null $before
   *   The value before the event, when applicable.
   * @param \Drupal\markaspot_agent\Record\ValueSnapshot|null $after
   *   The value after the event, when applicable.
   * @param \Drupal\markaspot_agent\Enum\Cause|null $cause
   *   The fixed reason permitted by this event kind.
   * @param \Drupal\markaspot_agent\Enum\CheckTrigger|null $trigger
   *   The original trigger of a check event.
   * @param int|null $seenCategory
   *   The category the check saw, if present.
   * @param int|null $seenStatus
   *   The status the check saw, if present.
   * @param int|null $seenRevision
   *   The report revision the check saw.
   * @param list<int>|null $officesBefore
   *   Office IDs before the event, or NULL for a city event or unknown
   *   offices during late recovery.
   * @param list<int>|null $officesAfter
   *   Office IDs after the save, or NULL when there was no save.
   * @param \Drupal\markaspot_agent\Record\ModelIdentity|null $model
   *   The model combination for a report or model-related city event.
   * @param int|null $recordedAt
   *   The timestamp shared with the related record, or the current time.
   */
  public function append(
    EventKind $kind,
    EventActor $actor,
    int $city,
    string $capability,
    ?int $report = NULL,
    ?int $check = NULL,
    ?int $proposal = NULL,
    ?int $savingRevision = NULL,
    ?ValueSnapshot $before = NULL,
    ?ValueSnapshot $after = NULL,
    ?Cause $cause = NULL,
    ?CheckTrigger $trigger = NULL,
    ?int $seenCategory = NULL,
    ?int $seenStatus = NULL,
    ?int $seenRevision = NULL,
    ?array $officesBefore = NULL,
    ?array $officesAfter = NULL,
    ?ModelIdentity $model = NULL,
    ?int $recordedAt = NULL,
  ): int {
    if ($city <= 0 || !preg_match('/\A[a-z][a-z0-9_]{0,47}\z/', $capability) || !$kind->acceptsActor($actor->kind)) {
      throw new \InvalidArgumentException('Invalid event scope or actor.');
    }
    foreach ([$report, $check, $proposal, $savingRevision, $seenCategory, $seenStatus, $seenRevision, $recordedAt] as $id) {
      if ($id !== NULL && $id <= 0) {
        throw new \InvalidArgumentException('Invalid event identifier.');
      }
    }
    $state = $kind->checkState();
    $end = ProposalEnd::tryFrom($kind->value);
    if ($kind->isCityEvent()) {
      if ($report !== NULL || $check !== NULL || $proposal !== NULL || $officesBefore !== NULL
        || $officesAfter !== NULL || $savingRevision !== NULL || $actor->office !== NULL) {
        throw new \InvalidArgumentException('City events have no report facts.');
      }
      $this->validateCityEvent($kind, $before, $after, $model, $cause);
    }
    elseif ($report === NULL || $check === NULL || $model === NULL
      || ($officesBefore === NULL && $cause !== Cause::LateCategoryChange)
      || (($end !== NULL || $kind === EventKind::Proposed || $kind === EventKind::RejectionUndone) !== ($proposal !== NULL))) {
      throw new \InvalidArgumentException('Missing or unexpected report event facts.');
    }
    $isDuplicate = $capability === ProposalStore::DUPLICATE_CAPABILITY;
    if ($state !== NULL) {
      $validCause = $state === CheckState::Superseded ? $cause?->supersedesCheck() : $state->allowsReason($cause);
      $invalidProposed = $kind === EventKind::Proposed
        && ($after === NULL || $after->id <= 0 || ($isDuplicate ? $before !== NULL : $before?->id !== $seenCategory));
      if ($trigger === NULL || $seenRevision === NULL || !$validCause
        || ($state === CheckState::Superseded && (($actor->kind === ActorKind::Operator) !== ($cause === Cause::OperatorDisabled)))
        || $invalidProposed) {
        throw new \InvalidArgumentException('Invalid check event facts.');
      }
    }
    elseif ($trigger !== NULL || $seenCategory !== NULL || $seenStatus !== NULL || $seenRevision !== NULL) {
      throw new \InvalidArgumentException('Only check events carry check input facts.');
    }
    if ($end !== NULL && (!$end->allowsCause($cause)
      || ($actor->kind === ActorKind::Operator && $cause !== Cause::OperatorDisabled))) {
      throw new \InvalidArgumentException('Invalid proposal end cause.');
    }
    $categorySave = !$isDuplicate && ($end === ProposalEnd::Accepted || $end === ProposalEnd::SetManually
      || $cause === Cause::AutomaticCategoryChange || $cause === Cause::LateCategoryChange);
    $duplicateAccepted = $isDuplicate && $end === ProposalEnd::Accepted;
    $cityMove = $end === ProposalEnd::Obsolete && $cause === Cause::DifferentCity;
    if (!$kind->isCityEvent() && $kind !== EventKind::Proposed && !$categorySave && !$duplicateAccepted && !$cityMove
      && ($before !== NULL || $after !== NULL)) {
      throw new \InvalidArgumentException('This event has no value transition.');
    }
    if (($categorySave && ($before?->id === $after?->id || $before?->id === 0 || $after?->id === 0
      || $officesAfter === NULL || ($savingRevision === NULL && $cause !== Cause::LateCategoryChange)
      || ($savingRevision !== NULL && $officesBefore === NULL)))
      || ($duplicateAccepted && ($before !== NULL || $after === NULL || $after->id <= 0))
      || ($cityMove && ($before?->id !== $city || $after === NULL || $after->id === 0 || $after->id === $city))
      || ($end === ProposalEnd::Accepted && ($after === NULL || $after->id <= 0))
      || ($savingRevision !== NULL && $officesAfter === NULL)
      || ($officesAfter !== NULL && $savingRevision === NULL && $cause !== Cause::LateCategoryChange)
      || ($end === NULL && $state !== CheckState::Superseded && ($savingRevision !== NULL || $officesAfter !== NULL))
      || (in_array($end, [ProposalEnd::Rejected, ProposalEnd::Withdrawn], TRUE) && ($savingRevision !== NULL || $officesAfter !== NULL))
      || ($kind === EventKind::RejectionUndone && $cause !== NULL)) {
      throw new \InvalidArgumentException('Invalid saving revision or offices.');
    }

    $snapshot = $check === NULL ? [] : $this->database->select('markaspot_agent_check', 'c')
      ->fields('c', ['report_number', 'seen_category_name'])->condition('id', $check)
      ->condition('nid', $report)->condition('root_jurisdiction', $city)
      ->execute()->fetchAssoc();
    $number = $snapshot['report_number'] ?? NULL;
    if ($number === NULL && $proposal !== NULL) {
      // A proposal can still be decided after its check has expired.
      $number = $this->database->select('markaspot_agent_proposal', 'p')
        ->fields('p', ['report_number'])->condition('id', $proposal)
        ->condition('nid', $report)->condition('root_jurisdiction', $city)
        ->execute()->fetchField();
    }
    return (int) $this->database->insert('markaspot_agent_event')->fields([
      'nid' => $report,
      'root_jurisdiction' => $city,
      'capability' => $capability,
      'check_id' => $check,
      'proposal_id' => $proposal,
      'revision_id' => $savingRevision,
      'actor_kind' => $actor->kind->value,
      'actor_id' => $actor->account,
      'system_path' => $actor->path?->value,
      'kind' => $kind->value,
      'report_number' => $number === FALSE ? NULL : $number,
      'seen_category_name' => $seenCategory === NULL ? NULL : ($snapshot['seen_category_name'] ?? NULL),
      'result' => $state === CheckState::Superseded ? NULL : ($state?->value ?? $end?->value),
      'cause' => $cause?->value,
      'recorded_at' => $recordedAt ?? $this->time->getCurrentTime(),
      'category_before' => $before?->id,
      'value_before_name' => $before?->name,
      'category_after' => $after?->id,
      'value_after_name' => $after?->name,
      'trigger_code' => $trigger?->value,
      'seen_category' => $seenCategory,
      'seen_status' => $seenStatus,
      'seen_revision' => $seenRevision,
      'offices_before' => $officesBefore === NULL ? NULL : self::encodeOffices($officesBefore),
      'offices_after' => $officesAfter === NULL ? NULL : self::encodeOffices($officesAfter),
    ] + $actor->affiliationFields() + ($model?->fields() ?? []))->execute();
  }

  /**
   * Encodes the captured offices without names or any other payload.
   *
   * @param list<int> $offices
   *   The office IDs in field order.
   */
  public static function encodeOffices(array $offices): string {
    if (!array_is_list($offices)) {
      throw new \InvalidArgumentException('Office IDs must be a list.');
    }
    foreach ($offices as $id) {
      if (!is_int($id) || $id <= 0) {
        throw new \InvalidArgumentException('Invalid office ID.');
      }
    }
    return json_encode($offices, JSON_THROW_ON_ERROR);
  }

  /**
   * Validates the fixed values of city and operator transitions.
   */
  private function validateCityEvent(EventKind $kind, ?ValueSnapshot $before, ?ValueSnapshot $after, ?ModelIdentity $model, ?Cause $cause): void {
    if ($cause !== ($kind === EventKind::DailyLimitReached ? Cause::DailyLimit : NULL)) {
      throw new \InvalidArgumentException('Unexpected city event cause.');
    }
    $hasModel = in_array($kind, [
      EventKind::DisruptionStarted, EventKind::DisruptionEnded, EventKind::Paused, EventKind::PauseEnded, EventKind::CombinationEntered,
    ], TRUE);
    if ($hasModel !== ($model !== NULL)) {
      throw new \InvalidArgumentException('Missing or unexpected model combination.');
    }
    $flag = match ($kind) {
      EventKind::Started, EventKind::Resumed, EventKind::CityAiOn, EventKind::Enabled, EventKind::DailyLimitReached,
      EventKind::DisruptionStarted, EventKind::Paused => 1,
      EventKind::Stopped, EventKind::CityAiOff, EventKind::Disabled,
      EventKind::DisruptionEnded, EventKind::PauseEnded => 0,
      default => NULL,
    };
    if ($flag !== NULL) {
      if ($before?->id !== 1 - $flag || $after?->id !== $flag
        || $before->name !== ($flag ? 'aus' : 'an') || $after->name !== ($flag ? 'an' : 'aus')) {
        throw new \InvalidArgumentException('Invalid on/off transition.');
      }
      return;
    }
    if (in_array($kind, [EventKind::InstructionChanged, EventKind::DailyLimitChanged], TRUE)) {
      if ($after === NULL || $after->name !== (string) $after->id || ($before !== NULL && $before->name !== (string) $before->id)) {
        throw new \InvalidArgumentException('Invalid numeric value transition.');
      }
      return;
    }
    if ($kind === EventKind::CombinationEntered && ($model === NULL || $after?->name !== $model->model)) {
      throw new \InvalidArgumentException('The entered combination is required.');
    }
  }

}
