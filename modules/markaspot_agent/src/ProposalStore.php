<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;

/**
 * Writes a proposal end and its event in the report save transaction.
 */
final class ProposalStore {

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
   * @return array{id: int, proposed_category: int}|null
   *   The open proposal, if any.
   */
  public function findOpen(int $nid): ?array {
    $proposal = $this->database->select('markaspot_agent_proposal', 'proposal')
      ->fields('proposal', ['id', 'proposed_category'])
      ->condition('nid', $nid)
      ->condition('open_slot', 1)
      ->execute()
      ->fetchAssoc();
    return $proposal === FALSE ? NULL : [
      'id' => (int) $proposal['id'],
      'proposed_category' => (int) $proposal['proposed_category'],
    ];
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
      ->condition('open_slot', 1);
    if ($reportIds !== NULL) {
      $query->condition('nid', $reportIds, 'IN');
    }
    return array_map('intval', $query->execute()->fetchAllKeyed());
  }

  /**
   * Ends the open proposal if it is still open at the time of the write.
   *
   * @param array{id: int, proposed_category: int} $proposal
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
    $now = $this->time->getCurrentTime();

    $ended = $this->database->update('markaspot_agent_proposal')
      ->fields([
        'open_slot' => NULL,
        'end_kind' => $kind,
        'end_cause' => $cause,
        'ended_at' => $now,
        'chosen_category' => $person ? $newCategory : NULL,
      ])
      ->condition('id', $proposal['id'])
      ->condition('open_slot', 1)
      ->execute();
    if ($ended === 1) {
      $this->database->insert('markaspot_agent_event')->fields([
        'proposal_id' => $proposal['id'],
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
