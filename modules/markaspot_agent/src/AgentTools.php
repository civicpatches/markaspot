<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Html;
use Drupal\markaspot_agent\Enum\AttemptError;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Enum\SystemPath;
use Drupal\markaspot_agent\Enum\ToolName;
use Drupal\markaspot_agent\Enum\ToolRefusal;
use Drupal\markaspot_agent\Record\ValueSnapshot;
use Drupal\markaspot_agent\Session\AgentSessionOutcome;
use Drupal\node\NodeInterface;

/**
 * Prepares model inputs and binds tools to a recorded attempt and check.
 *
 * @phpstan-type Check array{report: int, city: int, capability: string, category: ?int, fingerprint: string, instruction: int}
 * @phpstan-import-type Entry from AgentCategoryCatalog
 * @phpstan-import-type Candidate from AgentDuplicateCandidates
 */
final class AgentTools {

  public const STALE_TOOL_RESULT = 'stale_tool_result';
  private const RETRY_DELAY = 900;

  /**
   * Constructs the capability tools.
   */
  public function __construct(
    private readonly AgentRecords $records,
    private readonly AgentSettings $settings,
    private readonly AgentReportVisibility $visibility,
    private readonly AgentCategoryCatalog $catalog,
    private readonly AgentTextMask $mask,
    private readonly TimeInterface $time,
    private readonly AgentDuplicateCandidates $candidates,
  ) {}

  /**
   * Prepares a check for a request, or signals that no request may be sent.
   *
   * Call before reserving the first attempt and immediately before sending
   * each request. Pass every earlier read result that the request will reuse.
   *
   * @param int $check
   *   The pending check.
   * @param list<array{tool: ToolName, result: array<mixed>}> $earlierReads
   *   The original masked results of read tools that will be reused.
   * @param bool $probe
   *   Whether this one request is probing a provider disruption.
   * @param int|null $attempt
   *   The active attempt if the request belongs to a session.
   *
   * @return array{instruction: ?string}|null
   *   The masked work instruction when a request may proceed.
   *
   * @throws \UnexpectedValueException
   *   The fixed refusal code when an earlier result cannot be reused.
   */
  public function prepare(int $check, array $earlierReads = [], bool $probe = FALSE, ?int $attempt = NULL): ?array {
    $binding = $this->records->pendingToolCheck($check, $attempt);
    if ($binding === NULL) {
      return NULL;
    }
    return $this->records->withReportLock($binding['report'], function (bool $exists) use ($check, $earlierReads, $probe, $attempt): ?array {
      if (!$exists) {
        return NULL;
      }
      $binding = $this->activeUnderCityLock($check, $attempt, $probe);
      if ($binding === NULL) {
        return NULL;
      }
      $read = $this->visibility->readReport($binding['report'], $binding['city']);
      $report = $read['report'];
      $text = $read['text'];
      if ($earlierReads !== [] && ($report === NULL || !$this->matches($binding, $report, $text))) {
        throw new \UnexpectedValueException(self::STALE_TOOL_RESULT);
      }
      if ($report === NULL) {
        $reason = $read['reason'];
        if (!$probe && ($attempt === NULL || $read['body_denied'])
          && $reason !== NULL && CheckState::NotChecked->allowsReason($reason)) {
          $this->records->recordCheckResult($check, CheckState::NotChecked, [], $reason);
        }
        return NULL;
      }
      if ($text === NULL || !$this->matches($binding, $report, $text)) {
        return NULL;
      }
      $capability = $binding['capability'];
      if ($capability === ProposalStore::DUPLICATE_CAPABILITY) {
        $candidates = $this->candidates->candidates($report, $binding['city']);
        $this->checkEarlierReads($earlierReads, $report, $text, $capability, [], $candidates);
        if ($candidates === []) {
          if (!$probe) {
            $this->records->recordCheckResult($check, CheckState::NotChecked, self::offices($report), Cause::NoDuplicateCandidates);
          }
          return NULL;
        }
        $instruction = $this->settings->instruction($binding['city'], $capability, $binding['instruction']);
        return ['instruction' => $instruction === NULL ? NULL : $this->mask->outgoing($instruction)];
      }
      $entries = $this->catalog->entries($report, $binding['city']);
      $this->checkEarlierReads($earlierReads, $report, $text, $capability, $entries, []);
      foreach ($entries as $id => $entry) {
        if ($this->catalog->isProposable($report, $id, $entry)) {
          $instruction = $this->settings->instruction($binding['city'], $capability, $binding['instruction']);
          return ['instruction' => $instruction === NULL ? NULL : $this->mask->outgoing($instruction)];
        }
      }
      if (!$probe) {
        $this->records->recordCheckResult($check, CheckState::NotChecked, self::offices($report), Cause::NoEligibleCategory);
      }
      return NULL;
    });
  }

