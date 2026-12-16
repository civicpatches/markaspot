<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\markaspot_areas\Model\AreaResolutionResult;
use Drupal\node\NodeInterface;

/**
 * Records, reads, and purges immutable area routing decision audit rows.
 *
 * Treated as derived report location metadata:
 * - Immutable idempotent writes keyed by (nid, vid): identical retries succeed
 *   without altering the original timestamp, while conflicting rewrites fail.
 * - Strictly gated reads via AreaAccessPolicy::canViewDecision() checking BOTH
 *   the current default report and the exact recorded revision.
 * - Purged on report anonymization, archive erasure backfill, node/revision
 *   deletion, and scripts/scrub-pii.php.
 */
final class AreaDecisionRecorder {

  /**
   * Database table name.
   */
  public const TABLE = 'markaspot_areas_decision';

  /**
   * Constructs an AreaDecisionRecorder.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   Database connection.
   * @param \Drupal\markaspot_areas\Service\AreaAccessPolicy $accessPolicy
   *   Access policy service.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   System time service.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   Entity type manager for authoritative current & revision node loading.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly AreaAccessPolicy $accessPolicy,
    private readonly TimeInterface $time,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Persists an immutable routing decision idempotently for (nid, vid).
   *
   * Identical retries leave the original row and timestamp untouched. A
   * conflicting write for an already-recorded (nid, vid) is rejected.
   *
   * @param int $nid
   *   Service request node ID.
   * @param int $vid
   *   Persisted node revision ID on which the assignment was saved.
   * @param \Drupal\markaspot_areas\Model\AreaResolutionResult $result
   *   Resolver result.
   *
   * @throws \LogicException
   *   If an existing row for (nid, vid) contains a different decision payload.
   */
  public function recordDecision(int $nid, int $vid, AreaResolutionResult $result): void {
    if ($nid <= 0 || $vid <= 0 || $result->rootJurisdictionId === NULL) {
      return;
    }

    if ($result->outcome === AreaResolutionResult::OUTCOME_NOT_APPLICABLE && $result->areaSetRevisionId === NULL) {
      return;
    }

    $matchedJson = json_encode(array_values($result->matchedRuleUuids), JSON_THROW_ON_ERROR);
    $fields = [
      'nid' => $nid,
      'vid' => $vid,
      'root_jurisdiction_id' => $result->rootJurisdictionId,
      'area_set_revision_id' => $result->areaSetRevisionId,
      'outcome' => $result->outcome,
      'matched_rule_uuids' => $matchedJson,
      'winning_rule_uuid' => $result->winningRuleUuid,
      'assigned_org_gid' => $result->orgGid,
      'reason_code' => $result->reasonCode,
      'created' => $this->time->getRequestTime(),
    ];

    try {
      $this->database->insert(self::TABLE)
        ->fields($fields)
        ->execute();
      return;
    }
    catch (IntegrityConstraintViolationException $e) {
      // Unique (nid, vid) already exists: allow identical idempotent retry,
      // reject any conflicting mutation of the immutable audit record.
      $existing = $this->database->select(self::TABLE, 'd')
        ->fields('d')
        ->condition('d.nid', $nid)
        ->condition('d.vid', $vid)
        ->execute()
        ?->fetchAssoc();

      if (!is_array($existing) || !$this->matchesExistingRow($existing, $fields)) {
        throw new \LogicException(sprintf(
          'Conflicting area decision overwrite attempted for node %d revision %d.',
          $nid,
          $vid,
        ), 0, $e);
      }
    }
  }

  /**
   * Loads the recorded decision for a node (or specific revision) if allowed.
   *
   * Independently loads BOTH the current default report and the exact recorded
   * revision so revision access and cross-tenant moves are strictly enforced
   * regardless of which node revision object the caller passed.
   *
   * @param \Drupal\node\NodeInterface $node
   *   Service request node (or loaded revision).
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Requesting account.
   *
   * @return array<string, mixed>|null
   *   Decision record array, or NULL when absent or unauthorized.
   */
  public function loadDecisionForAccount(NodeInterface $node, AccountInterface $account): ?array {
    $nid = (int) $node->id();
    $vid = (int) $node->getRevisionId();
    if ($nid <= 0) {
      return NULL;
    }

    $nodeStorage = $this->entityTypeManager->getStorage('node');
    assert($nodeStorage instanceof RevisionableStorageInterface);
    $currentNode = $nodeStorage->load($nid);
    if (!$currentNode instanceof NodeInterface || $currentNode->bundle() !== 'service_request') {
      return NULL;
    }

    $query = $this->database->select(self::TABLE, 'd')
      ->fields('d')
      ->condition('d.nid', $nid);

    if (!$node->isDefaultRevision() && $vid > 0) {
      $query->condition('d.vid', $vid);
    }
    else {
      $query->orderBy('d.vid', 'DESC')->range(0, 1);
    }

    $row = $query->execute()?->fetchAssoc();
    if (!is_array($row)) {
      return NULL;
    }

    $recordedVid = (int) $row['vid'];
    $decisionRevision = $recordedVid === (int) $currentNode->getRevisionId()
      ? $currentNode
      : $nodeStorage->loadRevision($recordedVid);
    if (!$decisionRevision instanceof NodeInterface || (int) $decisionRevision->id() !== $nid) {
      return NULL;
    }

    $decisionRootId = (int) $row['root_jurisdiction_id'];
    if (!$this->accessPolicy->canViewDecision($account, $currentNode, $decisionRevision, $decisionRootId)) {
      return NULL;
    }

    $matched = json_decode((string) $row['matched_rule_uuids'], TRUE);
    return [
      'id' => (int) $row['id'],
      'nid' => (int) $row['nid'],
      'vid' => $recordedVid,
      'root_jurisdiction_id' => $decisionRootId,
      'area_set_revision_id' => $row['area_set_revision_id'] !== NULL ? (int) $row['area_set_revision_id'] : NULL,
      'outcome' => (string) $row['outcome'],
      'matched_rule_uuids' => is_array($matched) ? $matched : [],
      'winning_rule_uuid' => $row['winning_rule_uuid'] !== NULL ? (string) $row['winning_rule_uuid'] : NULL,
      'assigned_org_gid' => $row['assigned_org_gid'] !== NULL ? (int) $row['assigned_org_gid'] : NULL,
      'reason_code' => (string) $row['reason_code'],
      'created' => (int) $row['created'],
    ];
  }

