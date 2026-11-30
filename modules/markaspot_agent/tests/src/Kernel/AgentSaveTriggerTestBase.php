<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Database\Statement\FetchAs;
use Drupal\markaspot_agent\AgentBudget;
use Drupal\markaspot_agent\AgentSettings;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;

/**
 * Provides participating reports for the save-trigger tests.
 */
abstract class AgentSaveTriggerTestBase extends AgentVisibilityTestBase {

  protected const START_AGENT = FALSE;

  /**
   * The city participation settings used by the fixtures.
   */
  protected AgentSettings $settings;

  /**
   * Sequence for unique fixture request IDs.
   */
  private int $nextRequest = 0;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->settings = $this->container->get(AgentSettings::class);
    $this->config('markaspot_ai.settings')->set('default_provider', 'openai')
      ->set('providers.openai.chat_model', 'save-fixture-model')
      ->set('providers.openai.api_url', 'https://save-fixture.invalid')->save();
    $this->setCityAi(TRUE);
  }

  /**
   * Enables and starts the city without registering a tested combination.
   */
  protected function startCity(): void {
    $city = (int) $this->city->id();
    $this->assertTrue($this->settings->enable($city, 2 * AgentBudget::REQUEST_LIMIT + 345));
    $this->assertTrue($this->settings->start($city, $this->operator));
    $this->assertTrue($this->settings->participates($city));
    $this->assertFalse($this->settings->mayWork($city));
  }

  /**
   * Sets the effective product switch.
   */
  protected function setCityAi(bool $enabled): void {
    $this->city->set('field_nuxt_config', json_encode(['features' => ['aiProcessing' => $enabled]], JSON_THROW_ON_ERROR))->save();
  }

  /**
   * Creates an unsaved service request with fictional inputs.
   *
   * @param array<string, mixed> $fields
   *   Overrides for this report.
   */
  protected function newReport(array $fields = []): Node {
    return Node::create($fields + [
      'type' => 'service_request',
      'title' => 'Save fixture',
      'body' => ['value' => 'Text A', 'format' => 'plain_text'],
      'request_id' => sprintf('save-%d', ++$this->nextRequest),
      'uid' => $this->operator->id(),
      'status' => TRUE,
      'field_category' => $this->source->id(),
      'field_jurisdiction' => $this->city->id(),
    ]);
  }

  /**
   * Returns a fresh copy after all nested saves finish.
   */
  protected function stored(NodeInterface $report): Node {
    $stored = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($report->id());
    $this->assertInstanceOf(Node::class, $stored);
    return $stored;
  }

  /**
   * Reads this report's checks in creation order.
   *
   * @return list<array<string, mixed>>
   *   The stored check snapshots and their outcomes.
   */
  protected function checks(?NodeInterface $report = NULL): array {
    $query = $this->database->select('markaspot_agent_check', 'c')->fields('c')->orderBy('id');
    if ($report !== NULL) {
      $query->condition('nid', $report->id());
    }
    return $query->execute()->fetchAll(FetchAs::Associative);
  }

  /**
   * Creates a status using the product's Open311 mapping.
   */
  protected function productStatus(string $mapping): int {
    $term = Term::create([
      'vid' => 'service_status',
      'name' => 'Status fixture ' . $mapping,
      'field_open311_mapping' => $mapping,
      'field_jurisdiction' => $this->city->id(),
    ]);
    $term->save();
    return (int) $term->id();
  }

}