  /**
   * Rechecks report text and reused projections once the send lock is held.
   *
   * @param int $check
   *   The check being sent.
   * @param int $attempt
   *   The session's active attempt.
   * @param list<array{tool: ToolName, result: array<mixed>}> $earlierReads
   *   The masked read outputs about to leave the installation.
   */
  public function finalSendError(int $check, int $attempt, array $earlierReads): ?AttemptError {
    $binding = $this->records->pendingToolCheck($check, $attempt);
    if ($binding === NULL) {
      return AttemptError::CheckUnavailable;
    }
    $read = $this->visibility->readReport($binding['report'], $binding['city']);
    $report = $read['report'];
    $text = $read['text'];
    if ($report === NULL || $text === NULL || !$this->matches($binding, $report, $text)) {
      return AttemptError::CheckUnavailable;
    }
    if ($earlierReads !== []) {
      $capability = $binding['capability'];
      $entries = $capability === ProposalStore::CATEGORY_CAPABILITY
        ? $this->catalog->entries($report, $binding['city'])
        : [];
      $candidates = $capability === ProposalStore::DUPLICATE_CAPABILITY
        ? $this->candidates->candidates($report, $binding['city'])
        : [];
      $this->checkEarlierReads($earlierReads, $report, $text, $capability, $entries, $candidates);
    }
    if (!$this->visibility->allowsReportTextProcessing($report, $binding['city'])) {
      return AttemptError::CityAiOff;
    }
    return $this->settings->localRequestError($binding['city'])
      ?? ($this->records->pendingToolCheck($check, $attempt) === NULL ? AttemptError::CheckUnavailable : NULL);
  }

  /**
   * Retrieves the immutable instruction associated with the active attempt.
   */
  public function sessionInstruction(int $check, int $attempt): ?string {
    $binding = $this->records->pendingToolCheck($check, $attempt);
    return $binding === NULL ? NULL : $this->settings->instruction($binding['city'], $binding['capability'], $binding['instruction']);
  }

  /**
   * Checks work authority before entering even the tool argument validator.
   */
  public function workError(int $check, int $attempt): ?AttemptError {
    $binding = $this->records->pendingToolCheck($check, $attempt);
    if ($binding === NULL) {
      return AttemptError::CheckUnavailable;
    }
    return $this->settings->localRequestError($binding['city'])
      ?? ($this->settings->mayWork($binding['city']) ? NULL : AttemptError::CheckUnavailable);
  }

  /**
   * Records a request's terminal failure while the check is current.
   */
  public function recordRequestFailure(int $check, Cause $cause, bool $probe, ?int $attempt = NULL): bool {
    $binding = $this->records->pendingToolCheck($check, $attempt);
    if ($binding === NULL) {
      return FALSE;
    }
    return $this->records->withReportLock($binding['report'], function (bool $exists) use ($check, $cause, $probe, $attempt): bool {
      if (!$exists) {
        return FALSE;
      }
      $binding = $this->activeUnderCityLock($check, $attempt, $probe);
      if ($binding === NULL) {
        return FALSE;
      }
      $read = $this->visibility->readReport($binding['report'], $binding['city']);
      if ($read['report'] !== NULL && $this->matches($binding, $read['report'], $read['text'])
        && $this->settings->mayWork($binding['city'], lock: TRUE, probe: $probe)) {
        $state = $cause === Cause::ReportTooLong ? CheckState::NotChecked : CheckState::Failed;
        return $this->records->recordCheckResult($check, $state, self::offices($read['report']), $cause);
      }
      return FALSE;
    });
  }

