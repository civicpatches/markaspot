<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Hook;

use Drupal\Core\Database\Connection;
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
   * @var \WeakMap<\Drupal\node\NodeInterface, array{category: ?int, offices: list<int>, revision: int, actor: int|string}>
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
   * Captures the outer revision once SQL has assigned it.
   */
  #[Hook('node_update', order: Order::First)]
  public function capture(NodeInterface $node): void {
    if ($node->bundle() !== 'service_request' || _markaspot_group_is_syncing()) {
      return;
    }

    // Replace a snapshot left by an earlier save that failed in another hook.
    unset($this->updates[$node]);
    $original = $node->getOriginal();
    if (!$node->isDefaultRevision() || !$original instanceof NodeInterface || !$node->getRevisionId()) {
      return;
    }
    $category = $this->category($original);
    if ($category === $this->category($node)) {
      return;
    }

    $this->updates[$node] = [
      'category' => $category,
      'offices' => $this->offices($original),
      'revision' => (int) $node->getRevisionId(),
      'actor' => $this->actor->identify(),
    ];
  }

  /**
   * Ends the proposal using the stored category and offices after Group saves.
   */
  #[Hook('node_update', order: Order::Last)]
  public function finish(NodeInterface $node): void {
    // Group can re-save the same node object while changing a relationship.
    if (!isset($this->updates[$node]) || _markaspot_group_is_syncing()) {
      return;
    }
    $update = $this->updates[$node];
    unset($this->updates[$node]);

    $savepoint = NULL;
    try {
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
          $nid,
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
      $savepoint?->rollBack();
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
