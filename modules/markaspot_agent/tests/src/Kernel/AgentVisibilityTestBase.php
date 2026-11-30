<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\group\Entity\Group;
use Drupal\markaspot_agent\AgentReportVisibility;
use Drupal\node\NodeInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Installs the real Group grants and the fields needed for visibility tests.
 */
abstract class AgentVisibilityTestBase extends AgentReportListTestBase {

  /**
   * The service under test.
   */
  protected AgentReportVisibility $visibility;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->pushFixtureRequest();
    $this->field('group', 'jur', 'field_visibility', 'string');
    $this->field('group', 'jur', 'field_nuxt_config', 'string_long');
    $storage = $this->container->get('entity_type.manager')->getStorage('group');
    $storage->resetCache([$this->city->id(), $this->otherCity->id()]);
    $this->city = Group::load($this->city->id());
    $this->otherCity = Group::load($this->otherCity->id());
    $this->visibility = $this->container->get(AgentReportVisibility::class);
  }

  /**
   * Supplies the request context that Group validation expects in fixtures.
   */
  protected function pushFixtureRequest(): void {
    $request = Request::create('/');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
  }

  /**
   * Creates a public area beneath an existing jurisdiction.
   */
  protected function area(string $label, Group $parent): Group {
    $group = Group::create([
      'type' => 'jur',
      'label' => $label,
      'uid' => 1,
      'status' => TRUE,
      'field_parent_jurisdiction' => $parent->id(),
      'field_visibility' => 'public',
    ]);
    $group->save();
    return $group;
  }

  /**
   * Simulates a drifted area relationship without triggering Group repair.
   */
  protected function moveAreaRelationship(NodeInterface $from, NodeInterface $to): void {
    $this->assertSame(1, $this->database->update('group_relationship_field_data')
      ->fields(['entity_id' => $to->id()])
      ->condition('entity_id', $from->id())
      ->condition('plugin_id', 'group_node:service_request')
      ->condition('group_type', 'jur')
      ->execute());
  }

}
