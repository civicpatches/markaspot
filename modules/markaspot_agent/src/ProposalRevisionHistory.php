<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;
use Drupal\node\NodeStorageInterface;

/**
 * Checks retained report revisions for recovery and undo decisions.
 *
 * @phpstan-import-type RejectionBasis from \Drupal\markaspot_agent\ProposalStore
 */
final class ProposalRevisionHistory {

  /**
   * Constructs the report history reader.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
  ) {}

  /**
   * Captures the current report basis at rejection.
   *
   * @return RejectionBasis
   *   Evidence to compare with the current report and retained revisions.
   */
  public static function rejectionBasis(NodeInterface $report): array {
    $report = $report->getUntranslated();
    return [
      'revision' => (int) $report->getRevisionId(),
      'category' => AgentCategoryCatalog::current($report),
      'fingerprint' => hash('sha256', AgentReportVisibility::bodyText($report)),
      'changed' => (int) $report->getChangedTime(),
    ];
  }

  /**
   * Verifies the current report and its retained history from the rejection.
   *
   * @param \Drupal\node\NodeInterface $report
   *   The current default report, loaded under the report lock.
   * @param RejectionBasis|null $basis
   *   The default revision and its basis as recorded at rejection.
   * @param int|null $rejectedAt
   *   The rejection time, in seconds since the Unix epoch.
   */
  public function retainsRejectionBasis(NodeInterface $report, ?array $basis, ?int $rejectedAt): bool {
    if ($basis === NULL || $rejectedAt === NULL || $basis['revision'] <= 0) {
      return FALSE;
    }
    $current = (int) $report->getRevisionId();
    if ($current < $basis['revision'] || !$this->matchesRejectionBasis($report, $basis, $rejectedAt)) {
      return FALSE;
    }

    // Include pending revisions: their basis must also remain provable.
    $retained = $this->database->select('node_revision', 'revision')->fields('revision', ['vid'])
      ->condition('nid', $report->id())->condition('vid', $basis['revision'], '>=')
      ->orderBy('vid')->execute()->fetchCol();
    $ids = array_map('intval', $retained);
    if (($ids[0] ?? NULL) !== $basis['revision'] || !in_array($current, $ids, TRUE)
      || $this->hasRevisionGap($basis['revision'], (int) end($ids))) {
      return FALSE;
    }

    /** @var \Drupal\node\NodeStorageInterface $storage */
    $storage = $this->entities->getStorage('node');
    foreach ($ids as $id) {
      if ($id === $current) {
        continue;
      }
      $revision = $storage->loadRevisionUnchanged($id);
      if (!$revision instanceof NodeInterface || !$this->matchesRejectionBasis($revision, $basis, $rejectedAt)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Checks a snapshot for basis changes or evidence of an in-place save.
   *
   * @param \Drupal\node\NodeInterface $report
   *   The current report or a retained revision.
   * @param RejectionBasis $basis
   *   The recorded rejection basis.
   * @param int $rejectedAt
   *   The time at which the basis was recorded.
   */
  private function matchesRejectionBasis(NodeInterface $report, array $basis, int $rejectedAt): bool {
    $snapshot = self::rejectionBasis($report);
    return $snapshot['category'] === $basis['category']
      && $snapshot['fingerprint'] === $basis['fingerprint']
      && ($snapshot['revision'] !== $basis['revision'] || $snapshot['changed'] === $basis['changed'])
      && $snapshot['changed'] <= max($rejectedAt, (int) $report->getRevisionCreationTime());
  }

  /**
   * Locates a retained departure and its preceding default revision.
   *
   * @param \Drupal\node\NodeStorageInterface $storage
   *   The report storage.
   * @param \Drupal\node\NodeInterface $stored
   *   The current default report.
   * @param array{source_category: ?int, source_revision: ?int} $proposal
   *   The category and revision recorded at opening.
   *
   * @return array{?\Drupal\node\NodeInterface, ?\Drupal\node\NodeInterface}
   *   The established predecessor and the observed changed report.
   */
  public function retainedCategoryChange(NodeStorageInterface $storage, NodeInterface $stored, array $proposal): array {
    $sourceCategory = $proposal['source_category'];
    $sourceRevision = $proposal['source_revision'];
    $current = (int) $stored->getRevisionId();
    $onSource = AgentCategoryCatalog::current($stored) === $sourceCategory;
    $after = $onSource ? NULL : $stored;
    $firstChanged = $onSource ? NULL : $current;
    if ($sourceRevision === NULL || (!$onSource && $current <= $sourceRevision)) {
      return [NULL, $after];
    }

    $query = $this->database->select('node_revision', 'revision')->fields('revision', ['vid'])
      ->condition('nid', $stored->id())->condition('revision_default', 1)
      ->condition('vid', $sourceRevision, '>=')->orderBy('vid', 'DESC');
    foreach ($query->execute()->fetchCol() as $id) {
      $id = (int) $id;
      if (!$onSource && $id > $current) {
        return [NULL, $after];
      }
      if ($id === $current) {
        continue;
      }
      $revision = $storage->loadRevisionUnchanged($id);
      if (!$revision instanceof NodeInterface) {
        return [NULL, $after];
      }
      $category = AgentCategoryCatalog::current($revision);
      if ($category === $sourceCategory) {
        if ($firstChanged !== NULL) {
          $before = $this->hasRevisionGap($id, $firstChanged) ? NULL : $revision;
          return [$before, $after];
        }
      }
      elseif ($id > $sourceRevision) {
        // Keep the last changed snapshot, including subsequent Group routing.
        $after ??= $revision;
        $firstChanged = $id;
      }
    }
    return [NULL, $after];
  }

  /**
   * Attributes recovery only to a single newer, unambiguous default revision.
   *
   * @param \Drupal\node\NodeInterface $stored
   *   The report's current default revision.
   * @param int|null $source
   *   The proposal's original revision.
   *
   * @return int|null
   *   The saving revision when it can be attributed.
   */
  public function categoryChangeRevision(NodeInterface $stored, ?int $source): ?int {
    $current = (int) $stored->getRevisionId();
    if ($source === NULL || $source >= $current) {
      return NULL;
    }

    $history = $this->database->select('node_revision', 'revision');
    $otherRevisions = $history->fields('revision', ['vid'])
      ->condition('nid', $stored->id())
      ->condition($history->orConditionGroup()->condition('vid', $source, '>')->condition('revision_default', 0))
      ->range(0, 2)->execute()->fetchCol();
    if (array_map('intval', $otherRevisions) !== [$current]) {
      return NULL;
    }

    return $current;
  }

  /**
   * Checks whether a deleted revision could separate two retained revisions.
   */
  private function hasRevisionGap(int $before, int $after): bool {
    if ($after <= $before + 1) {
      return FALSE;
    }
    $intervening = $this->database->select('node_revision', 'revision')
      ->condition('vid', [$before + 1, $after - 1], 'BETWEEN')
      ->countQuery()->execute()->fetchField();
    return (int) $intervening !== $after - $before - 1;
  }

}
