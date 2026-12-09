<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Enum\EventKind;
use Drupal\markaspot_agent\Enum\ProposalEnd;
use Drupal\markaspot_agent\Record\DashboardActivityPayload;
use Drupal\markaspot_nuxt\Access\VersionHistoryAccessCheck;
use Drupal\node\NodeInterface;

/**
 * Projects retained work for a report in its current city.
 */
final class AgentActivityDetail {

  /**
   * Constructs the detail reader.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly EntityTypeManagerInterface $entities,
    private readonly AgentActivityQuery $activity,
    private readonly ProposalStore $proposals,
    private readonly ProposalValidityInterface $validity,
    private readonly VersionHistoryAccessCheck $history,
    private readonly AgentReportVisibility $visibility,
  ) {}

  /**
   * Builds report detail after the controller checks city and view access.
   *
   * @return array<string, mixed>
   *   The detail document.
   */
  public function read(NodeInterface $report, int $city, AccountInterface $reader, ?Cause $visibility, \DateTimeImmutable $horizon): array {
    $id = (int) $report->id();
    $proposals = $this->database->select('markaspot_agent_proposal', 'p')->fields('p')
      ->condition('root_jurisdiction', $city)->condition('nid', $id)
      ->orderBy('id', 'DESC')->execute()->fetchAll(FetchAs::Associative);
    $cutoff = $horizon->getTimestamp();
    $eventRows = $this->activity->reportEvents($city, $id, $cutoff);
    $targetIds = [];
    foreach ($proposals as $proposal) {
      if ($proposal['capability'] === ProposalStore::DUPLICATE_CAPABILITY && $proposal['target_nid'] !== NULL) {
        $targetIds[(int) $proposal['target_nid']] = (int) $proposal['target_nid'];
      }
    }
    $duplicateTargetKinds = [EventKind::Proposed->value, EventKind::Accepted->value];
    foreach ($eventRows as $row) {
      if ($row['capability'] === ProposalStore::DUPLICATE_CAPABILITY
        && in_array($row['kind'], $duplicateTargetKinds, TRUE)
        && $row['category_after'] !== NULL) {
        $targetIds[(int) $row['category_after']] = (int) $row['category_after'];
      }
    }
    $targetContexts = $targetIds === [] ? [] : $this->visibility->assessProposalContext(array_values($targetIds), $city);
    $targetReadable = static function (?int $targetId) use ($targetContexts, $city, $reader): bool {
      if ($targetId === NULL) {
        return FALSE;
      }
      $context = $targetContexts[$targetId] ?? NULL;
      return $context !== NULL && $context['report'] !== NULL && $context['city'] === $city
        && $context['report']->access('view', $reader);
    };

    $byCheck = [];
    $visibleProposals = [];
    $openById = [];
    foreach (ProposalStore::CAPABILITIES as $capability) {
      $candidate = $this->proposals->openInputs($city, $capability, [$id])[$id] ?? NULL;
      if ($candidate !== NULL) {
        $openById[$candidate['id']] = $candidate;
      }
    }
    foreach ($proposals as $proposal) {
      $isDuplicate = $proposal['capability'] === ProposalStore::DUPLICATE_CAPABILITY;
      $targetId = isset($proposal['target_nid']) ? (int) $proposal['target_nid'] : NULL;
      if ($proposal['open_slot'] !== NULL) {
        $open = $openById[(int) $proposal['id']] ?? NULL;
        if ($open === NULL || $this->validity->invalidCause($report, $city, $open, $visibility) !== NULL) {
          continue;
        }
        if ($isDuplicate && !$targetReadable($targetId)) {
          continue;
        }
      }
      elseif ($isDuplicate && !$targetReadable($targetId)) {
        $proposal['target_nid'] = NULL;
        $proposal['target_report_number'] = NULL;
        $proposal['reasoning'] = NULL;
      }
      $byCheck[(int) $proposal['check_id']] = $proposal;
      $visibleProposals[] = DashboardActivityPayload::proposal($proposal);
    }

    $checks = $this->checks($city, $id);
    $retainedAttempt = $this->retainedAttempts($cutoff)->fields('a', ['id'])
      ->where('a.check_id = c.id');
    // Cron keeps pending or unfinished checks and checks with a live attempt.
    $checks = $checks->condition($checks->orConditionGroup()
      ->isNotNull('c.pending_slot')->isNull('c.finished_at')
      ->condition('c.finished_at', $cutoff, '>=')->exists($retainedAttempt))
      ->fields('c')->orderBy('c.id', 'DESC')
      ->execute()->fetchAll(FetchAs::Associative);
    $attempts = $this->attempts($city, $id, $cutoff);
    $detail = [];
    foreach ($checks as $check) {
      $checkId = (int) $check['id'];
      [$exists, $canOpen] = $this->revision($check, $report, $reader);
      $detail[] = DashboardActivityPayload::check(
        $check, $attempts[$checkId] ?? [], $this->state($check, $byCheck[$checkId] ?? NULL),
        $byCheck[$checkId]['reasoning'] ?? NULL, $exists, $canOpen,
      );
    }
    $latestCheck = $detail[0]['id'] ?? 0;
    $latestProposal = array_key_first($byCheck);
    // A proposal can outlive its originating check and still carry its end.
    $state = $latestProposal > $latestCheck
      ? $this->stateFromProposal($byCheck[$latestProposal])
      : ($detail[0]['state'] ?? NULL);
    $events = array_map(static function (array $row) use ($report, $targetReadable, $duplicateTargetKinds): array {
      $targetVisible = $row['capability'] !== ProposalStore::DUPLICATE_CAPABILITY
        || !in_array($row['kind'], $duplicateTargetKinds, TRUE)
        || $targetReadable(isset($row['category_after']) ? (int) $row['category_after'] : NULL);
      return DashboardActivityPayload::event($row, $report, $targetVisible);
    }, $eventRows);
    return DashboardActivityPayload::detail($report, $state, $visibleProposals, $events, $detail, $horizon->format('Y-m-d'));
  }