  /**
   * Settles a session or an expired owner and schedules any remaining work.
   */
  public function finishRun(int $check, int $attempt, ?AgentSessionOutcome $outcome): void {
    if ($outcome !== NULL && !$this->records->renewAttempt($attempt)) {
      return;
    }
    $report = $this->records->attemptReport($check);
    if ($report === NULL) {
      return;
    }
    $this->records->withReportLock($report, function (bool $exists) use ($check, $attempt, $outcome): void {
      // The orphan sweep removes expired work left by a failed delete cleanup.
      if (!$exists && $outcome === NULL) {
        return;
      }
      $binding = $this->records->pendingToolCheck($check);
      $mayWork = $binding !== NULL && $this->settings->mayWork($binding['city'], lock: TRUE);
      $error = $outcome === NULL ? AttemptError::Aborted : $outcome->error;
      if ($outcome !== NULL && $binding !== NULL && !$mayWork && !($error?->releasesSlot() ?? FALSE)) {
        $error = $this->settings->localRequestError($binding['city']) ?? $error;
      }
      $retryAt = $error?->isTransient() ? $this->time->getCurrentTime() + self::RETRY_DELAY : $outcome?->retryAt;
      $releaseSlot = $outcome !== NULL && $binding !== NULL && !$mayWork;
      $finished = $this->records->finishAttempt(
        $attempt, $outcome?->requests ?? 0, $outcome?->usage, $outcome?->durationMs,
        $error, $retryAt, recover: $outcome === NULL, releaseSlot: $releaseSlot,
      );
      if (!$finished || !$mayWork) {
        return;
      }
      $cause = $this->records->pendingFailure($check);
      if ($cause !== NULL || $error === AttemptError::CheckUnavailable) {
        $this->finishPendingCheck($check, $cause);
      }
    });
  }

  /**
   * Finalizes a past failure or retires a check whose basis no longer exists.
   */
  public function finishPendingCheck(int $check, ?Cause $cause): void {
    if ($cause !== NULL && $this->recordRequestFailure($check, $cause, FALSE)) {
      return;
    }
    $binding = $this->records->pendingToolCheck($check);
    if ($binding === NULL) {
      return;
    }
    $this->records->withReportLock($binding['report'], function (bool $exists) use ($check): void {
      if (!$exists) {
        return;
      }
      $binding = $this->activeUnderCityLock($check, NULL, FALSE);
      if ($binding === NULL) {
        return;
      }
      $read = $this->visibility->readReport($binding['report'], $binding['city']);
      $report = $read['report'];
      $reason = match (TRUE) {
        $report === NULL => $this->visibility->assessProposals([$binding['report']], $binding['city'])[$binding['report']]['reason']
          ?? Cause::NoLongerVisible,
        $binding['capability'] === ProposalStore::CATEGORY_CAPABILITY && AgentCategoryCatalog::current($report) !== $binding['category'] => Cause::CategoryChanged,
        !$this->matches($binding, $report, $read['text']) => Cause::TextChanged,
        default => NULL,
      };
      if ($reason !== NULL) {
        $this->records->supersedeCheck($check, $reason, SystemPath::QueueWorker, $report === NULL ? [] : self::offices($report));
      }
    });
  }

