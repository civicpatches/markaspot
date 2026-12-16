<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_areas\Kernel;

use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Form\FormState;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupRole;
use Drupal\group\Entity\GroupType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\markaspot_areas\Form\AreaImportForm;
use Drupal\markaspot_areas\Form\AreaRevisionsForm;
use Drupal\markaspot_areas\Form\AreaSetManageForm;
use Drupal\markaspot_areas\Form\AreaSimulateForm;
use Drupal\markaspot_areas\Model\AreaResolutionResult;
use Drupal\markaspot_areas\Model\AreaScope;
use Drupal\markaspot_areas\Service\AreaAccessPolicy;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Kernel tests for Mark-a-Spot Areas Drupal OSS Admin UI routes and forms.
 */
#[PhpUnitGroup('markaspot_areas')]
#[RunTestsInSeparateProcesses]
final class AreaAdminUiKernelTest extends KernelTestBase {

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
   * Disable uid 1 super-user bypass.
   */
  protected bool $usesSuperUserAccessPolicy = FALSE;

  /**
   * Root jurisdiction A.
   */
  private Group $rootA;

  /**
   * Sub-jurisdiction under root A.
   */
  private Group $subA;

  /**
   * Root jurisdiction B.
   */
  private Group $rootB;

  /**
   * West organisation in root A.
   */
  private Group $orgWest;

  /**
   * Fallback organisation in root A.
   */
  private Group $orgFallback;

  /**
   * Service category.
   */
  private Term $catLitter;

  /**
   * Anonymous user.
   */
  private User $anonymous;

  /**
   * Root A viewer user.
   */
  private User $viewerA;

  /**
   * Root A editor user.
   */
  private User $editorA;

  /**
   * Root A publisher user (PERM_PUBLISH only).
   */
  private User $publisherA;

  /**
   * Root A combined admin (view + edit + publish).
   */
  private User $fullAdminA;

  /**
   * Sub-jurisdiction admin user.
   */
  private User $subAdminA;

