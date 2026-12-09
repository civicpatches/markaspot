<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\markaspot_agent\Cache\UncachedReads;
use Drupal\markaspot_agent\Enum\ActorKind;
use Drupal\markaspot_agent\Enum\AttemptError;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Enum\CheckTrigger;
use Drupal\markaspot_agent\Enum\EventKind;
use Drupal\markaspot_agent\Enum\ProposalEnd;
use Drupal\markaspot_agent\Enum\SystemPath;
use Drupal\markaspot_agent\Enum\ToolName;
use Drupal\markaspot_agent\Enum\ToolRefusal;
use Drupal\markaspot_agent\Exception\AgentRequestException;
use Drupal\markaspot_agent\Loop\AgentLoopRegistry;
use Drupal\markaspot_agent\Record\CheckInput;
use Drupal\markaspot_agent\Record\EventActor;
use Drupal\markaspot_agent\Record\ModelIdentity;
use Drupal\markaspot_agent\Record\ValueSnapshot;

/**
 * Writes checks, work logs and proposal decisions with their invariants.
 *
 * @phpstan-import-type RejectionBasis from \Drupal\markaspot_agent\ProposalStore
 */
final class AgentRecords {

  public const ATTEMPT_LEASE = 120;
  private const MAX_ATTEMPTS = 2;
  private const MAX_REQUESTS = 8;
  private const MAX_REQUEST_MS = 60_000;
  private const RETENTION_BATCH_SIZE = 1000;
  private const ORPHAN_REPORT_BATCH_SIZE = 100;

  /**
   * Constructs the record store.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly EventStore $events,
    private readonly ProposalStore $proposals,
    private readonly ?AgentCronTransaction $timing = NULL,
  ) {}

  /**
   * Creates a waiting check. A second unfinished row violates the unique key.
   */
  public function createCheck(CheckInput $input): int {
    return (int) $this->database->insert('markaspot_agent_check')->fields([
      'nid' => $input->report,
      'root_jurisdiction' => $input->city,
      'capability' => $input->capability,
      'trigger_code' => $input->trigger->value,
      'seen_category' => $input->category,
      'seen_category_name' => $input->categoryName,
      'report_number' => $input->reportNumber,
      'seen_status' => $input->status,
      'seen_revision' => $input->revision,
      'text_fingerprint' => $input->textFingerprint,
      'prompt_version' => $input->promptVersion,
      'instruction_version' => $input->instructionVersion,
      'instruction_bound' => (int) $input->instructionBound,
      'catalog_version' => $input->catalogVersion,
      'offices' => EventStore::encodeOffices($input->offices),
      'state' => CheckState::Waiting->value,
      'created_at' => $this->time->getCurrentTime(),
    ] + $input->model->fields())->execute();
  }

  /**
   * Reads the most recent check for the save path, including a set result.
   *
   * @return array{id: int, city: int, pending: bool, superseded: bool, reason: ?string, fingerprint: string}|null
   *   The check's identity and whether its basis is still current.
   */
  public function latestCheckForSave(int $report, string $capability): ?array {
    $row = $this->database->select('markaspot_agent_check', 'c')
      ->fields('c', ['id', 'root_jurisdiction', 'pending_slot', 'superseded_at', 'reason', 'text_fingerprint'])
      ->condition('nid', $report)->condition('capability', $capability)
      ->orderBy('id', 'DESC')->range(0, 1)->execute()->fetchAssoc();
    return $row === FALSE ? NULL : [
      'id' => (int) $row['id'],
      'city' => (int) $row['root_jurisdiction'],
      'pending' => $row['pending_slot'] !== NULL,
      'superseded' => $row['superseded_at'] !== NULL,
      'reason' => $row['reason'],
      'fingerprint' => $row['text_fingerprint'],
    ];
  }

  /**
   * Returns the latest work instruction version, or zero if none was saved.
   */
  public function latestInstructionVersion(int $city, string $capability, bool $lock = FALSE): int {
    $query = $this->database->select('markaspot_agent_instruction', 'instruction')
      ->fields('instruction', ['version'])->condition('gid', $city)
      ->condition('capability', $capability)->orderBy('version', 'DESC')->range(0, 1);
    if ($lock) {
      $query->forUpdate();
    }
    return (int) $query->execute()->fetchField();
  }

  /**
   * Reads the pending check and optionally verifies its live attempt.
   *
   * @return array{report: int, city: int, capability: string, category: ?int, fingerprint: string, instruction: int}|null
   *   The exact bindings used by the capability tools.
   */
  public function pendingToolCheck(int $check, ?int $attempt = NULL, bool $lock = FALSE): ?array {
    $query = $this->database->select('markaspot_agent_check', 'c');
    if ($attempt !== NULL) {
      $alias = $query->innerJoin('markaspot_agent_attempt', 'a', 'a.check_id = c.id');
      $query->condition("$alias.id", $attempt)->isNull("$alias.ended_at")
        ->condition("$alias.lease_until", $this->time->getCurrentTime(), '>');
    }
    if ($lock) {
      $query->forUpdate();
    }
    $row = $query->fields('c', [
      'nid', 'root_jurisdiction', 'capability', 'seen_category', 'text_fingerprint', 'instruction_version',
    ])
      ->condition('c.id', $check)->condition('c.pending_slot', 1)
      ->condition('c.capability', ProposalStore::CAPABILITIES, 'IN')->execute()->fetchAssoc();
    return $row === FALSE ? NULL : [
      'report' => (int) $row['nid'],
      'city' => (int) $row['root_jurisdiction'],
      'capability' => (string) $row['capability'],
      'category' => isset($row['seen_category']) ? (int) $row['seen_category'] : NULL,
      'fingerprint' => $row['text_fingerprint'],
      'instruction' => (int) $row['instruction_version'],
    ];
  }

  /**
   * Measures the installation's oldest unfinished waiting or deferred check.
   */
  public function oldestWaitingAge(?int $city = NULL): ?int {
    $query = $this->database->select('markaspot_agent_check', 'c')
      ->condition('pending_slot', 1)
      ->condition('state', [CheckState::Waiting->value, CheckState::Deferred->value], 'IN');
    if ($city !== NULL) {
      $query->condition('root_jurisdiction', $city);
    }
    $query->addExpression('MIN(created_at)');
    $oldest = $query->execute()->fetchField();
    return $oldest === NULL || $oldest === FALSE ? NULL : max(0, $this->time->getCurrentTime() - (int) $oldest);
  }

  /**
   * Returns due checks in ID order, skipping checks with an active owner.
   *
   * @param int $after
   *   Exclusive lower check ID cursor.
   * @param int|null $city
   *   Optional root jurisdiction filter.
   * @param list<string>|null $capabilities
   *   Optional capability allowlist.
   *
   * @return array<int, int>
   *   Check IDs keyed by check ID, mapped to the city.
   */
  public function dueChecks(int $after = 0, ?int $city = NULL, ?array $capabilities = NULL): array {
    if ($capabilities === []) {
      return [];
    }
    $query = $this->dueQuery($capabilities)->fields('c', ['id', 'root_jurisdiction'])
      ->condition('c.id', $after, '>')->orderBy('c.id')->range(0, 100);
    if ($city !== NULL) {
      $query->condition('c.root_jurisdiction', $city);
    }
    $rows = $query->execute()->fetchAllKeyed();
    return array_map('intval', $rows);
  }

  /**
   * Rechecks one wake-up against the work list before attempting admission.
   */
  public function dueCity(int $check): ?int {
    return $this->dueCheck($check)['city'] ?? NULL;
  }

  /**
   * Rechecks one wake-up and returns its city and capability.
   *
   * @return array{city: int, capability: string}|null
   *   The due check's city and capability, or NULL if not due.
   */
  public function dueCheck(int $check): ?array {
    $row = $this->dueQuery()->fields('c', ['root_jurisdiction', 'capability'])
      ->condition('c.id', $check)->execute()->fetchAssoc();
    return $row === FALSE ? NULL : [
      'city' => (int) $row['root_jurisdiction'],
      'capability' => (string) $row['capability'],
    ];
  }

