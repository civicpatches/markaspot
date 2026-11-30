<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Hook;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\SaveActor;
use Drupal\node\NodeInterface;
use Drupal\node\NodeStorageInterface;
use Psr\Log\LoggerInterface;

/**
 * Records one category decision after Group reconciles the report.
 */
final class AgentHooks {

  /**
   * Original values and revision for the outer update of each report object.
   *
   * @var \WeakMap<\Drupal\node\NodeInterface, array{category: ?int, offices: list<int>, revision: ?int, from_revision: int, new_revision: bool, actor: int|string|null, proposal: array{id: int, proposed_category: int, source_category: ?int, source_revision: ?int}}>
   */
  private \WeakMap $updates;

  /**
   * Constructs the report save hooks.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly SaveActor $actor,
    private readonly ProposalStore $proposals,
    private readonly LoggerInterface $logger,
  ) {
    $this->updates = new \WeakMap();
  }

  /**
   * Captures the default values before SQL writes the report.
   */
  #[Hook('entity_presave', order: Order::Last)]
  public function capture(EntityInterface $node): void {
    if (!$node instanceof NodeInterface) {
      return;
    }

    $proposal = NULL;
    try {
      if (_markaspot_group_is_syncing()) {
        return;
      }
      // Replace a snapshot left by an earlier save that failed in another hook.
      unset($this->updates[$node]);
      if ($node->bundle() !== 'service_request' || $node->isNew() || !$node->isDefaultRevision()) {
        return;
      }
      $original = $node->getOriginal();
      $category = $this->category($node);
      if ($original instanceof NodeInterface && $original->isDefaultRevision() && $this->category($original) === $category) {
        return;
      }
      $proposal = $this->proposals->findOpen((int) $node->id());
      if ($proposal === NULL) {
        return;
      }
      // During promotion, Drupal's original can be the pending revision.
      if (!$original instanceof NodeInterface || !$original->isDefaultRevision()) {
        $original = $this->entityTypeManager->getStorage('node')->loadUnchanged($node->id());
      }
      if (!$original instanceof NodeInterface || !$original->isDefaultRevision() || $this->category($original) === $category) {
        return;
      }
      // Once the stored category differs from the proposal's origin, only
      // cron can recover the missed save. A later save has a different actor.
      if (($proposal['source_revision'] !== NULL || $proposal['source_category'] !== NULL) && $proposal['source_category'] !== $this->category($original)) {
        return;
      }
      $this->updates[$node] = [
        'category' => $this->category($original),
        'offices' => $this->offices($original),
        'revision' => NULL,
        'from_revision' => (int) $original->getRevisionId(),
        'new_revision' => $node->isNewRevision(),
        'actor' => NULL,
        'proposal' => $proposal,
      ];
      $this->updates[$node]['actor'] = $this->actor->identify();
    }
    catch (\Throwable) {
      // A failed capture leaves the proposal open without affecting the save.
      $this->signalSaveFailure($node, $proposal['id'] ?? NULL);
    }
  }

  /**
   * Records the outer revision once SQL has assigned it.
   */
  #[Hook('node_update', order: Order::First)]
  public function captureRevision(NodeInterface $node): void {
    try {
      if (isset($this->updates[$node]) && !_markaspot_group_is_syncing() && $node->getRevisionId()) {
        $this->updates[$node]['revision'] = (int) $node->getRevisionId();
      }
    }
    catch (\Throwable) {
      $update = $this->updates[$node] ?? NULL;
      unset($this->updates[$node]);
      $this->signalSaveFailure($node, $update['proposal']['id'] ?? NULL, $update['revision'] ?? NULL);
    }
  }