  /**
   * Locks city authority, then fences the write against attempt recovery.
   *
   * @return Check|null
   *   The current binding under both locks.
   */
  private function activeUnderCityLock(int $check, ?int $attempt, bool $probe): ?array {
    $binding = $this->records->pendingToolCheck($check, $attempt);
    if ($binding === NULL || !$this->settings->mayWork($binding['city'], lock: TRUE, probe: $probe)) {
      return NULL;
    }
    return $this->records->pendingToolCheck($check, $attempt, lock: TRUE);
  }

  /**
   * Returns an executor whose only inputs are a tool name and JSON arguments.
   *
   * @return \Closure(string, mixed): array<mixed>
   *   The executor for this check and its active attempt.
   */
  public function bind(int $check, int $attempt): \Closure {
    return $this->tryBind($check, $attempt)
      ?? throw new \LogicException('The tool attempt does not belong to an unfinished category check.');
  }

  /**
   * Binds a session's tool executor, or returns NULL if its check has ended.
   *
   * @return \Closure(string, mixed): array<mixed>|null
   *   The executor for this check and its active attempt, when available.
   *
   * @phpstan-return (\Closure(string, mixed): array<mixed>)|null
   */
  public function tryBind(int $check, int $attempt, ?float $startedAt = NULL): ?\Closure {
    if ($this->records->pendingToolCheck($check, $attempt) === NULL) {
      return NULL;
    }
    /** @var array<string, int>|null $issuedCandidates */
    $issuedCandidates = NULL;
    /** @var list<string>|null $issuedPhotos */
    $issuedPhotos = NULL;
    return function (string $name, mixed $raw) use ($check, $attempt, $startedAt, &$issuedCandidates, &$issuedPhotos): array {
      return $this->execute($check, $attempt, $name, $raw, $startedAt, $issuedCandidates, $issuedPhotos);
    };
  }

