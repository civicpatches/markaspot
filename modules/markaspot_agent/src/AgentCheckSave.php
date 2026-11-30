<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\group\Entity\GroupInterface;
use Drupal\markaspot_agent\Enum\CheckTrigger;
use Drupal\markaspot_agent\Record\CheckInput;
use Drupal\markaspot_agent\Record\ModelIdentity;
use Drupal\markaspot_group\Service\CategoryRouting;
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

  // A check denied body access has no text fingerprint.
  private const UNREAD_TEXT = '0000000000000000000000000000000000000000000000000000000000000000';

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
    private readonly CategoryRouting $routing,
  ) {
    $this->publications = $keyValue->get(self::PUBLICATION_COLLECTION);
  }

  /**
   * Returns the root where the current publication took place.
   */
  public function publicationCity(int $report): ?int {
    $city = $this->publications->get((string) $report);
    return is_int($city) ? $city : NULL;
  }

  /**
   * Remembers a publication that took place during city participation.
   */
  public function rememberPublication(int $report, int $city): void {
    $this->publications->set((string) $report, $city);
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
   * @param string|null $text
   *   The access-checked body, or NULL if reading was denied.
   */
  public function input(NodeInterface $report, int $city, CheckTrigger $trigger, ModelIdentity $model, ?int $category, int $status, array $offices, ?string $text): CheckInput {
    $capability = ProposalStore::CATEGORY_CAPABILITY;
    return new CheckInput(
      (int) $report->id(), $city, $capability, $trigger, $category, $status ?: NULL,
      (int) $report->getRevisionId(), $text === NULL ? self::UNREAD_TEXT : hash('sha256', $text),
      self::PROMPT_VERSION, $this->records->latestInstructionVersion($city, $capability, lock: TRUE),
      $this->catalogVersion($report, $city), $model, $offices, instructionBound: TRUE,
    );
  }

  /**
   * Fingerprints the root city's published category tree and selection.
   */
  private function catalogVersion(NodeInterface $report, int $city): string {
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
        $officeId = $this->routing->forCategory($report, (int) $id)['category_organisation'];
        $office = $officeId === NULL ? NULL : $this->entities->getStorage('group')->load($officeId);
        $tree[$id] = [
          'allowed' => $allowed === NULL || in_array((int) $id, $allowed, TRUE),
          'parents' => array_column($term->get('parent')->getValue(), 'target_id'),
          'weight' => $term->getWeight(),
          'name' => $term->getName(),
          'description' => $term->getDescription(),
          'office' => $officeId,
          'office_name' => $office instanceof GroupInterface ? $office->label() : NULL,
        ];
      }
    }
    return hash('sha256', json_encode($tree, JSON_THROW_ON_ERROR));
  }

}
