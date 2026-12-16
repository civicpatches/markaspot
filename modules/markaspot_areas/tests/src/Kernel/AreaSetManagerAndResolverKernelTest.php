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
use Drupal\markaspot_areas\Exception\AreaAccessDeniedException;
use Drupal\markaspot_areas\Exception\AreaConflictException;
use Drupal\markaspot_areas\Exception\AreaValidationException;
use Drupal\markaspot_areas\Geometry\ExactIntMath;
use Drupal\markaspot_areas\Geometry\GeoLimits;
use Drupal\markaspot_areas\Geometry\GeometryException;
use Drupal\markaspot_areas\Geometry\NormalizedGeometry;
use Drupal\markaspot_areas\Model\AreaDefinition;
use Drupal\markaspot_areas\Model\AreaResolutionContext;
use Drupal\markaspot_areas\Model\AreaResolutionResult;
use Drupal\markaspot_areas\Model\AreaRule;
use Drupal\markaspot_areas\Model\AreaScope;
use Drupal\markaspot_areas\Model\AreaSetDocument;
use Drupal\markaspot_areas\Model\ImportMapping;
use Drupal\markaspot_areas\Service\AreaAccessPolicy;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for AreaSet versioning, access, import, validation & resolution.
 */
#[PhpUnitGroup('markaspot_areas')]
#[RunTestsInSeparateProcesses]
final class AreaSetManagerAndResolverKernelTest extends KernelTestBase {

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
    'markaspot_group',
    'markaspot_areas',
  ];

  /**
   * Disable uid 1 super-user bypass so every permission check is exercised.
   */
  protected bool $usesSuperUserAccessPolicy = FALSE;

  /**
   * Root jurisdiction A.
   */
  private Group $rootA;

  /**
   * Sub-jurisdiction below root A.
   */
  private Group $subDistrictA;

  /**
   * Root jurisdiction B (second tenant).
   */
  private Group $rootB;

  /**
   * NW organisation in root A.
   */
  private Group $orgNw;

  /**
   * NE organisation in root A.
   */
  private Group $orgNe;

  /**
   * SW organisation in root A.
   */
  private Group $orgSw;

  /**
   * SE organisation in root A.
   */
  private Group $orgSe;

  /**
   * Priority overlay organisation in root A.
   */
  private Group $orgPriority;

  /**
   * Fallback organisation in root A.
   */
  private Group $orgFallback;

  /**
   * Sub-district-only organisation fixture.
   */
  private Group $orgSubOnly;

  /**
   * Organisation in root B.
   */
  private Group $orgTenantB;

  /**
   * Litter service category.
   */
  private Term $catLitter;

  /**
   * Illegal dumping service category.
   */
  private Term $catIllegalDumping;

  /**
   * Unrouted lighting service category.
   */
  private Term $catLighting;

  /**
   * Root A publisher account.
   */
  private User $rootAdminA;

  /**
   * Root A editor account.
   */
  private User $rootEditorA;

  /**
   * Root A viewer account.
   */
  private User $rootViewerA;

  /**
   * Sub-jurisdiction admin account.
   */
  private User $subAdminA;

  /**
   * Plain root A member account.
   */
  private User $plainMemberA;

  /**
   * Root B editor account.
   */
  private User $rootEditorB;

  /**
   * Root B publisher account.
   */
  private User $rootAdminB;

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
    $this->installConfig(['system', 'user', 'field', 'node', 'taxonomy', 'group']);

    $this->createField('user', 'user', 'field_all_groups_member', 'boolean');
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    User::create(['uid' => 1, 'name' => 'system_root', 'status' => 1])->save();

    GroupType::create(['id' => 'jur', 'label' => 'Jurisdiction'])->save();
    GroupType::create(['id' => 'org', 'label' => 'Organisation'])->save();
    $relStorage = $this->container->get('entity_type.manager')->getStorage('group_relationship_type');
    foreach (['jur', 'org'] as $gt) {
      if (!$relStorage->load($gt . '-group_membership')) {
        $relStorage->createFromPlugin(GroupType::load($gt), 'group_membership')->save();
      }
    }

    GroupRole::create([
      'id' => 'jur-tenant_admin',
      'label' => 'Tenant Admin',
      'group_type' => 'jur',
      'scope' => 'individual',
    ])->save();
    GroupRole::create([
      'id' => 'jur-member',
      'label' => 'Member',
      'group_type' => 'jur',
      'scope' => 'individual',
    ])->save();

    $this->createField('group', 'jur', 'field_parent_jurisdiction', 'entity_reference', ['target_type' => 'group']);
    $this->createField('group', 'org', 'field_jurisdiction', 'entity_reference', ['target_type' => 'group']);

    Vocabulary::create(['vid' => 'service_category', 'name' => 'Service Category'])->save();
    $this->createField('taxonomy_term', 'service_category', 'field_jurisdiction', 'entity_reference', ['target_type' => 'group'], FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED);

    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();

    // Create two independent root jurisdictions and one sub-jurisdiction.
    $this->rootA = $this->createGroup('jur', 'North County');
    $this->subDistrictA = $this->createGroup('jur', 'West District', ['field_parent_jurisdiction' => $this->rootA->id()]);
    $this->rootB = $this->createGroup('jur', 'South County');

    // Organisations in root A.
    $this->orgNw = $this->createGroup('org', 'Unit NW', ['field_jurisdiction' => $this->rootA->id()]);
    $this->orgNe = $this->createGroup('org', 'Unit NE', ['field_jurisdiction' => $this->rootA->id()]);
    $this->orgSw = $this->createGroup('org', 'Unit SW', ['field_jurisdiction' => $this->rootA->id()]);
    $this->orgSe = $this->createGroup('org', 'Unit SE', ['field_jurisdiction' => $this->rootA->id()]);
    $this->orgPriority = $this->createGroup('org', 'Priority Unit', ['field_jurisdiction' => $this->rootA->id()]);
    $this->orgFallback = $this->createGroup('org', 'Central Fallback Unit', ['field_jurisdiction' => $this->rootA->id()]);
    $this->orgSubOnly = $this->createGroup('org', 'District Only Unit', ['field_jurisdiction' => $this->subDistrictA->id()]);

    // Organisation in root B.
    $this->orgTenantB = $this->createGroup('org', 'South Unit', ['field_jurisdiction' => $this->rootB->id()]);

    // Service categories.
    $this->catLitter = Term::create([
      'vid' => 'service_category',
      'name' => 'Litter',
      'field_jurisdiction' => [$this->rootA->id(), $this->rootB->id()],
    ]);
    $this->catLitter->save();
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

    // Drupal roles for scoped area permissions.
    Role::create(['id' => 'area_viewer', 'label' => 'Area Viewer'])
      ->grantPermission(AreaAccessPolicy::PERM_VIEW)
      ->save();
    Role::create(['id' => 'area_editor', 'label' => 'Area Editor'])
      ->grantPermission(AreaAccessPolicy::PERM_EDIT)
      ->save();
    Role::create(['id' => 'area_publisher', 'label' => 'Area Publisher'])
      ->grantPermission(AreaAccessPolicy::PERM_PUBLISH)
      ->save();

    $this->rootAdminA = $this->createAccount('root_admin_a', ['area_publisher']);
    $this->rootA->addMember($this->rootAdminA, ['group_roles' => ['jur-tenant_admin']]);

    $this->rootEditorA = $this->createAccount('root_editor_a', ['area_editor']);
    $this->rootA->addMember($this->rootEditorA, ['group_roles' => ['jur-tenant_admin']]);

    $this->rootViewerA = $this->createAccount('root_viewer_a', ['area_viewer']);
    $this->rootA->addMember($this->rootViewerA, ['group_roles' => ['jur-tenant_admin']]);

    // Sub-jurisdiction admin has tenant_admin ONLY on the child district.
    $this->subAdminA = $this->createAccount('sub_admin_a', ['area_publisher']);
    $this->subDistrictA->addMember($this->subAdminA, ['group_roles' => ['jur-tenant_admin']]);

    // Plain member on root A (no explicit admin group role).
    $this->plainMemberA = $this->createAccount('plain_member_a', ['area_publisher']);
    $this->rootA->addMember($this->plainMemberA, ['group_roles' => ['jur-member']]);

    // Root admin & editor of tenant B (strictly separated permissions).
    $this->rootEditorB = $this->createAccount('root_editor_b', ['area_editor']);
    $this->rootB->addMember($this->rootEditorB, ['group_roles' => ['jur-tenant_admin']]);

    $this->rootAdminB = $this->createAccount('root_admin_b', ['area_publisher']);
    $this->rootB->addMember($this->rootAdminB, ['group_roles' => ['jur-tenant_admin']]);
  }

  /**
   * Verifies milestone lifecycle: 2 areas, conflict, fallback, CAS & restore.
   */
  public function testMilestoneLifecycleConcurrencyAndRestore(): void {
    // Entity must be internal so JSON:API never exposes it.
    $def = $this->container->get('entity_type.manager')->getDefinition('markaspot_area_set');
    $this->assertTrue($def->isInternal());

    /** @var \Drupal\markaspot_areas\Service\AreaSetManager $manager */
    $manager = $this->container->get('markaspot_areas.set_manager');
    /** @var \Drupal\markaspot_areas\Service\AreaResolver $resolver */
    $resolver = $this->container->get('markaspot_areas.resolver');

    $scopeA = new AreaScope((int) $this->rootA->id());
    $westArea = $this->makeBoxArea('area-west', 'West Sector', 6.50, 51.30, 6.60, 51.40, 'WEST');
    $eastArea = $this->makeBoxArea('area-east', 'East Sector', 6.60, 51.30, 6.70, 51.40, 'EAST');

    // Missing fallback blocks publish.
    $docWithoutFallback = new AreaSetDocument(
      [$westArea, $eastArea],
      [
        $this->makeRule('rule-west', 'area-west', $this->orgNw, [(int) $this->catLitter->id()], 1),
        $this->makeRule('rule-east', 'area-east', $this->orgNe, [(int) $this->catLitter->id()], 1),
      ],
    );
    $draft1 = $manager->saveDraft($scopeA, $docWithoutFallback, NULL, NULL, $this->rootEditorA, 'Initial draft');
    $draft1Rev = $draft1->getDraftRevisionId();
    $this->assertNotNull($draft1Rev);
    $this->assertNull($draft1->getActiveRevisionId());

    try {
      $manager->publish($scopeA, $draft1Rev, NULL, $this->rootAdminA);
      $this->fail('Expected AreaValidationException when fallback ORG is missing.');
    }
    catch (AreaValidationException $e) {
      $codes = array_column($e->getErrors(), 'code');
      $this->assertContains('missing_fallback_org', $codes);
    }

    // Add explicit fallback and save draft 2 (atomic CAS check on draft1Rev).
    $docValid = new AreaSetDocument(
      [$westArea, $eastArea],
      [
        $this->makeRule('rule-west', 'area-west', $this->orgNw, [(int) $this->catLitter->id()], 1),
        $this->makeRule('rule-east', 'area-east', $this->orgNe, [(int) $this->catLitter->id()], 1),
        $this->makeRule('rule-fb', NULL, $this->orgFallback, [(int) $this->catLitter->id()], 1),
      ],
    );
    $draft2 = $manager->saveDraft($scopeA, $docValid, $draft1Rev, NULL, $this->rootEditorA, 'Added fallback');
    $draft2Rev = $draft2->getDraftRevisionId();
    $this->assertNotNull($draft2Rev);
    $this->assertGreaterThan($draft1Rev, $draft2Rev);

    // Concurrent write with stale expectedDraftRevisionId MUST throw conflict.
    try {
      $manager->saveDraft($scopeA, $docValid, $draft1Rev, NULL, $this->rootEditorA, 'Stale draft write');
      $this->fail('Expected AreaConflictException on stale expectedDraftRevisionId.');
    }
    catch (AreaConflictException) {
      // Expected.
    }

    // Publish draft 2 -> becomes active revision.
    $published1 = $manager->publish($scopeA, $draft2Rev, NULL, $this->rootAdminA, 'First release');
    $active1Rev = $published1->getActiveRevisionId();
    $this->assertNotNull($active1Rev);
    $this->assertNull($published1->getDraftRevisionId());

    // Resolve against active revision 1.
    $resWest = $resolver->resolve($this->makeContext((int) $this->rootA->id(), (int) $this->catLitter->id(), 6.55, 51.35));
    $this->assertSame(AreaResolutionResult::OUTCOME_ASSIGNED, $resWest->outcome);
    $this->assertSame((int) $this->orgNw->id(), $resWest->orgGid);
    $this->assertSame($active1Rev, $resWest->areaSetRevisionId);

    // Save a conflicting draft (interior overlap at same rank) -> publish fails
    // and active revision 1 MUST remain completely untouched.
    $overlapArea = $this->makeBoxArea('area-overlap', 'Overlap Sector', 6.55, 51.30, 6.65, 51.40, 'OVL');
    $docConflict = new AreaSetDocument(
      [$westArea, $overlapArea],
      [
        $this->makeRule('rule-west', 'area-west', $this->orgNw, [(int) $this->catLitter->id()], 1),
        $this->makeRule('rule-ovl', 'area-overlap', $this->orgNe, [(int) $this->catLitter->id()], 1),
        $this->makeRule('rule-fb', NULL, $this->orgFallback, [(int) $this->catLitter->id()], 1),
      ],
    );
    $conflictDraft = $manager->saveDraft($scopeA, $docConflict, NULL, $active1Rev, $this->rootEditorA, 'Conflicting draft');
    $conflictDraftRev = $conflictDraft->getDraftRevisionId();
    $this->assertNotNull($conflictDraftRev);

    // Stale expectedActiveRevisionId must fail CAS.
    try {
      $manager->saveDraft($scopeA, $docValid, $conflictDraftRev, NULL, $this->rootEditorA, 'Wrong active rev');
      $this->fail('Expected AreaConflictException on stale expectedActiveRevisionId.');
    }
    catch (AreaConflictException) {
      // Expected.
    }

    try {
      $manager->publish($scopeA, $conflictDraftRev, $active1Rev, $this->rootAdminA);
      $this->fail('Expected AreaValidationException on interior overlap conflict.');
    }
    catch (AreaValidationException $e) {
      $codes = array_column($e->getErrors(), 'code');
      $this->assertContains('rule_interior_conflict', $codes);
    }

    // Active revision 1 is still intact and serving requests.
    $stillActiveRes = $resolver->resolve($this->makeContext((int) $this->rootA->id(), (int) $this->catLitter->id(), 6.55, 51.35));
    $this->assertSame(AreaResolutionResult::OUTCOME_ASSIGNED, $stillActiveRes->outcome);
    $this->assertSame($active1Rev, $stillActiveRes->areaSetRevisionId);

    // Publish second valid release with shifted geometry (west 6.40..6.50).
    $shiftedWest = $this->makeBoxArea('area-west', 'Shifted West', 6.40, 51.30, 6.50, 51.40, 'WEST');
    $docV2 = new AreaSetDocument(
      [$shiftedWest, $eastArea],
      [
        $this->makeRule('rule-west', 'area-west', $this->orgNw, [(int) $this->catLitter->id()], 1),
        $this->makeRule('rule-east', 'area-east', $this->orgNe, [(int) $this->catLitter->id()], 1),
        $this->makeRule('rule-fb', NULL, $this->orgFallback, [(int) $this->catLitter->id()], 1),
      ],
    );
    $draftV2 = $manager->saveDraft($scopeA, $docV2, $conflictDraftRev, $active1Rev, $this->rootEditorA, 'V2 draft');
    $published2 = $manager->publish($scopeA, (int) $draftV2->getDraftRevisionId(), $active1Rev, $this->rootAdminA, 'Second release');
    $active2Rev = $published2->getActiveRevisionId();
    $this->assertNotNull($active2Rev);
    $this->assertNotSame($active1Rev, $active2Rev);

    // Point (6.55, 51.35) is now outside V2 -> fallback.
    $resV2 = $resolver->resolve($this->makeContext((int) $this->rootA->id(), (int) $this->catLitter->id(), 6.55, 51.35));
    $this->assertSame(AreaResolutionResult::OUTCOME_FALLBACK, $resV2->outcome);
    $this->assertSame('no_area_match_fallback', $resV2->reasonCode);

    // Restore historical revision 1: MUST create a draft (NOT activate),
    // and MUST restore the original unshifted geometry from revision 1.
    $restored = $manager->restore($scopeA, $active1Rev, $active2Rev, NULL, $this->rootAdminA);
    $this->assertSame($active2Rev, $restored->getActiveRevisionId());
    $restoreDraftRev = $restored->getDraftRevisionId();
    $this->assertNotNull($restoreDraftRev);

    // Simulating the restored draft returns the original West match!
    $simRestored = $resolver->resolve(
      $this->makeContext((int) $this->rootA->id(), (int) $this->catLitter->id(), 6.55, 51.35),
      $restoreDraftRev,
      $this->rootViewerA,
    );
    $this->assertSame(AreaResolutionResult::OUTCOME_ASSIGNED, $simRestored->outcome);
    $this->assertSame((int) $this->orgNw->id(), $simRestored->orgGid);

    // Unpublish orgNw -> restored draft validation flags target_org_unpublished
    // and blocks re-publish until fixed.
    $this->orgNw->setUnpublished()->save();
    $restoredDoc = $manager->loadRevisionDocument((int) $this->rootA->id(), $restoreDraftRev, $this->rootAdminA);
    $errors = $manager->validateForPublish($scopeA, $restoredDoc, $this->rootAdminA);
    $this->assertContains('target_org_unpublished', array_column($errors, 'code'));
  }

  /**
   * Verifies 4-quadrant partition, rank-1 priority with hole, ties & fallbacks.
   */
  public function testFourQuadrantPartitionPriorityHoleAndEdgeCases(): void {
    /** @var \Drupal\markaspot_areas\Service\AreaSetManager $manager */
    $manager = $this->container->get('markaspot_areas.set_manager');
    /** @var \Drupal\markaspot_areas\Service\AreaResolver $resolver */
    $resolver = $this->container->get('markaspot_areas.resolver');

    $scopeA = new AreaScope((int) $this->rootA->id());

    // 4 adjacent quadrants meeting at 4-way center (6.60, 51.35).
    $nw = $this->makeBoxArea('q-nw', 'Quadrant NW', 6.50, 51.35, 6.60, 51.45, 'NW');
    $ne = $this->makeBoxArea('q-ne', 'Quadrant NE', 6.60, 51.35, 6.70, 51.45, 'NE');
    $sw = $this->makeBoxArea('q-sw', 'Quadrant SW', 6.50, 51.25, 6.60, 51.35, 'SW');
    $se = $this->makeBoxArea('q-se', 'Quadrant SE', 6.60, 51.25, 6.70, 51.35, 'SE');

    // Rank 1 priority overlay spanning center with a hole inside NW.
    $priorityRing = [
      [[6.52, 51.33], [6.68, 51.33], [6.68, 51.43], [6.52, 51.43], [6.52, 51.33]],
      [[6.54, 51.37], [6.58, 51.37], [6.58, 51.41], [6.54, 51.41], [6.54, 51.37]],
    ];
    /** @var \Drupal\markaspot_areas\Geometry\GeoJsonNormalizer $normalizer */
    $normalizer = $this->container->get('markaspot_areas.geojson_normalizer');
    $parsedPrio = $normalizer->normalizeFeatureCollection(json_encode([
      'type' => 'FeatureCollection',
      'features' => [
        [
          'type' => 'Feature',
          'properties' => ['id' => 'PRIO'],
          'geometry' => ['type' => 'Polygon', 'coordinates' => $priorityRing],
        ],
      ],
    ], JSON_THROW_ON_ERROR));
    $this->assertSame([], $parsedPrio['errors']);
    $prioArea = new AreaDefinition('a-prio', 'Priority Zone', $parsedPrio['features'][0]['geometry'], 'PRIO');

    $catLitterId = (int) $this->catLitter->id();
    $catDumpingId = (int) $this->catIllegalDumping->id();
    $catLightingId = (int) $this->catLighting->id();

    $doc = new AreaSetDocument(
      [$nw, $ne, $sw, $se, $prioArea],
      [
        // Rank 1 priority area applies ONLY to Illegal Dumping.
        $this->makeRule('r-prio', 'a-prio', $this->orgPriority, [$catDumpingId], 1),
        // Rank 2 quadrants apply to both Litter and Illegal Dumping.
        $this->makeRule('r-nw', 'q-nw', $this->orgNw, [$catLitterId, $catDumpingId], 2),
        $this->makeRule('r-ne', 'q-ne', $this->orgNe, [$catLitterId, $catDumpingId], 2),
        $this->makeRule('r-sw', 'q-sw', $this->orgSw, [$catLitterId, $catDumpingId], 2),
        $this->makeRule('r-se', 'q-se', $this->orgSe, [$catLitterId, $catDumpingId], 2),
        // Explicit fallback ORG for both routed categories.
        $this->makeRule('r-fb', NULL, $this->orgFallback, [$catLitterId, $catDumpingId], 1),
      ],
    );

    $draft = $manager->saveDraft($scopeA, $doc, NULL, NULL, $this->rootEditorA);
    $published = $manager->publish($scopeA, (int) $draft->getDraftRevisionId(), NULL, $this->rootAdminA);
    $this->assertNotNull($published->getActiveRevisionId());

    $rootId = (int) $this->rootA->id();

    // 1. Litter inside NW -> orgNw.
    $r1 = $resolver->resolve($this->makeContext($rootId, $catLitterId, 6.53, 51.40));
    $this->assertSame(AreaResolutionResult::OUTCOME_ASSIGNED, $r1->outcome);
    $this->assertSame((int) $this->orgNw->id(), $r1->orgGid);

    // 2. Illegal Dumping inside Priority Zone (outside hole) -> Rank 1 wins.
    $r2 = $resolver->resolve($this->makeContext($rootId, $catDumpingId, 6.53, 51.40));
    $this->assertSame(AreaResolutionResult::OUTCOME_ASSIGNED, $r2->outcome);
    $this->assertSame((int) $this->orgPriority->id(), $r2->orgGid);

    // 3. Illegal Dumping inside HOLE of Priority Zone -> falls to Rank 2 NW.
    $r3 = $resolver->resolve($this->makeContext($rootId, $catDumpingId, 6.56, 51.39));
    $this->assertSame(AreaResolutionResult::OUTCOME_ASSIGNED, $r3->outcome);
    $this->assertSame((int) $this->orgNw->id(), $r3->orgGid);

    // 4. Litter on shared edge between NW and NE -> boundary_tie_fallback!
    $r4 = $resolver->resolve($this->makeContext($rootId, $catLitterId, 6.60, 51.40));
    $this->assertSame(AreaResolutionResult::OUTCOME_FALLBACK, $r4->outcome);
    $this->assertSame((int) $this->orgFallback->id(), $r4->orgGid);
    $this->assertSame('boundary_tie_fallback', $r4->reasonCode);
    $this->assertSame(['r-ne', 'r-nw'], $r4->matchedRuleUuids);

    // 5. Litter on 4-way center point -> boundary_tie_fallback (all 4 rules).
    $r5 = $resolver->resolve($this->makeContext($rootId, $catLitterId, 6.60, 51.35));
    $this->assertSame(AreaResolutionResult::OUTCOME_FALLBACK, $r5->outcome);
    $this->assertSame((int) $this->orgFallback->id(), $r5->orgGid);
    $this->assertSame('boundary_tie_fallback', $r5->reasonCode);
    $this->assertSame(['r-ne', 'r-nw', 'r-se', 'r-sw'], $r5->matchedRuleUuids);

    // 6. Litter outside all 4 quadrants -> no_area_match_fallback.
    $r6 = $resolver->resolve($this->makeContext($rootId, $catLitterId, 6.90, 51.60));
    $this->assertSame(AreaResolutionResult::OUTCOME_FALLBACK, $r6->outcome);
    $this->assertSame((int) $this->orgFallback->id(), $r6->orgGid);
    $this->assertSame('no_area_match_fallback', $r6->reasonCode);

    // 7. Unrouted category (Street Lighting) -> not_applicable!
    $r7 = $resolver->resolve($this->makeContext($rootId, $catLightingId, 6.53, 51.40));
    $this->assertSame(AreaResolutionResult::OUTCOME_NOT_APPLICABLE, $r7->outcome);
    $this->assertSame('no_applicable_rules', $r7->reasonCode);

    // 8. Missing explicit coordinates on routed category -> OUTCOME_ERROR!
    $r8 = $resolver->resolve($this->makeContext($rootId, $catLitterId, 6.53, 51.40, FALSE));
    $this->assertSame(AreaResolutionResult::OUTCOME_ERROR, $r8->outcome);
    $this->assertSame('missing_coordinates', $r8->reasonCode);

    // 9. Preserved manual/facility ORG -> not_applicable; unauthorized -> err.
    $rManual = $resolver->resolve($this->makeContext(
      $rootId, $catLitterId, 6.53, 51.40, TRUE,
      AreaResolutionContext::ORG_ORIGIN_MANUAL_AUTHORIZED,
    ));
    $this->assertSame(AreaResolutionResult::OUTCOME_NOT_APPLICABLE, $rManual->outcome);
    $this->assertSame('preserved_manual_org', $rManual->reasonCode);

    $rFacility = $resolver->resolve($this->makeContext(
      $rootId, $catLitterId, 6.53, 51.40, TRUE,
      AreaResolutionContext::ORG_ORIGIN_FACILITY,
    ));
    $this->assertSame(AreaResolutionResult::OUTCOME_NOT_APPLICABLE, $rFacility->outcome);
    $this->assertSame('preserved_facility_org', $rFacility->reasonCode);

    $rUnauthorized = $resolver->resolve($this->makeContext(
      $rootId, $catLitterId, 6.53, 51.40, TRUE,
      AreaResolutionContext::ORG_ORIGIN_UNAUTHORIZED,
    ));
    $this->assertSame(AreaResolutionResult::OUTCOME_ERROR, $rUnauthorized->outcome);
    $this->assertSame('unauthorized_organisation', $rUnauthorized->reasonCode);

    $rConflict = $resolver->resolve($this->makeContext(
      $rootId, $catLitterId, 6.53, 51.40, TRUE,
      AreaResolutionContext::ORG_ORIGIN_EMPTY,
      TRUE,
    ));
    $this->assertSame(AreaResolutionResult::OUTCOME_ERROR, $rConflict->outcome);
    $this->assertSame('scope_conflict', $rConflict->reasonCode);

    // 10. Inactive winning rank-1 ORG MUST route to explicit fallback ORG,
    // NEVER descending silently to rank-2 orgNw!
    $this->orgPriority->setUnpublished()->save();
    $r10 = $resolver->resolve($this->makeContext($rootId, $catDumpingId, 6.53, 51.40));
    $this->assertSame(AreaResolutionResult::OUTCOME_FALLBACK, $r10->outcome);
    $this->assertSame((int) $this->orgFallback->id(), $r10->orgGid);
    $this->assertSame('target_inactive_fallback', $r10->reasonCode);

    // 11. When fallback ORG is ALSO unavailable -> fail closed with error.
    $this->orgFallback->setUnpublished()->save();
    $r11 = $resolver->resolve($this->makeContext($rootId, $catDumpingId, 6.53, 51.40));
    $this->assertSame(AreaResolutionResult::OUTCOME_ERROR, $r11->outcome);
    $this->assertSame('fallback_unavailable', $r11->reasonCode);

    // 12. Unauthorized draft simulation rejected cleanly.
    $rSimDenied = $resolver->resolve(
      $this->makeContext($rootId, $catLitterId, 6.53, 51.40),
      $published->getActiveRevisionId(),
      $this->subAdminA,
    );
    $this->assertSame(AreaResolutionResult::OUTCOME_ERROR, $rSimDenied->outcome);
    $this->assertSame('simulation_access_denied', $rSimDenied->reasonCode);
  }

  /**
   * Verifies tenant isolation, root-admin boundaries, target validation & ECA.
   */
  public function testTenantIsolationAccessPolicyAndEcaGuard(): void {
    /** @var \Drupal\markaspot_areas\Service\AreaAccessPolicy $policy */
    $policy = $this->container->get('markaspot_areas.access_policy');
    /** @var \Drupal\markaspot_areas\Service\AreaSetManager $manager */
    $manager = $this->container->get('markaspot_areas.set_manager');
    /** @var \Drupal\markaspot_areas\Service\AreaResolver $resolver */
    $resolver = $this->container->get('markaspot_areas.resolver');

    $rootAId = (int) $this->rootA->id();
    $rootBId = (int) $this->rootB->id();
    $subId = (int) $this->subDistrictA->id();

    // Strict independent permission matrix verification.
    $this->assertTrue($policy->canView($this->rootViewerA, $rootAId));
    $this->assertFalse($policy->canEdit($this->rootViewerA, $rootAId));
    $this->assertFalse($policy->canPublish($this->rootViewerA, $rootAId));

    $this->assertFalse($policy->canView($this->rootEditorA, $rootAId));
    $this->assertTrue($policy->canEdit($this->rootEditorA, $rootAId));
    $this->assertFalse($policy->canPublish($this->rootEditorA, $rootAId));
    $this->assertTrue($policy->canAccessAdminForRoot($this->rootEditorA, $rootAId));

    $this->assertFalse($policy->canView($this->rootAdminA, $rootAId));
    $this->assertFalse($policy->canEdit($this->rootAdminA, $rootAId));
    $this->assertTrue($policy->canPublish($this->rootAdminA, $rootAId));
    $this->assertTrue($policy->canAccessAdminForRoot($this->rootAdminA, $rootAId));

    // Sub-jurisdiction admin, plain member, and foreign root admin are denied.
    $this->assertFalse($policy->canAccessAdminForRoot($this->subAdminA, $rootAId));
    $this->assertFalse($policy->canAccessAdminForRoot($this->subAdminA, $subId));
    $this->assertFalse($policy->canAccessAdminForRoot($this->plainMemberA, $rootAId));
    $this->assertFalse($policy->canAccessAdminForRoot($this->rootAdminB, $rootAId));

    // Non-root jurisdiction ID is never a valid area set scope.
    $this->assertFalse($policy->isVerifiedRootJurisdiction($subId));
    $this->assertFalse($policy->canPublish($this->rootAdminA, $subId));

    $box = $this->makeBoxArea('shared-box', 'Shared Box', 6.50, 51.30, 6.70, 51.45, 'BOX');
    $catId = (int) $this->catLitter->id();

    // Unauthorized saveDraft throws AreaAccessDeniedException.
    try {
      $manager->saveDraft(new AreaScope($rootAId), AreaSetDocument::empty(), NULL, NULL, $this->subAdminA);
      $this->fail('Expected AreaAccessDeniedException for sub-jurisdiction admin.');
    }
    catch (AreaAccessDeniedException) {
      // Expected.
    }

    // Simulate a legacy drifted org row whose field_jurisdiction still points
    // at a child jurisdiction (bypassing org presave normalization).
    $this->container->get('database')->update('group__field_jurisdiction')
      ->fields(['field_jurisdiction_target_id' => (int) $this->subDistrictA->id()])
      ->condition('entity_id', (int) $this->orgSubOnly->id())
      ->execute();
    $this->container->get('entity_type.manager')->getStorage('group')->resetCache([(int) $this->orgSubOnly->id()]);

    // Foreign ORG, wrong UUID, and sub-district-only ORG blocked on publish.
    $badDoc = new AreaSetDocument(
      [$box],
      [
        $this->makeRule('r-foreign', 'shared-box', $this->orgTenantB, [$catId], 1),
        new AreaRule('r-bad-uuid', AreaRule::EFFECT_ASSIGN_ORG, 'shared-box', '00000000-0000-0000-0000-000000000000', (int) $this->orgNw->id(), [$catId], 2),
        $this->makeRule('r-sub', 'shared-box', $this->orgSubOnly, [$catId], 3),
        $this->makeRule('r-fb', NULL, $this->orgFallback, [$catId], 1),
      ],
    );
    $validationErrors = $manager->validateForPublish(new AreaScope($rootAId), $badDoc, $this->rootAdminA);
    $codes = array_column($validationErrors, 'code');
    $this->assertContains('target_org_foreign_tenant', $codes, 'Codes: ' . implode(', ', $codes));
    $this->assertContains('target_org_uuid_mismatch', $codes, 'Codes: ' . implode(', ', $codes));
    $this->assertContains('target_org_not_root_scoped', $codes, 'Codes: ' . implode(', ', $codes));

    // Active legacy ECA process_apply_group blocks publish.
    $this->container->get('config.storage')->write('eca.eca.process_apply_group', [
      'id' => 'process_apply_group',
      'status' => TRUE,
    ]);
    $this->container->get('config.factory')->reset('eca.eca.process_apply_group');

    $validDocA = new AreaSetDocument(
      [$box],
      [
        $this->makeRule('r-a', 'shared-box', $this->orgNw, [$catId], 1),
        $this->makeRule('r-fb-a', NULL, $this->orgFallback, [$catId], 1),
      ],
    );
    $ecaErrors = $manager->validateForPublish(new AreaScope($rootAId), $validDocA, $this->rootAdminA);
    $this->assertContains('conflicting_legacy_eca', array_column($ecaErrors, 'code'));

    // Disabling legacy ECA unblocks publish.
    $this->container->get('config.storage')->write('eca.eca.process_apply_group', [
      'id' => 'process_apply_group',
      'status' => FALSE,
    ]);
    $this->container->get('config.factory')->reset('eca.eca.process_apply_group');

    // Custom active ECA model running service_request_sync_organisations also
    // blocks publish so synchronous ECA actions cannot race area routing.
    $this->container->get('config.storage')->write('eca.eca.custom_org_sync', [
      'id' => 'custom_org_sync',
      'status' => TRUE,
      'actions' => [
        'sync_orgs' => [
          'plugin' => 'service_request_sync_organisations',
          'configuration' => ['subject' => 'Notice', 'message' => 'Body'],
        ],
      ],
    ]);
    $this->container->get('config.factory')->reset('eca.eca.custom_org_sync');
    $customEcaErrors = $manager->validateForPublish(new AreaScope($rootAId), $validDocA, $this->rootAdminA);
    $this->assertContains('conflicting_legacy_eca', array_column($customEcaErrors, 'code'));
    $this->container->get('config.storage')->delete('eca.eca.custom_org_sync');
    $this->container->get('config.factory')->reset('eca.eca.custom_org_sync');

    // Two roots with IDENTICAL overlapping polygons stay strictly isolated!
    $draftA = $manager->saveDraft(new AreaScope($rootAId), $validDocA, NULL, NULL, $this->rootEditorA);
    $manager->publish(new AreaScope($rootAId), (int) $draftA->getDraftRevisionId(), NULL, $this->rootAdminA);

    $validDocB = new AreaSetDocument(
      [$box],
      [
        $this->makeRule('r-b', 'shared-box', $this->orgTenantB, [$catId], 1),
        $this->makeRule('r-fb-b', NULL, $this->orgTenantB, [$catId], 1),
      ],
    );
    $draftB = $manager->saveDraft(new AreaScope($rootBId), $validDocB, NULL, NULL, $this->rootEditorB);
    $manager->publish(new AreaScope($rootBId), (int) $draftB->getDraftRevisionId(), NULL, $this->rootAdminB);

    $resA = $resolver->resolve($this->makeContext($rootAId, $catId, 6.60, 51.35));
    $resB = $resolver->resolve($this->makeContext($rootBId, $catId, 6.60, 51.35));

    $this->assertSame((int) $this->orgNw->id(), $resA->orgGid);
    $this->assertSame((int) $this->orgTenantB->id(), $resB->orgGid);
  }

  /**
   * Verifies idempotent GeoJSON import, diffing and unknown-property stripping.
   */
  public function testGeoJsonImportIdempotencyAndPropertyStripping(): void {
    /** @var \Drupal\markaspot_areas\Service\AreaImportService $importer */
    $importer = $this->container->get('markaspot_areas.import');
    /** @var \Drupal\markaspot_areas\Service\AreaSetManager $manager */
    $manager = $this->container->get('markaspot_areas.set_manager');

    $scopeA = new AreaScope((int) $this->rootA->id());

    // EPSG:25832 upload containing extra personal/internal properties that MUST
    // be discarded and never stored in AreaSetDocument JSON.
    $geojson1 = json_encode([
      'type' => 'FeatureCollection',
      'crs' => [
        'type' => 'name',
        'properties' => ['name' => 'urn:ogc:def:crs:EPSG::25832'],
      ],
      'features' => [
        [
          'type' => 'Feature',
          'properties' => [
            'zone_code' => 'Z1',
            'zone_name' => 'Zone One',
            'staff_contact' => 'Private Person Name',
          ],
          'geometry' => [
            'type' => 'Polygon',
            'coordinates' => [
              [
                [330000, 5690000],
                [331000, 5690000],
                [331000, 5691000],
                [330000, 5691000],
                [330000, 5690000],
              ],
            ],
          ],
        ],
        [
          'type' => 'Feature',
          'properties' => [
            'zone_code' => 'Z2',
            'zone_name' => 'Zone Two',
            'staff_contact' => 'Another Private Name',
          ],
          'geometry' => [
            'type' => 'Polygon',
            'coordinates' => [
              [
                [331000, 5690000],
                [332000, 5690000],
                [332000, 5691000],
                [331000, 5691000],
                [331000, 5690000],
              ],
            ],
          ],
        ],
      ],
    ], JSON_THROW_ON_ERROR);

    $mapping = new ImportMapping('zone_code', 'zone_name', FALSE);
    $v1 = $importer->validateImport($scopeA, $geojson1, $mapping, NULL, $this->rootEditorA);
    $this->assertTrue($v1->isValid());
    $this->assertSame('EPSG:25832', $v1->crs);
    $this->assertCount(2, $v1->newAreas);

    $doc1 = $importer->applyValidatedImport(AreaSetDocument::empty(), $v1, $mapping);
    $this->assertStringNotContainsString('Private Person Name', $doc1->toJson());
    $this->assertStringNotContainsString('staff_contact', $doc1->toJson());

    // Attach a rule to Z2 so we can verify affectedRules on missing area.
    $z2 = $doc1->getAreaBySourceKey('Z2');
    $this->assertNotNull($z2);
    $doc1WithRule = new AreaSetDocument(
      $doc1->areas,
      [$this->makeRule('r-z2', $z2->uuid, $this->orgNe, [(int) $this->catLitter->id()], 1)],
    );
    $draft1 = $manager->saveDraft($scopeA, $doc1WithRule, NULL, NULL, $this->rootEditorA);
    $rev1 = (int) $draft1->getDraftRevisionId();

    // Idempotent double import: 0 new, 0 changed, 2 unchanged, same UUIDs!
    $v2 = $importer->validateImport($scopeA, $geojson1, $mapping, $rev1, $this->rootEditorA);
    $this->assertTrue($v2->isValid());
    $this->assertCount(0, $v2->newAreas);
    $this->assertCount(0, $v2->changedAreas);
    $this->assertCount(2, $v2->unchangedAreas);
    $this->assertCount(0, $v2->missingAreas);
    $this->assertSame($z2->uuid, $importer->applyValidatedImport($doc1WithRule, $v2, $mapping)->getAreaBySourceKey('Z2')?->uuid);

    // Second upload omits Z2 -> reported as missing + rule listed as affected.
    $geojsonMissingZ2 = json_encode([
      'type' => 'FeatureCollection',
      'crs' => ['type' => 'name', 'properties' => ['name' => 'urn:ogc:def:crs:EPSG::25832']],
      'features' => [
        [
          'type' => 'Feature',
          'properties' => ['zone_code' => 'Z1', 'zone_name' => 'Zone One'],
          'geometry' => [
            'type' => 'Polygon',
            'coordinates' => [
              [
                [330000, 5690000],
                [331000, 5690000],
                [331000, 5691000],
                [330000, 5691000],
                [330000, 5690000],
              ],
            ],
          ],
        ],
      ],
    ], JSON_THROW_ON_ERROR);

    $v3 = $importer->validateImport($scopeA, $geojsonMissingZ2, $mapping, $rev1, $this->rootEditorA);
    $this->assertCount(1, $v3->missingAreas);
    $this->assertCount(1, $v3->affectedRules);
    $this->assertSame('r-z2', $v3->affectedRules[0]->uuid);

    // Default removeMissing=FALSE retains Z2; TRUE removes Z2 explicitly.
    $keptDoc = $importer->applyValidatedImport($doc1WithRule, $v3, new ImportMapping('zone_code', 'zone_name', FALSE));
    $this->assertNotNull($keptDoc->getAreaBySourceKey('Z2'));

    $removedDoc = $importer->applyValidatedImport($doc1WithRule, $v3, new ImportMapping('zone_code', 'zone_name', TRUE));
    $this->assertNull($removedDoc->getAreaBySourceKey('Z2'));
  }

  /**
   * Verifies strict 4-permission separation, no global bypass, and entity ACLs.
   */
  public function testIndependentPermissionsAndAuthorizedReads(): void {
    /** @var \Drupal\user\PermissionHandlerInterface $permHandler */
    $permHandler = $this->container->get('user.permissions');
    $allPerms = $permHandler->getPermissions();
    $areaPerms = array_keys(array_filter(
      $allPerms,
      static fn(array $def): bool => ($def['provider'] ?? NULL) === 'markaspot_areas',
    ));
    sort($areaPerms);
    $this->assertSame([
      AreaAccessPolicy::PERM_EDIT,
      AreaAccessPolicy::PERM_PUBLISH,
      AreaAccessPolicy::PERM_VIEW,
      AreaAccessPolicy::PERM_VIEW_DECISIONS,
    ], $areaPerms);

    /** @var \Drupal\markaspot_areas\Service\AreaSetManager $manager */
    $manager = $this->container->get('markaspot_areas.set_manager');
    $scopeA = new AreaScope((int) $this->rootA->id());

    // Direct entity creation is forbidden (must use AreaSetManager).
    $accessHandler = $this->container->get('entity_type.manager')->getAccessControlHandler('markaspot_area_set');
    $this->assertFalse($accessHandler->createAccess(NULL, $this->rootAdminA));

    // Publisher-only CANNOT save drafts.
    try {
      $manager->saveDraft($scopeA, AreaSetDocument::empty(), NULL, NULL, $this->rootAdminA);
      $this->fail('Publisher without edit permission must not be able to saveDraft.');
    }
    catch (AreaAccessDeniedException) {
      // Expected.
    }

    // Editor CAN save draft, CANNOT publish or restore.
    $box = $this->makeBoxArea('box-1', 'Box 1', 6.50, 51.30, 6.60, 51.40, 'B1');
    $validDoc = new AreaSetDocument(
      [$box],
      [
        $this->makeRule('r-1', 'box-1', $this->orgNw, [(int) $this->catLitter->id()], 1),
        $this->makeRule('r-fb', NULL, $this->orgFallback, [(int) $this->catLitter->id()], 1),
      ],
    );
    $draft = $manager->saveDraft($scopeA, $validDoc, NULL, NULL, $this->rootEditorA);
    $draftRev = (int) $draft->getDraftRevisionId();

    try {
      $manager->publish($scopeA, $draftRev, NULL, $this->rootEditorA);
      $this->fail('Editor without publish permission must not be able to publish.');
    }
    catch (AreaAccessDeniedException) {
      // Expected.
    }

    // Publisher CAN publish AND CAN restore without needing PERM_EDIT.
    $pub = $manager->publish($scopeA, $draftRev, NULL, $this->rootAdminA);
    $activeRev = (int) $pub->getActiveRevisionId();
    // Versioned AreaSet entities cannot be deleted through entity access.
    $this->assertFalse($pub->access('delete', $this->rootAdminA));
    $restored = $manager->restore($scopeA, $activeRev, $activeRev, NULL, $this->rootAdminA);
    $this->assertNotNull($restored->getDraftRevisionId());

    // Foreign root admin cannot invoke validateForPublish on root A.
    try {
      $manager->validateForPublish($scopeA, $validDoc, $this->rootAdminB);
      $this->fail('Foreign root admin must not validate another root document.');
    }
    catch (AreaAccessDeniedException) {
      // Expected.
    }

    // Editor CANNOT restore.
    try {
      $manager->restore($scopeA, $activeRev, $activeRev, $restored->getDraftRevisionId(), $this->rootEditorA);
      $this->fail('Editor without publish permission must not be able to restore.');
    }
    catch (AreaAccessDeniedException) {
      // Expected.
    }

    // Authorized admin reads enforce AreaAccessPolicy.
    foreach ([$this->rootAdminB, $this->subAdminA] as $deniedUser) {
      try {
        $manager->loadAreaSet((int) $this->rootA->id(), $deniedUser);
        $this->fail('Unauthorized user must not load another root AreaSet.');
      }
      catch (AreaAccessDeniedException) {
        // Expected.
      }
    }
    try {
      $manager->loadRevisionDocument((int) $this->rootA->id(), $activeRev, $this->rootAdminB);
      $this->fail('Foreign root admin must not load another root revision document.');
    }
    catch (AreaAccessDeniedException) {
      // Expected.
    }
  }

  /**
   * Verifies tx-safe caching, corrupted active pointer, conflict & rev default.
   */
  public function testTransactionSafeCacheCorruptedPointerAndRevisionDefault(): void {
    /** @var \Drupal\markaspot_areas\Service\AreaSetManager $manager */
    $manager = $this->container->get('markaspot_areas.set_manager');
    /** @var \Drupal\markaspot_areas\Service\AreaResolver $resolver */
    $resolver = $this->container->get('markaspot_areas.resolver');
    $db = $this->container->get('database');

    $rootAId = (int) $this->rootA->id();
    $scopeA = new AreaScope($rootAId);
    $box1 = $this->makeBoxArea('box-v1', 'Box V1', 6.50, 51.30, 6.60, 51.40, 'B1');
    $doc1 = new AreaSetDocument(
      [$box1],
      [
        $this->makeRule('r-v1', 'box-v1', $this->orgNw, [(int) $this->catLitter->id()], 1),
        $this->makeRule('r-fb1', NULL, $this->orgFallback, [(int) $this->catLitter->id()], 1),
      ],
    );

    // Save draft 1, then draft 2 -> verify historical revision_default.
    $d1 = $manager->saveDraft($scopeA, $doc1, NULL, NULL, $this->rootEditorA, 'Draft 1');
    $d1Rev = (int) $d1->getDraftRevisionId();

    // Concurrent initial save with expected NULLs throws conflict.
    try {
      $manager->saveDraft($scopeA, $doc1, NULL, NULL, $this->rootEditorA, 'Colliding initial draft');
      $this->fail('Expected AreaConflictException on colliding initial draft.');
    }
    catch (AreaConflictException) {
      // Expected.
    }

    $d2 = $manager->saveDraft($scopeA, $doc1, $d1Rev, NULL, $this->rootEditorA, 'Draft 2');
    $d2Rev = (int) $d2->getDraftRevisionId();
    $storage = $this->container->get('entity_type.manager')->getStorage('markaspot_area_set');
    $loadedRev1 = $storage->loadRevision($d1Rev);
    $this->assertNotNull($loadedRev1);
    $this->assertTrue($loadedRev1->wasDefaultRevision(), 'Historical default draft revision must keep revision_default = 1.');

    // Publish inside an outer transaction that ROLLS BACK -> cache MUST NOT
    // retain the rolled-back active revision.
    $tx = $db->startTransaction();
    $pubInTx = $manager->publish($scopeA, $d2Rev, NULL, $this->rootAdminA, 'Rolled back publish');
    $inTxRes = $resolver->resolve($this->makeContext($rootAId, (int) $this->catLitter->id(), 6.55, 51.35));
    $this->assertSame(AreaResolutionResult::OUTCOME_ASSIGNED, $inTxRes->outcome);
    $this->assertSame((int) $pubInTx->getActiveRevisionId(), $inTxRes->areaSetRevisionId);
    $tx->rollBack();
    unset($tx);

    $afterRollbackRes = $resolver->resolve($this->makeContext($rootAId, (int) $this->catLitter->id(), 6.55, 51.35));
    $this->assertSame(AreaResolutionResult::OUTCOME_NOT_APPLICABLE, $afterRollbackRes->outcome, 'Rolled-back publish must never leak into runtime active cache.');

    // Publish for real, warm BOTH static and persistent caches via resolver,
    // then corrupt active_revision_id WITHOUT manual invalidation -> MUST STILL
    // fail closed!
    $realPub = $manager->publish($scopeA, $d2Rev, NULL, $this->rootAdminA, 'Committed publish');
    $this->assertNotNull($realPub->getActiveRevisionId());
    $warmedRes = $resolver->resolve($this->makeContext($rootAId, (int) $this->catLitter->id(), 6.55, 51.35));
    $this->assertSame(AreaResolutionResult::OUTCOME_ASSIGNED, $warmedRes->outcome);

    // AreaSetManager must not expose an unauthenticated active-document reader,
    // and the internal runtime loader must be declared non-public in YAML.
    $this->assertFalse(method_exists($manager, 'loadActiveDocument'));
    $servicesYaml = file_get_contents(__DIR__ . '/../../../markaspot_areas.services.yml');
    $this->assertIsString($servicesYaml);
    $this->assertMatchesRegularExpression('/markaspot_areas\.runtime_loader:[\s\S]*?public:\s*false/', $servicesYaml);

    $db->update('markaspot_area_set')
      ->fields(['active_revision_id' => 999999])
      ->condition('root_jurisdiction_id', $rootAId)
      ->execute();

    $corruptRes = $resolver->resolve($this->makeContext($rootAId, (int) $this->catLitter->id(), 6.55, 51.35));
    $this->assertSame(AreaResolutionResult::OUTCOME_ERROR, $corruptRes->outcome);
    $this->assertSame('active_revision_corrupted', $corruptRes->reasonCode);

    // Corrupt active_revision_id to point at an existing DRAFT revision
    // WITHOUT invalidating caches -> MUST fail closed (never serve draft!).
    $db->update('markaspot_area_set')
      ->fields(['active_revision_id' => $d1Rev])
      ->condition('root_jurisdiction_id', $rootAId)
      ->execute();
    $draftAsActive = $resolver->resolve($this->makeContext($rootAId, (int) $this->catLitter->id(), 6.55, 51.35));
    $this->assertSame(AreaResolutionResult::OUTCOME_ERROR, $draftAsActive->outcome);
    $this->assertSame('active_revision_corrupted', $draftAsActive->reasonCode);
  }

  /**
   * Verifies canonical orientation on publish, limits & bundle config parity.
   */
  public function testCanonicalGeometryOnPublishLimitsAndBundleParity(): void {
    /** @var \Drupal\markaspot_areas\Service\AreaSetManager $manager */
    $manager = $this->container->get('markaspot_areas.set_manager');
    $rootAId = (int) $this->rootA->id();
    $scopeA = new AreaScope($rootAId);
    $catId = (int) $this->catLitter->id();

    // Two identical squares with OPPOSITE raw winding constructed directly
    // (bypassing GeoJsonNormalizer) MUST be detected as overlapping!
    $ccwSquare = new NormalizedGeometry('Polygon', [
      [
        [
          [65000000, 513000000],
          [66000000, 513000000],
          [66000000, 514000000],
          [65000000, 514000000],
          [65000000, 513000000],
        ],
      ],
    ]);
    $cwSquare = new NormalizedGeometry('Polygon', [
      [
        [
          [65000000, 513000000],
          [65000000, 514000000],
          [66000000, 514000000],
          [66000000, 513000000],
          [65000000, 513000000],
        ],
      ],
    ]);

    $docOpposite = new AreaSetDocument(
      [
        new AreaDefinition('a-ccw', 'CCW Square', $ccwSquare, 'CCW'),
        new AreaDefinition('a-cw', 'CW Square', $cwSquare, 'CW'),
      ],
      [
        $this->makeRule('r-ccw', 'a-ccw', $this->orgNw, [$catId], 1),
        $this->makeRule('r-cw', 'a-cw', $this->orgNe, [$catId], 1),
        $this->makeRule('r-fb', NULL, $this->orgFallback, [$catId], 1),
      ],
    );
    $dOpp = $manager->saveDraft($scopeA, $docOpposite, NULL, NULL, $this->rootEditorA);
    try {
      $manager->publish($scopeA, (int) $dOpp->getDraftRevisionId(), NULL, $this->rootAdminA);
      $this->fail('Opposite-winding identical squares must trigger rule_interior_conflict on publish.');
    }
    catch (AreaValidationException $e) {
      $this->assertContains('rule_interior_conflict', array_column($e->getErrors(), 'code'));
    }

    // A single CW square saved via API is canonicalized to CCW on publish.
    $docSingleCw = new AreaSetDocument(
      [new AreaDefinition('a-cw-only', 'CW Only', $cwSquare, 'CW1')],
      [
        $this->makeRule('r-cw-only', 'a-cw-only', $this->orgNw, [$catId], 1),
        $this->makeRule('r-fb-only', NULL, $this->orgFallback, [$catId], 1),
      ],
    );
    $dCw = $manager->saveDraft($scopeA, $docSingleCw, (int) $dOpp->getDraftRevisionId(), NULL, $this->rootEditorA);
    $pubCw = $manager->publish($scopeA, (int) $dCw->getDraftRevisionId(), NULL, $this->rootAdminA);
    $activeLoadedDoc = $manager->loadRevisionDocument($rootAId, (int) $pubCw->getActiveRevisionId(), $this->rootAdminA);
    $persistedRing = $activeLoadedDoc->getArea('a-cw-only')->geometry->polygons[0][0];
    $this->assertSame(1, ExactIntMath::ringOrientationSign($persistedRing), 'Published exterior ring must be canonical CCW.');

    // Strict JSON payload hydration rejects JSON objects in nested list fields,
    // malformed area_uuid types, and non-integer target_org_gid/rank values.
    foreach ([
      '{"schema_version":1,"areas":[],"rules":[{"uuid":"r1","effect":"assign_org","area_uuid":null,"target_org_uuid":"u1","target_org_gid":5,"category_tids":{},"rank":1}]}',
      '{"schema_version":1,"areas":[],"rules":[{"uuid":"r1","effect":"assign_org","area_uuid":null,"target_org_uuid":"u1","target_org_gid":"5","category_tids":[1],"rank":1}]}',
      '{"schema_version":1,"areas":[],"rules":[{"uuid":"r1","effect":"assign_org","area_uuid":null,"target_org_uuid":"u1","target_org_gid":5,"category_tids":[1],"rank":"1"}]}',
      '{"schema_version":1,"areas":[],"rules":[{"uuid":"r1","effect":"assign_org","area_uuid":{},"target_org_uuid":"u1","target_org_gid":5,"category_tids":[1],"rank":1}]}',
      '{"schema_version":1,"areas":[],"rules":[{"uuid":"r1","effect":"assign_org","area_uuid":123,"target_org_uuid":"u1","target_org_gid":5,"category_tids":[1],"rank":1}]}',
      '{"schema_version":1,"areas":[],"rules":[{"uuid":"r1","effect":"assign_org","area_uuid":"","target_org_uuid":"u1","target_org_gid":5,"category_tids":[1],"rank":1}]}',
    ] as $malformedJson) {
      try {
        AreaSetDocument::fromJson($malformedJson);
        $this->fail('Expected InvalidArgumentException on malformed persisted JSON: ' . $malformedJson);
      }
      catch (\InvalidArgumentException) {
        // Expected.
      }
    }

    // Direct AreaRule construction enforces the exact same raw-byte & trimmed
    // areaUuid invariant (64-byte passes; empty, whitespace, 65-byte, or
    // padded 64-byte values throw) so drafts always round-trip losslessly.
    $valid64 = new AreaRule('r-ok64', AreaRule::EFFECT_ASSIGN_ORG, str_repeat('a', 64), (string) $this->orgNw->uuid(), (int) $this->orgNw->id(), [$catId], 1);
    $this->assertSame(str_repeat('a', 64), $valid64->areaUuid);
    foreach (['', '   ', str_repeat('a', 65), str_repeat('a', 64) . ' ', ' ' . str_repeat('a', 10)] as $invalidAreaUuid) {
      try {
        new AreaRule('r-bad', AreaRule::EFFECT_ASSIGN_ORG, $invalidAreaUuid, (string) $this->orgNw->uuid(), (int) $this->orgNw->id(), [$catId], 1);
        $this->fail('Expected InvalidArgumentException on invalid AreaRule areaUuid.');
      }
      catch (\InvalidArgumentException) {
        // Expected.
      }
    }

    // Per-feature polygon count limit is enforced on saveDraft().
    $tooManyPolys = [];
    $limit = (new GeoLimits())->maxPolygonsPerFeature + 1;
    for ($i = 0; $i < $limit; $i++) {
      $x0 = 60000000 + ($i * 100);
      $tooManyPolys[] = [[[$x0, 510000000], [$x0 + 50, 510000000], [$x0 + 50, 510000050], [$x0, 510000000]]];
    }
    $oversizedGeom = new NormalizedGeometry('MultiPolygon', $tooManyPolys);
    $oversizedDoc = new AreaSetDocument([new AreaDefinition('a-big', 'Too Many Polygons', $oversizedGeom)], []);
    try {
      $manager->saveDraft($scopeA, $oversizedDoc, NULL, (int) $pubCw->getActiveRevisionId(), $this->rootEditorA);
      $this->fail('Expected AreaValidationException when exceeding maxPolygonsPerFeature.');
    }
    catch (AreaValidationException $e) {
      $this->assertContains('too_many_polygons', array_column($e->getErrors(), 'code'));
    }

    // AreaAccessPolicy follows markaspot_open311 jurisdiction_group_type.
    /** @var \Drupal\markaspot_areas\Service\AreaAccessPolicy $policy */
    $policy = $this->container->get('markaspot_areas.access_policy');
    $this->assertTrue($policy->isVerifiedRootJurisdiction($rootAId));
    $this->container->get('config.storage')->write('markaspot_open311.settings', ['jurisdiction_group_type' => 'custom_jur']);
    $this->container->get('config.factory')->reset('markaspot_open311.settings');
    $this->assertFalse($policy->isVerifiedRootJurisdiction($rootAId));
    $this->container->get('config.storage')->write('markaspot_open311.settings', ['jurisdiction_group_type' => 'jur']);
    $this->container->get('config.factory')->reset('markaspot_open311.settings');
    $this->assertTrue($policy->isVerifiedRootJurisdiction($rootAId));

    // Pipe delimiter in area UUIDs MUST NOT cause pair-cache key collisions!
    $boxWest = $this->makeBoxArea('a', 'Area A', 6.50, 51.30, 6.60, 51.40, 'A');
    $boxEast = $this->makeBoxArea('b|c', 'Area BC', 6.60, 51.30, 6.70, 51.40, 'BC');
    $boxOverlap1 = $this->makeBoxArea('a|b', 'Area AB', 6.50, 51.30, 6.60, 51.40, 'AB');
    $boxOverlap2 = $this->makeBoxArea('c', 'Area C', 6.50, 51.30, 6.60, 51.40, 'C');
    $delimDoc = new AreaSetDocument(
      [$boxWest, $boxEast, $boxOverlap1, $boxOverlap2],
      [
        $this->makeRule('r-d1', 'a', $this->orgNw, [$catId], 1),
        $this->makeRule('r-d2', 'b|c', $this->orgNe, [$catId], 1),
        $this->makeRule('r-d3', 'a|b', $this->orgNw, [$catId], 2),
        $this->makeRule('r-d4', 'c', $this->orgNe, [$catId], 2),
        $this->makeRule('r-dfb', NULL, $this->orgFallback, [$catId], 1),
      ],
    );
    $delimErrors = $manager->validateForPublish($scopeA, $delimDoc, $this->rootAdminA);
    $this->assertContains('rule_interior_conflict', array_column($delimErrors, 'code'));

    // Invalid category TID [0] MUST throw (never silently widen to general []).
    try {
      new AreaRule('r-zero', AreaRule::EFFECT_ASSIGN_ORG, 'a', (string) $this->orgNw->uuid(), (int) $this->orgNw->id(), [0], 1);
      $this->fail('Expected InvalidArgumentException on non-positive category TID.');
    }
    catch (\InvalidArgumentException) {
      // Expected.
    }

    // Numeric string category TID and oversized UUID (> 64 bytes) MUST throw.
    try {
      AreaRule::fromArray([
        'uuid' => 'r-str',
        'effect' => AreaRule::EFFECT_ASSIGN_ORG,
        'area_uuid' => 'a',
        'target_org_uuid' => (string) $this->orgNw->uuid(),
        'target_org_gid' => (int) $this->orgNw->id(),
        'category_tids' => ['5'],
        'rank' => 1,
      ]);
      $this->fail('Expected InvalidArgumentException on string category TID.');
    }
    catch (\InvalidArgumentException) {
      // Expected.
    }
    try {
      new AreaRule(str_repeat('x', 65), AreaRule::EFFECT_ASSIGN_ORG, 'a', (string) $this->orgNw->uuid(), (int) $this->orgNw->id(), [$catId], 1);
      $this->fail('Expected InvalidArgumentException on rule UUID > 64 bytes.');
    }
    catch (\InvalidArgumentException) {
      // Expected.
    }

    // Empty polygon ring list [[]] throws in NormalizedGeometry constructor.
    try {
      new NormalizedGeometry('Polygon', [[]]);
      $this->fail('Expected GeometryException on empty polygon ring list.');
    }
    catch (GeometryException $e) {
      $this->assertSame('empty_polygon', $e->getErrorCode());
    }

    // Incomplete or non-list JSON (e.g. "areas":{}) MUST throw in fromJson().
    foreach (['{"schema_version":1}', '{"schema_version":1,"areas":{},"rules":[]}'] as $badJson) {
      try {
        AreaSetDocument::fromJson($badJson);
        $this->fail('Expected InvalidArgumentException for malformed JSON: ' . $badJson);
      }
      catch (\InvalidArgumentException) {
        // Expected.
      }
    }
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
            'coordinates' => [[[
              [$minLng, $minLat],
              [$maxLng, $minLat],
              [$maxLng, $maxLat],
              [$minLng, $maxLat],
              [$minLng, $minLat],
            ]][0]],
          ],
        ],
      ],
    ], JSON_THROW_ON_ERROR));
    $this->assertSame([], $parsed['errors']);
    return new AreaDefinition($uuid, $label, $parsed['features'][0]['geometry'], $sourceKey);
  }

  /**
   * Builds a root-level AreaResolutionContext.
   */
  private function makeContext(
    int $rootId,
    ?int $categoryTid,
    ?float $lng,
    ?float $lat,
    bool $hasExplicitCoordinates = TRUE,
    string $orgOrigin = AreaResolutionContext::ORG_ORIGIN_EMPTY,
    bool $scopeConflict = FALSE,
  ): AreaResolutionContext {
    return new AreaResolutionContext(
      $rootId,
      $rootId,
      NULL,
      FALSE,
      $categoryTid,
      $lng,
      $lat,
      $hasExplicitCoordinates,
      [],
      $orgOrigin,
      $scopeConflict,
    );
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
   *   Optional category TIDs.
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
    $group = Group::create([
      'type' => $type,
      'label' => $label,
      'status' => 1,
    ] + $values);
    $group->save();
    return $group;
  }

  /**
   * Creates a user account with roles.
   *
   * @param string $name
   *   Username.
   * @param string[] $roles
   *   Role IDs.
   */
  private function createAccount(string $name, array $roles = []): User {
    $user = User::create([
      'name' => $name,
      'mail' => $name . '@example.test',
      'status' => 1,
      'roles' => $roles,
    ]);
    $user->save();
    return $user;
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
   *   Storage settings.
   * @param int $cardinality
   *   Field cardinality.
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
