<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\markaspot_agent\Enum\CheckTrigger;
use Drupal\markaspot_agent\Record\CheckInput;
use Drupal\markaspot_agent\Record\ModelIdentity;
use Drupal\markaspot_group\Service\JurisdictionHierarchyResolverInterface;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;

/**
 * Captures check inputs and the participation of each publication.
 */
final class AgentCheckSave {

  public const PUBLICATION_COLLECTION = 'markaspot_agent.publication';

  // Slice 18 supplies the fixed prompt and its version.
  private const PROMPT_VERSION = 'pending-loop';

  /**
   * Current publications observed while participating, on the save database.
   */
  private readonly KeyValueStoreInterface $publications;

  /**
   * Constructs the check snapshot service.
   */
  public function __construct(
    KeyValueFactoryInterface $keyValue,
    private readonly EntityTypeManagerInterface $entities,
    private readonly JurisdictionHierarchyResolverInterface $hierarchy,
    private readonly AgentRecords $records,
  ) {
    $this->publications = $keyValue->get(self::PUBLICATION_COLLECTION);
  }

  /**
   * Checks whether the current publication can trigger text-change checks.
   */
  public function hasParticipatingPublication(int $report): bool {
    return $this->publications->has((string) $report);
  }

  /**
   * Remembers a publication that took place during city participation.
   */
  public function rememberPublication(int $report): void {
    $this->publications->set((string) $report, TRUE);
  }

  /**
   * Removes the record for a publication that ended.
   */
  public function forgetPublication(int $report): void {
    $this->publications->delete((string) $report);
  }

  /**
   * Takes the check's immutable snapshots from the final stored report.
   *
   * @param \Drupal\node\NodeInterface $report
   *   The visible default report after Group reconciliation.
   * @param int $city
   *   The final root jurisdiction.
   * @param \Drupal\markaspot_agent\Enum\CheckTrigger $trigger
   *   The publication or original-body change that caused the check.
   * @param \Drupal\markaspot_agent\Record\ModelIdentity $model
   *   The identity resolved by the participation check.
   * @param int|null $category
   *   The report's final category.
   * @param int $status
   *   The report's final product status or zero.
   * @param list<int> $offices
   *   The report's offices after this save.
   */
  public function input(NodeInterface $report, int $city, CheckTrigger $trigger, ModelIdentity $model, ?int $category, int $status, array $offices): CheckInput {
    $capability = ProposalStore::CATEGORY_CAPABILITY;
    return new CheckInput(
      (int) $report->id(), $city, $capability, $trigger, $category, $status ?: NULL,
      (int) $report->getRevisionId(), hash('sha256', AgentReportVisibility::bodyText($report)),
      self::PROMPT_VERSION, $this->records->latestInstructionVersion($city, $capability, lock: TRUE),
      $this->catalogVersion($city), $model, $offices, instructionBound: TRUE,
    );
  }

  /**
   * Fingerprints the root city's published category tree and selection.
   */
  private function catalogVersion(int $city): string {
    $terms = $this->entities->getStorage('taxonomy_term')->loadByProperties([
      'vid' => 'service_category',
      'status' => 1,
      'field_jurisdiction' => $city,
    ]);
    $allowed = $this->hierarchy->getAllowedCategoryIds($city);
    ksort($terms, SORT_NUMERIC);
    $tree = [];
    foreach ($terms as $id => $term) {
      if ($term instanceof TermInterface) {
        $tree[$id] = [
          'allowed' => $allowed === NULL || in_array((int) $id, $allowed, TRUE),
          'parents' => array_column($term->get('parent')->getValue(), 'target_id'),
          'weight' => $term->getWeight(),
          'name' => $term->getName(),
          'description' => $term->getDescription(),
        ];
      }
    }
    return hash('sha256', json_encode($tree, JSON_THROW_ON_ERROR));
  }

}
