<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_areas\Kernel;

use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupRole;
use Drupal\group\Entity\GroupType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\markaspot_areas\Exception\AreaAccessDeniedException;
use Drupal\markaspot_areas\Model\AreaDefinition;
use Drupal\markaspot_areas\Model\AreaResolutionResult;
use Drupal\markaspot_areas\Model\AreaRule;
use Drupal\markaspot_areas\Model\AreaScope;
use Drupal\markaspot_areas\Model\AreaSetDocument;
use Drupal\markaspot_areas\Service\AreaAccessPolicy;
use Drupal\markaspot_areas\Service\AreaDecisionRecorder;
use Drupal\markaspot_areas\Service\AreaIntakeHandler;
use Drupal\markaspot_areas\Service\AreaNodeContextBuilder;
use Drupal\markaspot_dashboard\Service\SplitRequestContext;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once dirname(__DIR__, 4) . '/markaspot_dashboard/src/Service/SplitRequestContext.php';

/**
 * End-to-end two-phase intake integration tests in markaspot_group.
 *
 * Covers:
 * - Four-quadrant partition, rank-1 priority with hole, boundary tie fallback,
 *   outside fallback, unrouted category passthrough.
 * - Reload persistence of field_organisation, group_relationship, revision ID,
 *   and markaspot_areas_decision.
 * - Exactly one notification email on assigned/fallback intake, zero emails
 *   and zero persisted rows on presave abort errors.
 * - Preservation of tenants without an active area set, category changes on
 *   existing reports, authorized manual/multi-org assignments, exclusive
 *   facility assignments, migrations (setSyncing), and dashboard splits.
 */
