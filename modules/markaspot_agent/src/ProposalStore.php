<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Database\Connection;

/**
 * Reads proposals and retained decision blocks.
 *
 * @phpstan-type Basis array{id: int, proposed_category: int, source_category: ?int, source_revision: ?int, text_fingerprint: ?string}
 * @phpstan-type RejectionBasis array{revision: int, latest_revision: int, changed: int}
 * @phpstan-type DashboardProposal array{id: int, proposed_category: int, source_category: ?int, source_revision: ?int, text_fingerprint: ?string, city: int, open: bool, source_name: ?string, target_name: ?string, reason: ?string, end: ?string, ended_at: ?int, actor_kind: ?string, actor_id: ?int, affiliation: ?string, office_name: ?string, line_visible: bool}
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
   * @return (Basis&array{city: int, source_category_name: ?string, offices: list<int>})|null
   *   The open proposal, if any.
   */
  public function findOpen(int $nid, string $capability, bool $lock = FALSE): ?array {
    $query = $this->database->select('markaspot_agent_proposal', 'proposal')
      ->fields('proposal', [
        'id', 'root_jurisdiction', 'proposed_category', 'source_category', 'source_category_name', 'source_revision', 'text_fingerprint', 'offices',
      ])
      ->condition('nid', $nid)
      ->condition('capability', $capability)
      ->condition('open_slot', 1);
    if ($lock) {
      $query->forUpdate();
    }
    $proposal = $query->execute()->fetchAssoc();
    return $proposal === FALSE ? NULL : [
      'city' => (int) $proposal['root_jurisdiction'],
      'source_category_name' => $proposal['source_category_name'],
      'offices' => json_decode($proposal['offices'] ?? '[]', TRUE, flags: JSON_THROW_ON_ERROR),
    ] + self::basis($proposal);
  }

  /**
   * Reads the open proposal, or the most recent proposal if none is open.
   *
   * @return DashboardProposal|null
   *   The proposal bound to the report, including its recorded city.
   */
  public function dashboardProposal(int $report): ?array {
    $query = $this->database->select('markaspot_agent_proposal', 'proposal')
      ->fields('proposal', [
        'id', 'root_jurisdiction', 'source_category', 'source_category_name',
        'source_revision', 'text_fingerprint', 'proposed_category',
        'proposed_category_name', 'reasoning', 'open_slot', 'end_kind',
        'ended_at', 'end_actor', 'end_actor_id', 'affiliation',
        'affiliation_office_name', 'field_line_hidden',
      ])
      ->condition('nid', $report)
      ->condition('capability', self::CATEGORY_CAPABILITY);
    $open = $query->addExpression('COALESCE(open_slot, 0)', 'is_open');
    $row = $query->orderBy($open, 'DESC')->orderBy('id', 'DESC')->range(0, 1)->execute()->fetchAssoc();
    return $row === FALSE ? NULL : [
      'city' => (int) $row['root_jurisdiction'],
      'open' => $row['open_slot'] !== NULL,
      'source_name' => $row['source_category_name'],
      'target_name' => $row['proposed_category_name'],
      'reason' => $row['reasoning'],
      'end' => $row['end_kind'],
      'ended_at' => isset($row['ended_at']) ? (int) $row['ended_at'] : NULL,
      'actor_kind' => $row['end_actor'],
      'actor_id' => isset($row['end_actor_id']) ? (int) $row['end_actor_id'] : NULL,
      'affiliation' => $row['affiliation'],
      'office_name' => $row['affiliation_office_name'],
      'line_visible' => isset($row['field_line_hidden']) && (int) $row['field_line_hidden'] === 0,
    ] + self::basis($row);
  }

  /**
   * Permanently hides previously ended lines in the report write transaction.
   */
  public function hideFieldLines(int $report, string $capability): void {
    $this->database->update('markaspot_agent_proposal')->fields(['field_line_hidden' => 1])
      ->condition('nid', $report)->condition('capability', $capability)
      ->condition('field_line_hidden', 0)->execute();
  }

  /**
   * Returns report IDs with an open proposal.
   *
   * @return iterable<int>
   *   Report IDs, including proposals that started without a category.
   */
  public function recoveryCandidates(string $capability): iterable {
    $query = $this->database->select('markaspot_agent_proposal', 'proposal');
    $result = $query->fields('proposal', ['nid'])
      ->condition('capability', $capability)
      ->condition('open_slot', 1)
      ->execute();
    while (($nid = $result->fetchField()) !== FALSE) {
      yield (int) $nid;
    }
  }

  /**
   * Checks whether a retained decision blocks this target for the report.
   */
  public function isTargetBlocked(int $nid, int $category, string $capability, bool $lock = FALSE, ?int $ignoreRejection = NULL): bool {
    $blocks = $this->database->select('markaspot_agent_decision_block', 'decision');
    $proposal = $blocks->innerJoin('markaspot_agent_proposal', 'proposal', 'proposal.id = decision.proposal_id');
    $blocks->fields('decision', ['category_id'])->condition('decision.nid', $nid)
      ->condition('decision.category_id', $category)->condition("$proposal.capability", $capability)->range(0, 1);
    if ($ignoreRejection !== NULL) {
      $blocks->condition('decision.proposal_id', $ignoreRejection, '<>');
    }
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
   * @return array<int, Basis>
   *   Open proposal inputs keyed by report ID.
   */
  public function openInputs(int $root, string $capability, ?array $reportIds = NULL): array {
    if ($reportIds === []) {
      return [];
    }
    $query = $this->database->select('markaspot_agent_proposal', 'proposal')
      ->fields('proposal', ['nid', 'id', 'proposed_category', 'source_category', 'source_revision', 'text_fingerprint'])
      ->condition('root_jurisdiction', $root)
      ->condition('capability', $capability)
      ->condition('open_slot', 1);
    if ($reportIds !== NULL) {
      $query->condition('nid', $reportIds, 'IN');
    }
    $inputs = [];
    foreach ($query->execute() as $row) {
      $inputs[(int) $row->nid] = self::basis((array) $row);
    }
    return $inputs;
  }

  /**
   * Reads the immutable binding and current end of a decision target.
   *
   * @return (Basis&array{report: int, city: int, open: bool, end: ?string, actor: ?int, changed: bool, rejection: ?RejectionBasis})|null
   *   The bound proposal, if found.
   */
  public function decisionInput(int $id, bool $lock = FALSE): ?array {
    $query = $this->database->select('markaspot_agent_proposal', 'proposal')
      ->fields('proposal', [
        'nid', 'root_jurisdiction', 'id', 'proposed_category', 'source_category',
        'source_revision', 'text_fingerprint', 'open_slot', 'end_kind',
        'end_actor_id', 'rejection_changed', 'rejection_revision',
        'rejection_latest_revision', 'rejection_report_changed',
      ])
      ->condition('id', $id)->condition('capability', self::CATEGORY_CAPABILITY);
    if ($lock) {
      $query->forUpdate();
    }
    $row = $query->execute()->fetchAssoc();
    return $row === FALSE ? NULL : [
      'report' => (int) $row['nid'],
      'city' => (int) $row['root_jurisdiction'],
      'open' => $row['open_slot'] !== NULL,
      'end' => $row['end_kind'],
      'actor' => isset($row['end_actor_id']) ? (int) $row['end_actor_id'] : NULL,
      'changed' => (bool) ($row['rejection_changed'] ?? 1),
      'rejection' => isset($row['rejection_revision'], $row['rejection_latest_revision'], $row['rejection_report_changed']) ? [
        'revision' => (int) $row['rejection_revision'],
        'latest_revision' => (int) $row['rejection_latest_revision'],
        'changed' => (int) $row['rejection_report_changed'],
      ] : NULL,
    ] + self::basis($row);
  }

  /**
   * Reads the default save and newest revision under the report row lock.
   *
   * @return RejectionBasis|null
   *   The persisted save state, or NULL if the default is missing.
   */
  public function reportSaveState(int $report): ?array {
    $current = $this->database->select('node_field_data', 'report')
      ->fields('report', ['vid', 'changed'])
      ->condition('nid', $report)->condition('default_langcode', 1)
      ->execute()->fetchAssoc();
    if ($current === FALSE) {
      return NULL;
    }

    // A pending draft saved and deleted after rejection would escape this
    // check. Pending drafts require content moderation, which is not shipped.
    $latest = $this->database->select('node_revision', 'revision');
    $latest->addExpression('MAX(revision.vid)');
    $vid = (int) $latest->condition('nid', $report)->execute()->fetchField();
    return [
      'revision' => (int) $current['vid'],
      'latest_revision' => $vid,
      'changed' => (int) $current['changed'],
    ];
  }

  /**
   * Invalidates exact cron attribution when a report loses a retained revision.
   */
  public function recordRevisionDeletion(int $report, int $revision): void {
    $this->database->update('markaspot_agent_proposal')->fields(['recovery_revision_deleted' => 1])
      ->condition('nid', $report)->condition('open_slot', 1)
      ->condition('source_revision', $revision, '<=')->execute();
  }

  /**
   * Normalizes the source and target used for fresh validation.
   *
   * @param array<string, mixed> $row
   *   The selected proposal columns.
   *
   * @return Basis
   *   The proposal basis.
   */
  private static function basis(array $row): array {
    return [
      'id' => (int) $row['id'],
      'proposed_category' => (int) $row['proposed_category'],
      'source_category' => isset($row['source_category']) ? (int) $row['source_category'] : NULL,
      'source_revision' => isset($row['source_revision']) ? (int) $row['source_revision'] : NULL,
      'text_fingerprint' => $row['text_fingerprint'],
    ];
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