  /**
   * Ends the proposal using the stored category and offices after Group saves.
   */
  #[Hook('node_update', order: Order::Last)]
  public function finish(NodeInterface $node): void {
    $savepoint = NULL;
    $update = NULL;
    $failed = FALSE;
    $changed = FALSE;
    try {
      // Group can re-save the same node object while changing a relationship.
      if (!isset($this->updates[$node]) || _markaspot_group_is_syncing()) {
        return;
      }
      $update = $this->updates[$node];
      unset($this->updates[$node]);
      if ($update['revision'] === NULL) {
        $failed = $update['actor'] !== NULL;
        return;
      }

      $savepoint = $this->database->startTransaction();
      $storage = $this->entityTypeManager->getStorage('node');
      $nid = (int) $node->id();
      $storage->resetCache([$nid]);
      try {
        $stored = $storage->load($nid);
      }
      finally {
        // A later product hook may still roll the report transaction back.
        $storage->resetCache([$nid]);
      }
      $category = $stored instanceof NodeInterface ? $this->category($stored) : NULL;
      if ($stored instanceof NodeInterface && $update['category'] !== $category) {
        $changed = TRUE;
        if ($update['actor'] !== NULL) {
          $this->proposals->end(
            $update['proposal'],
            $update['revision'],
            $update['actor'],
            $update['category'],
            $category,
            $update['offices'],
            $this->offices($stored),
          );
        }
      }
      $savepoint->commitOrRelease();
    }
    catch (\Throwable) {
      // Keep the product save independent of a failed proposal step.
      $failed = $update === NULL || $update['actor'] !== NULL;
      try {
        $savepoint?->rollBack();
      }
      catch (\Throwable) {
        // The database may have already invalidated the savepoint.
      }
    }
    finally {
      try {
        // Drupal also processes an active transaction on destruction.
        unset($savepoint);
      }
      catch (\Throwable) {
        // Savepoint cleanup must not throw from the hook either.
        $failed = TRUE;
      }
      if ($failed) {
        $this->signalSaveFailure($node, $update['proposal']['id'] ?? NULL, $update['revision'] ?? NULL);
      }
      if ($update !== NULL && $changed && ($failed || $update['actor'] === NULL)) {
        // Revision IDs alone cannot establish the order of promotions.
        $exact = $update['new_revision'] && $update['proposal']['source_revision'] !== NULL
          && $update['revision'] > $update['from_revision']
          && $update['revision'] > $update['proposal']['source_revision'];
        $this->rememberRecoveryRevisions(
          $update['proposal']['id'],
          $exact ? $update['from_revision'] : NULL,
          $exact ? $update['revision'] : NULL,
        );
      }
    }
  }

  /**
   * Records revision evidence separately from the failed decision write.
   */
  private function rememberRecoveryRevisions(int $proposal, ?int $before, ?int $after): void {
    $savepoint = NULL;
    try {
      $savepoint = $this->database->startTransaction();
      $this->proposals->rememberRecoveryRevisions($proposal, $before, $after);
      $savepoint->commitOrRelease();
      $savepoint = NULL;
    }
    catch (\Throwable) {
      $this->rollBackRecovery($savepoint);
    }
  }

  /**
   * Logs one save failure signal using only fixed text and identifiers.
   */
  private function signalSaveFailure(NodeInterface $node, ?int $proposal = NULL, ?int $revision = NULL): void {
    try {
      $this->logger->warning('markaspot_agent.save_step_failed report=@report proposal=@proposal revision=@revision', [
        '@report' => (int) $node->id(),
        '@proposal' => $proposal ?? 0,
        '@revision' => $revision ?? 0,
      ]);
    }
    catch (\Throwable) {
      // The logger must not interrupt the product save either.
    }
  }

  /**
   * Ends open proposals whose stored report no longer has the source category.
   */
  #[Hook('cron')]
  public function recoverCategoryChanges(): void {
    try {
      /** @var \Drupal\node\NodeStorageInterface $storage */
      $storage = $this->entityTypeManager->getStorage('node');
      foreach ($this->proposals->recoveryCandidates() as $nid) {
        $transaction = NULL;
        try {
          $transaction = $this->database->startTransaction();
          $this->recoverReport($nid, $storage);
          $transaction->commitOrRelease();
          $transaction = NULL;
        }
        catch (\Throwable) {
          if (!$this->rollBackRecovery($transaction)) {
            // A failed rollback leaves the connection's state uncertain.
            return;
          }
        }
      }
    }
    catch (\Throwable) {
      // Setup and candidate enumeration must not interrupt other cron hooks.
    }
  }