  /**
   * Dispatches one call and masks every text value returned to the model.
   *
   * @param int $check
   *   The check ID.
   * @param int $attempt
   *   The active attempt ID.
   * @param string $name
   *   The tool name.
   * @param mixed $raw
   *   Raw JSON arguments from the model.
   * @param float|null $startedAt
   *   Attempt monotonic start time.
   * @param array<string, int>|null $issuedCandidates
   *   Run-local candidate handle to report node ID bindings issued in this run.
   * @param list<string>|null $issuedPhotos
   *   Public photo descriptions issued to the model by read_report in this run.
   *
   * @return array<mixed>
   *   Masked tool output, or a fixed refusal code.
   */
  private function execute(
    int $check,
    int $attempt,
    string $name,
    mixed $raw,
    ?float $startedAt,
    ?array &$issuedCandidates = NULL,
    ?array &$issuedPhotos = NULL,
  ): array {
    $binding = $this->records->pendingToolCheck($check, $attempt);
    $capability = $binding['capability'] ?? ProposalStore::CATEGORY_CAPABILITY;
    [
      'tool' => $tool,
      'refusal' => $refusal,
      'category' => $category,
      'candidate' => $candidate,
      'outcome' => $outcome,
      'reason' => $reason,
    ] = AgentToolContract::validate($name, $raw, $capability);
    if ($refusal !== NULL) {
      return $this->refuse($attempt, $tool, $refusal);
    }
    if ($binding === NULL) {
      return $this->refuse($attempt, $tool, ToolRefusal::CheckUnavailable);
    }

    if ($tool === ToolName::ReadReport || $tool === ToolName::ReadCategories || $tool === ToolName::ReadCandidates) {
      if (!$this->settings->mayWork($binding['city'])) {
        return $this->refuse($attempt, $tool, ToolRefusal::CheckUnavailable);
      }
      $read = $this->visibility->readReport($binding['report'], $binding['city']);
      $report = $read['report'];
      $text = $read['text'];
      if ($report === NULL || $text === NULL || !$this->matches($binding, $report, $text)) {
        return $this->refuse($attempt, $tool, ToolRefusal::CheckUnavailable);
      }
      $entries = match (TRUE) {
        $tool === ToolName::ReadCategories => $this->catalog->entries($report, $binding['city']),
        $capability === ProposalStore::CATEGORY_CAPABILITY && $binding['category'] !== NULL => $this->catalog->entries($report, $binding['city'], $binding['category']),
        default => [],
      };
      $candidates = $tool === ToolName::ReadCandidates
        ? $this->candidates->candidates($report, $binding['city'])
        : [];
      if ($tool === ToolName::ReadCandidates) {
        $issuedCandidates = array_map(static fn (array $item): int => $item['nid'], $candidates);
      }
      $photos = $tool === ToolName::ReadReport
        ? $this->visibility->publicPhotoDescriptions($report)
        : NULL;
      if ($tool === ToolName::ReadReport) {
        $issuedPhotos = $photos;
      }
      $output = $this->project($tool, $report, $text, $capability, $entries, $candidates, $photos);
      $this->records->recordToolCall($attempt, $tool);
      return $output;
    }

    $sentence = $reason === NULL ? NULL : $this->mask->sentence($reason);
    if ($sentence === NULL) {
      return $this->refuse($attempt, $tool, ToolRefusal::UnexpectedInput);
    }
    return $this->records->withReportLock($binding['report'], function () use ($check, $attempt, $tool, $category, $candidate, $outcome, $sentence, $startedAt, $issuedCandidates, $issuedPhotos): array {
      $binding = $this->activeUnderCityLock($check, $attempt, FALSE);
      if ($binding === NULL) {
        return ['refusal' => ToolRefusal::CheckUnavailable->value];
      }
      $read = $this->visibility->readReport($binding['report'], $binding['city']);
      $report = $read['report'];
      if ($report === NULL || !$this->matches($binding, $report, $read['text'])) {
        return $this->refuse($attempt, $tool, ToolRefusal::CheckUnavailable);
      }
      if ($issuedPhotos !== NULL && $this->visibility->publicPhotoDescriptions($report) !== $issuedPhotos) {
        return $this->refuse($attempt, $tool, ToolRefusal::CheckUnavailable);
      }

      $offices = self::offices($report);
      $source = $proposed = NULL;
      $distanceMeters = NULL;
      if ($tool === ToolName::ProposeCategory && $category !== NULL) {
        $target = $this->catalog->entries($report, $binding['city'], $category)[$category] ?? NULL;
        if ($target === NULL || !$this->catalog->isProposable($report, $category, $target)) {
          return $this->refuse($attempt, $tool, ToolRefusal::IneligibleCategory);
        }
        $term = $report->hasField('field_category') ? $report->get('field_category')->entity : NULL;
        if ($binding['category'] !== NULL && $term === NULL) {
          return $this->refuse($attempt, $tool, ToolRefusal::CheckUnavailable);
        }
        $source = $binding['category'] === NULL ? NULL
          : new ValueSnapshot($binding['category'], (string) $term?->label());
        $proposed = new ValueSnapshot($category, $target['name']);
      }
      elseif ($tool === ToolName::ProposeDuplicate && $candidate !== NULL) {
        $boundNid = $issuedCandidates[$candidate] ?? NULL;
        if ($boundNid === NULL) {
          return $this->refuse($attempt, $tool, ToolRefusal::IneligibleCandidate);
        }
        $eligible = $this->candidates->eligibleTarget($report, $binding['city'], $boundNid);
        if ($eligible === NULL) {
          return $this->refuse($attempt, $tool, ToolRefusal::IneligibleCandidate);
        }
        $targetReport = $eligible['report'];
        $targetNumber = $targetReport->hasField('request_id') && !$targetReport->get('request_id')->isEmpty()
          ? (string) $targetReport->get('request_id')->value
          : (string) $targetReport->id();
        $proposed = new ValueSnapshot((int) $targetReport->id(), $targetNumber);
        $distanceMeters = $eligible['distance_meters'];
      }
      // City consent and the attempt deadline can change during validation.
      $mayWork = $this->settings->mayWork($binding['city'], lock: TRUE);
      if ($this->records->pendingToolCheck($check, $attempt) === NULL) {
        return ['refusal' => ToolRefusal::CheckUnavailable->value];
      }
      if (!$mayWork || $this->records->deadlineReached($check, $attempt, $startedAt)) {
        return $this->refuse($attempt, $tool, ToolRefusal::CheckUnavailable);
      }
      $recorded = $proposed !== NULL
        ? $this->records->openProposal($check, $source, $proposed, $offices, $sentence, $distanceMeters) !== NULL
        : $outcome !== NULL && $this->records->recordCheckResult($check, $outcome, $offices, sentence: $sentence);
      if (!$recorded) {
        return $this->refuse($attempt, $tool, ToolRefusal::CheckUnavailable);
      }
      $this->records->recordToolCall($attempt, $tool);
      return ['recorded' => TRUE];
    });
  }

