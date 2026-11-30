<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Database\Connection;

/**
 * Reads proposals and retained decision blocks.
 */
final class ProposalStore {

  public const CATEGORY_CAPABILITY = 'category';

  /**
   * Constructs the proposal store.
   */
  public function __construct(private readonly Connection $database) {}

  /**
   * Finds the proposal open for this report at the time of capture.
   *
   * @return array{id: int, city: int, proposed_category: int, source_category: ?int, source_category_name: ?string, source_revision: ?int, offices: list<int>}|null
   *   The open proposal, if any.
   */
  public function findOpen(int $nid, string $capability, bool $lock = FALSE): ?array {
    $query = $this->database->select('markaspot_agent_proposal', 'proposal')
      ->fields('proposal', [
        'id', 'root_jurisdiction', 'proposed_category', 'source_category', 'source_category_name', 'source_revision', 'offices',
      ])
      ->condition('nid', $nid)
      ->condition('capability', $capability)
      ->condition('open_slot', 1);
    if ($lock) {
      $query->forUpdate();
    }
    $proposal = $query->execute()->fetchAssoc();
    return $proposal === FALSE ? NULL : [
      'id' => (int) $proposal['id'],
      'city' => (int) $proposal['root_jurisdiction'],
      'proposed_category' => (int) $proposal['proposed_category'],
      'source_category' => isset($proposal['source_category']) ? (int) $proposal['source_category'] : NULL,
      'source_category_name' => $proposal['source_category_name'],
      'source_revision' => isset($proposal['source_revision']) ? (int) $proposal['source_revision'] : NULL,
      'offices' => json_decode($proposal['offices'] ?? '[]', TRUE, flags: JSON_THROW_ON_ERROR),
    ];
  }

  /**
   * Returns report IDs with an open proposal and a recorded source category.
   *
   * @return iterable<int>
   *   Report IDs, including proposals that started without a category.
   */
  public function recoveryCandidates(string $capability): iterable {
    $query = $this->database->select('markaspot_agent_proposal', 'proposal');
    $result = $query->fields('proposal', ['nid'])
      ->condition('capability', $capability)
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
  public function isTargetBlocked(int $nid, int $category, string $capability, bool $lock = FALSE): bool {
    $blocks = $this->database->select('markaspot_agent_decision_block', 'decision');
    $proposal = $blocks->innerJoin('markaspot_agent_proposal', 'proposal', 'proposal.id = decision.proposal_id');
    $blocks->fields('decision', ['category_id'])->condition('decision.nid', $nid)
      ->condition('decision.category_id', $category)->condition("$proposal.capability", $capability)->range(0, 1);
    if ($lock) {
      $blocks->forUpdate();
    }
    return $blocks->execute()->fetchField() !== FALSE;
  }

  /**
   * Checks for a reason that can outlive its originating check.
   */
  public function hasStoredReason(int $report): bool {
    return $this->database->select('markaspot_agent_proposal', 'proposal')->fields('proposal', ['id'])
      ->condition('nid', $report)->isNotNull('reasoning')->range(0, 1)->execute()->fetchField() !== FALSE;
  }

  /**
   * Finds open proposals recorded for the addressed root.
   *
   * @param int $root
   *   The root jurisdiction ID.
   * @param string $capability
   *   The capability being read.
   * @param list<int|string>|null $reportIds
   *   The requested report IDs, or NULL for the whole root.
   *
   * @return array<int, array{target: int, source: ?int, fingerprint: ?string}>
   *   Open proposal inputs keyed by report ID.
   */
  public function openInputs(int $root, string $capability, ?array $reportIds = NULL): array {
    if ($reportIds === []) {
      return [];
    }
    $query = $this->database->select('markaspot_agent_proposal', 'proposal')
      ->fields('proposal', ['nid', 'proposed_category', 'source_category', 'text_fingerprint'])
      ->condition('root_jurisdiction', $root)
      ->condition('capability', $capability)
      ->condition('open_slot', 1);
    if ($reportIds !== NULL) {
      $query->condition('nid', $reportIds, 'IN');
    }
    $inputs = [];
    foreach ($query->execute() as $row) {
      $inputs[(int) $row->nid] = [
        'target' => (int) $row->proposed_category,
        'source' => $row->source_category === NULL ? NULL : (int) $row->source_category,
        'fingerprint' => $row->text_fingerprint,
      ];
    }
    return $inputs;
  }

  /**
   * Selects the requested reports with open proposals in the addressed root.
   *
   * @param int $root
   *   The addressed root jurisdiction ID.
   * @param string $capability
   *   The capability being read.
   * @param list<string> $uuids
   *   The requested report UUIDs.
   *
   * @return list<int>
   *   The matching report IDs.
   */
  public function openReportIdsForUuids(int $root, string $capability, array $uuids): array {
    if ($uuids === []) {
      return [];
    }
    $query = $this->database->select('markaspot_agent_proposal', 'proposal');
    $node = $query->innerJoin('node', 'report', 'report.nid = proposal.nid');
    return array_map('intval', $query->fields('proposal', ['nid'])
      ->condition('proposal.root_jurisdiction', $root)
      ->condition('proposal.capability', $capability)
      ->condition('proposal.open_slot', 1)
      ->condition("$node.type", 'service_request')
      ->condition("$node.uuid", $uuids, 'IN')
      ->execute()->fetchCol());
  }

}
