<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\markaspot_agent\Enum\CheckTrigger;
use Drupal\markaspot_agent\Loop\AgentLoopRegistry;
use Drupal\markaspot_agent\Record\CheckInput;
use Drupal\markaspot_agent\Record\ModelIdentity;
use Drupal\node\NodeInterface;

/**
 * Captures check inputs and the participation of each publication.
 */
final class AgentCheckSave {

  public const PUBLICATION_COLLECTION = 'markaspot_agent.publication';

  // A check denied body access has no text fingerprint.
  public const UNREAD_TEXT = '0000000000000000000000000000000000000000000000000000000000000000';

  /**
   * Current publications observed while participating, on the save database.
   */
  private readonly KeyValueStoreInterface $publications;

  /**
   * Constructs the check snapshot service.
   */
  public function __construct(
    KeyValueFactoryInterface $keyValue,
    private readonly AgentRecords $records,
    private readonly AgentCategoryCatalog $catalog,
    private readonly AgentLoopRegistry $loops,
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
   * @param string $capability
   *   The capability code for this check.
   */
  public function input(NodeInterface $report, int $city, CheckTrigger $trigger, ModelIdentity $model, ?int $category, int $status, array $offices, ?string $text, string $capability = ProposalStore::CATEGORY_CAPABILITY): CheckInput {
    $loop = $this->loops->find($capability);
    $term = $report->hasField('field_category') ? $report->get('field_category')->entity : NULL;
    $catalogVersion = $capability === ProposalStore::CATEGORY_CAPABILITY
      ? hash('sha256', json_encode($this->catalog->entries($report, $city), JSON_THROW_ON_ERROR))
      : hash('sha256', $capability . ':1');
    return new CheckInput(
      (int) $report->id(), $city, $capability, $trigger, $category, $status ?: NULL,
      (int) $report->getRevisionId(), $text === NULL ? self::UNREAD_TEXT : hash('sha256', $text),
      $loop === NULL ? AgentLoopRegistry::UNBOUND_PROMPT : AgentLoopRegistry::version($loop),
      $this->records->latestInstructionVersion($city, $capability, lock: TRUE),
      $catalogVersion, $model, $offices, instructionBound: TRUE,
      categoryName: $category !== NULL ? $term?->label() : NULL,
      reportNumber: $report->hasField('request_id') ? $report->get('request_id')->value : NULL,
    );
  }

}