  /**
   * Selects only unfinished work that is due and has no owner.
   *
   * @param list<string>|null $capabilities
   *   Optional capability allowlist.
   */
  private function dueQuery(?array $capabilities = NULL): SelectInterface {
    $query = $this->database->select('markaspot_agent_check', 'c');
    $owner = $this->database->select('markaspot_agent_attempt', 'a');
    $owner->addExpression('1');
    $owner->where('a.check_id = c.id')->isNull('a.ended_at');
    return $query->condition('c.capability', $capabilities ?? ProposalStore::CAPABILITIES, 'IN')->condition('c.pending_slot', 1)
      ->condition($query->orConditionGroup()->isNull('c.due_at')
        ->condition('c.due_at', $this->time->getCurrentTime(), '<='))->notExists($owner);
  }

  /**
   * Finds the attempts whose owner can no longer send or write a result.
   *
   * @return array<int, int>
   *   Attempt IDs mapped to check IDs.
   */
  public function expiredAttempts(int $after = 0, ?int $city = NULL): array {
    $attempts = $this->database->select('markaspot_agent_attempt', 'a')
      ->fields('a', ['id', 'check_id'])->isNull('a.ended_at')
      ->condition('a.id', $after, '>')->condition('a.lease_until', $this->time->getCurrentTime(), '<=')
      ->orderBy('a.id')->range(0, 100);
    if ($city !== NULL) {
      $attempts->join('markaspot_agent_check', 'c', 'a.check_id = c.id');
      $attempts->condition('c.root_jurisdiction', $city);
    }
    return array_map('intval', $attempts->execute()->fetchAllKeyed());
  }

  /**
   * Renews a lease before its owner starts another bounded phase of work.
   */
  public function renewAttempt(int $attempt): bool {
    $now = $this->time->getCurrentTime();
    return $this->database->update('markaspot_agent_attempt')
      ->fields(['lease_until' => $now + self::ATTEMPT_LEASE])
      ->condition('id', $attempt)->isNull('ended_at')->condition('lease_until', $now, '>')
      ->execute() === 1;
  }

  /**
   * Bounds database lock waits on the shared connection during a session.
   *
   * @param callable(): T $work
   *   The session and its finalization.
   *
   * @return T
   *   The result of the session.
   *
   * @template T
   */
  public function withBoundedLockWait(callable $work): mixed {
    return AgentLockWait::during($this->database, $work);
  }

  /**
   * Returns the report for settling an attempt, including after supersession.
   */
  public function attemptReport(int $check): ?int {
    $report = $this->database->select('markaspot_agent_check', 'c')->fields('c', ['nid'])
      ->condition('id', $check)->execute()->fetchField();
    return $report === FALSE ? NULL : (int) $report;
  }

  /**
   * Returns a terminal failure still awaiting a guarded result write.
   */
  public function pendingFailure(int $check): ?Cause {
    $query = $this->database->select('markaspot_agent_check', 'c');
    $owner = $this->database->select('markaspot_agent_attempt', 'owner');
    $owner->addExpression('1');
    $owner->where('owner.check_id = c.id')->isNull('owner.ended_at');
    $work = $query->fields('c', ['last_counted_error', 'attempts'])->condition('c.id', $check)
      ->condition('c.pending_slot', 1)->condition('c.attempts', 0, '>')->notExists($owner)
      ->execute()->fetchAssoc();
    if ($work === FALSE) {
      return NULL;
    }
    $error = AttemptError::tryFrom((string) $work['last_counted_error']);
    if ((int) $work['attempts'] >= self::MAX_ATTEMPTS) {
      return AgentErrorClassification::resultCause($error ?? AttemptError::Unexpected) ?? Cause::UnexpectedError;
    }
    return in_array($error, [AttemptError::Unexpected, AttemptError::NoResult, AttemptError::ReportTooLong], TRUE)
      ? AgentErrorClassification::resultCause($error)
      : NULL;
  }

  /**
   * Runs a result decision under the same report lock used for product saves.
   *
   * @param int $report
   *   The report ID read from the check.
   * @param callable(bool): T $write
   *   The fresh validation and write, given whether the locked node exists.
   *
   * @return T
   *   The outcome of the callback.
   *
   * @template T
   */
  public function withReportLock(int $report, callable $write): mixed {
    return UncachedReads::run(fn () => $this->atomic(function () use ($report, $write) {
      return $write($this->lockReport($report));
    }));
  }

  /**
   * Clears model sentences unless their stored text basis can be verified.
   */
  public function clearResultText(int $report, ?string $verifiedFingerprint = NULL): void {
    foreach (['check' => 'result_sentence', 'proposal' => 'reasoning'] as $table => $column) {
      $query = $this->database->update('markaspot_agent_' . $table)->fields([$column => NULL])
        ->condition('nid', $report)->isNotNull($column);
      if ($verifiedFingerprint !== NULL) {
        $query->condition($query->orConditionGroup()
          ->isNull('text_fingerprint')->condition('text_fingerprint', $verifiedFingerprint, '<>'));
      }
      $query->execute();
    }
    if ($verifiedFingerprint === NULL) {
      $this->database->update('markaspot_agent_proposal')
        ->fields(['reasoning' => NULL])
        ->condition('capability', ProposalStore::DUPLICATE_CAPABILITY)
        ->condition('target_nid', $report)
        ->isNotNull('reasoning')
        ->execute();
    }
  }

  /**
   * Erases derived text and account IDs while keeping the report's history.
   */
  public function anonymizeReport(int $report): void {
    $this->withReportLock($report, function () use ($report): void {
      $this->clearResultText($report);
      foreach (['proposal' => 'end_actor_id', 'event' => 'actor_id'] as $table => $column) {
        $this->database->update('markaspot_agent_' . $table)->fields([$column => NULL])
          ->condition('nid', $report)->isNotNull($column)->execute();
      }
    });
  }

  /**
   * Finds archived reports that still have derived text or account IDs.
   *
   * @return list<int>
   *   Matching report IDs in ascending order.
   */
  public function pendingReportErasure(SelectInterface $archived, int $after, ?int $limit): array {
    $sources = [];
    foreach (['check' => ['result_sentence'], 'proposal' => ['reasoning', 'end_actor_id'], 'event' => ['actor_id']] as $table => $columns) {
      $records = $this->database->select('markaspot_agent_' . $table, 'record')->fields('record', ['nid'])
        ->condition('record.nid', $after, '>');
      $hasData = $records->orConditionGroup();
      foreach ($columns as $column) {
        $hasData->isNotNull('record.' . $column);
      }
      $sources[] = $records->condition($hasData);
    }
    $targetProposals = $this->database->select('markaspot_agent_proposal', 'record')
      ->condition('record.capability', ProposalStore::DUPLICATE_CAPABILITY)
      ->condition('record.target_nid', $after, '>')
      ->isNotNull('record.reasoning');
    $targetProposals->addField('record', 'target_nid', 'nid');
    $sources[] = $targetProposals;
    $pending = array_shift($sources);
    foreach ($sources as $source) {
      $pending->union($source);
    }
    $query = $this->database->select($pending, 'pending')->fields('pending', ['nid'])
      ->condition('pending.nid', $archived, 'IN')->orderBy('pending.nid');
    if ($limit !== NULL) {
      $query->range(0, $limit);
    }
    return array_map('intval', $query->execute()->fetchCol());
  }

  /**
   * Removes an account reference everywhere it is stored by the agent.
   */
  public function eraseAccount(int $account): void {
    $this->atomic(function () use ($account): void {
      foreach ([
        'install' => 'entered_uid',
        'city' => 'stop_uid',
        'instruction' => 'uid',
        'proposal' => 'end_actor_id',
        'event' => 'actor_id',
      ] as $table => $column) {
        $this->database->update('markaspot_agent_' . $table)->fields([$column => NULL])
          ->condition($column, $account)->execute();
      }
    });
  }

  /**
   * Reuses the same unfinished input or atomically supersedes and replaces it.
   *
   * @param \Drupal\markaspot_agent\Record\CheckInput $input
   *   The new check with the report offices after the triggering save.
   * @param \Drupal\markaspot_agent\Enum\SystemPath $path
   *   The system path detecting the changed input.
   * @param list<int> $officesBefore
   *   The report offices before the triggering save.
   */
  public function createOrReplaceCheck(CheckInput $input, SystemPath $path, array $officesBefore): int {
    return $this->atomic(function () use ($input, $path, $officesBefore): int {
      $current = $this->database->select('markaspot_agent_check', 'agent_check')->fields('agent_check')
        ->condition('nid', $input->report)->condition('capability', $input->capability)
        ->condition('pending_slot', 1)->forUpdate()->execute()->fetchAssoc();
      if ($current !== FALSE) {
        $category = isset($current['seen_category']) ? (int) $current['seen_category'] : NULL;
        $textChanged = $current['text_fingerprint'] !== $input->textFingerprint;
        if (!$textChanged && $category === $input->category) {
          return (int) $current['id'];
        }
        $cause = $category !== $input->category ? Cause::CategoryChanged : Cause::TextChanged;
        if (!$this->writeSupersession($current, $cause, new EventActor(ActorKind::System, path: $path), $officesBefore, $input->revision, $input->offices)) {
          throw new \LogicException('The unfinished check changed during replacement.');
        }
      }
      return $this->createCheck($input);
    });
  }

