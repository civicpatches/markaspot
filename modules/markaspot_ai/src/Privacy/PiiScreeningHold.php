<?php

declare(strict_types=1);

namespace Drupal\markaspot_ai\Privacy;

use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\node\NodeInterface;

/**
 * Publication hold for reports awaiting personal-name screening or review.
 *
 * Pending reports stay unpublished until screening completes. On failure,
 * staff review the description and publish it themselves. Automatic
 * publication skips held reports in its candidates query and queue worker.
 *
 * Entries are keyed by node UUID because the hold is placed in presave,
 * before a new node has an ID; hook_node_insert() adds the ID.
 */
final class PiiScreeningHold {

  /**
   * Key/value collection holding the active holds.
   */
  public const COLLECTION = 'markaspot_ai.pii_screening_hold';

  /**
   * Awaiting the first completed screening attempt.
   */
  public const PENDING = 'pending';

  /**
   * Records a hold for a report that is about to be saved.
   */
  public static function place(NodeInterface $node, string $reason): void {
    self::store()->set($node->uuid(), [
      'nid' => $node->isNew() ? NULL : (int) $node->id(),
      'reason' => $reason,
      'created' => \Drupal::time()->getRequestTime(),
    ]);
  }

  /**
   * Records the pending screening and publication intent before insert.
   */
  public static function placePending(NodeInterface $node, string $body_hash, bool $publish, bool $original_retained): void {
    self::store()->set($node->uuid(), [
      'nid' => NULL,
      'reason' => self::PENDING,
      'created' => \Drupal::time()->getCurrentTime(),
      'body_hash' => $body_hash,
      'publish' => $publish,
      'original_retained' => $original_retained,
    ]);
  }

  /**
   * Binds a presave hold to the new ID and returns whether screening is due.
   */
  public static function bindId(NodeInterface $node): bool {
    $hold = self::get($node);
    if ($hold === NULL) {
      return FALSE;
    }
    if ($hold['nid'] === NULL) {
      $hold['nid'] = (int) $node->id();
      self::store()->set($node->uuid(), $hold);
    }
    return $hold['reason'] === self::PENDING;
  }

  /**
   * Whether a report is held.
   */
  public static function isHeld(NodeInterface $node): bool {
    return self::store()->has($node->uuid());
  }

  /**
   * Returns the hold record of a report, if any.
   *
   * @return array{nid: int|null, reason: string, created: int, body_hash?: string, publish?: bool, original_retained?: bool}|null
   *   The hold record.
   */
  public static function get(NodeInterface $node): ?array {
    $hold = self::store()->get($node->uuid());
    return is_array($hold) ? $hold : NULL;
  }

  /**
   * Removes the hold of a report.
   */
  public static function release(NodeInterface $node): void {
    self::store()->delete($node->uuid());
  }

  /**
   * IDs of all held reports.
   *
   * @return int[]
   *   Node IDs.
   */
  public static function heldIds(): array {
    $ids = [];
    foreach (self::store()->getAll() as $hold) {
      if (is_array($hold) && !empty($hold['nid'])) {
        $ids[] = (int) $hold['nid'];
      }
    }
    return $ids;
  }

  /**
   * Returns IDs of pending reports whose hold predates the cutoff.
   *
   * @return int[]
   *   Node IDs.
   */
  public static function pendingIdsBefore(int $cutoff): array {
    $ids = [];
    foreach (self::store()->getAll() as $hold) {
      if (is_array($hold) && ($hold['reason'] ?? NULL) === self::PENDING
        && !empty($hold['nid']) && $hold['created'] < $cutoff) {
        $ids[] = (int) $hold['nid'];
      }
    }
    return $ids;
  }

  /**
   * The key/value store of active holds.
   */
  private static function store(): KeyValueStoreInterface {
    return \Drupal::keyValue(self::COLLECTION);
  }

}
