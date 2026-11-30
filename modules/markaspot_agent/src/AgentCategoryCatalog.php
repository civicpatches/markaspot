<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\group\Entity\GroupInterface;
use Drupal\markaspot_group\Service\CategoryRouting;
use Drupal\markaspot_group\Service\JurisdictionHierarchyResolverInterface;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;

/**
 * Reads the root city's published tree and report-specific category targets.
 *
 * @phpstan-type Entry array{parents: list<int>, weight: int, name: string, description: ?string, office: ?int, office_name: ?string, allowed: bool, leaf: bool}
 */
final class AgentCategoryCatalog {

  /**
   * Constructs the report-specific category catalog.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entities,
    private readonly JurisdictionHierarchyResolverInterface $hierarchy,
    private readonly CategoryRouting $routing,
    private readonly ProposalStore $proposals,
  ) {}

  /**
   * Loads the published tree in ID order, optionally routing only one term.
   *
   * @return array<int, Entry>
   *   Catalog entries indexed by term ID.
   */
  public function entries(NodeInterface $report, int $city, ?int $target = NULL): array {
    $terms = $this->entities->getStorage('taxonomy_term')->loadByProperties([
      'vid' => 'service_category',
      'status' => 1,
      'field_jurisdiction' => $city,
    ]);
    $allowed = $this->hierarchy->getAllowedCategoryIds($city);
    ksort($terms, SORT_NUMERIC);

    // Match the image category suggestions: count the first parent of every
    // published term of the owner, before applying the city's selection.
    $hasChildren = [];
    foreach ($terms as $term) {
      if ($term instanceof TermInterface) {
        $parent = (int) $term->get('parent')->target_id;
        $hasChildren[$parent] = TRUE;
      }
    }
    if ($target !== NULL) {
      $terms = array_intersect_key($terms, [$target => TRUE]);
    }

    $groups = $this->entities->getStorage('group');
    $entries = [];
    foreach ($terms as $id => $term) {
      if (!$term instanceof TermInterface) {
        continue;
      }
      $officeId = $this->routing->forCategory($report, (int) $id)['category_organisation'];
      $office = $officeId === NULL ? NULL : $groups->load($officeId);
      $entries[(int) $id] = [
        'parents' => array_map('intval', array_column($term->get('parent')->getValue(), 'target_id')),
        'weight' => $term->getWeight(),
        'name' => $term->getName(),
        'description' => $term->getDescription(),
        'office' => $office instanceof GroupInterface ? $officeId : NULL,
        'office_name' => $office instanceof GroupInterface ? (string) $office->label() : NULL,
        'allowed' => $allowed === NULL || in_array((int) $id, $allowed, TRUE),
        'leaf' => !isset($hasChildren[$id]),
      ];
    }
    return $entries;
  }

  /**
   * Returns the report's category ID, if it has one.
   */
  public static function current(NodeInterface $report): ?int {
    return $report->hasField('field_category') ? ((int) $report->get('field_category')->target_id ?: NULL) : NULL;
  }

  /**
   * Applies the selection, routing and permanent decision rules to an entry.
   *
   * @param \Drupal\node\NodeInterface $report
   *   The report with established public visibility in its recorded root.
   * @param int $id
   *   The category ID.
   * @param Entry $entry
   *   The category as resolved from the current catalog.
   */
  public function isProposable(NodeInterface $report, int $id, array $entry): bool {
    return $entry['allowed'] && $entry['leaf'] && $entry['office'] !== NULL
      && self::current($report) !== $id
      && !$this->proposals->isTargetBlocked((int) $report->id(), $id, ProposalStore::CATEGORY_CAPABILITY);
  }

}