  /**
   * Changes the scheduling state of an unfinished check.
   */
  public function setCheckProgress(int $check, CheckState $state, ?int $dueAt = NULL, ?Cause $reason = NULL): bool {
    $valid = match ($state) {
      CheckState::Waiting, CheckState::Working => $dueAt === NULL && $reason === NULL,
      CheckState::Deferred => $dueAt > 0 && in_array($reason, [Cause::Retry, Cause::DailyLimit], TRUE),
      default => FALSE,
    };
    if (!$valid) {
      throw new \InvalidArgumentException('Invalid check progress.');
    }
    return $this->database->update('markaspot_agent_check')->fields([
      'state' => $state->value,
      'due_at' => $dueAt,
      'defer_code' => $reason?->value,
    ])->condition('id', $check)->condition('pending_slot', 1)->execute() === 1;
  }

  /**
   * Binds an unversioned check or supersedes one with a different prompt.
   */
  public function bindPromptVersion(int $check, string $capability, string $version): bool {
    return $this->atomic(function () use ($check, $capability, $version): bool {
      $row = $this->database->select('markaspot_agent_check', 'c')->fields('c')
        ->condition('id', $check)->condition('capability', $capability)->condition('pending_slot', 1)
        ->forUpdate()->execute()->fetchAssoc();
      if ($row === FALSE) {
        return FALSE;
      }
      if ($row['prompt_version'] === $version) {
        return TRUE;
      }
      if ((isset($row['due_at']) && (int) $row['due_at'] > $this->time->getCurrentTime()) || $this->hasActiveAttempt($check)) {
        return FALSE;
      }
      if ($row['prompt_version'] === AgentLoopRegistry::UNBOUND_PROMPT) {
        return $this->database->update('markaspot_agent_check')->fields(['prompt_version' => $version])
          ->condition('id', $check)->execute() === 1;
      }
      $this->writeSupersession(
        $row, Cause::PromptVersionChanged, new EventActor(ActorKind::System, path: SystemPath::QueueWorker),
        json_decode($row['offices'], TRUE, flags: JSON_THROW_ON_ERROR), NULL, NULL,
      );
      return FALSE;
    });
  }

  /**
   * Records the freshly selected model on the unfinished check.
   */
  public function recordRequestModel(int $check, ModelIdentity $model): void {
    $this->database->update('markaspot_agent_check')->fields($model->fields())
      ->condition('id', $check)->condition('pending_slot', 1)->execute();
  }

  /**
   * Stores one terminal result and its event. True means this write won.
   *
   * @param int $check
   *   The check receiving the result.
   * @param \Drupal\markaspot_agent\Enum\CheckState $result
   *   The terminal result.
   * @param list<int> $offices
   *   The report offices at result time, in field order.
   * @param \Drupal\markaspot_agent\Enum\Cause|null $reason
   *   The result cause, where applicable.
   * @param string|null $sentence
   *   The result sentence kept on the check only.
   */
  public function recordCheckResult(int $check, CheckState $result, array $offices, ?Cause $reason = NULL, ?string $sentence = NULL): bool {
    if ($result === CheckState::ProposalOpen || !$result->allowsReason($reason)
      || ($sentence !== NULL && !in_array($result, [CheckState::Matches, CheckState::NoTarget], TRUE))) {
      throw new \InvalidArgumentException('Invalid check result.');
    }
    return $this->atomic(function () use ($check, $result, $offices, $reason, $sentence): bool {
      $time = $this->time->getCurrentTime();
      if (!$this->writeResult($check, $result, $time, $reason, $sentence)) {
        return FALSE;
      }
      $this->writeCheckEvent($this->loadRow('markaspot_agent_check', $check), EventKind::from($result->value), $time, $reason, officesBefore: $offices);
      return TRUE;
    });
  }

  /**
   * Adds supersession once without overwriting an existing result.
   *
   * @param int $check
   *   The check to supersede.
   * @param \Drupal\markaspot_agent\Enum\Cause $cause
   *   The reason its input is stale.
   * @param \Drupal\markaspot_agent\Enum\SystemPath $path
   *   The execution path that detected the change.
   * @param list<int> $officesBefore
   *   The report offices immediately before the event.
   * @param int|null $revision
   *   The revision of the save that caused supersession, when known.
   * @param list<int>|null $officesAfter
   *   Offices after a save, if one triggered supersession.
   */
  public function supersedeCheck(int $check, Cause $cause, SystemPath $path, array $officesBefore, ?int $revision = NULL, ?array $officesAfter = NULL): bool {
    if (!$cause->supersedesCheck() || $cause === Cause::OperatorDisabled) {
      throw new \InvalidArgumentException('Invalid supersession cause.');
    }
    return $this->atomic(function () use ($check, $cause, $path, $officesBefore, $revision, $officesAfter): bool {
      $row = $this->loadRow('markaspot_agent_check', $check, lock: TRUE);
      return $this->writeSupersession($row, $cause, new EventActor(ActorKind::System, path: $path), $officesBefore, $revision, $officesAfter);
    });
  }

  /**
   * Commits a counted attempt before the caller can send the first request.
   */
  public function beginAttempt(int $check): ?int {
    if ($this->database->inTransaction() && !$this->timing?->contains($this->database)) {
      throw new \LogicException('An attempt must commit before sending requests.');
    }
    return $this->atomic(function () use ($check): ?int {
      $city = $this->database->select('markaspot_agent_check', 'c')->fields('c', ['root_jurisdiction'])
        ->condition('id', $check)->execute()->fetchField();
      if ($city === FALSE) {
        return NULL;
      }
      $this->database->select('markaspot_agent_city', 'city')->fields('city', ['gid'])
        ->condition('gid', $city)->forUpdate()->execute()->fetchField();
      $row = $this->database->select('markaspot_agent_check', 'c')->fields('c')
        ->condition('id', $check)->condition('pending_slot', 1)->forUpdate()->execute()->fetchAssoc();
      $now = $this->time->getCurrentTime();
      if ($row === FALSE || (isset($row['due_at']) && (int) $row['due_at'] > $now)) {
        return NULL;
      }
      if ($this->hasActiveAttempt($check)) {
        return NULL;
      }
      $fields = ['state' => CheckState::Working->value, 'defer_code' => NULL, 'due_at' => NULL];
      if (!(bool) $row['instruction_bound']) {
        $fields += [
          'instruction_version' => $this->latestInstructionVersion((int) $row['root_jurisdiction'], $row['capability'], lock: TRUE),
          'instruction_bound' => 1,
        ];
      }
      $reserved = $this->database->update('markaspot_agent_check')
        ->fields($fields)
        ->expression('attempts', 'attempts + 1')
        ->condition('id', $check)->condition('pending_slot', 1)->condition('attempts', self::MAX_ATTEMPTS, '<')->execute();
      if ($reserved !== 1) {
        return NULL;
      }
      return (int) $this->database->insert('markaspot_agent_attempt')->fields([
        'check_id' => $check,
        'started_at' => $now,
        'lease_until' => $now + self::ATTEMPT_LEASE,
        'counted' => 1,
      ])->execute();
    });
  }

  /**
   * Tests ownership while the caller holds the check row lock.
   */
  private function hasActiveAttempt(int $check): bool {
    return $this->database->select('markaspot_agent_attempt', 'a')->fields('a', ['id'])
      ->condition('check_id', $check)->isNull('ended_at')->range(0, 1)->forUpdate()->execute()->fetchField() !== FALSE;
  }

