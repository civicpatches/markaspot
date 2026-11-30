<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Hook;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\SaveActor;
use Drupal\node\NodeInterface;

/**
 * Records one category decision after Group reconciles the report.
 */
final class AgentHooks {

  /**
   * Original values and revision for the outer update of each report object.
   *
   * @var \WeakMap<\Drupal\node\NodeInterface, array{category: ?int, offices: list<int>, revision: ?int, actor: int|string, proposal: array{id: int, proposed_category: int}}>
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
      $this->updates[$node] = [
        'category' => $this->category($original),
        'offices' => $this->offices($original),
        'revision' => NULL,
        'actor' => $this->actor->identify(),
        'proposal' => $proposal,
      ];
    }
    catch (\Throwable) {
      // A failed capture leaves the proposal open without affecting the save.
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
      unset($this->updates[$node]);
    }
  }

  /**
   * Ends the proposal using the stored category and offices after Group saves.
   */
  #[Hook('node_update', order: Order::Last)]
  public function finish(NodeInterface $node): void {
    $savepoint = NULL;
    try {
      // Group can re-save the same node object while changing a relationship.
      if (!isset($this->updates[$node]) || _markaspot_group_is_syncing()) {
        return;
      }
      $update = $this->updates[$node];
      unset($this->updates[$node]);
      if ($update['revision'] === NULL) {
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
      $savepoint->commitOrRelease();
    }
    catch (\Throwable) {
      // Keep the product save independent of a failed proposal step.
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
      }
    }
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