  /**
   * Checks and ends one proposal under the report's row lock.
   */
  private function recoverReport(int $nid, NodeStorageInterface $storage): void {
    // Serialize with default revision saves before rereading the proposal.
    $locked = $this->database->select('node', 'node')->fields('node', ['nid'])
      ->condition('nid', $nid)->forUpdate()->execute()->fetchField();
    $proposal = $locked ? $this->proposals->findOpen($nid) : NULL;
    if ($proposal === NULL || ($proposal['source_revision'] === NULL && $proposal['source_category'] === NULL)) {
      return;
    }
    $stored = $storage->loadUnchanged($nid);
    if (!$stored instanceof NodeInterface || $stored->bundle() !== 'service_request' || $this->category($stored) === $proposal['source_category']) {
      return;
    }
    [$before, $after] = $this->categoryChangeRevisions($storage, $stored, $proposal);
    $this->proposals->endLateCategoryChange(
      $proposal['id'],
      $after === NULL ? NULL : (int) $after->getRevisionId(),
      $proposal['source_category'],
      $this->category($after ?? $stored),
      $before === NULL ? [] : $this->offices($before),
      $this->offices($after ?? $stored),
    );
  }

  /**
   * Guards rollback and transaction destruction.
   */
  private function rollBackRecovery(?Transaction &$transaction): bool {
    $rolledBack = TRUE;
    try {
      $transaction?->rollBack();
    }
    catch (\Throwable) {
      $rolledBack = FALSE;
    }
    try {
      $transaction = NULL;
    }
    catch (\Throwable) {
      // Destruction can also throw while Drupal unwinds a transaction.
      $rolledBack = FALSE;
    }
    return $rolledBack;
  }

  /**
   * Loads the retained revisions observed during the missed category save.
   *
   * @param \Drupal\node\NodeStorageInterface $storage
   *   The report storage.
   * @param \Drupal\node\NodeInterface $stored
   *   The report's current default revision.
   * @param array{source_category: ?int, recovery_from_revision: ?int, recovery_revision: ?int} $proposal
   *   The proposal's category and observed revision IDs.
   *
   * @return array{?\Drupal\node\NodeInterface, ?\Drupal\node\NodeInterface}
   *   The revisions immediately before and after the change, when known.
   */
  private function categoryChangeRevisions(NodeStorageInterface $storage, NodeInterface $stored, array $proposal): array {
    if ($proposal['recovery_from_revision'] === NULL || $proposal['recovery_revision'] === NULL
      || $proposal['recovery_revision'] > (int) $stored->getRevisionId()) {
      return [NULL, NULL];
    }

    $before = $storage->loadRevision($proposal['recovery_from_revision']);
    $after = $storage->loadRevision($proposal['recovery_revision']);
    if (!$before instanceof NodeInterface || !$after instanceof NodeInterface
      || $before->id() !== $stored->id() || $after->id() !== $stored->id()
      || $this->category($before) !== $proposal['source_category'] || $this->category($after) === $proposal['source_category']) {
      return [NULL, NULL];
    }
    return [$before, $after];
  }

  /**
   * Returns the report's category ID.
   */
  private function category(NodeInterface $node): ?int {
    return $node->hasField('field_category') && !$node->get('field_category')->isEmpty()
      ? (int) $node->get('field_category')->target_id
      : NULL;
  }

  /**
   * Returns the report's office IDs.
   *
   * @return list<int>
   *   The IDs in field order.
   */
  private function offices(NodeInterface $node): array {
    return $node->hasField('field_organisation')
      ? array_values(array_map('intval', array_column($node->get('field_organisation')->getValue(), 'target_id')))
      : [];
  }

}