  /**
   * Charges one request and its full timeout before admitting transport.
   *
   * The check lock serializes the grant with recovery and the next attempt.
   * No result or report transaction can remain open after this method.
   *
   * @return array{grant: int, remaining: int, reserved_at: float}
   *   The charged timeout and remaining time at the point of reservation.
   */
  public function reserveRequest(int $check, int $attempt, ModelIdentity $model, ?float $startedAt, float $timeout): array {
    return $this->atomic(function () use ($check, $attempt, $model, $startedAt, $timeout): array {
      $binding = $this->pendingToolCheck($check, $attempt, lock: TRUE);
      if ($binding === NULL) {
        throw new AgentRequestException(AttemptError::CheckUnavailable);
      }
      $current = $this->loadRow('markaspot_agent_attempt', $attempt);
      [$usedRequests, $usedMs] = $this->usedRequestAllowance($check, $attempt);
      $now = $this->time->getCurrentTime();
      if ((int) $current['lease_until'] <= $now) {
        throw new AgentRequestException(AttemptError::CheckUnavailable);
      }
      $reservedAt = $this->time->getCurrentMicroTime();
      $elapsedMs = max(self::elapsedMs($startedAt ?? (float) $current['started_at'], $reservedAt), (int) $current['request_ms']);
      $remaining = self::MAX_REQUEST_MS - $usedMs - $elapsedMs;
      $grant = min((int) floor($timeout * 1_000), $remaining);
      if ($grant <= 0 || $usedRequests + (int) $current['request_count'] >= self::MAX_REQUESTS) {
        throw new AgentRequestException(AttemptError::NoResult);
      }
      $this->database->update('markaspot_agent_attempt')
        ->fields([
          'request_ms' => $elapsedMs + $grant,
          'lease_until' => $now + self::ATTEMPT_LEASE,
        ])
        ->expression('request_count', 'request_count + 1')->condition('id', $attempt)->execute();
      $this->recordRequestModel($check, $model);
      return ['grant' => $grant, 'remaining' => $remaining, 'reserved_at' => $reservedAt];
    });
  }

  /**
   * Checks the remaining report request allowance across all attempts.
   */
  public function hasRequestAllowance(int $check): bool {
    [$requests, $usedMs] = $this->usedRequestAllowance($check);
    return $requests < self::MAX_REQUESTS && $usedMs < self::MAX_REQUEST_MS;
  }

  /**
   * Checks the same cumulative time budget used for request admission.
   */
  public function deadlineReached(int $check, int $attempt, ?float $startedAt): bool {
    [, $usedMs] = $this->usedRequestAllowance($check, $attempt);
    $current = $this->loadRow('markaspot_agent_attempt', $attempt);
    $elapsedMs = self::elapsedMs($startedAt ?? (float) $current['started_at'], $this->time->getCurrentMicroTime());
    return $usedMs + max($elapsedMs, (int) $current['request_ms']) >= self::MAX_REQUEST_MS;
  }

  /**
   * Rounds elapsed time up to avoid giving back a fraction already used.
   */
  public static function elapsedMs(?float $start, float $end): int {
    return $start === NULL ? 0 : max(0, (int) ceil(($end - $start) * 1_000));
  }

  /**
   * Persists final validation time independently of the transport grant.
   */
  public function chargeRequestValidation(int $attempt, int $elapsedMs, int $unusedGrant): void {
    $now = $this->time->getCurrentTime();
    $updated = $this->database->update('markaspot_agent_attempt')
      ->fields(['lease_until' => $now + self::ATTEMPT_LEASE])
      ->expression('request_ms', 'request_ms + :elapsed - :unused', [
        ':elapsed' => $elapsedMs,
        ':unused' => $unusedGrant,
      ])
      ->condition('id', $attempt)->isNull('ended_at')->condition('lease_until', $now, '>')->execute();
    if ($updated !== 1) {
      throw new AgentRequestException(AttemptError::CheckUnavailable);
    }
  }

  /**
   * Sums the allowance consumed by the check, including released attempts.
   *
   * @return array{int, int}
   *   The request count and millisecond total.
   */
  private function usedRequestAllowance(int $check, ?int $exceptAttempt = NULL): array {
    $query = $this->database->select('markaspot_agent_check', 'c')->condition('c.id', $check);
    $join = 'a.check_id = c.id';
    if ($exceptAttempt !== NULL) {
      $join .= ' AND a.id <> :except_attempt';
    }
    $query->leftJoin('markaspot_agent_attempt', 'a', $join, $exceptAttempt === NULL ? [] : [':except_attempt' => $exceptAttempt]);
    $query->addExpression('c.expired_request_count + COALESCE(SUM(a.request_count), 0)', 'requests');
    $query->addExpression('c.expired_request_ms + COALESCE(SUM(a.request_ms), 0)', 'used_ms');
    $query->groupBy('c.id')->groupBy('c.expired_request_count')->groupBy('c.expired_request_ms');
    $used = $query->execute()->fetchAssoc() ?: [];
    return [(int) ($used['requests'] ?? 0), (int) ($used['used_ms'] ?? 0)];
  }

  /**
   * Returns unused timeout after transport or the whole grant before send.
   */
  public function settleRequest(int $attempt, int $grant, int $elapsedMs, bool $sent): void {
    $unused = $grant - ($sent ? min($grant, $elapsedMs) : 0);
    $now = $this->time->getCurrentTime();
    $query = $this->database->update('markaspot_agent_attempt')
      ->fields(['lease_until' => $now + self::ATTEMPT_LEASE])
      ->expression('request_ms', 'request_ms - :unused', [':unused' => $unused])
      ->condition('id', $attempt)->isNull('ended_at')
      ->condition('lease_until', $now, '>');
    if (!$sent) {
      $query->expression('request_count', 'request_count - 1');
    }
    $query->execute();
  }

  /**
   * Logs the numeric bound of a prepared request on an unfinished attempt.
   */
  public function recordRequestBound(int $attempt, int $bound): void {
    $this->atomic(function () use ($attempt, $bound): void {
      if ($this->loadRow('markaspot_agent_attempt', $attempt, lock: TRUE)['ended_at'] === NULL) {
        $this->database->insert('markaspot_agent_request')->fields([
          'attempt_id' => $attempt,
          'bound_bytes' => $bound,
        ])->execute();
      }
    });
  }

  /**
   * Ends the city's unfinished checks and open proposals during disablement.
   */
  public function closeDisabledCityWork(int $city): void {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('City disablement requires a transaction.');
    }
    // Close checks first. A proposal writer must finish its check before it
    // can insert a proposal, so it either wins first or the check is closed.
    $checks = $this->database->select('markaspot_agent_check', 'c')->fields('c')
      ->condition('root_jurisdiction', $city)->condition('pending_slot', 1)
      ->orderBy('id')->forUpdate()->execute()->fetchAll(FetchAs::Associative);
    $actor = new EventActor(ActorKind::Operator);
    foreach ($checks as $row) {
      $this->writeSupersession(
        $row, Cause::OperatorDisabled, $actor,
        $this->currentOffices((int) $row['nid']), NULL, NULL,
      );
    }

