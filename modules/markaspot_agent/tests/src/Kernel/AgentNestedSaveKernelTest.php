<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupType;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use PHPUnit\Framework\Attributes\Group as TestGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies the outer decision during real Group relationship re-saves.
 */
#[TestGroup('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentNestedSaveKernelTest extends AgentReportTestBase {

  use ContentModerationTestTrait;

  /**
   * The office from the report's original category.
   */
  private Group $pavingOffice;

  /**
   * The office derived during the category change.
   */
  private Group $treeOffice;

  /**
   * Revision observed on the update that initiated Group reconciliation.
   */
  private ?int $outerRevision = NULL;

  /**
   * Revisions observed during Group reconciliation.
   *
   * @var list<int>
   */
  private array $nestedRevisions = [];

  /**
   * Whether update hooks should probe the report under test.
   */
  private bool $observeUpdates = FALSE;

  /**
   * Whether to fail the outer node update after recording the decision.
   */
  private bool $rejectUpdate = FALSE;

  /**
   * Whether the event and end were written before the failure.
   */
  private bool $decisionBeforeRollback = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    GroupType::create(['id' => 'org', 'label' => 'Office', 'creator_membership' => FALSE])->save();
    $this->installRelationshipType('org');
    $this->field('group', 'org', 'field_jurisdiction', 'entity_reference', 'group');
    $this->field('group', 'org', 'field_service_categories', 'entity_reference', 'taxonomy_term', -1);
    $this->field('node', 'service_request', 'field_organisation', 'entity_reference', 'group', -1);
    $this->pavingOffice = $this->createOffice('Paving office', $this->source);
    $this->treeOffice = $this->createOffice('Tree office', $this->target);
    $this->createReport(['field_organisation' => $this->pavingOffice->id()]);
    $this->assertStoredCategory($this->source);
    $this->assertSame([$this->city->id(), $this->pavingOffice->id()], $this->relationshipGroupIds());
  }

  /**
   * Category and text change together, yielding exactly one outer decision.
   */
  public function testGroupResavesPreserveTheOuterDecision(): void {
    $previousRevision = (int) $this->report->getRevisionId();
    $this->changeCategoryAndText();
    $stored = $this->assertStoredCategory($this->target);
    $this->assertSame('New report text', $stored->get('body')->value);
    $this->assertSame((int) $this->treeOffice->id(), (int) $stored->get('field_organisation')->target_id);
    $this->assertSame([$this->city->id(), $this->treeOffice->id()], $this->relationshipGroupIds());
    $this->assertNotEmpty($this->nestedRevisions, 'Group re-saved the report.');
    $outerRevision = $this->outerRevision;
    $this->assertNotNull($outerRevision);
    $this->assertGreaterThan($previousRevision, $outerRevision);
    $this->assertGreaterThan($outerRevision, (int) $stored->getRevisionId(), 'A nested save created a later revision.');

    $event = $this->assertDecision('accepted', (int) $this->operator->id());
    $this->assertSame($outerRevision, (int) $event['revision_id']);
    $this->assertSame((int) $this->source->id(), (int) $event['category_before']);
    $this->assertSame((int) $this->target->id(), (int) $event['category_after']);
    $this->assertSame([(int) $this->pavingOffice->id()], json_decode($event['offices_before'], TRUE, flags: JSON_THROW_ON_ERROR));
    $this->assertSame([(int) $this->treeOffice->id()], json_decode($event['offices_after'], TRUE, flags: JSON_THROW_ON_ERROR));

    $revision = $this->container->get('entity_type.manager')->getStorage('node')->loadRevision($outerRevision);
    $this->assertInstanceOf(NodeInterface::class, $revision);
    $this->assertSame((int) $this->target->id(), (int) $revision->get('field_category')->target_id);
    $this->assertSame('New report text', $revision->get('body')->value);
  }

  /**
   * Failing the outer save rolls back the proposal end and its event together.
   */
  public function testOuterRollbackKeepsProposalOpen(): void {
    $this->rejectUpdate = TRUE;
    try {
      $this->changeCategoryAndText();
      $this->fail('The outer save should have failed.');
    }
    catch (EntityStorageException $exception) {
      $this->assertSame('Fixture rejects the outer report update.', $exception->getMessage());
    }

    $stored = $this->assertStoredCategory($this->source);
    $this->assertSame('Original text', $stored->get('body')->value);
    $this->assertSame([$this->city->id(), $this->pavingOffice->id()], $this->relationshipGroupIds());
    $this->assertNotEmpty($this->nestedRevisions, 'Group re-saved the report before the rollback.');
    $this->assertTrue($this->decisionBeforeRollback, 'The outer transaction had both the end and the event.');
    $this->assertOpen();
  }

  /**
   * Promoting a pending revision compares it to the previous default revision.
   */
  public function testPendingPromotionUsesPreviousDefaultValues(): void {
    $this->enableModules(['workflows', 'content_moderation']);
    $this->installEntitySchema('content_moderation_state');
    $this->addEntityTypeAndBundleToWorkflow($this->createEditorialWorkflow(), 'node', 'service_request');
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    $this->report = $this->assertStoredCategory($this->source);
    $this->report->set('moderation_state', 'published')->save();

    $this->report->set('moderation_state', 'draft');
    $this->report->set('field_category', $this->target->id());
    $this->report->set('field_organisation', $this->treeOffice->id());
    $this->report->save();
    $this->assertOpen();
    $default = $this->assertStoredCategory($this->source);
    $this->assertSame((int) $this->pavingOffice->id(), (int) $default->get('field_organisation')->target_id);

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $pending = $storage->loadRevision($this->report->getRevisionId());
    $this->assertInstanceOf(NodeInterface::class, $pending);
    $this->assertFalse($pending->isDefaultRevision());
    $this->assertSame((int) $this->target->id(), (int) $pending->get('field_category')->target_id);
    $this->assertSame((int) $this->treeOffice->id(), (int) $pending->get('field_organisation')->target_id);
    $this->withCookieAccount(function () use ($pending): void {
      $pending->set('moderation_state', 'published')->save();
    });

    $stored = $this->assertStoredCategory($this->target);
    $this->assertSame((int) $this->treeOffice->id(), (int) $stored->get('field_organisation')->target_id);
    $event = $this->assertDecision('accepted', (int) $this->operator->id());
    $this->assertSame((int) $this->source->id(), (int) $event['category_before']);
    $this->assertSame((int) $this->target->id(), (int) $event['category_after']);
    $this->assertSame([(int) $this->pavingOffice->id()], json_decode($event['offices_before'], TRUE, flags: JSON_THROW_ON_ERROR));
    $this->assertSame([(int) $this->treeOffice->id()], json_decode($event['offices_after'], TRUE, flags: JSON_THROW_ON_ERROR));
  }

  /**
   * Distinguishes the normal update from Group's relationship re-saves.
   */
  #[Hook('node_update')]
  public function observeRevision(NodeInterface $node): void {
    if (!$this->observeUpdates || $node->id() !== $this->report->id()) {
      return;
    }

    $revision = (int) $node->getRevisionId();
    if (_markaspot_group_is_syncing()) {
      $this->nestedRevisions[] = $revision;
    }
    else {
      $this->outerRevision = $revision;
    }
  }

  /**
   * Fails the outer save after all its node update hooks have completed.
   */
  #[Hook('entity_update')]
  public function rejectOuterSave(EntityInterface $entity): void {
    if ($this->rejectUpdate && $entity instanceof NodeInterface && $entity->id() === $this->report->id() && !_markaspot_group_is_syncing()) {
      $this->decisionBeforeRollback = $this->proposalRow()['end_kind'] === 'accepted' && count($this->events()) === 1;
      throw new EntityStorageException('Fixture rejects the outer report update.');
    }
  }

  /**
   * Saves the category and text in one authenticated operation.
   */
  private function changeCategoryAndText(): void {
    $this->observeUpdates = TRUE;
    $this->withCookieAccount(function (): void {
      $this->report->set('field_category', $this->target->id());
      $this->report->set('body', ['value' => 'New report text', 'format' => 'plain_text']);
      $this->report->save();
    });
  }

  /**
   * Creates an office mapped to a category for Group's routing logic.
   */
  private function createOffice(string $name, Term $category): Group {
    $office = Group::create([
      'type' => 'org',
      'label' => $name,
      'uid' => 1,
      'status' => TRUE,
      'field_jurisdiction' => $this->city->id(),
      'field_service_categories' => $category->id(),
    ]);
    $office->save();
    return $office;
  }

  /**
   * Reads the actual product relationships for this report.
   *
   * @return list<string|int>
   *   Related group IDs ordered by group ID.
   */
  private function relationshipGroupIds(): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('group_relationship');
    $storage->resetCache();
    $relationships = $storage->loadByProperties([
      'entity_id' => $this->report->id(),
      'plugin_id' => 'group_node:service_request',
    ]);
    $ids = [];
    foreach ($relationships as $relationship) {
      $ids[] = $relationship->getGroup()->id();
    }
    sort($ids, SORT_NUMERIC);
    return $ids;
  }

}
