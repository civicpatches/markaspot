<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Database;
use Drupal\markaspot_agent\Enum\Cause;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Proves fresh reads when services and entity caches already hold old data.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentVisibilityFreshReadKernelTest extends AgentVisibilityTestBase {

  /**
   * The independent writer to the isolated fixture database.
   */
  private Connection $writer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    Database::addConnectionInfo('agent_visibility_writer', 'default', Database::getConnectionInfo('default')['default']);
    $this->writer = Database::getConnection('default', 'agent_visibility_writer');
    $this->assertNotSame($this->database->getClientConnection(), $this->writer->getClientConnection());
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    Database::removeConnection('agent_visibility_writer');
    parent::tearDown();
  }

  /**
   * Sees a new tree edge and a newly restricted ancestor on the next answer.
   */
  public function testFreshTreeAndAncestorVisibility(): void {
    $city = (int) $this->city->id();
    $other = (int) $this->otherCity->id();
    $local = $this->report('Local report');
    $area = $this->area('Moved district', $this->otherCity);
    $leaf = $this->area('Ward', $area);
    $moved = $this->report('Report in moved district', root: $leaf);
    $id = (int) $moved->id();

    $public = $this->container->get('markaspot_group.hierarchy_resolver');
    $closed = $this->container->get('markaspot_group.organisation_hierarchy_resolver');
    $workspace = $this->container->get('markaspot_group.workspace_visibility');
    $this->assertSame(['city' => $city, 'reason' => NULL], $this->visibility->assess((int) $local->id(), $city));
    $this->assertSame(['city' => $other, 'reason' => NULL], $this->visibility->assess($id, $other));
    $this->assertNotContains((int) $leaf->id(), $public->getScopeJurisdictionIds($city));
    $this->assertNotContains((int) $leaf->id(), $closed->getScopeJurisdictionIds($city));
    $this->assertTrue($workspace->canAnonymousView((int) $area->id()));

    $this->assertSame(1, $this->writer->update('group__field_parent_jurisdiction')
      ->fields(['field_parent_jurisdiction_target_id' => $city])->condition('entity_id', $area->id())->execute());
    $this->assertSame(['city' => $city, 'reason' => NULL], $this->visibility->assess($id, $city));
    $this->assertSame(['city' => NULL, 'reason' => Cause::AmbiguousArea], $this->visibility->assess($id, $other));
    $this->assertTrue($workspace->canAnonymousView((int) $area->id()));

    $this->assertSame(1, $this->writer->update('group__field_visibility')
      ->fields(['field_visibility_value' => 'authenticated'])->condition('entity_id', $area->id())->execute());
    $this->assertSame(['city' => $city, 'reason' => Cause::RestrictedArea], $this->visibility->assess($id, $city));
  }

  /**
   * Sees relationship, report body and publication edits across connections.
   */
  public function testFreshRelationshipBodyAndPublication(): void {
    $city = (int) $this->city->id();
    $report = $this->report('Warm report');
    $id = (int) $report->id();
    $storage = $this->container->get('entity_type.manager')->getStorage('group_relationship');
    $relationship = $this->city->getRelationshipsByEntity($report, 'group_node:service_request');
    $this->assertCount(1, $relationship);
    $this->assertNotEmpty($storage->loadByEntity($report, 'group_node:service_request'));
    $relationshipId = reset($relationship)->id();
    $this->assertSame('Fictional report text', $this->visibility->readText($id, $city)['text']);

    $this->assertSame(1, $this->writer->update('node__body')
      ->fields(['body_value' => '<b>Fresh</b> body.', 'body_format' => 'full_html'])->condition('entity_id', $id)->execute());
    $this->assertSame('Fresh body.', $this->visibility->readText($id, $city)['text']);

    $this->assertSame(1, $this->writer->update('group_relationship_field_data')
      ->fields(['gid' => $this->otherCity->id()])->condition('id', $relationshipId)->execute());
    $this->assertSame(['city' => NULL, 'reason' => Cause::AmbiguousArea], $this->visibility->assess($id, $city));
    $this->assertSame(1, $this->writer->update('group_relationship_field_data')
      ->fields(['gid' => $city])->condition('id', $relationshipId)->execute());
    $this->assertSame(['city' => $city, 'reason' => NULL], $this->visibility->assess($id, $city));

    $this->assertSame(1, $this->writer->update('node_field_data')
      ->fields(['status' => 0])->condition('nid', $id)->execute());
    $this->assertSame(['city' => $city, 'reason' => Cause::NotPublic, 'text' => NULL], $this->visibility->readText($id, $city));
  }

  /**
   * Reads the effective city feature again even while its entity cache is warm.
   */
  public function testFreshCityTextProcessingSetting(): void {
    $city = (int) $this->city->id();
    $this->city->set('field_nuxt_config', '{"features":{"aiProcessing":true}}')->save();
    $scope = $this->container->get('markaspot_nuxt.feature_scope_resolver');
    $this->assertTrue($scope->isEnabledEffective('aiProcessing', $this->city, FALSE));
    $this->assertTrue($this->visibility->allowsTextProcessing($city));

    $this->assertSame(1, $this->writer->update('group__field_nuxt_config')
      ->fields(['field_nuxt_config_value' => '{"features":{"aiProcessing":false}}'])->condition('entity_id', $city)->execute());
    $this->assertTrue($scope->isEnabledEffective('aiProcessing', $this->city, FALSE));
    $this->assertFalse($this->visibility->allowsTextProcessing($city));
  }

}
