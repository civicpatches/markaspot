<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_areas\Kernel;

use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupRole;
use Drupal\group\Entity\GroupType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\markaspot_areas\Model\AreaResolutionResult;
use Drupal\markaspot_areas\Service\AreaAccessPolicy;
use Drupal\markaspot_areas\Service\AreaDecisionRecorder;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for AreaDecisionRecorder access control and erasure hooks.
 */
#[PhpUnitGroup('markaspot_areas')]
#[RunTestsInSeparateProcesses]
final class AreaDecisionPrivacyKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
    'taxonomy',
    'entity',
    'flexible_permissions',
    'group',
    'gnode',
    'markaspot_group',
    'markaspot_areas',
  ];

  /**
   * Disable uid 1 bypass so every account is checked strictly.
   */
  protected bool $usesSuperUserAccessPolicy = FALSE;

  /**
   * Root jurisdiction A.
   */
  private Group $rootA;

  /**
   * Root jurisdiction B.
   */
  private Group $rootB;

  /**
   * Root A admin with decision view permission.
   */
  private User $decisionViewerA;

  /**
   * Root A admin without decision view permission.
   */
  private User $noPermAdminA;

  /**
   * Root B admin with decision view permission.
   */
  private User $foreignAdminB;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    foreach (['user', 'node', 'group', 'group_relationship', 'group_config_wrapper', 'markaspot_area_set'] as $entityType) {
      $this->installEntitySchema($entityType);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('markaspot_areas', ['markaspot_areas_decision']);
    $this->installConfig(['system', 'user', 'field', 'node', 'group']);

    $this->createField('user', 'user', 'field_all_groups_member', 'boolean');
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    User::create(['uid' => 1, 'name' => 'system_root', 'status' => 1])->save();

    NodeType::create(['type' => 'service_request', 'name' => 'Service Request'])->save();
    GroupType::create(['id' => 'jur', 'label' => 'Jurisdiction'])->save();
    GroupType::create(['id' => 'org', 'label' => 'Organisation'])->save();
    $relStorage = $this->container->get('entity_type.manager')->getStorage('group_relationship_type');
    if (!$relStorage->load('jur-group_membership')) {
      $relStorage->createFromPlugin(GroupType::load('jur'), 'group_membership')->save();
    }
    foreach (['jur', 'org'] as $groupType) {
      if (!$relStorage->load($groupType . '-group_node-service_request')) {
        $relStorage->createFromPlugin(GroupType::load($groupType), 'group_node:service_request')->save();
      }
    }
    GroupRole::create([
      'id' => 'jur-tenant_admin',
      'label' => 'Tenant Admin',
      'group_type' => 'jur',
      'scope' => 'individual',
      'permissions' => ['view group_node:service_request entity'],
    ])->save();

    $this->createField('group', 'jur', 'field_parent_jurisdiction', 'entity_reference', ['target_type' => 'group']);
    $this->createField('group', 'org', 'field_jurisdiction', 'entity_reference', ['target_type' => 'group']);
    $this->createField('node', 'service_request', 'field_jurisdiction', 'entity_reference', ['target_type' => 'group'], FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED);
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();

    $this->rootA = Group::create(['type' => 'jur', 'label' => 'Root A', 'status' => 1]);
    $this->rootA->save();
    $this->rootB = Group::create(['type' => 'jur', 'label' => 'Root B', 'status' => 1]);
    $this->rootB->save();

    Role::create(['id' => 'decision_viewer', 'label' => 'Decision Viewer'])
      ->grantPermission('access content')
      ->grantPermission(AreaAccessPolicy::PERM_VIEW_DECISIONS)
      ->save();
    Role::create(['id' => 'decision_viewer_revisions', 'label' => 'Decision Viewer With Revisions'])
      ->grantPermission('access content')
      ->grantPermission('view service_request revisions')
      ->grantPermission(AreaAccessPolicy::PERM_VIEW_DECISIONS)
      ->save();
    Role::create(['id' => 'content_viewer_only', 'label' => 'Content Viewer'])
      ->grantPermission('access content')
      ->save();

    $this->decisionViewerA = User::create([
      'name' => 'decision_viewer_a',
      'mail' => 'dv_a@example.test',
      'status' => 1,
      'roles' => ['decision_viewer'],
    ]);
    $this->decisionViewerA->save();
    $this->rootA->addMember($this->decisionViewerA, ['group_roles' => ['jur-tenant_admin']]);

    $this->noPermAdminA = User::create([
      'name' => 'no_perm_admin_a',
      'mail' => 'np_a@example.test',
      'status' => 1,
      'roles' => ['content_viewer_only'],
    ]);
    $this->noPermAdminA->save();
    $this->rootA->addMember($this->noPermAdminA, ['group_roles' => ['jur-tenant_admin']]);

    $this->foreignAdminB = User::create([
      'name' => 'foreign_admin_b',
      'mail' => 'fb@example.test',
      'status' => 1,
      'roles' => ['decision_viewer'],
    ]);
    $this->foreignAdminB->save();
    $this->rootB->addMember($this->foreignAdminB, ['group_roles' => ['jur-tenant_admin']]);
  }

  /**
   * Tests idempotent writes, strict decision access & cross-tenant move denial.
   */
  public function testDecisionIdempotencyAndAccessControl(): void {
    /** @var \Drupal\markaspot_areas\Service\AreaDecisionRecorder $recorder */
    $recorder = $this->container->get('markaspot_areas.decision_recorder');

    $node = Node::create([
      'type' => 'service_request',
      'title' => 'Test Report',
      'status' => 1,
      'field_jurisdiction' => [$this->rootA->id()],
    ]);
    $node->save();
    $nid = (int) $node->id();
    $vid1 = (int) $node->getRevisionId();

    $result1 = new AreaResolutionResult(
      AreaResolutionResult::OUTCOME_ASSIGNED,
      (int) $this->rootA->id(),
      42,
      7,
      ['rule-a'],
      'rule-a',
      'area_match',
    );

    // Writing twice for the same (nid, vid) is idempotent (1 row total) and
    // preserves the original created timestamp.
    $recorder->recordDecision($nid, $vid1, $result1);
    $this->container->get('database')->update(AreaDecisionRecorder::TABLE)
      ->fields(['created' => 1700000000])
      ->condition('nid', $nid)
      ->condition('vid', $vid1)
      ->execute();
    $recorder->recordDecision($nid, $vid1, $result1);
    $count = (int) $this->container->get('database')
      ->select(AreaDecisionRecorder::TABLE)
      ->condition('nid', $nid)
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertSame(1, $count);
    $created = (int) $this->container->get('database')
      ->select(AreaDecisionRecorder::TABLE, 'd')
      ->fields('d', ['created'])
      ->condition('nid', $nid)
      ->condition('vid', $vid1)
      ->execute()
      ->fetchField();
    $this->assertSame(1700000000, $created, 'Idempotent retry must preserve original created timestamp.');

    // Conflicting decision overwrite for same (nid, vid) throws LogicException.
    $conflicting = new AreaResolutionResult(
      AreaResolutionResult::OUTCOME_FALLBACK,
      (int) $this->rootA->id(),
      99,
      7,
      [],
      NULL,
      'no_area_match_fallback',
    );
    try {
      $recorder->recordDecision($nid, $vid1, $conflicting);
      $this->fail('Expected LogicException on conflicting decision overwrite.');
    }
    catch (\LogicException) {
      // Expected.
    }

    // Root admin WITH decision perm + view access + revision access sees it.
    $revViewerA = User::create([
      'name' => 'rev_viewer_a',
      'mail' => 'rv_a@example.test',
      'status' => 1,
      'roles' => ['decision_viewer_revisions'],
    ]);
    $revViewerA->save();
    $this->rootA->addMember($revViewerA, ['group_roles' => ['jur-tenant_admin']]);

    $loaded = $recorder->loadDecisionForAccount($node, $revViewerA);
    $this->assertNotNull($loaded);
    $this->assertSame('area_match', $loaded['reason_code']);
    $this->assertSame(42, $loaded['assigned_org_gid']);

    // Root admin WITHOUT revision access is denied even on current revision!
    $this->assertNull($recorder->loadDecisionForAccount($node, $this->decisionViewerA));

    // Root admin WITHOUT decision permission is denied.
    $this->assertNull($recorder->loadDecisionForAccount($node, $this->noPermAdminA));

    // Foreign root admin is denied.
    $this->assertNull($recorder->loadDecisionForAccount($node, $this->foreignAdminB));

    // Non-default revision access requires revision view permission both when
    // passing the older revision and when passing the default node.
    $node->setNewRevision(TRUE);
    $node->setTitle('Updated Report');
    $node->save();
    $oldRev = $this->container->get('entity_type.manager')->getStorage('node')->loadRevision($vid1);
    $this->assertNotNull($oldRev);
    $this->assertNull($recorder->loadDecisionForAccount($oldRev, $this->decisionViewerA));
    $this->assertNull($recorder->loadDecisionForAccount($node, $this->decisionViewerA));

    // An admin with 'view service_request revisions' can read vid1's decision
    // via either current node or historical revision while in root A.
    $this->assertNotNull($recorder->loadDecisionForAccount($node, $revViewerA));
    $this->assertNotNull($recorder->loadDecisionForAccount($oldRev, $revViewerA));

    // Cross-tenant move: if an authorized admin moves the report from root A to
    // root B, neither root A admin (even when passing historical $oldRev whose
    // old field_jurisdiction still says root A) nor root B admin may read the
    // old routing decision.
    $this->container->get('current_user')->setAccount($this->foreignAdminB);
    $node->set('field_jurisdiction', [$this->rootB->id()]);
    $node->save();
    $this->assertNull($recorder->loadDecisionForAccount($node, $this->decisionViewerA));
    $this->assertNull($recorder->loadDecisionForAccount($node, $revViewerA));
    $this->assertNull($recorder->loadDecisionForAccount($oldRev, $revViewerA));
    $this->assertNull($recorder->loadDecisionForAccount($node, $this->foreignAdminB));
  }

  /**
   * Tests anonymization, archive backfill, revision delete & node delete hooks.
   */
  public function testPrivacyAndErasureHooks(): void {
    /** @var \Drupal\markaspot_areas\Service\AreaDecisionRecorder $recorder */
    $recorder = $this->container->get('markaspot_areas.decision_recorder');
    $db = $this->container->get('database');

    $node1 = Node::create([
      'type' => 'service_request',
      'title' => 'Report One',
      'status' => 1,
      'field_jurisdiction' => [$this->rootA->id()],
    ]);
    $node1->save();
    $vid1a = (int) $node1->getRevisionId();

    $node1->setNewRevision(TRUE);
    $node1->setTitle('Report One Rev 2');
    $node1->save();
    $vid1b = (int) $node1->getRevisionId();

    $node2 = Node::create([
      'type' => 'service_request',
      'title' => 'Report Two',
      'status' => 1,
      'field_jurisdiction' => [$this->rootA->id()],
    ]);
    $node2->save();

    $result = new AreaResolutionResult(
      AreaResolutionResult::OUTCOME_ASSIGNED,
      (int) $this->rootA->id(),
      99,
      3,
      ['r1'],
      'r1',
      'area_match',
    );
    $recorder->recordDecision((int) $node1->id(), $vid1a, $result);
    $recorder->recordDecision((int) $node1->id(), $vid1b, $result);
    $recorder->recordDecision((int) $node2->id(), (int) $node2->getRevisionId(), $result);

    // 1. hook_markaspot_archive_pending_erasure reports both archived nodes.
    $subquery = $db->select('node_field_data', 'n')
      ->fields('n', ['nid'])
      ->condition('n.type', 'service_request');
    $pending = markaspot_areas_markaspot_archive_pending_erasure($subquery, 0, 10);
    $this->assertSame([(int) $node1->id(), (int) $node2->id()], $pending);

    // Cursor pagination works cleanly.
    $pendingAfter1 = markaspot_areas_markaspot_archive_pending_erasure($subquery, (int) $node1->id(), 1);
    $this->assertSame([(int) $node2->id()], $pendingAfter1);

    // 2. Deleting a single old revision purges ONLY that revision's row.
    $nodeStorage = $this->container->get('entity_type.manager')->getStorage('node');
    $nodeStorage->deleteRevision($vid1a);
    $remainingVids = $db->select(AreaDecisionRecorder::TABLE, 'd')
      ->fields('d', ['vid'])
      ->condition('d.nid', (int) $node1->id())
      ->execute()
      ->fetchCol();
    $this->assertSame([(string) $vid1b], $remainingVids);

    // 3. hook_markaspot_report_anonymized purges rows for node1 idempotently.
    markaspot_areas_markaspot_report_anonymized($node1);
    markaspot_areas_markaspot_report_anonymized($node1);
    $countNode1 = (int) $db->select(AreaDecisionRecorder::TABLE)
      ->condition('nid', (int) $node1->id())
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertSame(0, $countNode1);

    // Archive pending erasure now lists only node2.
    $pendingNow = markaspot_areas_markaspot_archive_pending_erasure($subquery, 0, 10);
    $this->assertSame([(int) $node2->id()], $pendingNow);

    // 4. Deleting node2 purges its rows via hook_node_delete.
    $node2->delete();
    $countTotal = (int) $db->select(AreaDecisionRecorder::TABLE)
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertSame(0, $countTotal);
    $this->assertSame([], markaspot_areas_markaspot_archive_pending_erasure($subquery, 0, 10));
  }

  /**
   * Creates a field storage + config if absent.
   *
   * @param string $entityType
   *   Entity type ID.
   * @param string $bundle
   *   Bundle machine name.
   * @param string $fieldName
   *   Field machine name.
   * @param string $fieldType
   *   Field type plugin ID.
   * @param array<string, mixed> $settings
   *   Field storage settings.
   * @param int $cardinality
   *   Field storage cardinality.
   */
  private function createField(
    string $entityType,
    string $bundle,
    string $fieldName,
    string $fieldType,
    array $settings = [],
    int $cardinality = 1,
  ): void {
    if (!FieldStorageConfig::loadByName($entityType, $fieldName)) {
      FieldStorageConfig::create([
        'field_name' => $fieldName,
        'entity_type' => $entityType,
        'type' => $fieldType,
        'settings' => $settings,
        'cardinality' => $cardinality,
      ])->save();
    }
    if (!FieldConfig::loadByName($entityType, $bundle, $fieldName)) {
      FieldConfig::create([
        'field_name' => $fieldName,
        'entity_type' => $entityType,
        'bundle' => $bundle,
        'label' => $fieldName,
      ])->save();
    }
  }

}
