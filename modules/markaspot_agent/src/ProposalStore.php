<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Database\Connection;

/**
 * Reads proposals and retained decision blocks.
 *
 * @phpstan-type Basis array{id: int, capability: string, proposed_category: ?int, target_nid: ?int, target_report_number: ?string, distance_meters: ?int, source_category: ?int, source_revision: ?int, text_fingerprint: ?string}
 * @phpstan-type RejectionBasis array{revision: int, latest_revision: int, changed: int}
 * @phpstan-type DashboardProposal array{id: int, capability: string, proposed_category: ?int, target_nid: ?int, target_report_number: ?string, distance_meters: ?int, source_category: ?int, source_revision: ?int, text_fingerprint: ?string, open: bool, source_name: ?string, target_name: ?string, reason: ?string, end: ?string, ended_at: ?int, actor_kind: ?string, actor_id: ?int, affiliation: ?string, office_name: ?string, line_revision: ?int}
 */
final class ProposalStore {

  public const CATEGORY_CAPABILITY = 'category';
  public const DUPLICATE_CAPABILITY = 'duplicate';
  public const CAPABILITIES = [self::CATEGORY_CAPABILITY, self::DUPLICATE_CAPABILITY];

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
        'id', 'capability', 'root_jurisdiction', 'proposed_category', 'target_nid', 'target_report_number', 'distance_meters',
        'source_category', 'source_category_name', 'source_revision', 'text_fingerprint', 'offices',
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
   * Reads the open or most recent proposal recorded for the report's city.
   *
   * @return DashboardProposal|null
   *   The proposal bound to the report and city.
   */
  public function dashboardProposal(int $report, int $city, string $capability = self::CATEGORY_CAPABILITY): ?array {
    $query = $this->database->select('markaspot_agent_proposal', 'proposal')
      ->fields('proposal', [
        'id', 'capability', 'source_category', 'source_category_name',
        'source_revision', 'text_fingerprint', 'proposed_category',
        'proposed_category_name', 'target_nid', 'target_report_number',
        'distance_meters', 'reasoning', 'open_slot', 'end_kind',
        'ended_at', 'end_actor', 'end_actor_id', 'affiliation',
        'affiliation_office_name', 'field_line_hidden', 'field_line_revision',
      ])
      ->condition('nid', $report)
      ->condition('root_jurisdiction', $city)
      ->condition('capability', $capability);
    $open = $query->addExpression('COALESCE(open_slot, 0)', 'is_open');
    $row = $query->orderBy($open, 'DESC')->orderBy('id', 'DESC')->range(0, 1)->execute()->fetchAssoc();
    return $row === FALSE ? NULL : [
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
      'line_revision' => isset($row['field_line_revision'], $row['field_line_hidden']) && (int) $row['field_line_hidden'] === 0
        ? (int) $row['field_line_revision'] : NULL,
    ] + self::basis($row);
  }

  /**
   * Permanently hides previously ended lines in the report write transaction.
   */
  public function hideFieldLines(int $report, string $capability, ?int $exceptRevision = NULL): void {
    $query = $this->database->update('markaspot_agent_proposal')
      ->fields(['field_line_hidden' => 1, 'field_line_revision' => NULL, 'end_actor_id' => NULL])
      ->condition('nid', $report)->condition('capability', $capability)
      ->condition('field_line_hidden', 0);
    if ($exceptRevision !== NULL) {
      $query->condition($query->orConditionGroup()
        ->isNull('field_line_revision')->condition('field_line_revision', $exceptRevision, '<>'));
    }
    $query->execute();
  }

  /**
   * Checks for a line even after the check or its reasoning has expired.
   */
  public function hasFieldLine(int $report, string $capability, ?int $exceptRevision = NULL): bool {
    $query = $this->database->select('markaspot_agent_proposal', 'proposal')->fields('proposal', ['id'])
      ->condition('nid', $report)->condition('capability', $capability)
      ->condition('field_line_hidden', 0);
    if ($exceptRevision !== NULL) {
      $query->condition($query->orConditionGroup()
        ->isNull('field_line_revision')->condition('field_line_revision', $exceptRevision, '<>'));
    }
    return $query->range(0, 1)->execute()->fetchField() !== FALSE;
  }

  /**
   * Advances the verification only when it covered the previous default.
   */
  public function verifyFieldLines(int $report, string $capability, int $previous, int $revision): void {
    $this->hideFieldLines($report, $capability, $previous);
    $this->database->update('markaspot_agent_proposal')->fields(['field_line_revision' => $revision])
      ->condition('nid', $report)->condition('capability', $capability)
      ->condition('field_line_hidden', 0)->condition('field_line_revision', $previous)->execute();
  }

  /**
   * Reads the current default revision.
   */
  public function defaultRevision(int $report): ?int {
    $revision = $this->database->select('node_field_data', 'report')->fields('report', ['vid'])
      ->condition('nid', $report)->condition('default_langcode', 1)->execute()->fetchField();
    return $revision === FALSE ? NULL : (int) $revision;
  }