  /**
   * Reads retained attempts and tool outcomes scoped through their checks.
   *
   * @return array<int, list<array<string, mixed>>>
   *   Attempt projections keyed by check ID.
   */
  private function attempts(int $city, int $report, int $cutoff): array {
    $checkIds = $this->checks($city, $report)->fields('c', ['id']);
    $retained = $this->retainedAttempts($cutoff)->condition('a.check_id', $checkIds, 'IN');
    $attemptIds = (clone $retained)->fields('a', ['id']);
    $tools = [];
    $rows = $this->database->select('markaspot_agent_tool_call', 't')->fields('t')
      ->condition('t.attempt_id', $attemptIds, 'IN')->orderBy('t.id')->execute();
    foreach ($rows as $row) {
      $tools[(int) $row->attempt_id][] = (array) $row;
    }

    $attempts = [];
    $rows = $retained->fields('a')->orderBy('a.id')->execute();
    foreach ($rows as $row) {
      $attempts[(int) $row->check_id][] = DashboardActivityPayload::attempt((array) $row, $tools[(int) $row->id] ?? []);
    }
    return $attempts;
  }

  /**
   * Keeps attempts ineligible for deletion by AgentRecords::expireRecords().
   */
  private function retainedAttempts(int $cutoff): SelectInterface {
    $query = $this->database->select('markaspot_agent_attempt', 'a');
    return $query->condition($query->orConditionGroup()
      ->condition('a.started_at', $cutoff, '>=')->isNull('a.ended_at'));
  }

  /**
   * Builds a query for retained checks belonging to this city and report.
   */
  private function checks(int $city, int $report): SelectInterface {
    return $this->database->select('markaspot_agent_check', 'c')
      ->condition('c.root_jurisdiction', $city)->condition('c.nid', $report)
      ->condition('c.capability', ProposalStore::CAPABILITIES, 'IN');
  }

  /**
   * Resolves the latest word, including proposal ends and due retries.
   *
   * @param array<string, mixed> $check
   *   The recorded check.
   * @param array<string, mixed>|null $proposal
   *   The retained and eligible proposal for this check.
   *
   * @return array<string, mixed>|null
   *   The current check state for display.
   */
  private function state(array $check, ?array $proposal): ?array {
    $state = CheckState::from($check['state']);
    if ($state === CheckState::ProposalOpen && $proposal !== NULL) {
      return $this->stateFromProposal($proposal);
    }
    if ($check['superseded_at'] !== NULL) {
      return DashboardActivityPayload::state(CheckState::Superseded, $check['superseded_cause']);
    }
    if ($state === CheckState::ProposalOpen) {
      return NULL;
    }
    if ($state === CheckState::Deferred) {
      return (int) $check['due_at'] > $this->time->getCurrentTime()
        ? DashboardActivityPayload::state($state, $check['defer_code'], $check['due_at'])
        : DashboardActivityPayload::state(CheckState::Waiting);
    }
    return DashboardActivityPayload::state($state, $check['reason']);
  }

  /**
   * Projects the retained proposal outcome as the check's current word.
   *
   * @param array<string, mixed> $proposal
   *   The retained proposal.
   *
   * @return array<string, mixed>
   *   The state projection.
   */
  private function stateFromProposal(array $proposal): array {
    $end = ProposalEnd::tryFrom($proposal['end_kind'] ?? '');
    return DashboardActivityPayload::state($end ?? CheckState::ProposalOpen, $proposal['end_cause']);
  }

  /**
   * Checks the existing history gate and detects overwritten revision text.
   *
   * @param array<string, mixed> $check
   *   The check with its seen revision ID and input fingerprint.
   * @param \Drupal\node\NodeInterface $report
   *   The current report.
   * @param \Drupal\Core\Session\AccountInterface $reader
   *   The authenticated city reader.
   *
   * @return array{bool, bool}
   *   Whether the revision exists and can be opened as the checked text.
   */
  private function revision(array $check, NodeInterface $report, AccountInterface $reader): array {
    /** @var \Drupal\node\NodeStorageInterface $storage */
    $storage = $this->entities->getStorage('node');
    $revision = $storage->loadRevision((int) $check['seen_revision']);
    if (!$revision instanceof NodeInterface || $revision->id() !== $report->id()) {
      return [FALSE, FALSE];
    }
    $revision = $revision->getUntranslated();
    $canOpen = $this->history->accessNode($revision, $reader)->isAllowed()
      && $revision->access('view', $reader)
      && ($revision->isDefaultRevision() || $revision->access('view revision', $reader))
      && $revision->hasField('body') && $revision->get('body')->access('view', $reader)
      && hash_equals($check['text_fingerprint'], hash('sha256', AgentReportVisibility::bodyText($revision)));
    return [TRUE, $canOpen];
  }

}
