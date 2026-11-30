<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;

/**
 * Stores category proposals and their decision events.
 */
final class ProposalStore {

  private const CATEGORY_CAPABILITY = 'category';
  private const LATE_CATEGORY_CHANGE = 'category_change_detected_late';

  /**
   * Constructs the proposal store.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Finds the proposal open for this report at the time of capture.
   *
   * @return array{id: int, proposed_category: int, source_category: ?int, source_revision: ?int}|null
   *   The open proposal, if any.
   */
  public function findOpen(int $nid): ?array {
    $proposal = $this->database->select('markaspot_agent_proposal', 'proposal')
      ->fields('proposal', ['id', 'proposed_category', 'source_category', 'source_revision'])
      ->condition('nid', $nid)
      ->condition('capability', self::CATEGORY_CAPABILITY)
      ->condition('open_slot', 1)
      ->execute()
      ->fetchAssoc();
    return $proposal === FALSE ? NULL : [
      'id' => (int) $proposal['id'],
      'proposed_category' => (int) $proposal['proposed_category'],
      'source_category' => isset($proposal['source_category']) ? (int) $proposal['source_category'] : NULL,
      'source_revision' => isset($proposal['source_revision']) ? (int) $proposal['source_revision'] : NULL,
    ];
  }

  /**
   * Returns report IDs with an open proposal and a recorded source category.
   *
   * @return iterable<int>
   *   Report IDs, including proposals that started without a category.
   */
  public function recoveryCandidates(): iterable {
    $query = $this->database->select('markaspot_agent_proposal', 'proposal');
    $result = $query->fields('proposal', ['nid'])
      ->condition('capability', self::CATEGORY_CAPABILITY)
      ->condition('open_slot', 1)
      ->condition($query->orConditionGroup()->isNotNull('source_category')->isNotNull('source_revision'))
      ->execute();
    while (($nid = $result->fetchField()) !== FALSE) {
      yield (int) $nid;
    }
  }

  /**
   * Checks whether a retained decision blocks this target for the report.
   */
  public function isTargetBlocked(int $nid, int $category, string $capability = self::CATEGORY_CAPABILITY, bool $lock = FALSE): bool {
    $blocks = $this->database->select('markaspot_agent_decision_block', 'decision');
    $proposal = $blocks->innerJoin('markaspot_agent_proposal', 'proposal', 'proposal.id = decision.proposal_id');
    $blocks->fields('decision', ['category_id'])->condition('decision.nid', $nid)
      ->condition('decision.category_id', $category)->condition("$proposal.capability", $capability)->range(0, 1);
    if ($lock) {
      $blocks->forUpdate();
    }
    $block = $blocks->execute()->fetchField();
    if ($block !== FALSE) {
      return TRUE;
    }

    // The proof writers still retain their decisions directly on proposals.
    $query = $this->database->select('markaspot_agent_proposal', 'proposal');
    $saved = $query->orConditionGroup()->condition('end_kind', ['accepted', 'set_manually'], 'IN')
      ->condition($query->andConditionGroup()->condition('end_kind', 'obsolete')->condition('end_cause', self::LATE_CATEGORY_CHANGE));
    $savedCategory = $query->orConditionGroup()->condition('source_category', $category)->condition('proposed_category', $category);
    $rejected = $query->andConditionGroup()->condition('end_kind', 'rejected')->condition('proposed_category', $category);
    $query->fields('proposal', ['id'])
      ->condition('nid', $nid)
      ->condition('capability', $capability)
      ->isNull('end_actor')
      ->isNull('open_slot')
      ->condition($query->orConditionGroup()->condition($query->andConditionGroup()->condition($saved)->condition($savedCategory))->condition($rejected))
      ->range(0, 1);
    if ($lock) {
      $query->forUpdate();
    }
    return $query->execute()->fetchField() !== FALSE;
  }

  /**
   * Finds open proposals recorded for the addressed root.
   *
   * @param int $root
   *   The root jurisdiction ID.
   * @param list<int|string>|null $reportIds
   *   The requested report IDs, or NULL for the whole root.
   *
   * @return array<int, int>
   *   Proposed category IDs keyed by report ID.
   */
  public function openTargets(int $root, ?array $reportIds = NULL): array {
    if ($reportIds === []) {
      return [];
    }
    $query = $this->database->select('markaspot_agent_proposal', 'proposal')
      ->fields('proposal', ['nid', 'proposed_category'])
      ->condition('root_jurisdiction', $root)
      ->condition('capability', self::CATEGORY_CAPABILITY)
      ->condition('open_slot', 1);
    if ($reportIds !== NULL) {
      $query->condition('nid', $reportIds, 'IN');
    }
    return array_map('intval', $query->execute()->fetchAllKeyed());
  }