  /**
   * Reads the default revision and its text together without locking the node.
   *
   * @return array{revision: int, fingerprint: string}|null
   *   The default revision's text basis, when available.
   */
  public function defaultLineBasis(int $report): ?array {
    try {
      if (!$this->database->schema()->tableExists('node__body')) {
        return NULL;
      }
      $query = $this->database->select('node_field_data', 'report');
      $body = $query->leftJoin('node__body', 'body', '%alias.entity_id = report.nid AND %alias.revision_id = report.vid AND %alias.langcode = report.langcode AND %alias.deleted = 0 AND %alias.delta = 0');
      $row = $query->fields('report', ['vid'])
        ->fields($body, ['body_value', 'body_format'])
        ->condition('report.nid', $report)
        ->condition('report.default_langcode', 1)->execute()->fetchAssoc();
    }
    catch (\Exception) {
      return NULL;
    }
    return $row === FALSE ? NULL : [
      'revision' => (int) $row['vid'],
      'fingerprint' => hash('sha256', AgentReportVisibility::normalizeBodyText((string) $row['body_value'], $row['body_format'])),
    ];
  }

  /**
   * Returns report IDs with open proposals or unverified ended lines.
   *
   * @return iterable<int>
   *   Report IDs to recheck under the report lock.
   */
  public function recoveryCandidates(string $capability): iterable {
    $query = $this->database->select('markaspot_agent_proposal', 'proposal');
    $report = $query->leftJoin('node_field_data', 'report', '%alias.nid = proposal.nid AND %alias.default_langcode = 1');
    $staleLine = $query->andConditionGroup()->isNull('proposal.open_slot')
      ->condition('proposal.field_line_hidden', 0)
      ->condition($query->orConditionGroup()
        ->isNull('proposal.field_line_revision')->isNull("$report.vid")
        ->where("proposal.field_line_revision <> $report.vid"));
    $result = $query->fields('proposal', ['nid'])
      ->condition('proposal.capability', $capability)
      ->condition($query->orConditionGroup()->condition('proposal.open_slot', 1)->condition($staleLine))
      ->distinct()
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
    $query = $this->database->select('markaspot_agent_proposal', 'proposal')->fields('proposal', ['id'])
      ->isNotNull('reasoning')
      ->range(0, 1);
    $query->condition($query->orConditionGroup()
      ->condition('nid', $report)
      ->condition($query->andConditionGroup()
        ->condition('capability', self::DUPLICATE_CAPABILITY)
        ->condition('target_nid', $report)));
    return $query->execute()->fetchField() !== FALSE;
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
   * @return array<int, Basis&array{source_name: ?string, target_name: ?string, reason: ?string, proposed_at: int}>
   *   Open proposal inputs keyed by report ID.
   */
  public function openInputs(int $root, string $capability, ?array $reportIds = NULL): array {
    if ($reportIds === []) {
      return [];
    }
    $query = $this->database->select('markaspot_agent_proposal', 'proposal')
      ->fields('proposal', [
        'nid', 'id', 'capability', 'proposed_category', 'target_nid',
        'target_report_number', 'distance_meters', 'source_category',
        'source_revision', 'text_fingerprint', 'source_category_name',
        'proposed_category_name', 'reasoning', 'created_at',
      ])
      ->condition('root_jurisdiction', $root)
      ->condition('capability', $capability)
      ->condition('open_slot', 1);
    if ($reportIds !== NULL) {
      $query->condition('nid', $reportIds, 'IN');
    }
    $inputs = [];
    foreach ($query->execute() as $row) {
      $inputs[(int) $row->nid] = self::basis((array) $row) + [
        'source_name' => $row->source_category_name,
        'target_name' => $row->proposed_category_name,
        'reason' => $row->reasoning,
        'proposed_at' => (int) $row->created_at,
      ];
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
        'nid', 'root_jurisdiction', 'id', 'capability', 'proposed_category',
        'target_nid', 'target_report_number', 'distance_meters',
        'source_category', 'source_revision', 'text_fingerprint', 'open_slot',
        'end_kind', 'end_actor_id', 'rejection_changed', 'rejection_revision',
        'rejection_latest_revision', 'rejection_report_changed',
      ])
      ->condition('id', $id)->condition('capability', self::CAPABILITIES, 'IN');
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
      'capability' => (string) ($row['capability'] ?? self::CATEGORY_CAPABILITY),
      'proposed_category' => isset($row['proposed_category']) ? (int) $row['proposed_category'] : NULL,
      'target_nid' => isset($row['target_nid']) ? (int) $row['target_nid'] : NULL,
      'target_report_number' => $row['target_report_number'] ?? NULL,
      'distance_meters' => isset($row['distance_meters']) ? (int) $row['distance_meters'] : NULL,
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