  /**
   * Root B publisher user.
   */
  private User $publisherB;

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
    $this->anonymous = User::create(['uid' => 0, 'name' => '', 'status' => 0]);
    $this->anonymous->save();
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
      'permissions' => ['view group'],
    ])->save();
    GroupRole::create([
      'id' => 'jur-org_member',
      'label' => 'Organisation Member',
      'group_type' => 'jur',
      'scope' => 'individual',
      'permissions' => ['view group'],
    ])->save();
    GroupRole::create([
      'id' => 'org-viewer',
      'label' => 'Org Viewer',
      'group_type' => 'org',
      'scope' => 'individual',
      'permissions' => ['view group'],
    ])->save();

    $this->createField('group', 'jur', 'field_parent_jurisdiction', 'entity_reference', ['target_type' => 'group']);
    $this->createField('group', 'org', 'field_jurisdiction', 'entity_reference', ['target_type' => 'group']);

    Vocabulary::create(['vid' => 'service_category', 'name' => 'Service Category'])->save();
    $this->createField('taxonomy_term', 'service_category', 'field_jurisdiction', 'entity_reference', ['target_type' => 'group'], FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED);
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();

    $this->rootA = Group::create(['type' => 'jur', 'label' => 'North City', 'status' => 1]);
    $this->rootA->save();
    $this->subA = Group::create([
      'type' => 'jur',
      'label' => 'North District',
      'status' => 1,
      'field_parent_jurisdiction' => $this->rootA->id(),
    ]);
    $this->subA->save();
    $this->rootB = Group::create(['type' => 'jur', 'label' => 'South City', 'status' => 1]);
    $this->rootB->save();

    $this->orgWest = Group::create([
      'type' => 'org',
      'label' => 'West Team',
      'status' => 1,
      'field_jurisdiction' => $this->rootA->id(),
    ]);
    $this->orgWest->save();
    $this->orgFallback = Group::create([
      'type' => 'org',
      'label' => 'Fallback Team',
      'status' => 1,
      'field_jurisdiction' => $this->rootA->id(),
    ]);
    $this->orgFallback->save();

    $this->catLitter = Term::create([
      'vid' => 'service_category',
      'name' => 'Litter',
      'field_jurisdiction' => [$this->rootA->id()],
    ]);
    $this->catLitter->save();

    Role::create(['id' => 'r_viewer', 'label' => 'Viewer'])
      ->grantPermission(AreaAccessPolicy::PERM_VIEW)
      ->grantPermission('access content')
      ->save();
    Role::create(['id' => 'r_editor', 'label' => 'Editor'])
      ->grantPermission(AreaAccessPolicy::PERM_EDIT)
      ->grantPermission('access content')
      ->save();
    Role::create(['id' => 'r_publisher', 'label' => 'Publisher'])
      ->grantPermission(AreaAccessPolicy::PERM_PUBLISH)
      ->grantPermission('access content')
      ->save();

    $this->viewerA = $this->createAccount('viewer_a', ['r_viewer']);
    $this->rootA->addMember($this->viewerA, ['group_roles' => ['jur-tenant_admin']]);

    $this->editorA = $this->createAccount('editor_a', ['r_editor']);
    $this->rootA->addMember($this->editorA, ['group_roles' => ['jur-tenant_admin']]);
    $this->orgWest->addMember($this->editorA, ['group_roles' => ['org-viewer']]);
    $this->orgFallback->addMember($this->editorA, ['group_roles' => ['org-viewer']]);

    $this->publisherA = $this->createAccount('publisher_a', ['r_publisher']);
    $this->rootA->addMember($this->publisherA, ['group_roles' => ['jur-tenant_admin']]);
    $this->orgWest->addMember($this->publisherA, ['group_roles' => ['org-viewer']]);
    $this->orgFallback->addMember($this->publisherA, ['group_roles' => ['org-viewer']]);

    $this->fullAdminA = $this->createAccount('full_admin_a', ['r_viewer', 'r_editor', 'r_publisher']);
    $this->rootA->addMember($this->fullAdminA, ['group_roles' => ['jur-tenant_admin']]);
    $this->orgWest->addMember($this->fullAdminA, ['group_roles' => ['org-viewer']]);
    $this->orgFallback->addMember($this->fullAdminA, ['group_roles' => ['org-viewer']]);

    $this->subAdminA = $this->createAccount('sub_admin_a', ['r_publisher']);
    $this->subA->addMember($this->subAdminA, ['group_roles' => ['jur-tenant_admin']]);

    $this->publisherB = $this->createAccount('publisher_b', ['r_publisher']);
    $this->rootB->addMember($this->publisherB, ['group_roles' => ['jur-tenant_admin']]);
  }

  /**
   * Verifies route access enforcement across all roles and tenant boundaries.
   */
  public function testRouteAccessControlMatrix(): void {
    /** @var \Drupal\Core\Access\AccessManagerInterface $accessManager */
    $accessManager = $this->container->get('access_manager');
    $rootAId = (int) $this->rootA->id();
    $subAId = (int) $this->subA->id();
    $rootBId = (int) $this->rootB->id();

    // Anonymous denied everywhere.
    $this->assertFalse($accessManager->checkNamedRoute('markaspot_areas.overview', [], $this->anonymous));
    $this->assertFalse($accessManager->checkNamedRoute('markaspot_areas.manage', ['root_jurisdiction' => $rootAId], $this->anonymous));

    // Sub-jurisdiction admin denied everywhere (root A AND sub-district A).
    $this->assertFalse($accessManager->checkNamedRoute('markaspot_areas.overview', [], $this->subAdminA));
    $this->assertFalse($accessManager->checkNamedRoute('markaspot_areas.manage', ['root_jurisdiction' => $rootAId], $this->subAdminA));
    $this->assertFalse($accessManager->checkNamedRoute('markaspot_areas.manage', ['root_jurisdiction' => $subAId], $this->subAdminA));
    $this->assertFalse($accessManager->checkNamedRoute('markaspot_areas.import', ['root_jurisdiction' => $rootAId], $this->subAdminA));

    // Foreign root admin (tenant B) allowed on B, denied on A.
    $this->assertTrue($accessManager->checkNamedRoute('markaspot_areas.overview', [], $this->publisherB));
    $this->assertTrue($accessManager->checkNamedRoute('markaspot_areas.manage', ['root_jurisdiction' => $rootBId], $this->publisherB));
    $this->assertFalse($accessManager->checkNamedRoute('markaspot_areas.manage', ['root_jurisdiction' => $rootAId], $this->publisherB));
    $this->assertFalse($accessManager->checkNamedRoute('markaspot_areas.import', ['root_jurisdiction' => $rootAId], $this->publisherB));
    $this->assertFalse($accessManager->checkNamedRoute('markaspot_areas.simulate', ['root_jurisdiction' => $rootAId], $this->publisherB));
    $this->assertFalse($accessManager->checkNamedRoute('markaspot_areas.revisions', ['root_jurisdiction' => $rootAId], $this->publisherB));

    // Viewer A (PERM_VIEW): view/simulate/revisions allowed; import denied.
    $this->assertTrue($accessManager->checkNamedRoute('markaspot_areas.overview', [], $this->viewerA));
    $this->assertTrue($accessManager->checkNamedRoute('markaspot_areas.manage', ['root_jurisdiction' => $rootAId], $this->viewerA));
    $this->assertTrue($accessManager->checkNamedRoute('markaspot_areas.simulate', ['root_jurisdiction' => $rootAId], $this->viewerA));
    $this->assertTrue($accessManager->checkNamedRoute('markaspot_areas.revisions', ['root_jurisdiction' => $rootAId], $this->viewerA));
    $this->assertFalse($accessManager->checkNamedRoute('markaspot_areas.import', ['root_jurisdiction' => $rootAId], $this->viewerA));

    // Editor A (PERM_EDIT): import/manage/revisions allowed; simulate denied.
    $this->assertTrue($accessManager->checkNamedRoute('markaspot_areas.overview', [], $this->editorA));
    $this->assertTrue($accessManager->checkNamedRoute('markaspot_areas.manage', ['root_jurisdiction' => $rootAId], $this->editorA));
    $this->assertTrue($accessManager->checkNamedRoute('markaspot_areas.import', ['root_jurisdiction' => $rootAId], $this->editorA));
    $this->assertTrue($accessManager->checkNamedRoute('markaspot_areas.revisions', ['root_jurisdiction' => $rootAId], $this->editorA));
    $this->assertFalse($accessManager->checkNamedRoute('markaspot_areas.simulate', ['root_jurisdiction' => $rootAId], $this->editorA));

    // Publisher A (PERM_PUBLISH): manage/revisions allowed; others denied.
    $this->assertTrue($accessManager->checkNamedRoute('markaspot_areas.overview', [], $this->publisherA));
    $this->assertTrue($accessManager->checkNamedRoute('markaspot_areas.manage', ['root_jurisdiction' => $rootAId], $this->publisherA));
    $this->assertTrue($accessManager->checkNamedRoute('markaspot_areas.revisions', ['root_jurisdiction' => $rootAId], $this->publisherA));
    $this->assertFalse($accessManager->checkNamedRoute('markaspot_areas.import', ['root_jurisdiction' => $rootAId], $this->publisherA));
    $this->assertFalse($accessManager->checkNamedRoute('markaspot_areas.simulate', ['root_jurisdiction' => $rootAId], $this->publisherA));

    // Full Admin A (all 3 permissions) allowed on all routes.
    $this->assertTrue($accessManager->checkNamedRoute('markaspot_areas.import', ['root_jurisdiction' => $rootAId], $this->fullAdminA));
    $this->assertTrue($accessManager->checkNamedRoute('markaspot_areas.simulate', ['root_jurisdiction' => $rootAId], $this->fullAdminA));
  }

  /**
   * Tests UI flow: private GeoJSON import, rules, publish, simulate, restore.
   */
  public function testAdminImportRulesSimulatePublishAndRestoreFlow(): void {
    $rootAId = (int) $this->rootA->id();
    $this->container->get('current_user')->setAccount($this->editorA);

    // 1. GeoJSON private temporary:// upload -> preview -> immediate delete ->
    // serialize/unserialize round-trip -> apply.
    $geojson = json_encode([
      'type' => 'FeatureCollection',
      'features' => [
        [
          'type' => 'Feature',
          'properties' => ['code' => 'WEST', 'title' => 'West Zone'],
          'geometry' => [
            'type' => 'Polygon',
            'coordinates' => [[[6.50, 51.30], [6.60, 51.30], [6.60, 51.40], [6.50, 51.40], [6.50, 51.30]]],
          ],
        ],
      ],
    ], JSON_THROW_ON_ERROR);

    $tmpFile = tempnam(sys_get_temp_dir(), 'areas_ui_test_');
    $this->assertIsString($tmpFile);
    file_put_contents($tmpFile, $geojson);

    $uploadedFile = new UploadedFile($tmpFile, 'zones.geojson', 'application/geo+json', NULL, TRUE);
    $request = Request::create('/admin/config/markaspot/areas/' . $rootAId . '/import', 'POST', [], [], [
      'files' => ['geojson_file' => $uploadedFile],
    ]);
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);

    $importForm = AreaImportForm::create($this->container);
    $formState = new FormState();
    $form = $importForm->buildForm([], $formState, (string) $rootAId);
    $formState->setValues([
      'root_jurisdiction_id' => $rootAId,
      'source_key_property' => 'code',
      'label_property' => 'title',
      'remove_missing' => FALSE,
    ]);
    $importForm->previewSubmit($form, $formState);
    $this->container->get('request_stack')->pop();

    // Both raw upload and Drupal temporary:// staged copy are deleted.
    $this->assertFileDoesNotExist($tmpFile);
    $stagedDir = $this->container->get('file_system')->realpath('temporary://markaspot_areas');
    if (is_string($stagedDir) && is_dir($stagedDir)) {
      $remainingFiles = array_values(array_diff(scandir($stagedDir) ?: [], ['.', '..']));
      $this->assertSame([], $remainingFiles, 'temporary://markaspot_areas must contain zero leftover files.');
    }
    $this->assertTrue($formState->get('import_preview')->isValid());

    // Verify rebuilt preview renders individual new_list entries and
    // verify the form object survives PHP serialize/unserialize cleanly.
    $restoredImportForm = unserialize(serialize($importForm), ['allowed_classes' => [AreaImportForm::class]]);
    $this->assertInstanceOf(AreaImportForm::class, $restoredImportForm);
    $previewForm = $restoredImportForm->buildForm([], $formState, (string) $rootAId);
    $this->assertArrayHasKey('new_list', $previewForm['preview']);

    $formState->setValues([
      'root_jurisdiction_id' => $rootAId,
      'apply_log' => 'Imported west zone via UI',
    ]);
    $formState->setUserInput([
      'expected_active_revision_id' => (string) $previewForm['expected_active_revision_id']['#default_value'],
      'expected_draft_revision_id' => (string) $previewForm['expected_draft_revision_id']['#default_value'],
      'expected_concurrency_mac' => (string) $previewForm['expected_concurrency_mac']['#default_value'],
    ]);
    $restoredImportForm->applySubmit($previewForm, $formState);

    /** @var \Drupal\markaspot_areas\Service\AreaSetManager $manager */
    $manager = $this->container->get('markaspot_areas.set_manager');
    $areaSet = $manager->loadAreaSet($rootAId, $this->editorA);
    $this->assertNotNull($areaSet);
    $draftRev1 = $areaSet->getDraftRevisionId();
    $this->assertNotNull($draftRev1);

    $doc1 = $manager->loadRevisionDocument($rootAId, $draftRev1, $this->editorA);
    $westArea = $doc1->getAreaBySourceKey('WEST');
    $this->assertNotNull($westArea);

    // 2. Add West area rule + Explicit fallback rule via AreaSetManageForm
    // (after serialization round-trip).
    $manageForm = unserialize(serialize(AreaSetManageForm::create($this->container)), ['allowed_classes' => [AreaSetManageForm::class]]);
    $this->assertInstanceOf(AreaSetManageForm::class, $manageForm);

    // Add area rule as editorA.
    $manageState1 = new FormState();
    $mForm1 = $manageForm->buildForm([], $manageState1, (string) $rootAId);
    $this->assertArrayNotHasKey('publish_section', $mForm1);
    $manageState1->setValues([
      'root_jurisdiction_id' => $rootAId,
      'new_rule_area' => $westArea->uuid,
      'new_rule_org' => (int) $this->orgWest->id(),
      'new_rule_categories' => [(int) $this->catLitter->id() => (int) $this->catLitter->id()],
      'new_rule_rank' => 1,
      'log_message' => 'Assign west',
    ]);
    $manageState1->setUserInput([
      'expected_active_revision_id' => (string) $mForm1['expected_active_revision_id']['#default_value'],
      'expected_draft_revision_id' => (string) $mForm1['expected_draft_revision_id']['#default_value'],
      'expected_concurrency_mac' => (string) $mForm1['expected_concurrency_mac']['#default_value'],
    ]);
    $manageForm->addRuleSubmit($mForm1, $manageState1);

    // Add explicit fallback rule as editorA.
    $manageState2 = new FormState();
    $mForm2 = $manageForm->buildForm([], $manageState2, (string) $rootAId);
    $manageState2->setValues([
      'root_jurisdiction_id' => $rootAId,
      'new_rule_area' => '__fallback__',
      'new_rule_org' => (int) $this->orgFallback->id(),
      'new_rule_categories' => [(int) $this->catLitter->id() => (int) $this->catLitter->id()],
      'new_rule_rank' => 1,
      'log_message' => 'Assign fallback',
    ]);
    $manageState2->setUserInput([
      'expected_active_revision_id' => (string) $mForm2['expected_active_revision_id']['#default_value'],
      'expected_draft_revision_id' => (string) $mForm2['expected_draft_revision_id']['#default_value'],
      'expected_concurrency_mac' => (string) $mForm2['expected_concurrency_mac']['#default_value'],
    ]);
    $manageForm->addRuleSubmit($mForm2, $manageState2);

    // Publish draft as publisherA (strict separation: no edit perm needed).
    $this->container->get('current_user')->setAccount($this->publisherA);
    $manageState3 = new FormState();
    $mForm3 = $manageForm->buildForm([], $manageState3, (string) $rootAId);
    $this->assertArrayHasKey('publish_section', $mForm3);
    $this->assertArrayNotHasKey('add_rule', $mForm3);
    $manageState3->setValues([
      'root_jurisdiction_id' => $rootAId,
      'publish_log' => 'Go live v1',
    ]);
    $manageState3->setUserInput([
      'expected_active_revision_id' => (string) $mForm3['expected_active_revision_id']['#default_value'],
      'expected_draft_revision_id' => (string) $mForm3['expected_draft_revision_id']['#default_value'],
      'expected_concurrency_mac' => (string) $mForm3['expected_concurrency_mac']['#default_value'],
    ]);
    $manageForm->publishDraftSubmit($mForm3, $manageState3);

    $publishedSet = $manager->loadAreaSet($rootAId, $this->publisherA);
    $this->assertNotNull($publishedSet?->getActiveRevisionId());
    $this->assertNull($publishedSet?->getDraftRevisionId());

    // 3. Side-effect-free simulation via deserialized AreaSimulateForm.
    // viewerA lacks 'view group' on orgWest -> label MUST be masked!
    $this->container->get('current_user')->setAccount($this->viewerA);
    $simForm = unserialize(serialize(AreaSimulateForm::create($this->container)), ['allowed_classes' => [AreaSimulateForm::class]]);
    $this->assertInstanceOf(AreaSimulateForm::class, $simForm);
    $simState = new FormState();
    $sForm = $simForm->buildForm([], $simState, (string) $rootAId);
    $simState->setValues([
      'root_jurisdiction_id' => $rootAId,
      'lat' => 51.35,
      'lng' => 6.55,
      'category_tid' => (int) $this->catLitter->id(),
    ]);
    $simForm->submitForm($sForm, $simState);
    $simResults = $simState->get('simulation_results');
    $this->assertIsArray($simResults);
    $activeSim = reset($simResults);
    $this->assertInstanceOf(AreaResolutionResult::class, $activeSim);
    $this->assertSame(AreaResolutionResult::OUTCOME_ASSIGNED, $activeSim->outcome);
    $this->assertSame((int) $this->orgWest->id(), $activeSim->orgGid);

    $rebuiltSim = $simForm->buildForm([], $simState, (string) $rootAId);
    $this->assertStringNotContainsString('West Team', (string) $rebuiltSim['results']['#rows'][0][3]);
    $this->assertStringNotContainsString('#' . $this->orgWest->id(), (string) $rebuiltSim['results']['#rows'][0][3]);
    $this->assertSame('Restricted organisation', (string) $rebuiltSim['results']['#rows'][0][3]);

    // Simulation created ZERO nodes!
    $nodeCount = (int) $this->container->get('database')->select('node')->countQuery()->execute()->fetchField();
    $this->assertSame(0, $nodeCount);

    // 4. Restore historical draft revision via deserialized AreaRevisionsForm
    // as publisherA -> creates new draft and leaves active untouched!
    $this->container->get('current_user')->setAccount($this->publisherA);
    $activeRevBefore = $publishedSet->getActiveRevisionId();
    $revForm = unserialize(serialize(AreaRevisionsForm::create($this->container)), ['allowed_classes' => [AreaRevisionsForm::class]]);
    $this->assertInstanceOf(AreaRevisionsForm::class, $revForm);
    $revState = new FormState();
    $rForm = $revForm->buildForm([], $revState, (string) $rootAId);
    $revState->setValues([
      'root_jurisdiction_id' => $rootAId,
    ]);
    $revState->setUserInput([
      'expected_active_revision_id' => (string) $rForm['expected_active_revision_id']['#default_value'],
      'expected_draft_revision_id' => (string) $rForm['expected_draft_revision_id']['#default_value'],
      'expected_concurrency_mac' => (string) $rForm['expected_concurrency_mac']['#default_value'],
    ]);
    $revState->setTriggeringElement(['#restore_revision_id' => $draftRev1]);
    $revForm->restoreRevisionSubmit($rForm, $revState);

    $afterRestore = $manager->loadAreaSet($rootAId, $this->publisherA);
    $this->assertSame($activeRevBefore, $afterRestore?->getActiveRevisionId());
    $this->assertNotNull($afterRestore?->getDraftRevisionId());

    // 5. Stale POST form submission through Drupal FormBuilder MUST NOT publish
    // a newer concurrent draft!
    $this->container->get('current_user')->setAccount($this->editorA);
    // Save valid Draft A (with West + Fallback).
    $docA = $manager->loadRevisionDocument($rootAId, (int) $activeRevBefore, $this->editorA);
    $savedDraftA = $manager->saveDraft(
      new AreaScope($rootAId),
      $docA,
      $afterRestore->getDraftRevisionId(),
      $activeRevBefore,
      $this->editorA,
      'Reviewed Draft A',
    );
    $draftARev = (int) $savedDraftA->getDraftRevisionId();

    // Publisher renders the form on Draft A via real FormBuilder (captures
    // hidden signed tokens for Draft A).
    $this->container->get('current_user')->setAccount($this->publisherA);
    /** @var \Drupal\Core\Form\FormBuilderInterface $formBuilder */
    $formBuilder = $this->container->get('form_builder');
    $getState = new FormState();
    $getState->addBuildInfo('args', [(string) $rootAId]);
    $renderedOnDraftA = $formBuilder->buildForm(AreaSetManageForm::class, $getState);

    $staleActive = (string) $renderedOnDraftA['expected_active_revision_id']['#default_value'];
    $staleDraft = (string) $renderedOnDraftA['expected_draft_revision_id']['#default_value'];
    $staleMac = (string) $renderedOnDraftA['expected_concurrency_mac']['#default_value'];
    $this->assertSame((string) $draftARev, $staleDraft);

    // Concurrently, editor saves unreviewed Draft B!
    $this->container->get('current_user')->setAccount($this->editorA);
    $savedDraftB = $manager->saveDraft(
      new AreaScope($rootAId),
      $docA,
      $draftARev,
      $activeRevBefore,
      $this->editorA,
      'Concurrent Unreviewed Draft B',
    );
    $draftBRev = (int) $savedDraftB->getDraftRevisionId();
    $this->assertGreaterThan($draftARev, $draftBRev);

    // Publisher submits their stale form via real HTTP POST + valid CSRF
    // (1) with stale tokens -> MUST reject, Draft B MUST NOT be published!
    $this->container->get('current_user')->setAccount($this->publisherA);
    $session = new Session(new MockArraySessionStorage());
    $getReq = Request::create('/admin/config/markaspot/areas/' . $rootAId, 'GET');
    $getReq->setSession($session);
    $this->container->get('request_stack')->push($getReq);
    $csrfState = new FormState();
    $csrfState->addBuildInfo('args', [(string) $rootAId]);
    $csrfForm = $formBuilder->buildForm(AreaSetManageForm::class, $csrfState);
    $this->container->get('request_stack')->pop();
    $csrfToken = $this->container->get('csrf_token')->get($csrfForm['#token']);

    $stalePostReq = Request::create('/admin/config/markaspot/areas/' . $rootAId, 'POST', [
      'form_id' => 'markaspot_areas_manage_form',
      'form_build_id' => $csrfForm['#build_id'],
      'form_token' => $csrfToken,
      'expected_active_revision_id' => $staleActive,
      'expected_draft_revision_id' => $staleDraft,
      'expected_concurrency_mac' => $staleMac,
      'publish_log' => 'Stale publish click',
      'op' => (string) $renderedOnDraftA['publish_section']['publish_submit']['#value'],
    ]);
    $stalePostReq->setSession($session);
    $this->container->get('request_stack')->push($stalePostReq);
    $postState = new FormState();
    $postState->addBuildInfo('args', [(string) $rootAId]);
    $postState->disableRedirect();
    $formBuilder->buildForm(AreaSetManageForm::class, $postState);
    $this->container->get('request_stack')->pop();

    $afterStalePost = $manager->loadAreaSet($rootAId, $this->publisherA);
    $this->assertSame($activeRevBefore, $afterStalePost?->getActiveRevisionId(), 'Stale form submit must NOT publish newer concurrent Draft B.');
    $this->assertSame($draftBRev, $afterStalePost?->getDraftRevisionId());

    // (2) Omitting concurrency hidden fields in POST MUST ALSO be rejected
    // (must never fall back to rebuilt #default_value for Draft B)!
    $omittedPostReq = Request::create('/admin/config/markaspot/areas/' . $rootAId, 'POST', [
      'form_id' => 'markaspot_areas_manage_form',
      'form_build_id' => $csrfForm['#build_id'],
      'form_token' => $csrfToken,
      'publish_log' => 'Omitted hidden fields attempt',
      'op' => (string) $renderedOnDraftA['publish_section']['publish_submit']['#value'],
    ]);
    $omittedPostReq->setSession($session);
    $this->container->get('request_stack')->push($omittedPostReq);
    $omittedState = new FormState();
    $omittedState->addBuildInfo('args', [(string) $rootAId]);
    $omittedState->disableRedirect();
    $formBuilder->buildForm(AreaSetManageForm::class, $omittedState);
    $this->container->get('request_stack')->pop();

    $afterOmitted = $manager->loadAreaSet($rootAId, $this->publisherA);
    $this->assertSame($activeRevBefore, $afterOmitted?->getActiveRevisionId(), 'POST omitting concurrency hidden fields must NOT publish Draft B.');

    // (2b) Omitting ONLY expected_active_revision_id (Core inserts NULL) MUST
    // ALSO be rejected rather than normalizing NULL to empty string.
    $singleOmitState = new FormState();
    $singleOmitForm = $manageForm->buildForm([], $singleOmitState, (string) $rootAId);
    $singleOmitState->setValues([
      'root_jurisdiction_id' => $rootAId,
      'publish_log' => 'Single omitted field attempt',
    ]);
    $singleOmitState->setUserInput([
      'expected_active_revision_id' => NULL,
      'expected_draft_revision_id' => (string) $draftBRev,
      'expected_concurrency_mac' => (string) $singleOmitForm['expected_concurrency_mac']['#default_value'],
    ]);
    $manageForm->publishDraftSubmit($singleOmitForm, $singleOmitState);
    $afterSingleOmit = $manager->loadAreaSet($rootAId, $this->publisherA);
    $this->assertSame($activeRevBefore, $afterSingleOmit?->getActiveRevisionId(), 'NULL omitted concurrency field must be rejected.');

    // (3) Tampered MAC pointing to Draft B MUST ALSO be rejected!
    $tamperedState = new FormState();
    $tamperedForm = $manageForm->buildForm([], $tamperedState, (string) $rootAId);
    $tamperedState->setValues([
      'root_jurisdiction_id' => $rootAId,
      'publish_log' => 'Tampered MAC attempt',
    ]);
    $tamperedState->setUserInput([
      'expected_active_revision_id' => (string) $activeRevBefore,
      'expected_draft_revision_id' => (string) $draftBRev,
      'expected_concurrency_mac' => $staleMac,
    ]);
    $manageForm->publishDraftSubmit($tamperedForm, $tamperedState);
    $afterTampered = $manager->loadAreaSet($rootAId, $this->publisherA);
    $this->assertSame($activeRevBefore, $afterTampered?->getActiveRevisionId(), 'Tampered concurrency MAC must be rejected.');
  }

  /**
   * Creates a user account with roles.
   *
   * @param string $name
   *   Username.
   * @param string[] $roles
   *   Role IDs.
   */
  private function createAccount(string $name, array $roles): User {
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
