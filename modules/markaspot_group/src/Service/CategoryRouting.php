<?php

declare(strict_types=1);

namespace Drupal\markaspot_group\Service;

use Drupal\Core\Entity\EntityStorageException;
use Drupal\node\NodeInterface;

/**
 * Answers how changing only a report's category would route it.
 */
final class CategoryRouting {

  /**
   * Returns the stored offices, predicted offices and category-derived office.
   *
   * @param \Drupal\node\NodeInterface $report
   *   The existing service request, freshly loaded with no pending edits.
   * @param int $categoryId
   *   The proposed category term ID.
   *
   * @return array{before: list<int>, after: ?list<int>, category_organisation: ?int, reason?: 'single_organisation_cardinality'}
   *   Office IDs in field order and the active area or root office derived
   *   from the proposed category. A refused save has NULL after and a reason.
   */
  public function forCategory(NodeInterface $report, int $categoryId): array {
    $before = self::officeIds($report);
    try {
      _markaspot_group_enforce_single_organisation_assignment($report);
    }
    catch (EntityStorageException) {
      return [
        'before' => $before,
        'after' => NULL,
        'category_organisation' => NULL,
        'reason' => 'single_organisation_cardinality',
      ];
    }

    if (!$report->hasField('field_organisation') || !$report->hasField('field_category')) {
      return ['before' => $before, 'after' => $before, 'category_organisation' => NULL];
    }

    return RoutingLog::whileSilenced(static function () use ($report, $categoryId, $before): array {
      $candidate = clone $report;
      $candidate->setOriginal($report);
      $candidate->set('field_category', $categoryId);

      $jurisdiction = _markaspot_group_node_jurisdiction_id($candidate);
      $office = _markaspot_group_derive_org_from_category($candidate, $jurisdiction);
      if ($office !== NULL && !_markaspot_group_org_matches_jurisdiction($office, $jurisdiction)) {
        $office = NULL;
      }

      _markaspot_group_rederive_org_on_category_change($candidate);
      _markaspot_group_filter_organisation_field_by_jurisdiction($candidate, TRUE);

      $after = self::officeIds($candidate);
      $unique = _markaspot_group_field_target_ids($candidate, 'field_organisation');
      // The save writes the canonical IDs back only when it removes values.
      if (count($after) !== count($unique)) {
        $after = $unique;
      }

      return [
        'before' => $before,
        'after' => $after,
        'category_organisation' => $office,
      ];
    });
  }

  /**
   * Returns the office IDs in field order.
   *
   * @return list<int>
   *   The stored office IDs.
   */
  private static function officeIds(NodeInterface $report): array {
    if (!$report->hasField('field_organisation')) {
      return [];
    }

    return array_map('intval', array_column($report->get('field_organisation')->getValue(), 'target_id'));
  }

}