    $proposals = $this->database->select('markaspot_agent_proposal', 'p')->fields('p', ['id', 'nid'])
      ->condition('root_jurisdiction', $city)->condition('open_slot', 1)->orderBy('id')
      ->forUpdate()->execute()->fetchAllKeyed();
    foreach ($proposals as $proposal => $report) {
      $this->decideProposal(
        (int) $proposal, ProposalEnd::Withdrawn, $actor,
        $this->currentOffices((int) $report), Cause::OperatorDisabled,
      );
    }
  }

  /**
   * Reads the current office IDs for an operator event.
   *
   * @return list<int>
   *   The report offices in field order.
   */
  private function currentOffices(int $report): array {
    // Disablement holds the city lock. Use a non-locking field read so it
    // never waits on the report row or an entity cache row held by a save.
    if (!$this->database->schema()->tableExists('node__field_organisation')) {
      return [];
    }
    $query = $this->database->select('node__field_organisation', 'office');
    $query->innerJoin('node_field_data', 'report', '%alias.nid = office.entity_id AND %alias.langcode = office.langcode AND %alias.default_langcode = 1');
    $ids = $query->fields('office', ['field_organisation_target_id'])
      ->condition('office.entity_id', $report)->condition('office.deleted', 0)
      ->orderBy('office.delta')->execute()->fetchCol();
    return array_map('intval', $ids);
  }

  /**
   * Removes agent records in the report delete transaction, without events.
   */
  public function deleteReport(int $report): void {
    $checks = $this->database->select('markaspot_agent_check', 'c')->fields('c', ['id'])
      ->condition('nid', $report)->orderBy('id')->forUpdate()->execute()->fetchCol();
    if ($checks !== []) {
      $attempts = $this->database->select('markaspot_agent_attempt', 'a')->fields('a', ['id'])
        ->condition('check_id', $checks, 'IN')->orderBy('id')->forUpdate()->execute()->fetchCol();
      $this->deleteAttempts($attempts);
    }
    $duplicateTargetProposals = $this->database->select('markaspot_agent_proposal', 'p')
      ->fields('p', ['id', 'open_slot'])
      ->condition('p.capability', ProposalStore::DUPLICATE_CAPABILITY)
      ->condition('p.target_nid', $report)
      ->orderBy('p.id')
      ->forUpdate()
      ->execute()
      ->fetchAll(FetchAs::Associative);
    if ($duplicateTargetProposals !== []) {
      $proposalIds = array_map(static fn (array $row): int => (int) $row['id'], $duplicateTargetProposals);
      $openIds = array_values(array_map(
        static fn (array $row): int => (int) $row['id'],
        array_filter($duplicateTargetProposals, static fn (array $row): bool => $row['open_slot'] !== NULL),
      ));
      $this->database->delete('markaspot_agent_decision_block')
        ->condition('proposal_id', $proposalIds, 'IN')
        ->execute();
      if ($openIds !== []) {
        $this->database->update('markaspot_agent_proposal')
          ->fields([
            'open_slot' => NULL,
            'ended_at' => $this->time->getCurrentTime(),
            'end_kind' => ProposalEnd::Withdrawn->value,
            'end_cause' => Cause::TargetUnavailable->value,
            'end_actor' => ActorKind::System->value,
            'field_line_revision' => NULL,
            'reasoning' => NULL,
            'target_nid' => NULL,
            'target_report_number' => NULL,
          ])
          ->condition('id', $openIds, 'IN')
          ->execute();
      }
      $endedIds = array_values(array_diff($proposalIds, $openIds));
      if ($endedIds !== []) {
        $this->database->update('markaspot_agent_proposal')
          ->fields([
            'reasoning' => NULL,
            'target_nid' => NULL,
            'target_report_number' => NULL,
          ])
          ->condition('id', $endedIds, 'IN')
          ->execute();
      }
    }
    $this->database->update('markaspot_agent_event')
      ->fields([
        'category_after' => NULL,
        'value_after_name' => NULL,
      ])
      ->condition('capability', ProposalStore::DUPLICATE_CAPABILITY)
      ->condition('category_after', $report)
      ->execute();
    foreach (['check', 'proposal', 'decision_block', 'event'] as $table) {
      $this->database->delete('markaspot_agent_' . $table)->condition('nid', $report)->execute();
    }
  }

  /**
   * Finds a batch of missing reports with retained agent data.
   *
   * @return list<int>
   *   The missing report IDs.
   */
  public function orphanedReports(): array {
    $reports = [];
    $sources = [
      ['table' => 'markaspot_agent_check', 'field' => 'nid', 'duplicate_only' => FALSE],
      ['table' => 'markaspot_agent_proposal', 'field' => 'nid', 'duplicate_only' => FALSE],
      ['table' => 'markaspot_agent_proposal', 'field' => 'target_nid', 'duplicate_only' => TRUE],
      ['table' => 'markaspot_agent_decision_block', 'field' => 'nid', 'duplicate_only' => FALSE],
      ['table' => 'markaspot_agent_event', 'field' => 'nid', 'duplicate_only' => FALSE],
      ['table' => 'markaspot_agent_event', 'field' => 'category_after', 'duplicate_only' => TRUE],
      ['table' => 'key_value', 'field' => 'name', 'duplicate_only' => FALSE],
    ];
    foreach ($sources as $source) {
      $table = $source['table'];
      $field = $source['field'];
      $query = $this->database->select($table, 'r');
      $join = 'r.' . $field;
      if ($source['duplicate_only']) {
        $query->condition('r.capability', ProposalStore::DUPLICATE_CAPABILITY);
      }
      if ($table === 'key_value') {
        // Drupal creates this table on the first write.
        if (!$this->database->schema()->tableExists($table)) {
          break;
        }
        $join = 'CAST(r.name AS DECIMAL(20, 0))';
        $query->condition('r.collection', AgentCheckSave::PUBLICATION_COLLECTION);
      }
      $query->leftJoin('node', 'n', "n.nid = $join");
      $query->fields('r', [$field])->isNull('n.nid')->isNotNull('r.' . $field);
      if ($reports !== []) {
        $query->condition('r.' . $field, $reports, 'NOT IN');
      }
      $ids = $query->distinct()->orderBy('r.' . $field)
        ->range(0, self::ORPHAN_REPORT_BATCH_SIZE - count($reports))->execute()->fetchCol();
      $reports = array_merge($reports, array_map('intval', $ids));
      if (count($reports) === self::ORPHAN_REPORT_BATCH_SIZE) {
        break;
      }
    }
    return $reports;
  }

  /**
   * Returns the local calendar boundary for retained working records.
   */
  public static function retentionCutoff(ConfigFactoryInterface $config, int $now): \DateTimeImmutable {
    return AgentBudget::localTime($config, $now)->setTime(0, 0)->modify('-90 days');
  }

  /**
   * Expires working records and events before the local calendar cutoff.
   */
  public function expireRecords(int $cutoff): void {
    $events = $this->database->select('markaspot_agent_event', 'e')->fields('e', ['id'])
      ->condition('recorded_at', $cutoff, '<')->orderBy('recorded_at')->orderBy('id')
      ->range(0, self::RETENTION_BATCH_SIZE)->execute()->fetchCol();
    if ($events !== []) {
      $this->database->delete('markaspot_agent_event')->condition('id', $events, 'IN')->execute();
    }

    $expired = $this->database->select('markaspot_agent_attempt', 'a')->fields('a', ['id', 'check_id'])
      ->condition('started_at', $cutoff, '<')->isNotNull('ended_at')->orderBy('started_at')->orderBy('id')
      ->range(0, self::RETENTION_BATCH_SIZE)->execute()->fetchAllKeyed();
    $byCheck = [];
    foreach ($expired as $attempt => $check) {
      $byCheck[$check][] = $attempt;
    }
    foreach ($byCheck as $check => $attempts) {
      $this->expireAttempts((int) $check, $attempts, $cutoff);
    }

    // Keep a check while a retained attempt still needs its report binding.
    $attempts = $this->database->select('markaspot_agent_attempt', 'a')->fields('a', ['check_id']);
    $checks = $this->database->select('markaspot_agent_check', 'c')->fields('c', ['id'])->isNull('pending_slot')
      ->condition('finished_at', $cutoff, '<')->condition('id', $attempts, 'NOT IN')
      ->orderBy('finished_at')->orderBy('id')->range(0, self::RETENTION_BATCH_SIZE)->execute()->fetchCol();
    if ($checks !== []) {
      $this->database->delete('markaspot_agent_check')->condition('id', $checks, 'IN')
        ->condition('id', $attempts, 'NOT IN')->execute();
    }
  }

  /**
   * Expires attempt logs without restoring a pending check's used allowance.
   *
   * @param int $check
   *   The check ID.
   * @param list<int|string> $ids
   *   The selected attempt IDs for this check.
   * @param int $cutoff
   *   The local calendar cutoff timestamp.
   */
  private function expireAttempts(int $check, array $ids, int $cutoff): void {
    $this->atomic(function () use ($check, $ids, $cutoff): void {
      $row = $this->database->select('markaspot_agent_check', 'c')->fields('c', ['pending_slot'])
        ->condition('id', $check)->forUpdate()->execute()->fetchAssoc();
      if ($row === FALSE) {
        return;
      }
      $attempts = $this->database->select('markaspot_agent_attempt', 'a')
        ->fields('a', ['id', 'request_count', 'request_ms'])->condition('check_id', $check)->condition('id', $ids, 'IN')
        ->condition('started_at', $cutoff, '<')->isNotNull('ended_at')
        ->orderBy('id')->forUpdate()->execute()->fetchAll(FetchAs::Associative);
      if ($attempts !== [] && $row['pending_slot'] !== NULL) {
        $this->database->update('markaspot_agent_check')->condition('id', $check)
          ->expression('expired_request_count', 'expired_request_count + :requests', [':requests' => array_sum(array_column($attempts, 'request_count'))])
          ->expression('expired_request_ms', 'expired_request_ms + :duration', [':duration' => array_sum(array_column($attempts, 'request_ms'))])->execute();
      }
      $this->deleteAttempts(array_column($attempts, 'id'));
    });
  }

  /**
   * Removes locked attempts and their request and tool-call records.
   *
   * @param list<int|string> $attempts
   *   The attempt IDs returned by the database.
   */
  private function deleteAttempts(array $attempts): void {
    if ($attempts === []) {
      return;
    }
    foreach (['request', 'tool_call'] as $table) {
      $this->database->delete('markaspot_agent_' . $table)->condition('attempt_id', $attempts, 'IN')->execute();
    }
    $this->database->delete('markaspot_agent_attempt')->condition('id', $attempts, 'IN')->execute();
  }

  /**
   * Stores an attempt's counts or records a crash as aborted and counted.
   */
  public function finishAttempt(
    int $attempt,
    int $requests,
    ?int $usage,
    ?int $durationMs,
    ?AttemptError $error = NULL,
    ?int $retryAt = NULL,
    bool $recover = FALSE,
    bool $releaseSlot = FALSE,
  ): bool {
    if ($requests < 0 || ($usage !== NULL && $usage < 0) || ($durationMs !== NULL && $durationMs < 0)) {
      throw new \InvalidArgumentException('Invalid attempt metrics.');
    }
    return $this->atomic(function () use ($attempt, $requests, $usage, $durationMs, $error, $retryAt, $recover, $releaseSlot): bool {
      $check = $this->database->select('markaspot_agent_attempt', 'a')->fields('a', ['check_id'])
        ->condition('id', $attempt)->execute()->fetchField();
      if ($check === FALSE) {
        return FALSE;
      }
      $check = (int) $check;
      $row = $this->loadRow('markaspot_agent_check', $check, lock: TRUE);
      $work = $this->loadRow('markaspot_agent_attempt', $attempt, lock: TRUE);
      $now = $this->time->getCurrentTime();
      if ($work['ended_at'] !== NULL || $recover !== ((int) $work['lease_until'] <= $now)) {
        return FALSE;
      }
      $released = $releaseSlot || ($error?->releasesSlot() ?? FALSE);
      $ended = $this->database->update('markaspot_agent_attempt')->fields([
        'ended_at' => $now,
        'counted' => (int) !$released,
        'request_count' => max($requests, (int) $work['request_count']),
        'request_ms' => max($durationMs ?? 0, (int) $work['request_ms']),
        'usage' => $usage,
        'duration_ms' => $durationMs,
        'error_code' => $error?->value,
      ])->condition('id', $attempt)->isNull('ended_at')->execute();
      if ($ended !== 1) {
        return FALSE;
      }
      if ($released) {
        $updated = $this->database->update('markaspot_agent_check')->expression('attempts', 'attempts - 1')
          ->condition('id', $check)->condition('attempts', 0, '>')->execute();
        if ($updated !== 1) {
          throw new \LogicException('Attempt counter is unavailable.');
        }
      }
      elseif ($row['pending_slot'] !== NULL) {
        $this->database->update('markaspot_agent_check')->fields(['last_counted_error' => $error?->value])
          ->condition('id', $check)->execute();
      }
      if ($error === AttemptError::DailyLimit && $retryAt !== NULL) {
        $this->setCheckProgress($check, CheckState::Deferred, $retryAt, Cause::DailyLimit);
      }
      elseif (!$released && $error?->isTransient() && (int) $row['attempts'] < self::MAX_ATTEMPTS && $retryAt !== NULL) {
        $this->setCheckProgress($check, CheckState::Deferred, $retryAt, Cause::Retry);
      }
      elseif ($error !== AttemptError::DailyLimit) {
        $this->setCheckProgress($check, CheckState::Waiting);
      }
      return TRUE;
    });
  }

  /**
   * Logs the validated tool identity and outcome for an unfinished attempt.
   */
  public function recordToolCall(int $attempt, ToolName $tool, ?ToolRefusal $refusal = NULL): int {
    if (($tool === ToolName::Unknown) !== ($refusal === ToolRefusal::UnknownTool)) {
      throw new \InvalidArgumentException('Invalid tool call outcome.');
    }
    return $this->atomic(function () use ($attempt, $tool, $refusal): int {
      if ($this->loadRow('markaspot_agent_attempt', $attempt, lock: TRUE)['ended_at'] !== NULL) {
        throw new \LogicException('The attempt has already ended.');
      }
      return (int) $this->database->insert('markaspot_agent_tool_call')->fields([
        'attempt_id' => $attempt,
        'tool' => $tool->value,
        'valid' => (int) ($refusal === NULL),
        'refusal_code' => $refusal?->value,
      ])->execute();
    });
  }

  /**
   * Records guard refusals together after the rejected operations unwind.
   *
   * @param int $attempt
   *   The still-open attempt that held the guard.
   * @param list<\Drupal\markaspot_agent\Enum\ToolName> $tools
   *   One tool name per refusal, or Unknown outside a tool call.
   */
  public function recordRunLockRefusals(int $attempt, array $tools): void {
    if ($this->database->inTransaction() && !$this->timing?->contains($this->database)) {
      throw new \LogicException('Run lock refusals must be written outside the operation transaction.');
    }
    if ($tools === []) {
      return;
    }
    $this->atomic(function () use ($attempt, $tools): void {
      if ($this->loadRow('markaspot_agent_attempt', $attempt, lock: TRUE)['ended_at'] !== NULL) {
        throw new \LogicException('The attempt has already ended.');
      }
      $insert = $this->database->insert('markaspot_agent_tool_call')
        ->fields(['attempt_id', 'tool', 'valid', 'refusal_code']);
      foreach ($tools as $tool) {
        $insert->values([$attempt, $tool->value, 0, ToolRefusal::RunLock->value]);
      }
      $insert->execute();
    });
  }

  /**
   * Atomically opens one proposal and records the check result and event.
   *
   * Source and target are product snapshots and reasoning is already masked.
   * A finished check or blocked target returns NULL. An occupied proposal
   * slot rejects the write.
   *
   * @param int $check
   *   The check that produced the proposal.
   * @param \Drupal\markaspot_agent\Record\ValueSnapshot|null $source
   *   The category the check evaluated, when present.
   * @param \Drupal\markaspot_agent\Record\ValueSnapshot $target
   *   The proposed category.
   * @param list<int> $offices
   *   The report offices at result time, in field order.
   * @param string|null $reasoning
   *   The masked proposal reasoning.
   * @param int|null $distanceMeters
   *   Optional rounded distance in meters for duplicate proposals.
   */
  public function openProposal(int $check, ?ValueSnapshot $source, ValueSnapshot $target, array $offices, ?string $reasoning = NULL, ?int $distanceMeters = NULL): ?int {
    if ($target->id <= 0 || ($reasoning !== NULL && mb_strlen($reasoning) > 200)) {
      throw new \InvalidArgumentException('Invalid proposal snapshot.');
    }
    return $this->atomic(function () use ($check, $source, $target, $offices, $reasoning, $distanceMeters): ?int {
      $row = $this->loadRow('markaspot_agent_check', $check);
      $isDuplicate = $row['capability'] === ProposalStore::DUPLICATE_CAPABILITY;
      if ((!$isDuplicate && $source?->id === $target->id) || ($isDuplicate && $target->id === (int) $row['nid'])) {
        throw new \InvalidArgumentException('Invalid proposal snapshot.');
      }
      $this->lockReport((int) $row['nid']);
      $row = $this->loadRow('markaspot_agent_check', $check, lock: TRUE);
      if ($this->proposals->isTargetBlocked((int) $row['nid'], $target->id, $row['capability'], lock: TRUE)) {
        return NULL;
      }
      $time = $this->time->getCurrentTime();
      if (!$this->writeResult($check, CheckState::ProposalOpen, $time)) {
        return NULL;
      }
      if (!$isDuplicate && $source?->id !== (isset($row['seen_category']) ? (int) $row['seen_category'] : NULL)) {
        throw new \InvalidArgumentException('The source category differs from the check input.');
      }
      $fields = [
        'nid' => $row['nid'],
        'root_jurisdiction' => $row['root_jurisdiction'],
        'capability' => $row['capability'],
        'check_id' => $check,
        'report_number' => $row['report_number'],
        'source_category' => $isDuplicate ? (isset($row['seen_category']) ? (int) $row['seen_category'] : NULL) : $source?->id,
        'source_category_name' => $isDuplicate ? $row['seen_category_name'] : $source?->name,
        'source_revision' => $row['seen_revision'],
        'text_fingerprint' => $row['text_fingerprint'],
        'offices' => $row['offices'],
        'proposed_category' => $isDuplicate ? NULL : $target->id,
        'proposed_category_name' => $isDuplicate ? NULL : $target->name,
        'target_nid' => $isDuplicate ? $target->id : NULL,
        'target_report_number' => $isDuplicate ? ltrim($target->name, '#') : NULL,
        'distance_meters' => $isDuplicate ? $distanceMeters : NULL,
        'reasoning' => $reasoning,
        'created_at' => $time,
      ];
      $proposal = (int) $this->database->insert('markaspot_agent_proposal')->fields($fields + $this->model($row)->fields())->execute();
      $this->proposals->hideFieldLines((int) $row['nid'], $row['capability']);
      $eventBefore = $isDuplicate ? NULL : $source;
      $eventAfter = $isDuplicate ? new ValueSnapshot($target->id, '#' . ltrim($target->name, '#')) : $target;
      $this->writeCheckEvent($row, EventKind::Proposed, $time, proposal: $proposal, before: $eventBefore, after: $eventAfter, officesBefore: $offices);
      return $proposal;
    });
  }

  /**
   * Commits one decision together with its event and permanent blocks.
   *
   * @param int $proposal
   *   The proposal to end.
   * @param \Drupal\markaspot_agent\Enum\ProposalEnd $end
   *   The decision outcome.
   * @param \Drupal\markaspot_agent\Record\EventActor $actor
   *   The actor and affiliation at decision time.
   * @param list<int>|null $officesBefore
   *   The offices before the decision, or NULL if unavailable in recovery.
   * @param \Drupal\markaspot_agent\Enum\Cause|null $cause
   *   The fixed cause for an obsolete or withdrawn proposal.
   * @param \Drupal\markaspot_agent\Record\ValueSnapshot|null $after
   *   The final category on a category change, or another changed value.
   * @param int|null $revision
   *   The revision of the save that caused the decision, when known.
   * @param list<int>|null $officesAfter
   *   The stored offices after a save, if applicable.
   * @param \Drupal\markaspot_agent\Record\ValueSnapshot|null $before
   *   The old value at decision time, when a value changed.
   * @param RejectionBasis|null $rejection
   *   The report basis verified under lock at rejection.
   * @param int|null $lineRevision
   *   The default revision verified for the field line, when available.
   */
  public function decideProposal(
    int $proposal,
    ProposalEnd $end,
    EventActor $actor,
    ?array $officesBefore,
    ?Cause $cause = NULL,
    ?ValueSnapshot $after = NULL,
    ?int $revision = NULL,
    ?array $officesAfter = NULL,
    ?ValueSnapshot $before = NULL,
    ?array $rejection = NULL,
    ?int $lineRevision = NULL,
  ): bool {
    return $this->atomic(function () use ($proposal, $end, $actor, $officesBefore, $cause, $after, $revision, $officesAfter, $before, $rejection, $lineRevision): bool {
      // Disablement already holds the city lock. The conditional proposal
      // update arbitrates the end without taking the report lock in reverse.
      if ($actor->kind !== ActorKind::Operator) {
        $this->lockReport((int) $this->loadRow('markaspot_agent_proposal', $proposal)['nid']);
      }
      $row = $this->loadRow('markaspot_agent_proposal', $proposal, lock: TRUE);
      if ($row['open_slot'] === NULL) {
        return FALSE;
      }
      if ($row['check_id'] === NULL) {
        throw new \LogicException('A check snapshot is required to decide a proposal.');
      }
      $isDuplicate = $row['capability'] === ProposalStore::DUPLICATE_CAPABILITY;
      $target = $isDuplicate ? (int) $row['target_nid'] : (int) $row['proposed_category'];
      $source = isset($row['source_category']) ? (int) $row['source_category'] : NULL;
      $humanSave = $end === ProposalEnd::Accepted || $end === ProposalEnd::SetManually;
      if ($isDuplicate) {
        if ($end === ProposalEnd::SetManually
          || ($cause === Cause::DifferentCity && $before?->id !== (int) $row['root_jurisdiction'])
          || ($end === ProposalEnd::Accepted && $after?->id !== $target)) {
          throw new \InvalidArgumentException('Invalid decided duplicate proposal.');
        }
      }
      else {
        $categoryChanged = $humanSave || in_array($cause, [Cause::AutomaticCategoryChange, Cause::LateCategoryChange], TRUE);
        if (($categoryChanged && ($before?->id !== $source || $after?->id === 0 || $source === $after?->id))
          || ($cause === Cause::DifferentCity && $before?->id !== (int) $row['root_jurisdiction'])
          || ($end === ProposalEnd::Accepted && $after?->id !== $target)
          || ($end === ProposalEnd::SetManually && $after?->id === $target)) {
          throw new \InvalidArgumentException('Invalid decided category.');
        }
      }
      $time = $this->time->getCurrentTime();
      $hidden = $cause === Cause::DifferentCity;
      $textFields = [];
      if ($actor->kind !== ActorKind::Person) {
        // Disablement holds the city lock, so read both values together
        // without acquiring the report lock in reverse order.
        $basis = $this->proposals->defaultLineBasis((int) $row['nid']);
        if ($basis === NULL || $basis['fingerprint'] !== $row['text_fingerprint']
          || ($actor->kind !== ActorKind::Operator && $basis['revision'] !== $lineRevision)) {
          $hidden = TRUE;
          $textFields['reasoning'] = NULL;
        }
        else {
          $lineRevision = $basis['revision'];
        }
      }
      $ended = $this->database->update('markaspot_agent_proposal')->fields([
        'open_slot' => NULL,
        'end_kind' => $end->value,
        'end_cause' => $cause?->value,
        'ended_at' => $time,
        'chosen_category' => !$isDuplicate && $humanSave ? $after?->id : NULL,
        'chosen_category_name' => !$isDuplicate && $humanSave ? $after?->name : NULL,
        'end_actor' => $actor->kind->value,
        'end_actor_id' => $hidden ? NULL : $actor->account,
        'end_system_path' => $actor->path?->value,
        'end_revision' => $revision,
        'field_line_hidden' => (int) $hidden,
        'field_line_revision' => $hidden ? NULL : ($lineRevision ?? $rejection['revision'] ?? NULL),
        'rejection_changed' => $rejection === NULL ? NULL : 0,
        'rejection_revision' => $rejection['revision'] ?? NULL,
        'rejection_latest_revision' => $rejection['latest_revision'] ?? NULL,
        'rejection_report_changed' => $rejection['changed'] ?? NULL,
      ] + $textFields + $actor->affiliationFields())->condition('id', $proposal)->condition('open_slot', 1)->execute();
      if ($ended !== 1) {
        return FALSE;
      }

      $this->events->append(
        EventKind::from($end->value), $actor, (int) $row['root_jurisdiction'], $row['capability'],
        report: (int) $row['nid'], check: (int) $row['check_id'], proposal: $proposal,
        savingRevision: $revision, before: $before, after: $after, cause: $cause,
        officesBefore: $officesBefore, officesAfter: $officesAfter, model: $this->model($row), recordedAt: $time,
      );

      $blocked = match (TRUE) {
        $isDuplicate && ($end === ProposalEnd::Rejected || $end === ProposalEnd::Accepted) => [$target],
        !$isDuplicate && ($humanSave || $cause === Cause::LateCategoryChange) => array_unique([$target, $source]),
        !$isDuplicate && $end === ProposalEnd::Rejected => [$target],
        default => [],
      };
      foreach ($blocked as $category) {
        if ($category !== NULL) {
          $this->database->insert('markaspot_agent_decision_block')->fields([
            'proposal_id' => $proposal,
            'nid' => $row['nid'],
            'category_id' => $category,
          ])->execute();
        }
      }
      return TRUE;
    });
  }

  /**
   * Invalidates undo after a default report save, including in-place saves.
   */
  public function markRejectionsChanged(int $report): void {
    // An UPDATE sees the newest rejection even when presave established an
    // older read snapshot before it could acquire the report lock.
    $this->atomic(function () use ($report): void {
      $this->database->update('markaspot_agent_proposal')->fields(['rejection_changed' => 1])
        ->condition('nid', $report)->condition('capability', ProposalStore::CAPABILITIES, 'IN')
        ->condition('end_kind', ProposalEnd::Rejected->value)->condition('rejection_changed', 0)
        ->execute();
    });
  }

  /**
   * Reopens a validated rejection while holding its report and city locks.
   *
   * @param int $proposal
   *   The rejected proposal.
   * @param \Drupal\markaspot_agent\Record\EventActor $actor
   *   The undo actor and their current affiliation.
   * @param list<int> $offices
   *   The offices at the time of the undo.
   */
  public function undoRejection(int $proposal, EventActor $actor, array $offices): bool {
    return $this->atomic(function () use ($proposal, $actor, $offices): bool {
      $row = $this->loadRow('markaspot_agent_proposal', $proposal, lock: TRUE);
      $updated = $this->database->update('markaspot_agent_proposal')->fields([
        'open_slot' => 1,
        'end_kind' => NULL,
        'end_cause' => NULL,
        'ended_at' => NULL,
        'end_actor' => NULL,
        'end_actor_id' => NULL,
        'end_system_path' => NULL,
        'end_revision' => NULL,
        'field_line_hidden' => NULL,
        'field_line_revision' => NULL,
        'rejection_changed' => NULL,
        'rejection_revision' => NULL,
        'rejection_latest_revision' => NULL,
        'rejection_report_changed' => NULL,
        'affiliation' => NULL,
        'affiliation_office_id' => NULL,
        'affiliation_office_name' => NULL,
      ])->condition('id', $proposal)->condition('end_kind', ProposalEnd::Rejected->value)
        ->condition('end_actor_id', $actor->account)->condition('rejection_changed', 0)->execute();
      if ($updated !== 1) {
        return FALSE;
      }
      $this->database->delete('markaspot_agent_decision_block')->condition('proposal_id', $proposal)->execute();
      $this->events->append(
        EventKind::RejectionUndone, $actor, (int) $row['root_jurisdiction'], $row['capability'],
        report: (int) $row['nid'], check: (int) $row['check_id'], proposal: $proposal,
        officesBefore: $offices, model: $this->model($row),
      );
      return TRUE;
    });
  }

  /**
   * Conditionally sets the check's first terminal result.
   */
  private function writeResult(int $check, CheckState $result, int $time, ?Cause $reason = NULL, ?string $sentence = NULL): bool {
    return $this->database->update('markaspot_agent_check')->fields([
      'pending_slot' => NULL,
      'state' => $result->value,
      'result' => $result->value,
      'reason' => $reason?->value,
      'result_sentence' => $sentence,
      'finished_at' => $time,
      'due_at' => NULL,
      'defer_code' => NULL,
    ])->condition('id', $check)->condition('pending_slot', 1)->isNull('result')->execute() === 1;
  }

  /**
   * Adds a supersession fact to the locked row and appends its event.
   *
   * @param array<string, mixed> $row
   *   The locked check row.
   * @param \Drupal\markaspot_agent\Enum\Cause $cause
   *   The reason its input is stale.
   * @param \Drupal\markaspot_agent\Record\EventActor $actor
   *   The system or operator that superseded the check.
   * @param list<int> $officesBefore
   *   The report offices immediately before the event.
   * @param int|null $revision
   *   The revision of the save that caused supersession.
   * @param list<int>|null $officesAfter
   *   The offices after the save, if applicable.
   */
  private function writeSupersession(array $row, Cause $cause, EventActor $actor, array $officesBefore, ?int $revision, ?array $officesAfter): bool {
    $time = $this->time->getCurrentTime();
    $updated = $this->database->update('markaspot_agent_check')->fields([
      'superseded_at' => $time,
      'superseded_cause' => $cause->value,
      'pending_slot' => NULL,
      'finished_at' => $row['finished_at'] ?? $time,
      'due_at' => NULL,
      'defer_code' => NULL,
    ])->condition('id', $row['id'])->isNull('superseded_at')->execute();
    if ($updated !== 1) {
      return FALSE;
    }
    $this->writeCheckEvent($row, EventKind::Superseded, $time, $cause, $actor, revision: $revision, officesAfter: $officesAfter, officesBefore: $officesBefore);
    return TRUE;
  }

  /**
   * Projects immutable check facts onto a check event.
   *
   * @param array<string, mixed> $row
   *   The check row.
   * @param \Drupal\markaspot_agent\Enum\EventKind $kind
   *   The recorded check result or the supersession kind.
   * @param int $time
   *   The timestamp shared with the check update.
   * @param \Drupal\markaspot_agent\Enum\Cause|null $cause
   *   The result or supersession cause, if applicable.
   * @param \Drupal\markaspot_agent\Record\EventActor|null $actor
   *   The supersession actor. Check results are attributed to the agent.
   * @param int|null $proposal
   *   The proposal opened by this check, when applicable.
   * @param \Drupal\markaspot_agent\Record\ValueSnapshot|null $before
   *   The source category snapshot for a proposal opening.
   * @param \Drupal\markaspot_agent\Record\ValueSnapshot|null $after
   *   The target category snapshot for a proposal opening.
   * @param int|null $revision
   *   The saving revision for a supersession triggered by a save.
   * @param list<int>|null $officesAfter
   *   The offices after the save, if applicable.
   * @param list<int>|null $officesBefore
   *   The offices at the time of the event.
   */
  private function writeCheckEvent(
    array $row,
    EventKind $kind,
    int $time,
    ?Cause $cause = NULL,
    ?EventActor $actor = NULL,
    ?int $proposal = NULL,
    ?ValueSnapshot $before = NULL,
    ?ValueSnapshot $after = NULL,
    ?int $revision = NULL,
    ?array $officesAfter = NULL,
    ?array $officesBefore = NULL,
  ): void {
    $this->events->append(
      $kind, $actor ?? new EventActor(ActorKind::Agent),
      (int) $row['root_jurisdiction'], $row['capability'], report: (int) $row['nid'], check: (int) $row['id'],
      proposal: $proposal, savingRevision: $revision, before: $before, after: $after, cause: $cause,
      trigger: CheckTrigger::from($row['trigger_code']), seenCategory: isset($row['seen_category']) ? (int) $row['seen_category'] : NULL,
      seenStatus: isset($row['seen_status']) ? (int) $row['seen_status'] : NULL, seenRevision: (int) $row['seen_revision'],
      officesBefore: $officesBefore, officesAfter: $officesAfter,
      model: $this->model($row), recordedAt: $time,
    );
  }

  /**
   * Locks the node row and returns whether it exists.
   */
  public function lockReport(int $report): bool {
    // Report save, HTTP decisions, result commit and cron take the node row
    // first. Then take city rows by ID, before writing checks or proposals.
    // Result commit and disablement take checks before proposals. Disablement
    // starts with installation and city and never waits on the node row.
    // Only the report holder writes that report's decision blocks.
    return $this->database->select('node', 'report')->fields('report', ['nid'])
      ->condition('nid', $report)->forUpdate()->execute()->fetchField() !== FALSE;
  }

  /**
   * Restores the typed combination from a check or proposal snapshot.
   *
   * @param array<string, mixed> $row
   *   The stored combination columns.
   */
  private function model(array $row): ModelIdentity {
    return new ModelIdentity($row['provider'], $row['model'], $row['host'], $row['api_version']);
  }

  /**
   * Reads a record by ID, optionally locking it for a conditional write.
   *
   * @return array<string, mixed>
   *   The persisted record.
   */
  private function loadRow(string $table, int $id, bool $lock = FALSE): array {
    $query = $this->database->select($table, 'record')->fields('record')->condition('id', $id);
    if ($lock) {
      $query->forUpdate();
    }
    $row = $query->execute()->fetchAssoc();
    if ($row === FALSE) {
      throw new \OutOfBoundsException('The agent record does not exist.');
    }
    return $row;
  }

  /**
   * Keeps a related set of writes together, including in an outer save.
   *
   * @param callable $write
   *   The writes which must share a transaction.
   *
   * @return mixed
   *   The outcome of the writes.
   *
   * @template T
   * @phpstan-param callable(): T $write
   * @phpstan-return T
   */
  private function atomic(callable $write): mixed {
    $transaction = $this->database->startTransaction();
    try {
      $result = $write();
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    $transaction->commitOrRelease();
    return $result;
  }

}