  /**
   * Returns TRUE if at least one routing decision row exists for a node.
   *
   * @param int $nid
   *   Service request node ID.
   *
   * @return bool
   *   TRUE when a recorded decision exists for this node.
   */
  public function hasDecisionForNode(int $nid): bool {
    if ($nid <= 0) {
      return FALSE;
    }

    $found = $this->database->select(self::TABLE, 'd')
      ->fields('d', ['id'])
      ->condition('d.nid', $nid)
      ->range(0, 1)
      ->execute()
      ?->fetchField();

    return $found !== FALSE;
  }

  /**
   * Purges all decision records belonging to a node (idempotent).
   *
   * Called on node deletion and report anonymization.
   *
   * @param int $nid
   *   Service request node ID.
   */
  public function purgeForNode(int $nid): void {
    if ($nid <= 0) {
      return;
    }
    $this->database->delete(self::TABLE)
      ->condition('nid', $nid)
      ->execute();
  }

  /**
   * Purges decision records belonging to a deleted node revision.
   *
   * @param int $vid
   *   Node revision ID.
   */
  public function purgeForRevision(int $vid): void {
    if ($vid <= 0) {
      return;
    }
    $this->database->delete(self::TABLE)
      ->condition('vid', $vid)
      ->execute();
  }

  /**
   * Finds archived report NIDs that still retain decision rows (backfill hook).
   *
   * @param \Drupal\Core\Database\Query\SelectInterface $archivedNids
   *   Subquery of archived service request node IDs.
   * @param int $afterNid
   *   Only return NIDs strictly greater than this cursor.
   * @param int|null $limit
   *   Optional result limit.
   *
   * @return int[]
   *   Ascending list of node IDs needing erasure.
   */
  public function findPendingErasureNids(SelectInterface $archivedNids, int $afterNid, ?int $limit): array {
    $query = $this->database->select(self::TABLE, 'd')
      ->fields('d', ['nid'])
      ->condition('d.nid', $archivedNids, 'IN')
      ->condition('d.nid', $afterNid, '>')
      ->distinct()
      ->orderBy('d.nid', 'ASC');

    if ($limit !== NULL) {
      $query->range(0, $limit);
    }

    $col = $query->execute()?->fetchCol() ?? [];
    return array_map('intval', $col);
  }

  /**
   * Compares an existing decision row with a retry payload (ignoring created).
   *
   * @param array<string, mixed> $existing
   *   Row fetched from markaspot_areas_decision.
   * @param array<string, mixed> $candidate
   *   Candidate insert fields.
   *
   * @return bool
   *   TRUE when all semantic decision columns match identically.
   */
  private function matchesExistingRow(array $existing, array $candidate): bool {
    $intOrNull = static fn(mixed $v): ?int => ($v === NULL || $v === '') ? NULL : (int) $v;
    $strOrNull = static fn(mixed $v): ?string => $v === NULL ? NULL : (string) $v;

    return (int) $existing['root_jurisdiction_id'] === (int) $candidate['root_jurisdiction_id']
      && $intOrNull($existing['area_set_revision_id']) === $intOrNull($candidate['area_set_revision_id'])
      && (string) $existing['outcome'] === (string) $candidate['outcome']
      && (string) $existing['matched_rule_uuids'] === (string) $candidate['matched_rule_uuids']
      && $strOrNull($existing['winning_rule_uuid']) === $strOrNull($candidate['winning_rule_uuid'])
      && $intOrNull($existing['assigned_org_gid']) === $intOrNull($candidate['assigned_org_gid'])
      && (string) $existing['reason_code'] === (string) $candidate['reason_code'];
  }

}