  /**
   * Selects the requested reports with open proposals in the addressed root.
   *
   * @param int $root
   *   The addressed root jurisdiction ID.
   * @param list<string> $uuids
   *   The requested report UUIDs.
   *
   * @return list<int>
   *   The matching report IDs.
   */
  public function openReportIdsForUuids(int $root, array $uuids): array {
    if ($uuids === []) {
      return [];
    }
    $query = $this->database->select('markaspot_agent_proposal', 'proposal');
    $node = $query->innerJoin('node', 'report', 'report.nid = proposal.nid');
    return array_map('intval', $query->fields('proposal', ['nid'])
      ->condition('proposal.root_jurisdiction', $root)
      ->condition('proposal.capability', self::CATEGORY_CAPABILITY)
      ->condition('proposal.open_slot', 1)
      ->condition("$node.type", 'service_request')
      ->condition("$node.uuid", $uuids, 'IN')
      ->execute()->fetchCol());
  }

  /**
   * Ends the open proposal if it is still open at the time of the write.
   *
   * @param array{id: int, proposed_category: int, source_category: ?int, source_revision: ?int} $proposal
   *   The proposal that was open at capture.
   * @param int $revision
   *   The outer save's revision ID.
   * @param int|string $actor
   *   The acting account ID or the system path code.
   * @param int|null $oldCategory
   *   The category before the save.
   * @param int|null $newCategory
   *   The final stored category.
   * @param list<int> $oldOffices
   *   The offices before the save.
   * @param list<int> $newOffices
   *   The final stored offices.
   */
  public function end(
    array $proposal,
    int $revision,
    int|string $actor,
    ?int $oldCategory,
    ?int $newCategory,
    array $oldOffices,
    array $newOffices,
  ): void {
    $person = is_int($actor);
    $kind = match (TRUE) {
      !$person => 'obsolete',
      $newCategory === $proposal['proposed_category'] => 'accepted',
      default => 'set_manually',
    };
    $cause = $person ? NULL : 'category_changed_automatically';
    $this->writeEnd($proposal['id'], $kind, $cause, $revision, $actor, $oldCategory, $newCategory, $oldOffices, $newOffices);
  }

  /**
   * Records a late category change in the caller's recovery transaction.
   *
   * @param int $id
   *   The proposal ID.
   * @param int|null $revision
   *   The saving revision, or NULL when it is unavailable.
   * @param int|null $oldCategory
   *   The proposal's original category.
   * @param int|null $newCategory
   *   The category found by recovery.
   * @param list<int> $oldOffices
   *   The offices before the change, if available.
   * @param list<int> $newOffices
   *   The offices found by recovery.
   */
  public function endLateCategoryChange(int $id, ?int $revision, ?int $oldCategory, ?int $newCategory, array $oldOffices, array $newOffices): void {
    $this->writeEnd($id, 'obsolete', self::LATE_CATEGORY_CHANGE, $revision, 'cron', $oldCategory, $newCategory, $oldOffices, $newOffices);
  }

  /**
   * Writes one end and its event if the proposal is still open.
   *
   * @param int $id
   *   The proposal ID.
   * @param string $kind
   *   The decision kind code.
   * @param string|null $cause
   *   The cause code, if applicable.
   * @param int|null $revision
   *   The saving revision, if available.
   * @param int|string $actor
   *   The account ID or system path code.
   * @param int|null $oldCategory
   *   The category before the change.
   * @param int|null $newCategory
   *   The category after the change.
   * @param list<int> $oldOffices
   *   The offices before the change.
   * @param list<int> $newOffices
   *   The offices after the change.
   */
  private function writeEnd(int $id, string $kind, ?string $cause, ?int $revision, int|string $actor, ?int $oldCategory, ?int $newCategory, array $oldOffices, array $newOffices): void {
    $person = is_int($actor);
    $now = $this->time->getCurrentTime();

    $ended = $this->database->update('markaspot_agent_proposal')
      ->fields([
        'open_slot' => NULL,
        'end_kind' => $kind,
        'end_cause' => $cause,
        'ended_at' => $now,
        'chosen_category' => $person ? $newCategory : NULL,
      ])
      ->condition('id', $id)
      ->condition('open_slot', 1)
      ->execute();
    if ($ended === 1) {
      $this->database->insert('markaspot_agent_event')->fields([
        'proposal_id' => $id,
        'revision_id' => $revision,
        'actor_id' => $person ? $actor : NULL,
        'system_path' => $person ? NULL : $actor,
        'kind' => $kind,
        'cause' => $cause,
        'recorded_at' => $now,
        'category_before' => $oldCategory,
        'category_after' => $newCategory,
        'offices_before' => json_encode($oldOffices, JSON_THROW_ON_ERROR),
        'offices_after' => json_encode($newOffices, JSON_THROW_ON_ERROR),
      ])->execute();
    }
  }

}