  /**
   * Checks the category and text against what the check originally saw.
   *
   * @param Check $binding
   *   The check's original inputs.
   * @param \Drupal\node\NodeInterface $report
   *   The freshly loaded default report.
   * @param string|null $text
   *   The original body read with anonymous access.
   */
  private function matches(array $binding, NodeInterface $report, ?string $text): bool {
    if ($text === NULL || hash('sha256', $text) !== $binding['fingerprint']) {
      return FALSE;
    }
    return $binding['capability'] === ProposalStore::DUPLICATE_CAPABILITY
      || AgentCategoryCatalog::current($report) === $binding['category'];
  }

  /**
   * Confirms that retained tool outputs are still the public projections.
   *
   * @param list<array{tool: ToolName, result: array<mixed>}> $earlierReads
   *   The earlier masked projections to verify.
   * @param \Drupal\node\NodeInterface $report
   *   The currently visible report.
   * @param string $text
   *   The original body, read with anonymous access.
   * @param string $capability
   *   The active check capability.
   * @param array<int, Entry> $entries
   *   The current category catalog for the report.
   * @param array<string, Candidate> $candidates
   *   The current authorized duplicate candidates.
   */
  private function checkEarlierReads(array $earlierReads, NodeInterface $report, string $text, string $capability, array $entries, array $candidates): void {
    $projections = [];
    foreach ($earlierReads as ['tool' => $tool, 'result' => $result]) {
      $projections[$tool->value] ??= $this->project($tool, $report, $text, $capability, $entries, $candidates);
      if ($projections[$tool->value] !== $result) {
        throw new \UnexpectedValueException(self::STALE_TOOL_RESULT);
      }
    }
  }

  /**
   * Builds the same masked projection for a fresh read and for reuse checks.
   *
   * @param \Drupal\markaspot_agent\Enum\ToolName $tool
   *   The read tool.
   * @param \Drupal\node\NodeInterface $report
   *   The report visible to an anonymous reader.
   * @param string $text
   *   The original body read with anonymous access.
   * @param string $capability
   *   The active check capability.
   * @param array<int, Entry> $entries
   *   The current category or the full catalog, as needed by the tool.
   * @param array<string, Candidate> $candidates
   *   The authorized duplicate candidates keyed by run-local handle.
   * @param list<string>|null $photos
   *   Pre-read public photo descriptions, or NULL to read freshly.
   *
   * @return array<mixed>
   *   The model-facing result.
   */
  private function project(ToolName $tool, NodeInterface $report, string $text, string $capability, array $entries, array $candidates, ?array $photos = NULL): array {
    return $this->mask->payload(match ($tool) {
      ToolName::ReadReport => $this->readReportPayload($report, $text, $capability, $entries, $photos),
      ToolName::ReadCategories => ['categories' => $this->tree($report, $entries)],
      ToolName::ReadCandidates => ['candidates' => self::candidateList($candidates)],
      default => throw new \UnexpectedValueException(self::STALE_TOOL_RESULT),
    });
  }