#[PhpUnitGroup('markaspot_areas')]
#[RunTestsInSeparateProcesses]
final class AreaIntakeIntegrationKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'options',
    'node',
    'taxonomy',
    'geolocation',
    'entity',
    'flexible_permissions',
    'group',
    'gnode',
    'markaspot_group',
    'markaspot_areas',
  ];

  /**
   * Disable uid 1 super-user bypass so account checks remain realistic.
   */
  protected bool $usesSuperUserAccessPolicy = FALSE;

  /**
   * Default map-center coordinates simulating unmoved/omitted Open311 location.
   */
  private const DEFAULT_LAT = 51.3000;
  private const DEFAULT_LNG = 6.5000;

  /**
   * Root jurisdiction A.
   */
  private Group $rootA;

  /**
   * Root jurisdiction B.
   */
  private Group $rootB;

  /**
   * NW quadrant organisation.
   */
  private Group $orgNw;

  /**
   * NE quadrant organisation.
   */
  private Group $orgNe;

  /**
   * SW quadrant organisation.
   */
  private Group $orgSw;

  /**
   * SE quadrant organisation.
   */
  private Group $orgSe;

  /**
   * Priority overlay organisation.
   */
  private Group $orgPriority;

  /**
   * Explicit fallback organisation.
   */
  private Group $orgFallback;

  /**
   * Unrouted category organisation.
   */
  private Group $orgLighting;

  /**
   * Exclusive facility organisation.
   */
  private Group $orgFacility;

  /**
   * Tenant B organisation.
   */
  private Group $orgTenantB;

  /**
   * Litter service category for root A.
   */
  private Term $catLitter;

  /**
   * Litter service category for root B.
   */
  private Term $catLitterB;

  /**
   * Illegal dumping service category.
   */
  private Term $catIllegalDumping;

  /**
   * Unrouted lighting service category.
   */
  private Term $catLighting;

  /**
   * Anonymous user.
   */
  private User $anonymous;

  /**
   * Root A editor user.
   */
  private User $rootEditorA;

  /**
   * Root A publisher user.
   */
  private User $rootAdminA;

  /**
   * Root A staff user (jur-moderator).
   */
  private User $staffA;

  /**
   * Ordinary authenticated citizen (no group memberships).
   */
  private User $citizen;

  /**
   * Read-only member on root A (jur-member).
   */
  private User $plainMemberA;

  /**
   * Foreign-tenant staff user (jur-moderator on root B only).
   */
  private User $staffB;

  /**
   * Active published revision ID for root A.
   */
  private int $activeRevisionA;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $entityTypes = [
      'user',
      'node',
      'taxonomy_term',
      'group',
      'group_relationship',
      'group_config_wrapper',
      'markaspot_area_set',
    ];
    foreach ($entityTypes as $entityType) {
      $this->installEntitySchema($entityType);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('markaspot_areas', ['markaspot_areas_decision']);
    $this->installConfig(['system', 'user', 'field', 'filter', 'node', 'taxonomy', 'group']);

    // Capture outgoing notification mails via Drupal's test mail collector.
    $this->config('system.mail')
      ->set('interface.default', 'test_mail_collector')
      ->save();
    $this->config('system.site')
      ->set('mail', 'noreply@example.test')
      ->set('name', 'Test Portal')
      ->save();
    $this->config('markaspot_group.settings')
      ->set('jurisdiction_field_strategy', 'most_specific')
      ->save();

    $this->createField('user', 'user', 'field_all_groups_member', 'boolean');
    $this->anonymous = User::create(['uid' => 0, 'name' => '', 'status' => 0]);
    $this->anonymous->save();
    User::create(['uid' => 1, 'name' => 'system_root', 'status' => 1, 'mail' => 'root@example.test'])->save();

    NodeType::create(['type' => 'service_request', 'name' => 'Service Request'])->save();
    GroupType::create(['id' => 'jur', 'label' => 'Jurisdiction'])->save();
    GroupType::create(['id' => 'org', 'label' => 'Organisation'])->save();
    $relStorage = $this->container->get('entity_type.manager')->getStorage('group_relationship_type');
    foreach (['jur', 'org'] as $gt) {
      if (!$relStorage->load($gt . '-group_membership')) {
        $relStorage->createFromPlugin(GroupType::load($gt), 'group_membership')->save();
      }
      if (!$relStorage->load($gt . '-group_node-service_request')) {
        $relStorage->createFromPlugin(GroupType::load($gt), 'group_node:service_request')->save();
      }
    }

    GroupRole::create([
      'id' => 'jur-tenant_admin',
      'label' => 'Tenant Admin',
      'group_type' => 'jur',
      'scope' => 'individual',
      'permissions' => ['view group_node:service_request entity'],
    ])->save();
    GroupRole::create([
      'id' => 'jur-moderator',
      'label' => 'Moderator',
      'group_type' => 'jur',
      'scope' => 'individual',
      'permissions' => ['view group_node:service_request entity'],
    ])->save();
    GroupRole::create([
      'id' => 'jur-editorial',
      'label' => 'Editorial',
      'group_type' => 'jur',
      'scope' => 'individual',
      'permissions' => [
        'view group_node:service_request entity',
        'create group_node:service_request entity',
        'update any group_node:service_request entity',
      ],
    ])->save();
    GroupRole::create([
      'id' => 'jur-member',
      'label' => 'Member',
      'group_type' => 'jur',
      'scope' => 'individual',
      'permissions' => ['view group_node:service_request entity'],
    ])->save();
    GroupRole::create([
      'id' => 'jur-org_member',
      'label' => 'Org Member',
      'group_type' => 'jur',
      'scope' => 'individual',
      'permissions' => ['view group_node:service_request entity'],
    ])->save();
    GroupRole::create([
      'id' => 'org-viewer',
      'label' => 'Org Viewer',
      'group_type' => 'org',
      'scope' => 'individual',
      'permissions' => ['view group'],
    ])->save();
    GroupRole::create([
      'id' => 'org-creator',
      'label' => 'Org Creator',
      'group_type' => 'org',
      'scope' => 'individual',
      'permissions' => [
        'view group',
        'create group_node:service_request entity',
      ],
    ])->save();

    $this->createField('group', 'jur', 'field_parent_jurisdiction', 'entity_reference', ['target_type' => 'group']);
    $this->createField('group', 'jur', 'field_boundary', 'string_long');
    $this->createField('group', 'jur', 'field_nuxt_config', 'string_long');
    $this->createField('group', 'org', 'field_jurisdiction', 'entity_reference', ['target_type' => 'group']);
    $this->createField('group', 'org', 'field_service_categories', 'entity_reference', ['target_type' => 'taxonomy_term'], FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED);
    $this->createField('group', 'org', 'field_head_organisation_e_mail', 'email');

    Vocabulary::create(['vid' => 'service_category', 'name' => 'Service Category'])->save();
    $this->createField('taxonomy_term', 'service_category', 'field_jurisdiction', 'entity_reference', ['target_type' => 'group'], FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED);

    $this->createField('node', 'service_request', 'field_jurisdiction', 'entity_reference', ['target_type' => 'group'], FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED);
    $this->createField('node', 'service_request', 'field_organisation', 'entity_reference', ['target_type' => 'group'], FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED);
    $this->createField('node', 'service_request', 'field_assigned_team', 'entity_reference', ['target_type' => 'group']);
    $this->createField('node', 'service_request', 'field_assignee', 'entity_reference', ['target_type' => 'user']);
    $this->createField('node', 'service_request', 'field_category', 'entity_reference', ['target_type' => 'taxonomy_term']);
    $this->createField('node', 'service_request', 'field_geolocation', 'geolocation', [], 1, [
      ['lat' => self::DEFAULT_LAT, 'lng' => self::DEFAULT_LNG],
    ]);
    $this->createField('node', 'service_request', 'field_facility', 'string');
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();

    // Two root tenants: rootA uses markaspot_areas, rootB does NOT.
    $this->rootA = $this->createGroup('jur', 'North City', [
      'field_nuxt_config' => json_encode(['features' => ['personalAssignment' => TRUE]], JSON_THROW_ON_ERROR),
    ]);
    $this->rootB = $this->createGroup('jur', 'South City');

    // Service categories (each tenant owns its own terms).
    $this->catLitter = Term::create([
      'vid' => 'service_category',
      'name' => 'Litter',
      'field_jurisdiction' => [$this->rootA->id()],
    ]);
    $this->catLitter->save();
    $this->catLitterB = Term::create([
      'vid' => 'service_category',
      'name' => 'Litter South',
      'field_jurisdiction' => [$this->rootB->id()],
    ]);
    $this->catLitterB->save();
    $this->catIllegalDumping = Term::create([
      'vid' => 'service_category',
      'name' => 'Illegal Dumping',
      'field_jurisdiction' => [$this->rootA->id()],
    ]);
    $this->catIllegalDumping->save();
    $this->catLighting = Term::create([
      'vid' => 'service_category',
      'name' => 'Street Lighting',
      'field_jurisdiction' => [$this->rootA->id()],
    ]);
    $this->catLighting->save();

    // Organisations.
    $this->orgNw = $this->createOrg('Unit NW', $this->rootA, 'nw@example.test');
    $this->orgNe = $this->createOrg('Unit NE', $this->rootA, 'ne@example.test');
    $this->orgSw = $this->createOrg('Unit SW', $this->rootA, 'sw@example.test');
    $this->orgSe = $this->createOrg('Unit SE', $this->rootA, 'se@example.test');
    $this->orgPriority = $this->createOrg('Priority Unit', $this->rootA, 'prio@example.test');
    $this->orgFallback = $this->createOrg('Central Fallback', $this->rootA, 'fallback@example.test');
    $this->orgLighting = $this->createOrg('Lighting Unit', $this->rootA, 'lighting@example.test', [(int) $this->catLighting->id()]);
    $this->orgFacility = $this->createOrg('Facility Unit', $this->rootA, 'facility@example.test');
    $this->orgTenantB = $this->createOrg('South General Unit', $this->rootB, 'south@example.test', [(int) $this->catLitterB->id()]);

    Role::create(['id' => 'area_editor', 'label' => 'Area Editor'])
      ->grantPermission('access content')
      ->grantPermission(AreaAccessPolicy::PERM_EDIT)
      ->save();
    Role::create(['id' => 'area_publisher', 'label' => 'Area Publisher'])
      ->grantPermission('access content')
      ->grantPermission('view service_request revisions')
      ->grantPermission(AreaAccessPolicy::PERM_PUBLISH)
      ->grantPermission(AreaAccessPolicy::PERM_VIEW_DECISIONS)
      ->save();
    Role::create(['id' => 'staff_editor', 'label' => 'Staff Editor'])
      ->grantPermission('access content')
      ->save();

    $this->rootEditorA = User::create([
      'name' => 'root_editor_a',
      'mail' => 'editor_a@example.test',
      'status' => 1,
      'roles' => ['area_editor'],
    ]);
    $this->rootEditorA->save();
    $this->rootA->addMember($this->rootEditorA, ['group_roles' => ['jur-tenant_admin']]);

    $this->rootAdminA = User::create([
      'name' => 'root_admin_a',
      'mail' => 'admin_a@example.test',
      'status' => 1,
      'roles' => ['area_publisher'],
    ]);
    $this->rootAdminA->save();
    $this->rootA->addMember($this->rootAdminA, ['group_roles' => ['jur-tenant_admin']]);

    $this->staffA = User::create([
      'name' => 'staff_a',
      'mail' => 'staff_a@example.test',
      'status' => 1,
      'roles' => ['staff_editor'],
    ]);
    $this->staffA->save();
    $this->rootA->addMember($this->staffA, ['group_roles' => ['jur-editorial']]);

    $this->citizen = User::create([
      'name' => 'citizen_user',
      'mail' => 'citizen@example.test',
      'status' => 1,
      'roles' => ['staff_editor'],
    ]);
    $this->citizen->save();

    $this->plainMemberA = User::create([
      'name' => 'plain_member_a',
      'mail' => 'member_a@example.test',
      'status' => 1,
      'roles' => ['staff_editor'],
    ]);
    $this->plainMemberA->save();
    $this->rootA->addMember($this->plainMemberA, ['group_roles' => ['jur-member']]);

    $this->staffB = User::create([
      'name' => 'staff_b',
      'mail' => 'staff_b@example.test',
      'status' => 1,
      'roles' => ['staff_editor'],
    ]);
    $this->staffB->save();
    $this->rootB->addMember($this->staffB, ['group_roles' => ['jur-moderator']]);

    $this->publishRootAreaSet();
    $this->resetCollectedMails();
  }

  /**
   * Tests 4-quadrant intake, priority hole, boundary tie, reload & single mail.
   */
  public function testIntakeFourQuadrantsPriorityFallbackAndSingleMail(): void {
    $this->container->get('current_user')->setAccount($this->anonymous);

    // 1. Litter in NW -> Unit NW, 1 mail, persisted relations & decision.
    $nodeNw = Node::create([
      'type' => 'service_request',
      'title' => 'Litter in NW',
      'status' => 1,
      'field_jurisdiction' => [$this->rootA->id()],
      'field_category' => [$this->catLitter->id()],
      'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
    ]);
    $nodeNw->save();

    $reloadedNw = $this->reloadNode((int) $nodeNw->id());
    $this->assertSame([(int) $this->orgNw->id()], $this->extractIds($reloadedNw, 'field_organisation'));
    $this->assertSame([(int) $this->orgNw->id()], $this->loadOrgRelationGroupIds((int) $reloadedNw->id()));

    // Verify persisted node_access grants exist for the assigned node.
    $grantCount = (int) $this->container->get('database')
      ->select('node_access', 'na')
      ->condition('na.nid', (int) $reloadedNw->id())
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertGreaterThan(0, $grantCount, 'Persisted node_access grants must be written for area-assigned requests.');

    /** @var \Drupal\markaspot_areas\Service\AreaDecisionRecorder $recorder */
    $recorder = $this->container->get('markaspot_areas.decision_recorder');
    $decisionNw = $recorder->loadDecisionForAccount($reloadedNw, $this->rootAdminA);
    $this->assertNotNull($decisionNw);
    $this->assertSame((int) $reloadedNw->getRevisionId(), $decisionNw['vid']);
    $this->assertSame($this->activeRevisionA, $decisionNw['area_set_revision_id']);
    $this->assertSame(AreaResolutionResult::OUTCOME_ASSIGNED, $decisionNw['outcome']);
    $this->assertSame((int) $this->orgNw->id(), $decisionNw['assigned_org_gid']);
    $this->assertSame('area_match', $decisionNw['reason_code']);

    $mails = $this->getCollectedMails();
    $this->assertCount(1, $mails, 'Exactly one notification email must be sent on area-assigned intake.');
    $this->assertSame('nw@example.test', $mails[0]['to']);

    // Public confidentiality: field_organisation is forbidden for anonymous,
    // ordinary citizens, plain view-only jur members, unrelated org members,
    // and foreign-tenant staff on areas-governed reports, while authorized
    // tenant staff and members of the assigned org keep view access.
    $orgNwMember = User::create([
      'name' => 'org_nw_viewer',
      'mail' => 'org_nw_viewer@example.test',
      'status' => 1,
      'roles' => ['citizen'],
    ]);
    $orgNwMember->save();
    $this->orgNw->addMember($orgNwMember, ['group_roles' => ['org-viewer']]);
    $orgNeMember = User::create([
      'name' => 'org_ne_viewer',
      'mail' => 'org_ne_viewer@example.test',
      'status' => 1,
      'roles' => ['citizen'],
    ]);
    $orgNeMember->save();
    $this->orgNe->addMember($orgNeMember, ['group_roles' => ['org-viewer']]);

    $this->assertTrue($reloadedNw->get('field_organisation')->access('view', $this->anonymous, TRUE)->isForbidden());
    $this->assertTrue($reloadedNw->get('field_organisation')->access('view', $this->citizen, TRUE)->isForbidden());
    $this->assertTrue($reloadedNw->get('field_organisation')->access('view', $this->plainMemberA, TRUE)->isForbidden());
    $this->assertTrue($reloadedNw->get('field_organisation')->access('view', $orgNeMember, TRUE)->isForbidden());
    $this->assertTrue($reloadedNw->get('field_organisation')->access('view', $this->staffB, TRUE)->isForbidden());
    $this->assertTrue($reloadedNw->get('field_organisation')->access('view', $this->staffA, TRUE)->isAllowed());
    $this->assertTrue($reloadedNw->get('field_organisation')->access('view', $orgNwMember, TRUE)->isAllowed());

    $orgFieldDef = $reloadedNw->getFieldDefinition('field_organisation');
    $this->assertTrue(markaspot_areas_jsonapi_entity_field_filter_access($orgFieldDef, $this->anonymous)->isForbidden());
    $this->assertTrue(markaspot_areas_jsonapi_entity_field_filter_access($orgFieldDef, $this->citizen)->isForbidden());
    $this->assertTrue(markaspot_areas_jsonapi_entity_field_filter_access($orgFieldDef, $this->plainMemberA)->isForbidden());
    $this->assertTrue(markaspot_areas_jsonapi_entity_field_filter_access($orgFieldDef, $this->staffB)->isForbidden());
    $this->assertFalse(markaspot_areas_jsonapi_entity_field_filter_access($orgFieldDef, $this->staffA)->isForbidden());

    // 2. Litter on 4-way center -> boundary_tie_fallback -> Fallback, 1 mail.
    $this->resetCollectedMails();
    $nodeTie = Node::create([
      'type' => 'service_request',
      'title' => 'Litter on 4-way boundary',
      'status' => 1,
      'field_jurisdiction' => [$this->rootA->id()],
      'field_category' => [$this->catLitter->id()],
      'field_geolocation' => ['lat' => 51.35, 'lng' => 6.60],
    ]);
    $nodeTie->save();

    $reloadedTie = $this->reloadNode((int) $nodeTie->id());
    $this->assertSame([(int) $this->orgFallback->id()], $this->extractIds($reloadedTie, 'field_organisation'));
    $this->assertSame([(int) $this->orgFallback->id()], $this->loadOrgRelationGroupIds((int) $reloadedTie->id()));
    $decisionTie = $recorder->loadDecisionForAccount($reloadedTie, $this->rootAdminA);
    $this->assertNotNull($decisionTie);
    $this->assertSame(AreaResolutionResult::OUTCOME_FALLBACK, $decisionTie['outcome']);
    $this->assertSame('boundary_tie_fallback', $decisionTie['reason_code']);

    $tieMails = $this->getCollectedMails();
    $this->assertCount(1, $tieMails);
    $this->assertSame('fallback@example.test', $tieMails[0]['to']);

    // 3. Illegal Dumping in Rank-1 priority overlay vs inside its HOLE.
    $this->resetCollectedMails();
    $nodePrio = Node::create([
      'type' => 'service_request',
      'title' => 'Dumping in Priority Zone',
      'status' => 1,
      'field_jurisdiction' => [$this->rootA->id()],
      'field_category' => [$this->catIllegalDumping->id()],
      'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
    ]);
    $nodePrio->save();
    $this->assertSame([(int) $this->orgPriority->id()], $this->extractIds($this->reloadNode((int) $nodePrio->id()), 'field_organisation'));

    $nodeHole = Node::create([
      'type' => 'service_request',
      'title' => 'Dumping in Priority Hole',
      'status' => 1,
      'field_jurisdiction' => [$this->rootA->id()],
      'field_category' => [$this->catIllegalDumping->id()],
      'field_geolocation' => ['lat' => 51.39, 'lng' => 6.56],
    ]);
    $nodeHole->save();
    $this->assertSame([(int) $this->orgNw->id()], $this->extractIds($this->reloadNode((int) $nodeHole->id()), 'field_organisation'));

    // 4. Unrouted category (Street Lighting) passes through to existing
    // _markaspot_group_derive_org_from_category() -> orgLighting.
    $this->resetCollectedMails();
    $nodeLighting = Node::create([
      'type' => 'service_request',
      'title' => 'Broken Street Lamp',
      'status' => 1,
      'field_jurisdiction' => [$this->rootA->id()],
      'field_category' => [$this->catLighting->id()],
      'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
    ]);
    $nodeLighting->save();
    $reloadedLighting = $this->reloadNode((int) $nodeLighting->id());
    $this->assertSame([(int) $this->orgLighting->id()], $this->extractIds($reloadedLighting, 'field_organisation'));
    $lightingMails = $this->getCollectedMails();
    $this->assertCount(1, $lightingMails);
    $this->assertSame('lighting@example.test', $lightingMails[0]['to']);
  }

  /**
   * Verifies errors abort BEFORE first DB write with 0 nodes, 0 rows, 0 mails.
   */
  public function testIntakeErrorsAbortBeforeWriteWithZeroMails(): void {
    $this->container->get('current_user')->setAccount($this->anonymous);
    $this->resetCollectedMails();

    // 1. Omitted coordinates (Drupal applies field_geolocation default_value)
    // MUST abort regardless of markaspot_validation defaultLocation setting!
    $this->container->get('config.storage')->write('markaspot_validation.settings', ['defaultLocation' => '0']);
    $this->container->get('config.factory')->reset('markaspot_validation.settings');
    try {
      Node::create([
        'type' => 'service_request',
        'title' => 'Omitted Coords Default 0',
        'status' => 1,
        'field_jurisdiction' => [$this->rootA->id()],
        'field_category' => [$this->catLitter->id()],
      ])->save();
      $this->fail('Expected EntityStorageException when coordinates are omitted (even with defaultLocation=0).');
    }
    catch (EntityStorageException) {
      // Expected.
    }

    // 1b. Mutating only geolocation metadata ('data') or only a single axis
    // ('lat' without 'lng') on a defaulted item MUST still abort!
    try {
      $metaOnly = Node::create([
        'type' => 'service_request',
        'title' => 'Metadata Only Mutation On Default',
        'status' => 1,
        'field_jurisdiction' => [$this->rootA->id()],
        'field_category' => [$this->catLitter->id()],
      ]);
      $metaOnly->get('field_geolocation')->first()?->set('data', ['note' => 'metadata-only']);
      $metaOnly->save();
      $this->fail('Expected EntityStorageException after metadata-only mutation on synthetic default coordinates.');
    }
    catch (EntityStorageException) {
      // Expected.
    }

    try {
      $singleAxis = Node::create([
        'type' => 'service_request',
        'title' => 'Single Axis Update On Default',
        'status' => 1,
        'field_jurisdiction' => [$this->rootA->id()],
        'field_category' => [$this->catLitter->id()],
      ]);
      $singleAxis->get('field_geolocation')->first()?->set('lat', 51.40);
      $singleAxis->save();
      $this->fail('Expected EntityStorageException after single-axis update leaving longitude synthetic.');
    }
    catch (EntityStorageException) {
      // Expected.
    }

    // 1c. Entity serialization round-trips (such as NodeForm preview tempstore)
    // MUST preserve synthetic default provenance across serialize/unserialize,
    // including after metadata-only or single-axis edits!
    foreach (['plain', 'meta', 'single_axis'] as $mode) {
      $unsaved = Node::create([
        'type' => 'service_request',
        'title' => 'Serialized Default ' . $mode,
        'status' => 1,
        'field_jurisdiction' => [$this->rootA->id()],
        'field_category' => [$this->catLitter->id()],
      ]);
      if ($mode === 'meta') {
        $unsaved->get('field_geolocation')->first()?->set('data', ['note' => 'preview-meta']);
      }
      elseif ($mode === 'single_axis') {
        $unsaved->get('field_geolocation')->first()?->set('lat', 51.40);
      }
      $restored = unserialize(serialize($unsaved), ['allowed_classes' => [Node::class]]);
      $this->assertInstanceOf(Node::class, $restored);
      try {
        $restored->save();
        $this->fail('Serialized synthetic default (' . $mode . ') must abort before DB write.');
      }
      catch (EntityStorageException) {
        // Expected.
      }
    }

    // 1d. Early presave rejection thrown by markaspot_group BEFORE
    // AreaIntakeHandler runs MUST NOT strip synthetic provenance across a
    // subsequent serialize/unserialize retry!
    $savedConfigJson = (string) $this->rootA->get('field_nuxt_config')->value;
    $this->rootA->set('field_nuxt_config', json_encode(['features' => ['personalAssignment' => FALSE]], JSON_THROW_ON_ERROR));
    $this->rootA->save();
    $earlyRejected = Node::create([
      'type' => 'service_request',
      'title' => 'Early Group Reject Then Retry',
      'status' => 1,
      'field_jurisdiction' => [$this->rootA->id()],
      'field_category' => [$this->catLitter->id()],
      'field_assignee' => [$this->rootAdminA->id()],
    ]);
    try {
      $earlyRejected->save();
      $this->fail('Expected early markaspot_group personal-assignment rejection.');
    }
    catch (EntityStorageException $e) {
      $this->assertStringContainsString('Personal assignment is disabled', $e->getMessage());
    }
    $this->rootA->set('field_nuxt_config', $savedConfigJson);
    $this->rootA->save();
    $earlyRejected->set('field_assignee', []);
    $retriedAfterEarlyReject = unserialize(serialize($earlyRejected), ['allowed_classes' => [Node::class]]);
    $this->assertInstanceOf(Node::class, $retriedAfterEarlyReject);
    try {
      $retriedAfterEarlyReject->save();
      $this->fail('Retrying serialized node after early presave rejection must still abort on synthetic default coordinates.');
    }
    catch (EntityStorageException $e) {
      $this->assertStringContainsString('Explicit report coordinates are required', $e->getMessage());
    }
    try {
      Node::create([
        'type' => 'service_request',
        'title' => 'Forged Org Anon',
        'status' => 1,
        'field_jurisdiction' => [$this->rootA->id()],
        'field_category' => [$this->catLitter->id()],
        'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
        'field_organisation' => [$this->orgTenantB->id()],
      ])->save();
      $this->fail('Expected EntityStorageException on unauthorized foreign field_organisation.');
    }
    catch (EntityStorageException) {
      // Expected.
    }

    // 2b. Authenticated citizen, read-only jur-member, view-only org member,
    // foreign-tenant staff, and child-district-only jur-moderator MUST ALL
    // abort when pre-populating a local ORG on root A!
    $childDistrictA = $this->createGroup('jur', 'Child District A', [
      'field_parent_jurisdiction' => $this->rootA->id(),
    ]);
    $childModA = User::create([
      'name' => 'child_mod_a',
      'mail' => 'child_mod_a@example.test',
      'status' => 1,
      'roles' => ['staff_editor'],
    ]);
    $childModA->save();
    $childDistrictA->addMember($childModA, ['group_roles' => ['jur-moderator']]);

    $orgViewOnly = User::create([
      'name' => 'org_view_only',
      'mail' => 'org_view@example.test',
      'status' => 1,
      'roles' => ['staff_editor'],
    ]);
    $orgViewOnly->save();
    $this->orgNe->addMember($orgViewOnly, ['group_roles' => ['org-viewer']]);

    foreach ([$this->citizen, $this->plainMemberA, $this->staffB, $childModA, $orgViewOnly] as $unauthorizedUser) {
      $this->container->get('current_user')->setAccount($unauthorizedUser);
      try {
        Node::create([
          'type' => 'service_request',
          'title' => 'Spoofed Org by ' . $unauthorizedUser->getAccountName(),
          'status' => 1,
          'field_jurisdiction' => [$this->rootA->id()],
          'field_category' => [$this->catLitter->id()],
          'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
          'field_organisation' => [$this->orgNe->id()],
        ])->save();
        $this->fail('Expected EntityStorageException for unauthorized account ' . $unauthorizedUser->getAccountName());
      }
      catch (EntityStorageException) {
        // Expected.
      }
    }
    $this->container->get('current_user')->setAccount($this->anonymous);

    // Unprivileged citizen cannot call admin target pickers directly.
    $targetValidator = $this->container->get('markaspot_areas.target_validator');
    try {
      $targetValidator->loadEligibleCategoriesForAdmin((int) $this->rootA->id(), $this->citizen);
      $this->fail('Citizen must not access loadEligibleCategoriesForAdmin.');
    }
    catch (AreaAccessDeniedException) {
      // Expected.
    }
    try {
      $targetValidator->loadEligibleOrganisationsForAdmin((int) $this->rootA->id(), $this->citizen);
      $this->fail('Citizen must not access loadEligibleOrganisationsForAdmin.');
    }
    catch (AreaAccessDeniedException) {
      // Expected.
    }

    // 2c. Forged exclusive facility org without stamping -> abort!
    try {
      Node::create([
        'type' => 'service_request',
        'title' => 'Forged Facility Org',
        'status' => 1,
        'field_jurisdiction' => [$this->rootA->id()],
        'field_category' => [$this->catLitter->id()],
        'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
        'field_facility' => 'park-01',
        'field_organisation' => [$this->orgFacility->id()],
      ])->save();
      $this->fail('Expected EntityStorageException on forged facility organisation.');
    }
    catch (EntityStorageException) {
      // Expected.
    }

    // 3a. Contradictory dual-root field_jurisdiction -> abort!
    try {
      Node::create([
        'type' => 'service_request',
        'title' => 'Dual Root',
        'status' => 1,
        'field_jurisdiction' => [$this->rootA->id(), $this->rootB->id()],
        'field_category' => [$this->catLitter->id()],
        'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
      ])->save();
      $this->fail('Expected EntityStorageException on contradictory dual-root jurisdiction.');
    }
    catch (EntityStorageException) {
      // Expected.
    }

    // 3b. Ambiguous multi-root category with empty jur -> abort!
    $sharedCategory = Term::create([
      'vid' => 'service_category',
      'name' => 'Shared Category AB',
      'field_jurisdiction' => [$this->rootA->id(), $this->rootB->id()],
    ]);
    $sharedCategory->save();
    try {
      Node::create([
        'type' => 'service_request',
        'title' => 'Ambiguous Shared Category',
        'status' => 1,
        'field_category' => [$sharedCategory->id()],
        'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
      ])->save();
      $this->fail('Expected EntityStorageException on ambiguous multi-root category.');
    }
    catch (EntityStorageException) {
      // Expected.
    }

    // Verify ZERO nodes, ZERO decisions, and ZERO mails were created!
    $nodeCount = (int) $this->container->get('database')
      ->select('node')
      ->countQuery()
      ->execute()
      ->fetchField();
    $decisionCount = (int) $this->container->get('database')
      ->select(AreaDecisionRecorder::TABLE)
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertSame(0, $nodeCount);
    $this->assertSame(0, $decisionCount);
    $this->assertSame([], $this->getCollectedMails());

    // 4. Legitimate report submitted EXPLICITLY at map-center coordinates MUST
    // succeed and route to SW quadrant even when defaultLocation=1!
    $this->container->get('config.storage')->write('markaspot_validation.settings', ['defaultLocation' => '1']);
    $this->container->get('config.factory')->reset('markaspot_validation.settings');
    $nodeAtCenter = Node::create([
      'type' => 'service_request',
      'title' => 'Explicit Report At Map Center',
      'status' => 1,
      'field_jurisdiction' => [$this->rootA->id()],
      'field_category' => [$this->catLitter->id()],
      'field_geolocation' => ['lat' => self::DEFAULT_LAT, 'lng' => self::DEFAULT_LNG],
    ]);
    $nodeAtCenter->save();
    $this->assertSame([(int) $this->orgSw->id()], $this->extractIds($this->reloadNode((int) $nodeAtCenter->id()), 'field_organisation'));

    // Serialized explicit map-center report MUST ALSO succeed after preview.
    $unsavedExplicit = Node::create([
      'type' => 'service_request',
      'title' => 'Serialized Explicit Report At Map Center',
      'status' => 1,
      'field_jurisdiction' => [$this->rootA->id()],
      'field_category' => [$this->catLitter->id()],
      'field_geolocation' => ['lat' => self::DEFAULT_LAT, 'lng' => self::DEFAULT_LNG],
    ]);
    $restoredExplicit = unserialize(serialize($unsavedExplicit), ['allowed_classes' => [Node::class]]);
    $this->assertInstanceOf(Node::class, $restoredExplicit);
    $restoredExplicit->save();
    $this->assertSame([(int) $this->orgSw->id()], $this->extractIds($this->reloadNode((int) $restoredExplicit->id()), 'field_organisation'));

    $this->container->get('config.storage')->write('markaspot_validation.settings', ['defaultLocation' => '0']);
    $this->container->get('config.factory')->reset('markaspot_validation.settings');
  }

  /**
   * Verifies preservation of legacy tenants, edits, manual, sync & split paths.
   */
  public function testPreservationOfExistingBehaviors(): void {
    // 1. Tenant B has NO active area set -> existing category derivation works
    // unchanged and writes ZERO markaspot_areas_decision rows.
    $this->container->get('current_user')->setAccount($this->anonymous);
    $nodeB = Node::create([
      'type' => 'service_request',
      'title' => 'South City Litter',
      'status' => 1,
      'field_jurisdiction' => [$this->rootB->id()],
      'field_category' => [$this->catLitterB->id()],
      'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
    ]);
    $nodeB->save();
    $reloadedNodeB = $this->reloadNode((int) $nodeB->id());
    $this->assertSame([(int) $this->orgTenantB->id()], $this->extractIds($reloadedNodeB, 'field_organisation'));
    $this->assertFalse($reloadedNodeB->get('field_organisation')->access('view', $this->anonymous, TRUE)->isForbidden());
    $bDecisions = (int) $this->container->get('database')
      ->select(AreaDecisionRecorder::TABLE)
      ->condition('nid', (int) $nodeB->id())
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertSame(0, $bDecisions);

    // 1a-ii. Legacy tenant B saving with omitted coordinates (synthetic default
    // applied) MUST persist clean field_geolocation_data in SQL with ZERO
    // internal synthetic provenance keys in base or revision tables.
    $nodeBDefault = Node::create([
      'type' => 'service_request',
      'title' => 'South City Default Coords Clean Storage',
      'status' => 1,
      'field_jurisdiction' => [$this->rootB->id()],
      'field_category' => [$this->catLitterB->id()],
    ]);
    $nodeBDefault->save();
    $db = $this->container->get('database');
    $baseGeoRows = $db->select('node__field_geolocation', 'g')
      ->fields('g', ['field_geolocation_data'])
      ->condition('g.entity_id', (int) $nodeBDefault->id())
      ->execute()
      ->fetchCol();
    $revGeoRows = $db->select('node_revision__field_geolocation', 'g')
      ->fields('g', ['field_geolocation_data'])
      ->condition('g.entity_id', (int) $nodeBDefault->id())
      ->execute()
      ->fetchCol();
    $this->assertNotEmpty($baseGeoRows, 'Base geolocation row must exist for persisted legacy report.');
    $this->assertNotEmpty($revGeoRows, 'Revision geolocation row must exist for persisted legacy report.');
    foreach ($baseGeoRows as $baseGeoData) {
      $this->assertStringNotContainsString(
        '_markaspot_areas_synthetic',
        (string) $baseGeoData,
        'Persisted base field_geolocation_data must never store internal synthetic markers.',
      );
    }
    foreach ($revGeoRows as $revGeoData) {
      $this->assertStringNotContainsString(
        '_markaspot_areas_synthetic',
        (string) $revGeoData,
        'Persisted revision field_geolocation_data must never store internal synthetic markers.',
      );
    }

    // 1b. Unrelated tenants without active areas (rootB + rootC) suffer ZERO
    // interference even on mismatched jur/category inputs.
    $rootC = $this->createGroup('jur', 'East City');
    $nodeUnrelated = Node::create([
      'type' => 'service_request',
      'title' => 'Unrelated Tenant Control',
      'status' => 1,
      'field_jurisdiction' => [$rootC->id()],
      'field_category' => [$this->catLitterB->id()],
      'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
    ]);
    $nodeUnrelated->save();
    $this->assertGreaterThan(0, (int) $nodeUnrelated->id());

    // 2a. Authorized staff manual multi-ORG assignment in DESCENDING ID order
    // -> BOTH ORGs preserved in exact caller-submitted order!
    $this->container->get('current_user')->setAccount($this->staffA);
    $expectedMultiOrdered = [(int) $this->orgNe->id(), (int) $this->orgNw->id()];
    $this->assertGreaterThan($expectedMultiOrdered[1], $expectedMultiOrdered[0], 'Fixture must test descending org ID order.');
    $nodeMulti = Node::create([
      'type' => 'service_request',
      'title' => 'Manual Multi-Org',
      'status' => 1,
      'field_jurisdiction' => [$this->rootA->id()],
      'field_category' => [$this->catLitter->id()],
      'field_geolocation' => ['lat' => 51.30, 'lng' => 6.65],
      'field_organisation' => [$this->orgNe->id(), $this->orgNw->id()],
    ]);
    $nodeMulti->save();
    $this->assertSame(
      $expectedMultiOrdered,
      $this->extractIdsOrdered($this->reloadNode((int) $nodeMulti->id()), 'field_organisation'),
      'Exact caller-submitted multi-organisation ordering must be preserved.',
    );

    // 2b. Authorized staff manual multi-ORG when field_jurisdiction is OMITTED
    // (derived from category) MUST ALSO preserve both ORGs in order!
    $nodeMultiDerivedJur = Node::create([
      'type' => 'service_request',
      'title' => 'Manual Multi-Org Derived Jur',
      'status' => 1,
      'field_category' => [$this->catLitter->id()],
      'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
      'field_organisation' => [$this->orgNe->id(), $this->orgNw->id()],
    ]);
    $nodeMultiDerivedJur->save();
    $reloadedMultiDerived = $this->reloadNode((int) $nodeMultiDerivedJur->id());
    $this->assertSame([(int) $this->rootA->id()], $this->extractIds($reloadedMultiDerived, 'field_jurisdiction'));
    $this->assertSame($expectedMultiOrdered, $this->extractIdsOrdered($reloadedMultiDerived, 'field_organisation'));

    // 2c. Partial removal preservation under most_specific: root-owned +
    // child-owned ORGs submitted with root jur + coordinates inside child
    // district MUST preserve BOTH recipients through final insert!
    $this->container->get('current_user')->setAccount($this->rootAdminA);
    $childJur = $this->createGroup('jur', 'NW Child District', [
      'field_parent_jurisdiction' => $this->rootA->id(),
      'field_boundary' => json_encode([
        'type' => 'Polygon',
        'coordinates' => [[[6.50, 51.35], [6.60, 51.35], [6.60, 51.45], [6.50, 51.45], [6.50, 51.35]]],
      ], JSON_THROW_ON_ERROR),
    ]);
    $orgChild = $this->createOrg('Child Unit NW', $childJur, 'child_nw@example.test');
    $this->container->get('database')->update('group__field_jurisdiction')
      ->fields(['field_jurisdiction_target_id' => (int) $childJur->id()])
      ->condition('entity_id', (int) $orgChild->id())
      ->execute();
    $this->container->get('entity_type.manager')->getStorage('group')->resetCache([(int) $orgChild->id()]);
    $this->container->get('markaspot_group.organisation_hierarchy_resolver')->resetCache();
    $this->container->get('markaspot_group.hierarchy_resolver')->resetCache();
    $this->container->get('current_user')->setAccount($this->staffA);
    $expectedMixed = [(int) $this->orgNw->id(), (int) $orgChild->id()];
    sort($expectedMixed);
    $nodePartialPreserve = Node::create([
      'type' => 'service_request',
      'title' => 'Manual Mixed Root + Child Org',
      'status' => 1,
      'field_jurisdiction' => [$this->rootA->id()],
      'field_category' => [$this->catLitter->id()],
      'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
      'field_organisation' => [$this->orgNw->id(), $orgChild->id()],
    ]);
    $nodePartialPreserve->save();
    $this->assertSame($expectedMixed, $this->extractIds($this->reloadNode((int) $nodePartialPreserve->id()), 'field_organisation'));

    // 2c-ii. Child-only editor (member ONLY of childJur, NOT rootA) MUST be
    // allowed to preserve a manual child-owned ORG under both root-submitted
    // (geo-resolved to childJur) and explicit child-submitted most_specific!
    $this->container->get('current_user')->setAccount($this->rootAdminA);
    $childOnlyEditor = User::create([
      'name' => 'child_only_editor',
      'mail' => 'child_editor@example.test',
      'status' => 1,
      'roles' => ['staff_editor'],
    ]);
    $childOnlyEditor->save();
    $childJur->addMember($childOnlyEditor, ['group_roles' => ['jur-editorial']]);
    $this->container->get('current_user')->setAccount($childOnlyEditor);

    $nodeChildEditorRootSubmit = Node::create([
      'type' => 'service_request',
      'title' => 'Child Editor Root Submit Under Most Specific',
      'status' => 1,
      'field_jurisdiction' => [$this->rootA->id()],
      'field_category' => [$this->catLitter->id()],
      'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
      'field_organisation' => [$orgChild->id()],
    ]);
    $nodeChildEditorRootSubmit->save();
    $this->assertSame(
      [(int) $orgChild->id()],
      $this->extractIds($this->reloadNode((int) $nodeChildEditorRootSubmit->id()), 'field_organisation'),
    );

    $nodeChildEditorExplicitChild = Node::create([
      'type' => 'service_request',
      'title' => 'Child Editor Explicit Child Under Most Specific',
      'status' => 1,
      'field_jurisdiction' => [$childJur->id()],
      'field_category' => [$this->catLitter->id()],
      'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
      'field_organisation' => [$orgChild->id()],
    ]);
    $nodeChildEditorExplicitChild->save();
    $this->assertSame(
      [(int) $orgChild->id()],
      $this->extractIds($this->reloadNode((int) $nodeChildEditorExplicitChild->id()), 'field_organisation'),
    );

    // Negative control: synthetic map-center default coordinates inside a child
    // district MUST NEVER authorize a child-only editor submitting rootA!
    $this->container->get('current_user')->setAccount($this->rootAdminA);
    $childSwJur = $this->createGroup('jur', 'SW Child District Covering Default', [
      'field_parent_jurisdiction' => $this->rootA->id(),
      'field_boundary' => json_encode([
        'type' => 'Polygon',
        'coordinates' => [[[6.50, 51.25], [6.60, 51.25], [6.60, 51.35], [6.50, 51.35], [6.50, 51.25]]],
      ], JSON_THROW_ON_ERROR),
    ]);
    $orgSwChild = $this->createOrg('Child Unit SW', $childSwJur, 'child_sw@example.test');
    $this->container->get('database')->update('group__field_jurisdiction')
      ->fields(['field_jurisdiction_target_id' => (int) $childSwJur->id()])
      ->condition('entity_id', (int) $orgSwChild->id())
      ->execute();
    $this->container->get('entity_type.manager')->getStorage('group')->resetCache([(int) $orgSwChild->id()]);
    $this->container->get('markaspot_group.organisation_hierarchy_resolver')->resetCache();
    $this->container->get('markaspot_group.hierarchy_resolver')->resetCache();
    $childSwOnlyEditor = User::create([
      'name' => 'child_sw_only_editor',
      'mail' => 'child_sw_editor@example.test',
      'status' => 1,
      'roles' => ['staff_editor'],
    ]);
    $childSwOnlyEditor->save();
    $childSwJur->addMember($childSwOnlyEditor, ['group_roles' => ['jur-editorial']]);
    $this->container->get('current_user')->setAccount($childSwOnlyEditor);
    try {
      Node::create([
        'type' => 'service_request',
        'title' => 'Synthetic Default Must Not Authorize Child Editor',
        'status' => 1,
        'field_jurisdiction' => [$this->rootA->id()],
        'field_category' => [$this->catLitter->id()],
        'field_organisation' => [$orgSwChild->id()],
      ])->save();
      $this->fail('Omitted coordinates must never authorize a child-only editor via default map center.');
    }
    catch (EntityStorageException) {
      // Expected.
    }

    // Sibling-district insert-time isolation: an NW-only editor submitting
    // explicit NW jurisdiction + root-owned orgNw while OMITTING coordinates
    // (default map center lies inside sibling district childSwJur) MUST keep
    // field_jurisdiction = NW and NEVER acquire a childSwJur group link!
    $this->container->get('current_user')->setAccount($childOnlyEditor);
    $nodeNwOmittedCoords = Node::create([
      'type' => 'service_request',
      'title' => 'NW Editor Omitted Coords Sibling Isolation',
      'status' => 1,
      'field_jurisdiction' => [$childJur->id()],
      'field_category' => [$this->catLitter->id()],
      'field_organisation' => [$this->orgNw->id()],
    ]);
    $nodeNwOmittedCoords->save();
    $reloadedNwOmitted = $this->reloadNode((int) $nodeNwOmittedCoords->id());
    $this->assertSame(
      [(int) $childJur->id()],
      $this->extractIds($reloadedNwOmitted, 'field_jurisdiction'),
      'Synthetic default coordinates inside a sibling district must never overwrite explicit field_jurisdiction on insert.',
    );
    $this->assertSame([(int) $this->orgNw->id()], $this->extractIds($reloadedNwOmitted, 'field_organisation'));
    $jurRels = $this->container->get('entity_type.manager')
      ->getStorage('group_relationship')
      ->loadByProperties([
        'entity_id' => (int) $reloadedNwOmitted->id(),
        'plugin_id' => 'group_node:service_request',
      ]);
    $linkedJurIds = [];
    foreach ($jurRels as $rel) {
      $grp = $rel->getGroup();
      if ($grp && $grp->bundle() === 'jur') {
        $linkedJurIds[] = (int) $grp->id();
      }
    }
    $this->assertNotContains(
      (int) $childSwJur->id(),
      $linkedJurIds,
      'Synthetic default coordinates must never attach the report to a sibling sub-jurisdiction group.',
    );

    // Multi-sibling jurisdiction submission: an SW-only editor (even with
    // create permission in BOTH SW-owned orgSwChild AND root-owned orgNw)
    // submitting [SW, NW] while omitting coordinates MUST abort before DB write
    // (zero nodes, zero node_access grants for NW)!
    $this->container->get('current_user')->setAccount($this->rootAdminA);
    $orgSwChild->addMember($childSwOnlyEditor, ['group_roles' => ['org-creator']]);
    $this->orgNw->addMember($childSwOnlyEditor, ['group_roles' => ['org-creator']]);
    $this->container->get('current_user')->setAccount($childSwOnlyEditor);
    $nodeCountBeforeMultiSib = (int) $this->container->get('database')->select('node')->countQuery()->execute()->fetchField();
    $grantCountBeforeMultiSib = (int) $this->container->get('database')
      ->select('node_access', 'na')
      ->condition('na.gid', (int) $childJur->id())
      ->countQuery()
      ->execute()
      ->fetchField();
    foreach ([$this->orgNw, $orgSwChild] as $targetOrg) {
      try {
        Node::create([
          'type' => 'service_request',
          'title' => 'SW Editor Unauthorized Sibling NW Scope (' . $targetOrg->label() . ')',
          'status' => 1,
          'field_jurisdiction' => [$childSwJur->id(), $childJur->id()],
          'field_category' => [$this->catLitter->id()],
          'field_organisation' => [$targetOrg->id()],
        ])->save();
        $this->fail('SW-only editor submitting sibling districts [SW, NW] with ' . $targetOrg->label() . ' must abort before DB write.');
      }
      catch (EntityStorageException) {
        // Expected.
      }
    }
    $this->assertSame(
      $nodeCountBeforeMultiSib,
      (int) $this->container->get('database')->select('node')->countQuery()->execute()->fetchField(),
      'Rejected multi-sibling submission must persist zero nodes.',
    );
    $this->assertSame(
      $grantCountBeforeMultiSib,
      (int) $this->container->get('database')
        ->select('node_access', 'na')
        ->condition('na.gid', (int) $childJur->id())
        ->countQuery()
        ->execute()
        ->fetchField(),
      'Rejected multi-sibling submission must create zero node_access grants for unauthorized sibling NW.',
    );

    // Unrouted category (Street Lighting) with empty field_organisation and
    // omitted coordinates: markaspot_areas must NOT suppress base boundary
    // replacement, so base markaspot_group replaces [SW, NW] with [SW] and
    // creates zero node_access grants for unauthorized sibling NW.
    $nodeUnroutedMultiSib = Node::create([
      'type' => 'service_request',
      'title' => 'Unrouted Empty Org Multi-Sibling Base Behavior',
      'status' => 1,
      'field_jurisdiction' => [$childSwJur->id(), $childJur->id()],
      'field_category' => [$this->catLighting->id()],
    ]);
    $nodeUnroutedMultiSib->save();
    $reloadedUnroutedMultiSib = $this->reloadNode((int) $nodeUnroutedMultiSib->id());
    $this->assertSame(
      [(int) $childSwJur->id()],
      $this->extractIds($reloadedUnroutedMultiSib, 'field_jurisdiction'),
      'Unrouted category must keep base boundary replacement to SW instead of retaining sibling NW.',
    );
    $this->assertSame(
      $grantCountBeforeMultiSib,
      (int) $this->container->get('database')
        ->select('node_access', 'na')
        ->condition('na.gid', (int) $childJur->id())
        ->countQuery()
        ->execute()
        ->fetchField(),
      'Unrouted category with empty org must create zero node_access grants for sibling NW.',
    );

    // Inactive tenant sharing a multi-root category with active rootA MUST NOT
    // have its legacy insert-time sub-jurisdiction boundary routing altered.
    $this->container->get('current_user')->setAccount($this->rootAdminA);
    $childJurB = $this->createGroup('jur', 'South City District Covering Default', [
      'field_parent_jurisdiction' => $this->rootB->id(),
      'field_boundary' => json_encode([
        'type' => 'Polygon',
        'coordinates' => [[[6.50, 51.25], [6.60, 51.25], [6.60, 51.35], [6.50, 51.35], [6.50, 51.25]]],
      ], JSON_THROW_ON_ERROR),
    ]);
    $sharedCategoryAB = Term::create([
      'vid' => 'service_category',
      'name' => 'Shared Multi-Root Category',
      'field_jurisdiction' => [$this->rootA->id(), $this->rootB->id()],
    ]);
    $sharedCategoryAB->save();
    $this->container->get('markaspot_group.organisation_hierarchy_resolver')->resetCache();
    $this->container->get('markaspot_group.hierarchy_resolver')->resetCache();
    $this->container->get('current_user')->setAccount($this->anonymous);
    $nodeInactiveShared = Node::create([
      'type' => 'service_request',
      'title' => 'Inactive Root B Shared Category Omitted Coords',
      'status' => 1,
      'field_jurisdiction' => [$this->rootB->id()],
      'field_category' => [$sharedCategoryAB->id()],
    ]);
    $nodeInactiveShared->save();
    $this->assertSame(
      [(int) $childJurB->id()],
      $this->extractIds($this->reloadNode((int) $nodeInactiveShared->id()), 'field_jurisdiction'),
      'Inactive tenant B sharing a category with active tenant A must retain untouched legacy boundary assignment.',
    );

    // Inactive tenant B sharing a multi-root category with active rootA MUST
    // ALSO keep untouched legacy presave org filtering (never restored by
    // markaspot_areas) on rootB + childB coordinates + childB-owned org.
    $rootUser = User::load(1);
    $this->assertNotNull($rootUser);
    $this->container->get('current_user')->setAccount($rootUser);
    $orgChildB = $this->createOrg('South Child Unit', $childJurB, 'child_b@example.test');
    $this->container->get('database')->update('group__field_jurisdiction')
      ->fields(['field_jurisdiction_target_id' => (int) $childJurB->id()])
      ->condition('entity_id', (int) $orgChildB->id())
      ->execute();
    $this->container->get('entity_type.manager')->getStorage('group')->resetCache([(int) $orgChildB->id()]);
    $this->container->get('markaspot_group.organisation_hierarchy_resolver')->resetCache();
    $this->container->get('markaspot_group.hierarchy_resolver')->resetCache();
    $editorB = User::create([
      'name' => 'editorial_b',
      'mail' => 'editorial_b@example.test',
      'status' => 1,
      'roles' => ['staff_editor'],
    ]);
    $editorB->save();
    $this->rootB->addMember($editorB, ['group_roles' => ['jur-editorial']]);
    $this->assertTrue(
      $this->container->get('markaspot_areas.access_policy')->canAssignOrganisationInRoot(
        $editorB,
        (int) $this->rootB->id(),
        [(int) $orgChildB->id()],
        (int) $childJurB->id(),
      ),
      'Control assertion: editorB must hold real assignment authority on rootB/childJurB.',
    );
    $this->container->get('current_user')->setAccount($editorB);
    $nodeInactiveSharedManual = Node::create([
      'type' => 'service_request',
      'title' => 'Inactive Root B Shared Category Manual Child Org',
      'status' => 1,
      'field_jurisdiction' => [$this->rootB->id()],
      'field_category' => [$sharedCategoryAB->id()],
      'field_geolocation' => ['lat' => 51.30, 'lng' => 6.55],
      'field_organisation' => [$orgChildB->id()],
    ]);
    $nodeInactiveSharedManual->save();
    $reloadedInactiveManual = $this->reloadNode((int) $nodeInactiveSharedManual->id());
    $this->assertSame(
      [(int) $childJurB->id()],
      $this->extractIds($reloadedInactiveManual, 'field_jurisdiction'),
    );
    $this->assertSame(
      [],
      $this->extractIds($reloadedInactiveManual, 'field_organisation'),
      'Inactive tenant B must not have legacy presave-filtered child org restored by markaspot_areas.',
    );
    $this->container->get('current_user')->setAccount($this->staffA);

    // 2d. Explicit child jurisdiction + child-owned ORG under 'root' strategy:
    // markaspot_group keeps an already populated field_jurisdiction under
    // 'root' strategy, so effective-jurisdiction evaluation must match it.
    $this->container->get('config.storage')->write('markaspot_group.settings', [
      'jurisdiction_group_type' => 'jur',
      'org_group_type' => 'org',
      'org_hierarchy_mode' => 'most_specific',
      'jurisdiction_field_strategy' => 'root',
    ]);
    $this->container->get('config.factory')->reset('markaspot_group.settings');
    $nodeRootStrategyChild = Node::create([
      'type' => 'service_request',
      'title' => 'Explicit Child Under Root Strategy',
      'status' => 1,
      'field_jurisdiction' => [$childJur->id()],
      'field_category' => [$this->catLitter->id()],
      'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
      'field_organisation' => [$orgChild->id()],
    ]);
    $nodeRootStrategyChild->save();
    $this->assertSame(
      [(int) $orgChild->id()],
      $this->extractIds($this->reloadNode((int) $nodeRootStrategyChild->id()), 'field_organisation'),
    );
    $this->container->get('config.storage')->write('markaspot_group.settings', [
      'jurisdiction_group_type' => 'jur',
      'org_group_type' => 'org',
      'org_hierarchy_mode' => 'most_specific',
      'jurisdiction_field_strategy' => 'most_specific',
    ]);
    $this->container->get('config.factory')->reset('markaspot_group.settings');

    // 3. Existing report category change: markaspot_areas MUST NOT trigger on
    // update. Switching an existing Lighting report to Litter
    // must NOT invoke area routing to assign orgNw, and must write zero new
    // decision audit rows.
    $this->container->get('current_user')->setAccount($this->anonymous);
    $nodeExisting = Node::create([
      'type' => 'service_request',
      'title' => 'Existing Lighting Report',
      'status' => 1,
      'field_jurisdiction' => [$this->rootA->id()],
      'field_category' => [$this->catLighting->id()],
      'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
    ]);
    $nodeExisting->save();
    $reloadedExisting = $this->reloadNode((int) $nodeExisting->id());
    $this->assertSame([(int) $this->orgLighting->id()], $this->extractIds($reloadedExisting, 'field_organisation'));

    $this->container->get('current_user')->setAccount($this->staffA);
    $reloadedExisting->setNewRevision(TRUE);
    $reloadedExisting->set('field_category', [$this->catLitter->id()]);
    $reloadedExisting->save();
    $afterCatChange = $this->reloadNode((int) $reloadedExisting->id());
    $this->assertNotContains((int) $this->orgNw->id(), $this->extractIds($afterCatChange, 'field_organisation'));
    $existingDecisionCount = (int) $this->container->get('database')
      ->select(AreaDecisionRecorder::TABLE)
      ->condition('nid', (int) $afterCatChange->id())
      ->condition('vid', (int) $afterCatChange->getRevisionId())
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertSame(0, $existingDecisionCount);

    // 4. Migration (setSyncing(TRUE)) skips routing even with empty coords.
    $nodeSync = Node::create([
      'type' => 'service_request',
      'title' => 'Migrated Report',
      'status' => 1,
      'field_jurisdiction' => [$this->rootA->id()],
      'field_category' => [$this->catLitter->id()],
    ]);
    $nodeSync->setSyncing(TRUE);
    $nodeSync->save();
    $this->assertSame([], $this->extractIds($this->reloadNode((int) $nodeSync->id()), 'field_organisation'));

    // 5. Dashboard SplitRequestContext skips area routing on split children.
    $splitContext = new SplitRequestContext();
    $this->rebindIntakeHandler(NULL, $splitContext);
    $nodeSplit = Node::create([
      'type' => 'service_request',
      'title' => 'Split Child Report',
      'status' => 1,
      'field_jurisdiction' => [$this->rootA->id()],
      'field_category' => [$this->catLitter->id()],
    ]);
    $splitContext->saveChild($nodeSplit);
    $this->assertSame([], $this->extractIds($this->reloadNode((int) $nodeSplit->id()), 'field_organisation'));

    // 6. Exclusive facility preserves orgFacility ONLY when stamped by
    // FacilityManager object-identity provenance.
    $facilityOrgId = (int) $this->orgFacility->id();
    $stubFacilityManager = new class ($facilityOrgId) {

      /**
       * Stamped org IDs keyed by exact service_request object identity.
       *
       * @var \SplObjectStorage<\Drupal\node\NodeInterface, int>
       */
      private \SplObjectStorage $stamped;

      public function __construct(private readonly int $orgId) {
        $this->stamped = new \SplObjectStorage();
      }

      /**
       * Records trusted facility org assignment for an exact node instance.
       */
      public function stamp(NodeInterface $node): void {
        $this->stamped[$node] = $this->orgId;
      }

      /**
       * Returns the facility-assigned org ID for this exact node instance.
       */
      public function getAssignedOrganisationId(NodeInterface $node): ?int {
        return $this->stamped->contains($node) ? (int) $this->stamped[$node] : NULL;
      }

    };
    $this->rebindIntakeHandler($stubFacilityManager, NULL);
    $this->container->get('current_user')->setAccount($this->anonymous);
    $nodeFacility = Node::create([
      'type' => 'service_request',
      'title' => 'Exclusive Facility Report',
      'status' => 1,
      'field_jurisdiction' => [$this->rootA->id()],
      'field_category' => [$this->catLitter->id()],
      'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
      'field_facility' => 'park-01',
      // Simulates markaspot_facility_node_presave running first.
      'field_organisation' => [$this->orgFacility->id()],
    ]);
    $stubFacilityManager->stamp($nodeFacility);
    $nodeFacility->save();
    $this->assertSame(
      [(int) $this->orgFacility->id()],
      $this->extractIds($this->reloadNode((int) $nodeFacility->id()), 'field_organisation'),
    );

    // 7. Audit-vs-recipient consistency guard: if area assignment was
    // NOT applied on insert, recordDecisionOnInsert writes ZERO audit rows.
    $mismatchedDecision = new AreaResolutionResult(
      AreaResolutionResult::OUTCOME_ASSIGNED,
      (int) $this->rootA->id(),
      (int) $this->orgNw->id(),
      $this->activeRevisionA,
      ['r-nw'],
      'r-nw',
      'area_match',
    );
    $this->container->get('markaspot_areas.intake')->recordDecisionOnInsert($nodeFacility, $mismatchedDecision, FALSE);
    try {
      $this->container->get('markaspot_areas.intake')->recordDecisionOnInsert($nodeFacility, $mismatchedDecision, TRUE);
      $this->fail('Expected EntityStorageException when persisted field_organisation diverges from applied area decision.');
    }
    catch (EntityStorageException) {
      // Expected fail-closed divergence protection.
    }
    $facilityDecisionCount = (int) $this->container->get('database')
      ->select(AreaDecisionRecorder::TABLE)
      ->condition('nid', (int) $nodeFacility->id())
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertSame(0, $facilityDecisionCount, 'Must never record an assigned audit row that disagrees with persisted field_organisation.');
  }

  /**
   * Verifies area notification emails wait for root transaction commit.
   */
  public function testNotificationEmailsDeferredUntilTransactionCommit(): void {
    $this->container->get('current_user')->setAccount($this->anonymous);
    $realMailManager = $this->container->get('plugin.manager.mail');

    // In-memory PHP spy survives SQL rollbacks so premature sends are caught.
    $mailSpy = new class ($realMailManager) implements MailManagerInterface {

      /**
       * Recorded outgoing mail calls.
       *
       * @var array<int, array<string, mixed>>
       */
      public array $sent = [];

      public function __construct(private readonly MailManagerInterface $inner) {}

      /**
       * {@inheritdoc}
       */
      public function mail($module, $key, $to, $langcode, $params = [], $reply = NULL, $send = TRUE): array {
        $this->sent[] = ['module' => $module, 'key' => $key, 'to' => $to];
        return $this->inner->mail($module, $key, $to, $langcode, $params, $reply, $send);
      }

      /**
       * {@inheritdoc}
       */
      public function getInstance(array $options) {
        return $this->inner->getInstance($options);
      }

      /**
       * {@inheritdoc}
       */
      public function getDefinition($plugin_id, $exception_on_invalid = TRUE) {
        return $this->inner->getDefinition($plugin_id, $exception_on_invalid);
      }

      /**
       * {@inheritdoc}
       */
      public function getDefinitions() {
        return $this->inner->getDefinitions();
      }

      /**
       * {@inheritdoc}
       */
      public function hasDefinition($plugin_id) {
        return $this->inner->hasDefinition($plugin_id);
      }

      /**
       * {@inheritdoc}
       */
      public function createInstance($plugin_id, array $configuration = []) {
        return $this->inner->createInstance($plugin_id, $configuration);
      }

    };
    $this->container->set('plugin.manager.mail', $mailSpy);

    $db = $this->container->get('database');

    // 1a. Rolled-back outer transaction with pending assigned-team notification
    // MUST emit ZERO emails!
    $txRollback = $db->startTransaction();
    $rolledBack = Node::create([
      'type' => 'service_request',
      'title' => 'Rolled Back Team Intake',
      'status' => 1,
      'field_jurisdiction' => [$this->rootA->id()],
      'field_category' => [$this->catLitter->id()],
      'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
      'field_assigned_team' => [$this->orgNw->id()],
    ]);
    $rolledBack->_markaspot_group_pending_assigned_team_notification = (int) $this->orgNw->id();
    $rolledBack->save();
    $this->assertSame([], $mailSpy->sent, 'No email may fire before the outer transaction commits.');
    $txRollback->rollBack();
    unset($txRollback);
    $this->assertSame([], $mailSpy->sent, 'Rolled-back team transaction must emit zero notification emails.');

    // 1b. Rolled-back outer transaction with non-self assignee ONLY (no
    // assigned team so Group exclusivity preserves field_assignee) MUST emit
    // ZERO emails!
    $this->container->get('current_user')->setAccount($this->staffA);
    $txRollbackAssignee = $db->startTransaction();
    $rolledBackAssignee = Node::create([
      'type' => 'service_request',
      'title' => 'Rolled Back Assignee Intake',
      'status' => 1,
      'field_jurisdiction' => [$this->rootA->id()],
      'field_category' => [$this->catLitter->id()],
      'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
      'field_assignee' => [$this->rootAdminA->id()],
    ]);
    $rolledBackAssignee->save();
    $this->assertSame(
      [(int) $this->rootAdminA->id()],
      $this->extractIds($this->reloadNode((int) $rolledBackAssignee->id()), 'field_assignee'),
      'Assignee must remain populated before rollback to exercise assignee notification deferral.',
    );
    $this->assertSame([], $mailSpy->sent, 'Assignee notification must not fire before transaction commits.');
    $txRollbackAssignee->rollBack();
    unset($txRollbackAssignee);
    $this->assertSame([], $mailSpy->sent, 'Rolled-back assignee transaction must emit zero notification emails.');
    $this->container->get('current_user')->setAccount($this->anonymous);

    // 1c. Enabling a conflicting legacy ECA org-sync model AFTER publication
    // MUST abort governed intake BEFORE DB write with ZERO emails!
    $this->container->get('config.storage')->write('eca.eca.custom_post_publish_sync', [
      'id' => 'custom_post_publish_sync',
      'status' => TRUE,
      'actions' => [
        'sync_org' => [
          'plugin' => 'service_request_sync_organisations',
        ],
      ],
    ]);
    $this->container->get('config.factory')->reset('eca.eca.custom_post_publish_sync');
    $nodesBeforeEca = (int) $db->select('node')->countQuery()->execute()->fetchField();
    try {
      Node::create([
        'type' => 'service_request',
        'title' => 'Blocked By Post-Publish ECA',
        'status' => 1,
        'field_jurisdiction' => [$this->rootA->id()],
        'field_category' => [$this->catLitter->id()],
        'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
      ])->save();
      $this->fail('Expected EntityStorageException when conflicting ECA model is enabled after publication.');
    }
    catch (EntityStorageException) {
      // Expected.
    }
    $this->assertSame($nodesBeforeEca, (int) $db->select('node')->countQuery()->execute()->fetchField());
    $this->assertSame([], $mailSpy->sent);
    $this->container->get('config.storage')->delete('eca.eca.custom_post_publish_sync');
    $this->container->get('config.factory')->reset('eca.eca.custom_post_publish_sync');

    // 2. Rolled-back nested savepoint inside a committed outer transaction
    // MUST ALSO emit ZERO phantom notification emails!
    $txOuter = $db->startTransaction();
    $txInner = $db->startTransaction();
    Node::create([
      'type' => 'service_request',
      'title' => 'Savepoint Rolled Back Intake',
      'status' => 1,
      'field_jurisdiction' => [$this->rootA->id()],
      'field_category' => [$this->catLitter->id()],
      'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
    ])->save();
    $txInner->rollBack();
    unset($txInner);
    unset($txOuter);
    $this->assertSame([], $mailSpy->sent, 'Rolled-back nested savepoint inside committed outer transaction must emit zero emails.');

    // 3. Committed outer transaction emits EXACTLY ONE email AFTER commit!
    $txCommit = $db->startTransaction();
    Node::create([
      'type' => 'service_request',
      'title' => 'Committed Intake',
      'status' => 1,
      'field_jurisdiction' => [$this->rootA->id()],
      'field_category' => [$this->catLitter->id()],
      'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
    ])->save();
    $this->assertSame([], $mailSpy->sent, 'Email must wait until outer transaction commits.');
    unset($txCommit);
    $this->assertCount(1, $mailSpy->sent);
    $this->assertSame('nw@example.test', $mailSpy->sent[0]['to']);

    // 3b. Positive control for non-self assignee-only committed intake: BOTH
    // org and assignee notifications wait for commit and then fire after!
    $mailSpy->sent = [];
    $this->container->get('current_user')->setAccount($this->staffA);
    $txCommitAssignee = $db->startTransaction();
    $committedAssignee = Node::create([
      'type' => 'service_request',
      'title' => 'Committed Assignee Intake',
      'status' => 1,
      'field_jurisdiction' => [$this->rootA->id()],
      'field_category' => [$this->catLitter->id()],
      'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
      'field_assignee' => [$this->rootAdminA->id()],
    ]);
    $committedAssignee->save();
    $this->assertSame(
      [(int) $this->rootAdminA->id()],
      $this->extractIds($this->reloadNode((int) $committedAssignee->id()), 'field_assignee'),
    );
    $this->assertSame([], $mailSpy->sent, 'Committed assignee intake must defer all mails until commit.');
    unset($txCommitAssignee);
    $recipients = array_column($mailSpy->sent, 'to');
    $this->assertContains('nw@example.test', $recipients);
    $this->assertContains('admin_a@example.test', $recipients);
    $this->container->get('current_user')->setAccount($this->anonymous);
  }

  /**
   * Rebinds markaspot_areas.intake with optional facility/split stubs.
   */
  private function rebindIntakeHandler(?object $facilityManager, ?object $splitContext): void {
    $builder = new AreaNodeContextBuilder(
      $this->container->get('entity_type.manager'),
      $this->container->get('markaspot_group.organisation_hierarchy_resolver'),
      $this->container->get('config.factory'),
      $this->container->get('markaspot_areas.access_policy'),
      $facilityManager,
    );
    $intake = new AreaIntakeHandler(
      $builder,
      $this->container->get('markaspot_areas.set_manager'),
      $this->container->get('markaspot_areas.resolver'),
      $this->container->get('markaspot_areas.decision_recorder'),
      $this->container->get('markaspot_areas.target_validator'),
      $this->container->get('database'),
      $this->container->get('current_user'),
      $this->container->get('entity_type.manager'),
      $this->container->get('markaspot_group.organisation_hierarchy_resolver'),
      $this->container->get('config.factory'),
      $this->container->get('logger.factory'),
      $splitContext,
    );
    $this->container->set('markaspot_areas.node_context_builder', $builder);
    $this->container->set('markaspot_areas.intake', $intake);
  }

  /**
   * Publishes the 4-quadrant + priority-with-hole AreaSet for root A.
   */
  private function publishRootAreaSet(): void {
    /** @var \Drupal\markaspot_areas\Service\AreaSetManager $manager */
    $manager = $this->container->get('markaspot_areas.set_manager');
    /** @var \Drupal\markaspot_areas\Geometry\GeoJsonNormalizer $normalizer */
    $normalizer = $this->container->get('markaspot_areas.geojson_normalizer');

    $nw = $this->makeBoxArea('q-nw', 'Quadrant NW', 6.50, 51.35, 6.60, 51.45, 'NW');
    $ne = $this->makeBoxArea('q-ne', 'Quadrant NE', 6.60, 51.35, 6.70, 51.45, 'NE');
    $sw = $this->makeBoxArea('q-sw', 'Quadrant SW', 6.50, 51.25, 6.60, 51.35, 'SW');
    $se = $this->makeBoxArea('q-se', 'Quadrant SE', 6.60, 51.25, 6.70, 51.35, 'SE');

    $parsedPrio = $normalizer->normalizeFeatureCollection(json_encode([
      'type' => 'FeatureCollection',
      'features' => [
        [
          'type' => 'Feature',
          'properties' => ['key' => 'PRIO'],
          'geometry' => [
            'type' => 'Polygon',
            'coordinates' => [
              [[6.52, 51.33], [6.68, 51.33], [6.68, 51.43], [6.52, 51.43], [6.52, 51.33]],
              [[6.54, 51.37], [6.58, 51.37], [6.58, 51.41], [6.54, 51.41], [6.54, 51.37]],
            ],
          ],
        ],
      ],
    ], JSON_THROW_ON_ERROR));
    $prio = new AreaDefinition('a-prio', 'Priority Zone', $parsedPrio['features'][0]['geometry'], 'PRIO');

    $catLitterId = (int) $this->catLitter->id();
    $catDumpingId = (int) $this->catIllegalDumping->id();

    $doc = new AreaSetDocument(
      [$nw, $ne, $sw, $se, $prio],
      [
        $this->makeRule('r-prio', 'a-prio', $this->orgPriority, [$catDumpingId], 1),
        $this->makeRule('r-nw', 'q-nw', $this->orgNw, [$catLitterId, $catDumpingId], 2),
        $this->makeRule('r-ne', 'q-ne', $this->orgNe, [$catLitterId, $catDumpingId], 2),
        $this->makeRule('r-sw', 'q-sw', $this->orgSw, [$catLitterId, $catDumpingId], 2),
        $this->makeRule('r-se', 'q-se', $this->orgSe, [$catLitterId, $catDumpingId], 2),
        $this->makeRule('r-fb', NULL, $this->orgFallback, [$catLitterId, $catDumpingId], 1),
      ],
    );

    $scopeA = new AreaScope((int) $this->rootA->id());
    $draft = $manager->saveDraft($scopeA, $doc, NULL, NULL, $this->rootEditorA);
    $published = $manager->publish($scopeA, (int) $draft->getDraftRevisionId(), NULL, $this->rootAdminA);
    $this->activeRevisionA = (int) $published->getActiveRevisionId();
  }

  /**
   * Builds a normalized rectangular AreaDefinition.
   */
  private function makeBoxArea(
    string $uuid,
    string $label,
    float $minLng,
    float $minLat,
    float $maxLng,
    float $maxLat,
    string $sourceKey,
  ): AreaDefinition {
    /** @var \Drupal\markaspot_areas\Geometry\GeoJsonNormalizer $normalizer */
    $normalizer = $this->container->get('markaspot_areas.geojson_normalizer');
    $parsed = $normalizer->normalizeFeatureCollection(json_encode([
      'type' => 'FeatureCollection',
      'features' => [
        [
          'type' => 'Feature',
          'properties' => ['key' => $sourceKey],
          'geometry' => [
            'type' => 'Polygon',
            'coordinates' => [[
              [$minLng, $minLat],
              [$maxLng, $minLat],
              [$maxLng, $maxLat],
              [$minLng, $maxLat],
              [$minLng, $minLat],
            ]],
          ],
        ],
      ],
    ], JSON_THROW_ON_ERROR));
    return new AreaDefinition($uuid, $label, $parsed['features'][0]['geometry'], $sourceKey);
  }

  /**
   * Builds an AreaRule pointing to an organisation group.
   *
   * @param string $uuid
   *   Rule UUID.
   * @param string|null $areaUuid
   *   Area UUID or NULL for fallback.
   * @param \Drupal\group\Entity\Group $org
   *   Target organisation group.
   * @param int[] $categoryTids
   *   Category term IDs.
   * @param int $rank
   *   Priority rank.
   */
  private function makeRule(string $uuid, ?string $areaUuid, Group $org, array $categoryTids, int $rank): AreaRule {
    return new AreaRule(
      $uuid,
      AreaRule::EFFECT_ASSIGN_ORG,
      $areaUuid,
      (string) $org->uuid(),
      (int) $org->id(),
      $categoryTids,
      $rank,
    );
  }

  /**
   * Creates a group entity.
   *
   * @param string $type
   *   Group bundle.
   * @param string $label
   *   Group label.
   * @param array<string, mixed> $values
   *   Extra field values.
   */
  private function createGroup(string $type, string $label, array $values = []): Group {
    $group = Group::create(['type' => $type, 'label' => $label, 'status' => 1] + $values);
    $group->save();
    return $group;
  }

  /**
   * Creates an organisation group with jurisdiction, email & categories.
   *
   * @param string $label
   *   Group label.
   * @param \Drupal\group\Entity\Group $jurisdiction
   *   Owning jurisdiction.
   * @param string $email
   *   Head organisation email.
   * @param int[] $categoryTids
   *   Optional category TIDs for field_service_categories.
   */
  private function createOrg(string $label, Group $jurisdiction, string $email, array $categoryTids = []): Group {
    $values = [
      'field_jurisdiction' => $jurisdiction->id(),
      'field_head_organisation_e_mail' => $email,
    ];
    if ($categoryTids !== []) {
      $values['field_service_categories'] = $categoryTids;
    }
    return $this->createGroup('org', $label, $values);
  }

  /**
   * Reloads a node fresh from database storage.
   */
  private function reloadNode(int $nid): Node {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([$nid]);
    $node = $storage->loadUnchanged($nid);
    $this->assertInstanceOf(Node::class, $node);
    return $node;
  }

  /**
   * Extracts sorted unique integer target IDs from a node field.
   *
   * @return int[]
   *   Sorted target IDs.
   */
  private function extractIds(Node $node, string $fieldName): array {
    $ids = $this->extractIdsOrdered($node, $fieldName);
    sort($ids);
    return $ids;
  }

  /**
   * Extracts unique integer target IDs preserving exact stored field order.
   *
   * @return int[]
   *   Target IDs in stored order.
   */
  private function extractIdsOrdered(Node $node, string $fieldName): array {
    return array_values(array_unique(array_filter(
      array_map('intval', array_column($node->get($fieldName)->getValue(), 'target_id')),
      static fn(int $id): bool => $id > 0,
    )));
  }

  /**
   * Returns sorted org group IDs linked via group_relationship to a node.
   *
   * @return int[]
   *   Sorted org group IDs.
   */
  private function loadOrgRelationGroupIds(int $nid): array {
    $rels = $this->container->get('entity_type.manager')
      ->getStorage('group_relationship')
      ->loadByProperties([
        'entity_id' => $nid,
        'plugin_id' => 'group_node:service_request',
      ]);
    $orgIds = [];
    foreach ($rels as $rel) {
      $group = $rel->getGroup();
      if ($group && $group->bundle() === 'org') {
        $orgIds[] = (int) $group->id();
      }
    }
    $orgIds = array_values(array_unique($orgIds));
    sort($orgIds);
    return $orgIds;
  }

  /**
   * Clears collected test mails.
   */
  private function resetCollectedMails(): void {
    $this->container->get('state')->set('system.test_mail_collector', []);
  }

  /**
   * Returns collected test mails.
   *
   * @return array<int, array<string, mixed>>
   *   Mail records.
   */
  private function getCollectedMails(): array {
    $mails = $this->container->get('state')->get('system.test_mail_collector', []);
    return is_array($mails) ? $mails : [];
  }

  /**
   * Creates a field storage + instance if absent.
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
   *   Field cardinality.
   * @param array<int, array<string, mixed>> $defaultValue
   *   Optional field config default value.
   */
  private function createField(
    string $entityType,
    string $bundle,
    string $fieldName,
    string $fieldType,
    array $settings = [],
    int $cardinality = 1,
    array $defaultValue = [],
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
      $config = [
        'field_name' => $fieldName,
        'entity_type' => $entityType,
        'bundle' => $bundle,
        'label' => $fieldName,
      ];
      if ($defaultValue !== []) {
        $config['default_value'] = $defaultValue;
      }
      FieldConfig::create($config)->save();
    }
  }

}
