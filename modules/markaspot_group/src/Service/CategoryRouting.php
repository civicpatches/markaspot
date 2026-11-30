<?php

declare(strict_types=1);

namespace Drupal\markaspot_group\Service;

use Drupal\node\NodeInterface;

/**
 * Answers how changing only a report's category would route it.
 */
final class CategoryRouting {

  /**
   * Returns the stored offices, predicted offices and category-derived office.
   *
   * @param \Drupal\node\NodeInterface $report
   *   The existing report, freshly loaded with no pending edits.
   * @param int $categoryId
   *   The proposed category term ID.
   *
   * @return array{before: list<int>, after: list<int>, category_organisation: ?int}
   *   Sorted office IDs before and after a category-only save and the active
   *   area or root office derived from the proposed category, if any.
   */
  public function forCategory(NodeInterface $report, int $categoryId): array {
    $before = _markaspot_group_field_target_ids($report, 'field_organisation');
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

      return [
        'before' => $before,
        'after' => _markaspot_group_field_target_ids($candidate, 'field_organisation'),
        'category_organisation' => $office,
      ];
    });
  }

}