  /**
   * Builds the unmasked read_report payload with optional public photo context.
   *
   * @param \Drupal\node\NodeInterface $report
   *   The report visible to an anonymous reader.
   * @param string $text
   *   The original body read with anonymous access.
   * @param string $capability
   *   The active check capability.
   * @param array<int, Entry> $entries
   *   The current category entry, when checking categories.
   * @param list<string>|null $photos
   *   Pre-read public photo descriptions, or NULL to read freshly.
   *
   * @return array<string, mixed>
   *   The read_report fields before text masking.
   */
  private function readReportPayload(NodeInterface $report, string $text, string $capability, array $entries, ?array $photos = NULL): array {
    $payload = $capability === ProposalStore::DUPLICATE_CAPABILITY
      ? [
        'body' => $text,
        'created' => gmdate('c', (int) $report->getCreatedTime()),
        'current_category' => ($term = $report->hasField('field_category') ? $report->get('field_category')->entity : NULL) !== NULL
          ? (string) $term->label() : NULL,
        'address' => $this->visibility->publicAddress($report),
      ]
      : [
        'body' => $text,
        'created' => gmdate('c', (int) $report->getCreatedTime()),
        'current_category' => $entries[AgentCategoryCatalog::current($report)]['name'] ?? NULL,
      ];
    $photos ??= $this->visibility->publicPhotoDescriptions($report);
    if ($photos !== []) {
      $payload['photo_descriptions'] = $photos;
    }
    return $payload;
  }

  /**
   * Projects pre-authorized neighbor candidates using run-local handles only.
   *
   * @param array<string, Candidate> $candidates
   *   Authorized candidates keyed by handle.
   *
   * @return list<array{candidate: string, body: string, category: ?string, address: ?string, created: string, distance_meters: ?int}>
   *   Model-facing candidate projections without internal node IDs.
   */
  private static function candidateList(array $candidates): array {
    $list = [];
    foreach ($candidates as $item) {
      $list[] = [
        'candidate' => $item['handle'],
        'body' => $item['body'],
        'category' => $item['category'],
        'address' => $item['address'],
        'created' => gmdate('c', $item['created']),
        'distance_meters' => $item['distance_meters'],
      ];
    }
    return $list;
  }

  /**
   * Projects the published tree using parent IDs for the public nodes.
   *
   * @param \Drupal\node\NodeInterface $report
   *   The report being checked.
   * @param array<int, Entry> $entries
   *   The city's published categories.
   *
   * @return list<array{category_id: int, parent_ids: list<int>, name: string, description: ?string, office: ?string, current: bool, proposable: bool}>
   *   The available category information and its two selection markers.
   */
  private function tree(NodeInterface $report, array $entries): array {
    $current = AgentCategoryCatalog::current($report);
    $tree = [];
    foreach ($entries as $id => $entry) {
      $tree[] = [
        'category_id' => $id,
        'parent_ids' => array_values(array_filter($entry['parents'], static fn (int $parent): bool => isset($entries[$parent]))),
        'name' => $entry['name'],
        'description' => $entry['description'] === NULL ? NULL : trim(Html::decodeEntities(strip_tags($entry['description']))),
        'office' => $entry['office_name'],
        'current' => $current === $id,
        'proposable' => $this->catalog->isProposable($report, $id, $entry),
      ];
    }
    return $tree;
  }

  /**
   * Records a refusal without retaining or returning any supplied argument.
   *
   * @return array{refusal: string}
   *   The fixed model-facing refusal code.
   */
  private function refuse(int $attempt, ToolName $tool, ToolRefusal $refusal): array {
    $this->records->recordToolCall($attempt, $tool, $refusal);
    return ['refusal' => $this->mask->outgoing($refusal->value)];
  }

  /**
   * Gets the report's current offices for the event, in field order.
   *
   * @return list<int>
   *   The assigned office IDs.
   */
  private static function offices(NodeInterface $report): array {
    return $report->hasField('field_organisation')
      ? array_map('intval', array_column($report->get('field_organisation')->getValue(), 'target_id'))
      : [];
  }

}
