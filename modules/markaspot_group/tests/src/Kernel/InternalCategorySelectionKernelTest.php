<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_group\Kernel;

use Drupal\Core\Entity\EntityReferenceSelection\SelectionWithAutocreateInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupMembership;
use Drupal\group\Entity\GroupRole;
use Drupal\group\Entity\GroupType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\markaspot_group\Service\JurisdictionScopeValidator;
use Drupal\markaspot_group\Service\WorkspaceVisibilityInterface;
use Drupal\markaspot_open311\Exception\GeoreportException;
use Drupal\markaspot_open311\Plugin\rest\resource\GeoreportRequestIndexResource;
use Drupal\markaspot_open311\Service\GeoreportProcessorService;
use Drupal\markaspot_open311\Service\SearchApiQueryService;
use Drupal\markaspot_open311\Service\StatusClassifier;
use Drupal\markaspot_validation\Service\BoundaryValidator;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\taxonomy\TermInterface;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\RoleInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests jurisdiction-scoped referencing of unpublished internal categories.
 */
#[PhpUnitGroup('markaspot_group')]
#[RunTestsInSeparateProcesses]
final class InternalCategorySelectionKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'filter',
    'text',
    'node',
    'taxonomy',
    'language',
    'entity',
    'flexible_permissions',
    'group',
    'gnode',
    'serialization',
    'rest',
    'markaspot_group',
    'markaspot_tenant_admin',
  ];

  /**
   * Disable uid 1 bypass so every role exercises its real permissions.
   */
  protected bool $usesSuperUserAccessPolicy = FALSE;

  /**
   * Root jurisdiction A.
   */
  private Group $jurA;

  /**
   * First child jurisdiction below root jurisdiction A.
   */
  private Group $childA;

  /**
   * Grandchild jurisdiction below childA.
   */
  private Group $grandchildA;

  /**
   * Sibling child jurisdiction below root jurisdiction A.
   */
  private Group $childA2;

  /**
   * Root jurisdiction B.
   */
  private Group $jurB;

  /**
   * Organisation assigned to jurisdiction A.
   */
  private Group $orgA;

  /**
   * Organisation assigned to jurisdiction B.
   */
  private Group $orgB;

  /**
   * Published category in jurisdiction A.
   */
  private TermInterface $publishedA;

  /**
   * Unpublished internal category in jurisdiction A.
   */
  private TermInterface $internalA;

  /**
   * Unpublished child category beneath internalA in jurisdiction A.
   */
  private TermInterface $internalChildA;

  /**
   * Published category in jurisdiction B.
   */
  private TermInterface $publishedB;

  /**
   * Unpublished internal category in jurisdiction B.
   */
  private TermInterface $internalB;

  /**
   * Published child category beneath internalB in jurisdiction B.
   */
  private TermInterface $publishedChildUnderInternalB;

  /**
   * Unpublished category without jurisdiction (global/shared).
   */
  private TermInterface $globalInternal;

  /**
   * Unpublished term in an unrelated vocabulary.
   */
  private TermInterface $unpublishedTag;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    foreach (['user', 'node', 'taxonomy_term', 'group', 'group_relationship', 'group_config_wrapper'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'field', 'filter', 'node', 'taxonomy', 'language', 'group']);

    ConfigurableLanguage::createFromLangcode('de')->save();
    $this->config('language.types')
      ->set('negotiation.language_interface.enabled', ['language-selected' => 0])
      ->save();
    $this->container->get('language_negotiator')
      ->setCurrentUser($this->container->get('current_user'));
    $this->setInterfaceLanguage('en');

    // Ensure uid 0 and uid 1 exist cleanly.
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    User::create(['uid' => 1, 'name' => 'root', 'status' => 1])->save();

    NodeType::create(['type' => 'service_request', 'name' => 'Service Request'])->save();

    $this->setUpRoles();
    $this->setUpGroups();
    $this->setUpTaxonomyAndNodeFields();
    $this->setUpFixtures();
  }

  /**
   * Staff roles can assign own internal categories and reject foreign ones.
   */
  public function testStaffRolesAssignOwnInternalCategoryAndRejectForeign(): void {
    $roleMatrix = [
      'moderator' => 'jur-moderator',
      'editorial_board' => 'jur-editorial',
      'tenant_admin' => 'jur-tenant_admin',
    ];

    foreach ($roleMatrix as $drupalRole => $groupRole) {
      $staffA = $this->createScopedUser($drupalRole . '_a', $drupalRole, $this->jurA, $groupRole);
      $staffB = $this->createScopedUser($drupalRole . '_b', $drupalRole, $this->jurB, $groupRole);

      $this->assertFalse(
        $staffA->hasPermission('administer taxonomy'),
        $drupalRole . ' must not hold administer taxonomy.',
      );
      $this->assertFalse(
        $staffB->hasPermission('administer taxonomy'),
        $drupalRole . ' must not hold administer taxonomy.',
      );

      // Verify jurisdiction A staff across view, create, and edit.
      $this->assertStaffCategoryValidation(
        $staffA,
        $this->jurA,
        $this->publishedA,
        $this->internalA,
        $this->internalB,
        $drupalRole . ' in jurA',
      );

      // Verify jurisdiction B staff in the reverse direction.
      $this->assertStaffCategoryValidation(
        $staffB,
        $this->jurB,
        $this->publishedB,
        $this->internalB,
        $this->internalA,
        $drupalRole . ' in jurB',
      );
    }

    // Administrator retains global access across both jurisdictions.
    $admin = $this->createUserWithRole('site_admin', 'administrator');
    $this->switchUser($admin);
    foreach ([
      [$this->jurA, $this->internalA, $this->publishedA],
      [$this->jurB, $this->internalB, $this->publishedB],
      [$this->jurA, $this->internalB, $this->publishedA],
    ] as [$jur, $internalCategory, $publishedCategory]) {
      $created = $this->buildReportNode($internalCategory, $jur, (int) $admin->id());
      $this->assertCategoryValid($created, 'administrator create');

      $existing = $this->saveReportNode($publishedCategory, $jur, (int) $admin->id());
      $existing->set('field_category', $internalCategory->id());
      $this->assertCategoryValid($existing, 'administrator edit');
    }
  }

  /**
   * Anonymous users cannot see or submit internal categories via GeoReport.
   */
  public function testAnonymousCannotSeeOrSubmitInternalCategoryIncludingGeoreport(): void {
    $anonymous = User::getAnonymousUser();
    $this->switchUser($anonymous);

    $this->assertTrue($this->publishedA->access('view', $anonymous));
    $this->assertFalse($this->internalA->access('view', $anonymous));
    $this->assertFalse($this->internalB->access('view', $anonymous));
    $this->assertFalse($this->globalInternal->access('view', $anonymous));

    // Direct entity validation rejects internal categories and allows public.
    $this->assertCategoryValid(
      $this->buildReportNode($this->publishedA, $this->jurA, 0),
      'anonymous published category',
    );
    $this->assertCategoryRejected(
      $this->buildReportNode($this->internalA, $this->jurA, 0),
      'anonymous internalA with jurA',
    );
    $this->assertCategoryRejected(
      $this->buildReportNode($this->internalA, NULL, 0),
      'anonymous internalA without jurisdiction',
    );
    $this->assertCategoryRejected(
      $this->buildReportNode($this->internalB, $this->jurB, 0),
      'anonymous internalB',
    );
    $this->assertCategoryRejected(
      $this->buildReportNode($this->globalInternal, NULL, 0),
      'anonymous globalInternal',
    );

    // Replacing a published category with an internal one is rejected for
    // anonymous, while retaining a pre-existing inaccessible reference falls
    // under Drupal core's ValidReferenceConstraintValidator exemption.
    $existingPublic = $this->saveReportNode($this->publishedA, $this->jurA, 0);
    $existingPublic->set('field_category', $this->internalA->id());
    $this->assertCategoryRejected($existingPublic, 'anonymous replacing published with internalA');

    $existingInternal = $this->saveReportNode($this->internalA, $this->jurA, 0);
    $existingInternal->setTitle('Unrelated field update');
    $this->assertCategoryValid($existingInternal, 'anonymous retaining pre-existing inaccessible reference');

    // GeoReport services.json hides unpublished internal categories.
    $processor = $this->createGeoreportProcessor();
    $services = $processor->getTaxonomyTree('service_category', 'en', 0, NULL, (int) $this->jurA->id());
    $serviceCodes = array_column($services, 'service_code');
    $this->assertContains('PUB-A', $serviceCodes);
    $this->assertNotContains('INT-A', $serviceCodes);

    // GeoReport POST /requests.json rejects submitting an internal category.
    $resource = $this->createGeoreportRequestIndexResource($processor);
    $beforeCount = (int) $this->container->get('entity_type.manager')
      ->getStorage('node')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'service_request')
      ->count()
      ->execute();

    try {
      $resource->createNode([
        'service_code' => 'INT-A',
        'jurisdiction_id' => (int) $this->jurA->id(),
        'description' => 'Anonymous attempt with internal category',
      ]);
      $this->fail('GeoReport createNode must reject an anonymous submission using an internal category.');
    }
    catch (GeoreportException $exception) {
      $this->assertSame(400, $exception->getStatusCode());
      $this->assertStringContainsString('cannot be referenced', $exception->getMessage());
    }

    $afterCount = (int) $this->container->get('entity_type.manager')
      ->getStorage('node')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'service_request')
      ->count()
      ->execute();
    $this->assertSame($beforeCount, $afterCount, 'Rejected GeoReport submission must not persist a node.');
  }

  /**
   * Plain, derived, mixed, drifted, and revoked memberships stay bounded.
   */
  public function testNonStaffMembershipsMixedResponsibilitiesAndRevocation(): void {
    // Authenticated citizen without any jurisdiction membership.
    $citizen = $this->createUserWithRole('citizen_plain', NULL);
    $this->switchUser($citizen);
    $this->assertCategoryValid($this->buildReportNode($this->publishedA, $this->jurA, (int) $citizen->id()), 'citizen published');
    $this->assertCategoryRejected($this->buildReportNode($this->internalA, $this->jurA, (int) $citizen->id()), 'citizen internalA');
    $this->assertCategoryRejected($this->buildReportNode($this->globalInternal, NULL, (int) $citizen->id()), 'citizen globalInternal');

    // Ordinary jur-member without elevated staff role stays rejected.
    $plainMember = $this->createScopedUser('plain_jur_member', NULL, $this->jurA, 'jur-member');
    $this->switchUser($plainMember);
    $this->assertCategoryRejected($this->buildReportNode($this->internalA, $this->jurA, (int) $plainMember->id()), 'plain jur-member internalA');
    $this->assertCategoryRejected($this->buildReportNode($this->globalInternal, NULL, (int) $plainMember->id()), 'plain jur-member globalInternal');

    // API user holding plain jur-member stays rejected.
    $apiUser = $this->createScopedUser('api_member', 'api_user', $this->jurA, 'jur-member');
    $this->switchUser($apiUser);
    $this->assertCategoryRejected($this->buildReportNode($this->internalA, $this->jurA, (int) $apiUser->id()), 'api_user jur-member internalA');
    $this->assertCategoryRejected($this->buildReportNode($this->globalInternal, NULL, (int) $apiUser->id()), 'api_user jur-member globalInternal');

    // Contractor joining an org gets derived jur-org_member, which must not
    // grant internal category assignment.
    $contractor = $this->createUserWithRole('contractor_org_a', 'contractor');
    $this->orgA->addMember($contractor);
    $derivedMembership = GroupMembership::loadSingle($this->jurA, $contractor);
    $this->assertNotFalse($derivedMembership, 'Organisation hook must create a derived jurisdiction membership.');
    $this->assertSame(['jur-org_member'], array_keys($derivedMembership->getRoles(FALSE)));
    $this->switchUser($contractor);
    $this->assertCategoryRejected($this->buildReportNode($this->internalA, $this->jurA, (int) $contractor->id()), 'contractor derived jur-org_member internalA');
    $this->assertCategoryRejected($this->buildReportNode($this->globalInternal, NULL, (int) $contractor->id()), 'contractor derived jur-org_member globalInternal');

    // Account with elevated role in jurA but plain jur-member in jurB only
    // receives internal category privileges in jurA.
    $mixedMember = $this->createScopedUser('mixed_role_member', 'moderator', $this->jurA, 'jur-moderator');
    $this->jurB->addMember($mixedMember, ['group_roles' => ['jur-member']]);
    $this->switchUser($mixedMember);
    $this->assertCategoryValid($this->buildReportNode($this->internalA, $this->jurA, (int) $mixedMember->id()), 'mixed member internalA in jurA');
    $this->assertCategoryRejected($this->buildReportNode($this->internalB, $this->jurB, (int) $mixedMember->id()), 'mixed member internalB in jurB');
    $this->assertCategoryRejected($this->buildReportNode($this->globalInternal, $this->jurB, (int) $mixedMember->id()), 'mixed member globalInternal on jurB report');

    // Account with elevated role in jurA and org-derived jur-org_member in jurB
    // stays rejected in jurB.
    $mixedOrg = $this->createScopedUser('mixed_org_member', 'moderator', $this->jurA, 'jur-moderator');
    $this->orgB->addMember($mixedOrg);
    $this->switchUser($mixedOrg);
    $this->assertCategoryValid($this->buildReportNode($this->internalA, $this->jurA, (int) $mixedOrg->id()), 'mixed org member internalA in jurA');
    $this->assertCategoryRejected($this->buildReportNode($this->internalB, $this->jurB, (int) $mixedOrg->id()), 'mixed org member internalB in jurB');
    $this->assertCategoryRejected($this->buildReportNode($this->globalInternal, $this->jurB, (int) $mixedOrg->id()), 'mixed org member globalInternal on jurB report');

    // Drifted staff accounts without memberships fail closed on both category
    // assignment and direct view access to global internal categories.
    foreach (['moderator', 'editorial_board', 'tenant_admin'] as $role) {
      $drifted = $this->createUserWithRole('drifted_' . $role, $role);
      $this->switchUser($drifted);
      $this->assertCategoryRejected($this->buildReportNode($this->internalA, $this->jurA, (int) $drifted->id()), 'drifted ' . $role . ' internalA');
      $this->assertCategoryRejected($this->buildReportNode($this->globalInternal, NULL, (int) $drifted->id()), 'drifted ' . $role . ' globalInternal');
      $this->assertFalse(
        $this->globalInternal->access('view', $drifted),
        'drifted ' . $role . ' must not retain direct view access to global internal categories.',
      );
    }

    // Same-request role downgrade and membership revocation take effect
    // immediately without manual static cache resets.
    $revoked = $this->createScopedUser('same_request_revoked', 'moderator', $this->jurA, 'jur-moderator');
    $this->switchUser($revoked);
    $this->assertCategoryValid($this->buildReportNode($this->internalA, $this->jurA, (int) $revoked->id()), 'before same-request downgrade');

    $membership = GroupMembership::loadSingle($this->jurA, $revoked);
    $this->assertNotFalse($membership);
    $membership->set('group_roles', ['jur-member'])->save();
    $this->assertCategoryRejected(
      $this->buildReportNode($this->internalA, $this->jurA, (int) $revoked->id()),
      'immediately after same-request downgrade to jur-member',
    );

    $membership->set('group_roles', ['jur-moderator'])->save();
    $this->assertCategoryValid($this->buildReportNode($this->internalA, $this->jurA, (int) $revoked->id()), 'after restoring jur-moderator');

    $this->jurA->removeMember($revoked);
    $this->assertCategoryRejected(
      $this->buildReportNode($this->internalA, $this->jurA, (int) $revoked->id()),
      'immediately after same-request membership removal',
    );
  }

  /**
   * Hierarchy boundaries isolate siblings and separate upward from downward.
   */
  public function testHierarchySiblingIsolationParentDirectionAndCorruptParent(): void {
    // Insert a legacy unpublished category directly attached to sibling childA2
    // via SQL so presave root-redirection is bypassed.
    $legacySiblingInternal = $this->createCategory('Internal Legacy Child A2', 'INT-A2', 0, NULL);
    $this->container->get('database')->insert('taxonomy_term__field_jurisdiction')
      ->fields([
        'bundle' => 'service_category',
        'deleted' => 0,
        'entity_id' => (int) $legacySiblingInternal->id(),
        'revision_id' => (int) $legacySiblingInternal->getRevisionId(),
        'langcode' => 'en',
        'delta' => 0,
        'field_jurisdiction_target_id' => (int) $this->childA2->id(),
      ])
      ->execute();
    $this->container->get('entity_type.manager')->getStorage('taxonomy_term')->resetCache([$legacySiblingInternal->id()]);
    $legacySiblingInternal = $this->container->get('entity_type.manager')
      ->getStorage('taxonomy_term')
      ->load($legacySiblingInternal->id());

    foreach ([
      'moderator' => 'jur-moderator',
      'editorial_board' => 'jur-editorial',
      'tenant_admin' => 'jur-tenant_admin',
    ] as $drupalRole => $groupRole) {
      $childStaff = $this->createScopedUser('child_' . $drupalRole, $drupalRole, $this->childA, $groupRole);
      $this->switchUser($childStaff);

      // Child staff can assign inherited root internal category on own child
      // and grandchild reports.
      $this->assertCategoryValid(
        $this->buildReportNode($this->internalA, $this->childA, (int) $childStaff->id()),
        'child ' . $drupalRole . ' create with root internalA on childA',
      );
      $this->assertCategoryValid(
        $this->buildReportNode($this->internalA, $this->grandchildA, (int) $childStaff->id()),
        'child ' . $drupalRole . ' create with root internalA on grandchildA',
      );

      $editOwn = $this->saveReportNode($this->publishedA, $this->childA, (int) $childStaff->id());
      $editOwn->set('field_category', $this->internalA->id());
      $this->assertCategoryValid($editOwn, 'child ' . $drupalRole . ' edit with root internalA on childA');

      // Child staff cannot assign sibling's legacy category even on childA or
      // on an unscoped new report.
      $this->assertCategoryRejected(
        $this->buildReportNode($legacySiblingInternal, $this->childA, (int) $childStaff->id()),
        'child ' . $drupalRole . ' legacy sibling internal on childA report',
      );
      $this->assertCategoryRejected(
        $this->buildReportNode($legacySiblingInternal, NULL, (int) $childStaff->id()),
        'child ' . $drupalRole . ' legacy sibling internal on unscoped report',
      );

      // Child staff editing a sibling (childA2) or parent (jurA) report cannot
      // assign root internal, sibling internal, or global internal categories.
      $siblingReport = $this->saveReportNode($this->publishedA, $this->childA2, (int) $childStaff->id());
      foreach ([$this->internalA, $legacySiblingInternal, $this->globalInternal] as $term) {
        $siblingReport->set('field_category', $term->id());
        $this->assertCategoryRejected(
          $siblingReport,
          'child ' . $drupalRole . ' editing sibling childA2 report with ' . $term->label(),
        );
      }

      $parentReport = $this->saveReportNode($this->publishedA, $this->jurA, (int) $childStaff->id());
      foreach ([$this->internalA, $this->globalInternal] as $term) {
        $parentReport->set('field_category', $term->id());
        $this->assertCategoryRejected(
          $parentReport,
          'child ' . $drupalRole . ' editing parent jurA report with ' . $term->label(),
        );
      }

      // Cross-root foreign internal category stays rejected.
      $this->assertCategoryRejected(
        $this->buildReportNode($this->internalB, $this->childA, (int) $childStaff->id()),
        'child ' . $drupalRole . ' create with foreign internalB',
      );
    }

    // Root staff can operate on root and descendant reports, but a report in
    // childA still cannot reference sibling childA2's legacy category.
    $rootStaff = $this->createScopedUser('root_mod_a', 'moderator', $this->jurA, 'jur-moderator');
    $this->switchUser($rootStaff);
    $this->assertCategoryValid(
      $this->buildReportNode($this->internalA, $this->childA, (int) $rootStaff->id()),
      'root staff assigning root internalA to childA report',
    );
    $this->assertCategoryRejected(
      $this->buildReportNode($legacySiblingInternal, $this->childA, (int) $rootStaff->id()),
      'root staff assigning childA2 legacy internal to childA report',
    );
    $this->assertCategoryValid(
      $this->buildReportNode($legacySiblingInternal, $this->childA2, (int) $rootStaff->id()),
      'root staff assigning childA2 legacy internal to childA2 report',
    );

    // Corrupt hierarchy (parent pointing to wrong-bundle org group) fails
    // closed instead of treating the broken child as a standalone root.
    $brokenChild = Group::create([
      'type' => 'jur',
      'label' => 'Broken Child Jurisdiction',
      'field_parent_jurisdiction' => ['target_id' => $this->orgA->id()],
    ]);
    $brokenChild->save();
    $brokenStaff = $this->createScopedUser('broken_child_mod', 'moderator', $brokenChild, 'jur-moderator');
    $this->switchUser($brokenStaff);
    $this->assertCategoryRejected(
      $this->buildReportNode($this->globalInternal, $brokenChild, (int) $brokenStaff->id()),
      'corrupt parent hierarchy must fail closed',
    );
  }

  /**
   * Multi-valued, reordered, cleared, and re-targeted report jurisdictions.
   */
  public function testMultiValuedClearedAndRetargetedReportJurisdictions(): void {
    $modA = $this->createScopedUser('multi_val_mod_a', 'moderator', $this->jurA, 'jur-moderator');
    $multiStaff = $this->createScopedUser('multi_val_mod_ab', 'moderator', $this->jurA, 'jur-moderator');
    $this->jurB->addMember($multiStaff, ['group_roles' => ['jur-moderator']]);
    $childStaff = $this->createScopedUser('multi_val_child_a', 'moderator', $this->childA, 'jur-moderator');

    // Cross-root multi-valued [A, B] and [B, A] are rejected regardless of
    // field order for both single-jurisdiction and multi-jurisdiction staff.
    foreach ([$modA, $multiStaff] as $staff) {
      $this->switchUser($staff);
      $ab = $this->buildReportNodeWithJurisdictions($this->internalA, [$this->jurA, $this->jurB], (int) $staff->id());
      $ba = $this->buildReportNodeWithJurisdictions($this->internalA, [$this->jurB, $this->jurA], (int) $staff->id());
      $this->assertCategoryRejected($ab, $staff->getAccountName() . ' [A, B] with internalA');
      $this->assertCategoryRejected($ba, $staff->getAccountName() . ' [B, A] with internalA');
    }

    // Same-root multi-valued [jurA, childA] is allowed for root staff (who
    // operates on both) and rejected for childA staff (who lacks jurA).
    $this->switchUser($modA);
    $sameRoot = $this->buildReportNodeWithJurisdictions($this->internalA, [$this->jurA, $this->childA], (int) $modA->id());
    $this->assertCategoryValid($sameRoot, 'root staff [jurA, childA] with internalA');

    $this->switchUser($childStaff);
    $sameRootChild = $this->buildReportNodeWithJurisdictions($this->internalA, [$this->jurA, $this->childA], (int) $childStaff->id());
    $this->assertCategoryRejected($sameRootChild, 'childA staff [jurA, childA] with internalA');

    // Clearing or replacing field_jurisdiction on an existing foreign B report
    // by A-only staff cannot bypass persisted B scope.
    $this->switchUser($modA);
    $foreignReport = $this->saveReportNode($this->publishedB, $this->jurB, (int) $modA->id());

    $foreignReport->set('field_jurisdiction', []);
    $foreignReport->set('field_category', $this->internalA->id());
    $this->assertCategoryRejected($foreignReport, 'jurA staff clearing jurB report jurisdiction');

    $foreignReport->set('field_jurisdiction', [['target_id' => $this->jurA->id()]]);
    $foreignReport->set('field_category', $this->internalA->id());
    $this->assertCategoryRejected($foreignReport, 'jurA staff retargeting jurB report to jurA');

    // Multi-jurisdiction staff clearing field_jurisdiction on an existing B
    // report retains persisted B scope (internalA rejected, internalB allowed).
    $this->switchUser($multiStaff);
    $reportInB = $this->saveReportNode($this->publishedB, $this->jurB, (int) $multiStaff->id());
    $reportInB->set('field_jurisdiction', []);
    $reportInB->set('field_category', $this->internalA->id());
    $this->assertCategoryRejected($reportInB, 'multi staff clearing jurB report with internalA');

    $reportInB->set('field_category', $this->internalB->id());
    $this->assertCategoryValid($reportInB, 'multi staff clearing jurB report keeps jurB scope for internalB');

    // Multi-jurisdiction staff legitimately moving an existing B report to A
    // may assign internalA and must reject internalB.
    $reportInB->set('field_jurisdiction', [['target_id' => $this->jurA->id()]]);
    $reportInB->set('field_category', $this->internalA->id());
    $this->assertCategoryValid($reportInB, 'multi staff moving jurB report to jurA with internalA');

    $reportInB->set('field_category', $this->internalB->id());
    $this->assertCategoryRejected($reportInB, 'multi staff moving jurB report to jurA with internalB');

    // Persisted report with no jurisdiction fails closed unless assigned to an
    // operated jurisdiction. Delete any presave-derived jurisdiction rows so
    // the persisted record genuinely has an empty field_jurisdiction.
    $this->switchUser($modA);
    $unassignedExisting = Node::create([
      'type' => 'service_request',
      'title' => 'Persisted unassigned report',
      'uid' => $modA->id(),
      'status' => 1,
      'field_category' => ['target_id' => $this->publishedA->id()],
    ]);
    $unassignedExisting->save();
    $this->container->get('database')->delete('node__field_jurisdiction')
      ->condition('entity_id', $unassignedExisting->id())
      ->execute();
    $this->container->get('database')->delete('node_revision__field_jurisdiction')
      ->condition('entity_id', $unassignedExisting->id())
      ->execute();
    $nodeStorage = $this->container->get('entity_type.manager')->getStorage('node');
    $nodeStorage->resetCache([$unassignedExisting->id()]);
    $unassignedExisting = $nodeStorage->load($unassignedExisting->id());
    $this->assertTrue($unassignedExisting->get('field_jurisdiction')->isEmpty());

    $unassignedExisting->set('field_category', $this->internalA->id());
    $this->assertCategoryRejected($unassignedExisting, 'existing unassigned report with empty jurisdiction');

    $unassignedExisting->set('field_jurisdiction', [['target_id' => $this->jurA->id()]]);
    $this->assertCategoryValid($unassignedExisting, 'existing unassigned report assigned to jurA');
  }

  /**
   * Multilingual unpublished translations stay consistent across all paths.
   */
  public function testMultilingualUnpublishedTranslationVisibilityAndValidation(): void {
    $admin = $this->createUserWithRole('i18n_admin', 'administrator');
    $this->switchUser($admin);

    // Term 1: English default is published, German translation is unpublished.
    $enPubDeUnpub = $this->createCategory('Road Public EN', 'I18N-1', 1, $this->jurA);
    $enPubDeUnpub->addTranslation('de', [
      'name' => 'Geheimer Strassenschaden DE',
      'status' => 0,
      'field_jurisdiction' => ['target_id' => $this->jurA->id()],
    ])->save();

    // Term 2: English default is unpublished, German translation is published.
    $enUnpubDePub = $this->createCategory('Internal Root EN', 'I18N-2', 0, $this->jurA);
    $enUnpubDePub->addTranslation('de', [
      'name' => 'Oeffentliche Uebersetzung DE',
      'status' => 1,
      'field_jurisdiction' => ['target_id' => $this->jurA->id()],
    ])->save();

    $runtimeField = $this->container->get('entity_field.manager')
      ->getFieldDefinitions('node', 'service_request')['field_category'];
    $manager = $this->container->get('plugin.manager.entity_reference_selection');

    $anonymous = User::getAnonymousUser();
    $modA = $this->createScopedUser('i18n_mod_a', 'moderator', $this->jurA, 'jur-moderator');
    $modB = $this->createScopedUser('i18n_mod_b', 'moderator', $this->jurB, 'jur-moderator');

    // In German context, anonymous and jurB staff must not see either term (no
    // unpublished German label leak). Validation follows the default
    // translation: an unpublished German translation keeps the category
    // submittable, an unpublished default keeps it internal.
    $this->setInterfaceLanguage('de');
    foreach ([$anonymous, $modB] as $account) {
      $this->switchUser($account);
      $report = $this->buildReportNode($this->publishedA, $this->jurA, (int) $account->id(), 'de');
      $handler = $manager->getSelectionHandler($runtimeField, $report);

      $tree = $handler->getReferenceableEntities()['service_category'] ?? [];
      $this->assertArrayNotHasKey($enPubDeUnpub->id(), $tree, $account->getAccountName() . ' tree hides unpublished DE translation');
      $this->assertArrayNotHasKey($enUnpubDePub->id(), $tree, $account->getAccountName() . ' tree hides unpublished EN default');
      $this->assertSame(count($tree), $handler->countReferenceableEntities());

      $searchDe = $handler->getReferenceableEntities('DE')['service_category'] ?? [];
      $this->assertArrayNotHasKey($enPubDeUnpub->id(), $searchDe, $account->getAccountName() . ' autocomplete hides unpublished DE translation');
      $this->assertArrayNotHasKey($enUnpubDePub->id(), $searchDe, $account->getAccountName() . ' autocomplete hides unpublished EN default');

      $validated = array_values($handler->validateReferenceableEntities([$enPubDeUnpub->id(), $enUnpubDePub->id()]));
      $report = $this->buildReportNode($enPubDeUnpub, $this->jurA, (int) $account->id(), 'de');
      if ($account->isAnonymous()) {
        $this->assertEquals([$enPubDeUnpub->id()], $validated);
        $this->assertCategoryValid($report, 'anonymous DE validation accepts a published default with unpublished DE translation');
      }
      else {
        // Staff of another jurisdiction stay limited to their own categories.
        $this->assertSame([], $validated);
        $this->assertCategoryRejected($report, 'foreign staff DE validation rejects another jurisdiction');
      }
      $this->assertCategoryRejected(
        $this->buildReportNode($enUnpubDePub, $this->jurA, (int) $account->id(), 'de'),
        $account->getAccountName() . ' DE validation rejects unpublished EN default',
      );
    }

    // In German context, in-scope jurA staff can see, search, and validate.
    $this->switchUser($modA);
    $reportDeA = $this->buildReportNode($this->publishedA, $this->jurA, (int) $modA->id(), 'de');
    $staffHandlerDe = $manager->getSelectionHandler($runtimeField, $reportDeA);
    $staffTreeDe = $staffHandlerDe->getReferenceableEntities()['service_category'] ?? [];
    $this->assertArrayHasKey($enPubDeUnpub->id(), $staffTreeDe);
    $this->assertArrayHasKey($enUnpubDePub->id(), $staffTreeDe);
    $this->assertSame('Geheimer Strassenschaden DE', $staffTreeDe[$enPubDeUnpub->id()]);
    $this->assertSame('Oeffentliche Uebersetzung DE', $staffTreeDe[$enUnpubDePub->id()]);
    $this->assertSame(count($staffTreeDe), $staffHandlerDe->countReferenceableEntities());
    $staffSearchDe = $staffHandlerDe->getReferenceableEntities('Geheimer')['service_category'] ?? [];
    $this->assertArrayHasKey($enPubDeUnpub->id(), $staffSearchDe);
    $this->assertSame('Geheimer Strassenschaden DE', $staffSearchDe[$enPubDeUnpub->id()]);
    $this->assertCategoryValid($this->buildReportNode($enPubDeUnpub, $this->jurA, (int) $modA->id(), 'de'), 'jurA staff DE unpublished translation');
    $this->assertCategoryValid($this->buildReportNode($enUnpubDePub, $this->jurA, (int) $modA->id(), 'de'), 'jurA staff DE unpublished default');

    // Batched limited autocomplete continues across batch boundaries when
    // leading SQL candidates are filtered out by translation status.
    $this->switchUser($admin);
    for ($i = 1; $i <= 12; $i++) {
      $filteredCandidate = $this->createCategory(
        sprintf('BatchCheck Filtered %02d', $i),
        sprintf('BATCH-F-%02d', $i),
        1,
        $this->jurA,
      );
      $filteredCandidate->addTranslation('de', [
        'name' => sprintf('BatchCheck Versteckt %02d', $i),
        'status' => 0,
        'field_jurisdiction' => ['target_id' => $this->jurA->id()],
      ])->save();
    }
    $eligibleBatch1 = $this->createCategory('BatchCheck Public 01', 'BATCH-P-01', 1, $this->jurA);
    $eligibleBatch1->addTranslation('de', [
      'name' => 'BatchCheck Sichtbar 01',
      'status' => 1,
      'field_jurisdiction' => ['target_id' => $this->jurA->id()],
    ])->save();
    $eligibleBatch2 = $this->createCategory('BatchCheck Public 02', 'BATCH-P-02', 1, $this->jurA);
    $eligibleBatch2->addTranslation('de', [
      'name' => 'BatchCheck Sichtbar 02',
      'status' => 1,
      'field_jurisdiction' => ['target_id' => $this->jurA->id()],
    ])->save();

    $this->switchUser($anonymous);
    $anonHandlerDe = $manager->getSelectionHandler($runtimeField, $this->buildReportNode($this->publishedA, $this->jurA, 0, 'de'));
    $batchedDe = $anonHandlerDe->getReferenceableEntities('BatchCheck', 'CONTAINS', 2)['service_category'] ?? [];
    $this->assertCount(2, $batchedDe);
    $this->assertSame('BatchCheck Sichtbar 01', $batchedDe[$eligibleBatch1->id()]);
    $this->assertSame('BatchCheck Sichtbar 02', $batchedDe[$eligibleBatch2->id()]);
    $this->assertSame(2, $anonHandlerDe->countReferenceableEntities('BatchCheck'));

    // In English context, anonymous can see and assign the published English
    // term (enPubDeUnpub), while enUnpubDePub remains forbidden.
    $this->setInterfaceLanguage('en');
    $this->switchUser($anonymous);
    $anonHandlerEn = $manager->getSelectionHandler($runtimeField, $this->buildReportNode($this->publishedA, $this->jurA, 0, 'en'));
    $anonTreeEn = $anonHandlerEn->getReferenceableEntities()['service_category'] ?? [];
    $this->assertArrayHasKey($enPubDeUnpub->id(), $anonTreeEn);
    $this->assertSame('Road Public EN', $anonTreeEn[$enPubDeUnpub->id()]);
    $this->assertArrayNotHasKey($enUnpubDePub->id(), $anonTreeEn);
    $this->assertCategoryValid($this->buildReportNode($enPubDeUnpub, $this->jurA, 0, 'en'), 'anonymous EN published translation');
    $this->assertCategoryRejected($this->buildReportNode($enUnpubDePub, $this->jurA, 0, 'en'), 'anonymous EN unpublished default');
    // The report language does not turn a published category into an internal
    // one, and it does not open an internal category either.
    $this->assertCategoryValid($this->buildReportNode($enPubDeUnpub, $this->jurA, 0, 'de'), 'anonymous DE report in EN interface');
    $this->assertCategoryRejected($this->buildReportNode($enUnpubDePub, $this->jurA, 0, 'de'), 'anonymous DE report with internal default');
  }

  /**
   * Missing field_jurisdiction on service_category fails closed.
   */
  public function testMissingServiceCategoryJurisdictionFieldFailsClosed(): void {
    // Keep taxonomy_term.field_jurisdiction storage alive via tags while
    // removing the bundle field from service_category.
    FieldConfig::create([
      'field_name' => 'field_jurisdiction',
      'entity_type' => 'taxonomy_term',
      'bundle' => 'tags',
      'label' => 'Jurisdiction',
      'settings' => [
        'handler' => 'default:group',
        'handler_settings' => ['target_bundles' => ['jur' => 'jur']],
      ],
    ])->save();

    $serviceCategoryJurField = FieldConfig::loadByName('taxonomy_term', 'service_category', 'field_jurisdiction');
    $this->assertNotNull($serviceCategoryJurField);
    $serviceCategoryJurField->delete();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();

    $modA = $this->createScopedUser('missing_field_mod_a', 'moderator', $this->jurA, 'jur-moderator');
    $this->switchUser($modA);

    $runtimeField = $this->container->get('entity_field.manager')
      ->getFieldDefinitions('node', 'service_request')['field_category'];
    $report = $this->buildReportNode($this->publishedA, $this->jurA, (int) $modA->id());
    $handler = $this->container->get('plugin.manager.entity_reference_selection')
      ->getSelectionHandler($runtimeField, $report);

    $tree = $handler->getReferenceableEntities()['service_category'] ?? [];
    $this->assertArrayHasKey($this->publishedA->id(), $tree);
    $this->assertArrayNotHasKey($this->internalA->id(), $tree);
    $this->assertArrayNotHasKey($this->internalB->id(), $tree);
    $this->assertArrayNotHasKey($this->globalInternal->id(), $tree);

    $search = $handler->getReferenceableEntities('Internal')['service_category'] ?? [];
    $this->assertSame([], $search);

    $this->assertCategoryValid($this->buildReportNode($this->publishedA, $this->jurA, (int) $modA->id()), 'published category still allowed when field_jurisdiction missing');
    $this->assertCategoryRejected($this->buildReportNode($this->internalA, $this->jurA, (int) $modA->id()), 'internalA rejected when field_jurisdiction missing');
    $this->assertCategoryRejected($this->buildReportNode($this->globalInternal, $this->jurA, (int) $modA->id()), 'globalInternal rejected when field_jurisdiction missing');
  }

  /**
   * Options list, search, autocreate, other vocabularies, and config safety.
   */
  public function testOptionsTreeSearchNewEntitiesAndStoredConfig(): void {
    $storedField = FieldConfig::loadByName('node', 'service_request', 'field_category');
    $this->assertNotNull($storedField);
    $this->assertSame(
      'default:taxonomy_term',
      $storedField->getSetting('handler'),
      'Runtime field alter must clone FieldConfig and leave stored config untouched.',
    );

    $runtimeField = $this->container->get('entity_field.manager')
      ->getFieldDefinitions('node', 'service_request')['field_category'];
    $this->assertSame('service_request_category:taxonomy_term', $runtimeField->getSetting('handler'));

    $manager = $this->container->get('plugin.manager.entity_reference_selection');
    $modA = $this->createScopedUser('tree_mod_a', 'moderator', $this->jurA, 'jur-moderator');
    $reportA = $this->buildReportNode($this->publishedA, $this->jurA, (int) $modA->id());

    // Staff tree options and search include own internal terms, not foreign.
    $this->switchUser($modA);
    $handler = $manager->getSelectionHandler($runtimeField, $reportA);
    $treeOptions = $handler->getReferenceableEntities();
    $catOptions = $treeOptions['service_category'] ?? [];
    $this->assertArrayHasKey($this->publishedA->id(), $catOptions);
    $this->assertArrayHasKey($this->internalA->id(), $catOptions);
    $this->assertArrayHasKey($this->internalChildA->id(), $catOptions);
    $this->assertArrayHasKey($this->globalInternal->id(), $catOptions);
    $this->assertArrayNotHasKey($this->internalB->id(), $catOptions);
    $this->assertArrayNotHasKey($this->publishedChildUnderInternalB->id(), $catOptions);

    $searchOptions = $handler->getReferenceableEntities('Internal');
    $searchCats = $searchOptions['service_category'] ?? [];
    $this->assertArrayHasKey($this->internalA->id(), $searchCats);
    $this->assertArrayHasKey($this->internalChildA->id(), $searchCats);
    $this->assertArrayHasKey($this->globalInternal->id(), $searchCats);
    $this->assertArrayNotHasKey($this->internalB->id(), $searchCats);
    $this->assertSame(count($catOptions), $handler->countReferenceableEntities());
    $this->assertSame(count($searchCats), $handler->countReferenceableEntities('Internal'));
    $limited = $handler->getReferenceableEntities('Internal', 'CONTAINS', 2)['service_category'] ?? [];
    $this->assertCount(2, $limited);

    // Unrelated vocabulary terms stay rejected.
    $this->assertSame([], $handler->validateReferenceableEntities([$this->unpublishedTag->id()]));

    // Empty target_bundles fails closed for both tree options and validation.
    $emptyBundlesField = clone $runtimeField;
    $emptyBundlesField->setSetting('handler_settings', ['target_bundles' => []]);
    $emptyHandler = $manager->getSelectionHandler($emptyBundlesField, $reportA);
    $this->assertSame([], $emptyHandler->getReferenceableEntities());
    $this->assertSame([], $emptyHandler->validateReferenceableEntities([$this->internalA->id(), $this->publishedA->id()]));

    // Auto-create validation still rejects unsaved unpublished terms.
    $this->assertInstanceOf(SelectionWithAutocreateInterface::class, $handler);
    $unsavedUnpublished = Term::create(['vid' => 'service_category', 'name' => 'Draft', 'status' => 0]);
    $unsavedPublished = Term::create(['vid' => 'service_category', 'name' => 'Public', 'status' => 1]);
    $validatedNew = $handler->validateReferenceableNewEntities([$unsavedUnpublished, $unsavedPublished]);
    $this->assertCount(1, $validatedNew);
    $this->assertSame('Public', reset($validatedNew)->label());

    // Anonymous options tree hides all unpublished terms and their children.
    $this->switchUser(User::getAnonymousUser());
    $anonHandler = $manager->getSelectionHandler($runtimeField, $this->buildReportNode($this->publishedA, $this->jurA, 0));
    $anonCats = $anonHandler->getReferenceableEntities()['service_category'] ?? [];
    $this->assertArrayHasKey($this->publishedA->id(), $anonCats);
    $this->assertArrayNotHasKey($this->internalA->id(), $anonCats);
    $this->assertArrayNotHasKey($this->internalChildA->id(), $anonCats);
    $this->assertArrayNotHasKey($this->internalB->id(), $anonCats);
    $this->assertArrayNotHasKey($this->publishedChildUnderInternalB->id(), $anonCats);
    $this->assertArrayNotHasKey($this->globalInternal->id(), $anonCats);

    // Custom handlers configured on field_category stay preserved untouched.
    $customField = clone $storedField;
    $customField->setSetting('handler', 'custom_category:taxonomy_term');
    $fields = ['field_category' => $customField];
    markaspot_group_entity_bundle_field_info_alter(
      $fields,
      $this->container->get('entity_type.manager')->getDefinition('node'),
      'service_request',
    );
    $this->assertSame('custom_category:taxonomy_term', $fields['field_category']->getSetting('handler'));

    // Explicit selection of the handler in FieldConfig satisfies config schema.
    $storedField->setSetting('handler', 'service_request_category:taxonomy_term')->save();
    $this->assertSame(
      'service_request_category:taxonomy_term',
      FieldConfig::loadByName('node', 'service_request', 'field_category')->getSetting('handler'),
    );
  }

  /**
   * Asserts view, create, and edit behavior for staff in one jurisdiction.
   */
  private function assertStaffCategoryValidation(
    UserInterface $staff,
    Group $ownJur,
    TermInterface $ownPublished,
    TermInterface $ownInternal,
    TermInterface $foreignInternal,
    string $label,
  ): void {
    $this->switchUser($staff);

    $this->assertTrue($ownInternal->access('view', $staff), $label . ' can view own internal category.');
    $this->assertFalse($foreignInternal->access('view', $staff), $label . ' cannot view foreign internal category.');

    // Create with own internal category (with and without jurisdiction).
    $this->assertCategoryValid(
      $this->buildReportNode($ownInternal, $ownJur, (int) $staff->id()),
      $label . ' create with own internal category + jurisdiction',
    );
    $this->assertCategoryValid(
      $this->buildReportNode($ownInternal, NULL, (int) $staff->id()),
      $label . ' create with own internal category without jurisdiction',
    );

    // Create with foreign internal category fails regardless of jurisdiction.
    $this->assertCategoryRejected(
      $this->buildReportNode($foreignInternal, $ownJur, (int) $staff->id()),
      $label . ' create with foreign internal category + jurisdiction',
    );
    $this->assertCategoryRejected(
      $this->buildReportNode($foreignInternal, NULL, (int) $staff->id()),
      $label . ' create with foreign internal category without jurisdiction',
    );

    // Edit existing report: switch published -> own internal succeeds.
    $existing = $this->saveReportNode($ownPublished, $ownJur, (int) $staff->id());
    $existing->set('field_category', $ownInternal->id());
    $this->assertCategoryValid($existing, $label . ' edit switching to own internal category');

    // Edit existing report carrying own internal category succeeds.
    $existingWithInternal = $this->saveReportNode($ownInternal, $ownJur, (int) $staff->id());
    $existingWithInternal->setTitle('Updated title keeping internal category');
    $this->assertCategoryValid($existingWithInternal, $label . ' edit keeping own internal category');

    // Edit existing report: switch to foreign internal category fails.
    $existing->set('field_category', $foreignInternal->id());
    $this->assertCategoryRejected($existing, $label . ' edit switching to foreign internal category');
  }

  /**
   * Asserts field_category validation passes cleanly.
   */
  private function assertCategoryValid(Node $node, string $context): void {
    $violations = $node->get('field_category')->validate();
    $messages = [];
    foreach ($violations as $violation) {
      $messages[] = $violation->getPropertyPath() . ': ' . $violation->getMessage();
    }
    $this->assertCount(0, $violations, $context . ' unexpectedly failed validation: ' . implode('; ', $messages));
  }

  /**
   * Asserts field_category validation rejects the referenced term.
   */
  private function assertCategoryRejected(Node $node, string $context): void {
    $violations = $node->get('field_category')->validate();
    $this->assertGreaterThan(0, count($violations), $context . ' should have failed category validation.');
    $this->assertSame('0.target_id', $violations[0]->getPropertyPath(), $context . ' violation path mismatch.');
    $this->assertStringContainsString('cannot be referenced', (string) $violations[0]->getMessage(), $context);
  }

  /**
   * Builds an unsaved service_request node with zero or one jurisdiction.
   */
  private function buildReportNode(TermInterface $category, ?Group $jurisdiction, int $uid, string $langcode = 'en'): Node {
    return $this->buildReportNodeWithJurisdictions(
      $category,
      $jurisdiction !== NULL ? [$jurisdiction] : [],
      $uid,
      $langcode,
    );
  }

  /**
   * Builds an unsaved service_request node with arbitrary jurisdictions.
   *
   * @param \Drupal\taxonomy\TermInterface $category
   *   The category term to reference.
   * @param \Drupal\group\Entity\Group[] $jurisdictions
   *   Target jurisdiction groups.
   * @param int $uid
   *   Author user ID.
   * @param string $langcode
   *   Entity language code.
   */
  private function buildReportNodeWithJurisdictions(
    TermInterface $category,
    array $jurisdictions,
    int $uid,
    string $langcode = 'en',
  ): Node {
    $values = [
      'type' => 'service_request',
      'langcode' => $langcode,
      'title' => 'Synthetic report',
      'uid' => $uid,
      'status' => 1,
      'field_category' => ['target_id' => $category->id()],
    ];
    if ($jurisdictions !== []) {
      $values['field_jurisdiction'] = array_map(
        static fn(Group $group): array => ['target_id' => $group->id()],
        $jurisdictions,
      );
    }
    return Node::create($values);
  }

  /**
   * Saves a service_request node fixture directly.
   */
  private function saveReportNode(TermInterface $category, Group $jurisdiction, int $uid): Node {
    $node = $this->buildReportNode($category, $jurisdiction, $uid);
    $node->save();
    return $node;
  }

  /**
   * Switches the active account and resets per-user static/access caches.
   */
  private function switchUser(AccountInterface $account): void {
    $this->container->get('current_user')->setAccount($account);
    drupal_static_reset();
    $entityTypeManager = $this->container->get('entity_type.manager');
    $entityTypeManager->getAccessControlHandler('taxonomy_term')->resetCache();
    $entityTypeManager->getStorage('taxonomy_term')->resetCache();
    $this->container->get('markaspot_group.hierarchy_resolver')->resetCache();
    $this->container->get('markaspot_group.organisation_hierarchy_resolver')->resetCache();
  }

  /**
   * Selects the active negotiated interface and content language.
   */
  private function setInterfaceLanguage(string $langcode): void {
    $this->config('language.negotiation')->set('selected_langcode', $langcode)->save();
    $languageManager = $this->container->get('language_manager');
    $languageManager->reset();
    $this->assertSame($langcode, $languageManager->getCurrentLanguage(LanguageInterface::TYPE_INTERFACE)->getId());
    $this->assertSame($langcode, $languageManager->getCurrentLanguage(LanguageInterface::TYPE_CONTENT)->getId());
  }

  /**
   * Creates a user with an optional role and one jurisdiction membership.
   */
  private function createScopedUser(string $name, ?string $drupalRole, Group $group, string $groupRole): UserInterface {
    $user = $this->createUserWithRole($name, $drupalRole);
    $group->addMember($user, ['group_roles' => [$groupRole]]);
    drupal_static_reset();
    return $user;
  }

  /**
   * Creates a user with an optional Drupal role and no group memberships.
   */
  private function createUserWithRole(string $name, ?string $drupalRole): UserInterface {
    $values = ['name' => $name, 'status' => 1];
    if ($drupalRole !== NULL) {
      $values['roles'] = [$drupalRole];
    }
    $user = User::create($values);
    $user->save();
    return $user;
  }

  /**
   * Configures Drupal roles matching Mark-a-Spot without taxonomy admin.
   */
  private function setUpRoles(): void {
    $anonymous = Role::load(RoleInterface::ANONYMOUS_ID) ?? Role::create([
      'id' => RoleInterface::ANONYMOUS_ID,
      'label' => 'Anonymous',
    ]);
    $anonymous->grantPermission('access content')->save();

    $authenticated = Role::load(RoleInterface::AUTHENTICATED_ID) ?? Role::create([
      'id' => RoleInterface::AUTHENTICATED_ID,
      'label' => 'Authenticated',
    ]);
    $authenticated->grantPermission('access content')->save();

    Role::create([
      'id' => 'moderator',
      'label' => 'Moderator',
      'permissions' => ['access content', 'create service_request content'],
    ])->save();

    Role::create([
      'id' => 'editorial_board',
      'label' => 'Editorial board',
      'permissions' => [
        'access content',
        'create service_request content',
        'edit any service_request content',
        'create terms in service_category',
        'edit terms in service_category',
      ],
    ])->save();

    Role::create([
      'id' => 'tenant_admin',
      'label' => 'Tenant admin',
      'permissions' => [
        'access content',
        'create service_request content',
        'create terms in service_category',
        'edit terms in service_category',
      ],
    ])->save();

    Role::create([
      'id' => 'contractor',
      'label' => 'Contractor',
      'permissions' => ['access content'],
    ])->save();

    Role::create([
      'id' => 'api_user',
      'label' => 'API User',
      'permissions' => ['access content'],
    ])->save();

    Role::create([
      'id' => 'administrator',
      'label' => 'Administrator',
      'is_admin' => TRUE,
      'permissions' => ['access content', 'administer taxonomy'],
    ])->save();
  }

  /**
   * Sets up jur and org group types, hierarchy fields, and group roles.
   */
  private function setUpGroups(): void {
    FieldStorageConfig::create([
      'field_name' => 'field_all_groups_member',
      'entity_type' => 'user',
      'type' => 'boolean',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_all_groups_member',
      'entity_type' => 'user',
      'bundle' => 'user',
      'label' => 'All groups member',
    ])->save();

    $jurType = GroupType::create(['id' => 'jur', 'label' => 'Jurisdiction']);
    $jurType->save();
    $orgType = GroupType::create(['id' => 'org', 'label' => 'Organisation']);
    $orgType->save();

    $relStorage = $this->container->get('entity_type.manager')->getStorage('group_relationship_type');
    foreach (['group_membership', 'group_node:service_request'] as $pluginId) {
      foreach ([$jurType, $orgType] as $groupType) {
        $relType = $relStorage->createFromPlugin($groupType, $pluginId);
        if (!$relStorage->load($relType->id())) {
          $relType->save();
        }
      }
    }

    foreach (['jur-moderator', 'jur-editorial', 'jur-tenant_admin', 'jur-member', 'jur-org_member'] as $roleId) {
      GroupRole::create([
        'id' => $roleId,
        'label' => $roleId,
        'group_type' => 'jur',
        'scope' => 'individual',
      ])->save();
    }
    foreach (['org-member', 'org-moderator'] as $roleId) {
      GroupRole::create([
        'id' => $roleId,
        'label' => $roleId,
        'group_type' => 'org',
        'scope' => 'individual',
      ])->save();
    }

    FieldStorageConfig::create([
      'field_name' => 'field_jurisdiction',
      'entity_type' => 'group',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'group'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_jurisdiction',
      'entity_type' => 'group',
      'bundle' => 'org',
      'label' => 'Jurisdiction',
      'settings' => [
        'handler' => 'default:group',
        'handler_settings' => ['target_bundles' => ['jur' => 'jur']],
      ],
    ])->save();

    FieldStorageConfig::create([
      'field_name' => 'field_parent_jurisdiction',
      'entity_type' => 'group',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'group'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_parent_jurisdiction',
      'entity_type' => 'group',
      'bundle' => 'jur',
      'label' => 'Parent jurisdiction',
      'settings' => [
        'handler' => 'default:group',
        'handler_settings' => ['target_bundles' => ['jur' => 'jur']],
      ],
    ])->save();
  }

  /**
   * Sets up service_category, tags, and service_request fields.
   */
  private function setUpTaxonomyAndNodeFields(): void {
    Vocabulary::create(['vid' => 'service_category', 'name' => 'Service Category'])->save();
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();

    FieldStorageConfig::create([
      'field_name' => 'field_jurisdiction',
      'entity_type' => 'taxonomy_term',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'group'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_jurisdiction',
      'entity_type' => 'taxonomy_term',
      'bundle' => 'service_category',
      'label' => 'Jurisdiction',
      'settings' => [
        'handler' => 'default:group',
        'handler_settings' => ['target_bundles' => ['jur' => 'jur']],
      ],
    ])->save();

    FieldStorageConfig::create([
      'field_name' => 'field_service_code',
      'entity_type' => 'taxonomy_term',
      'type' => 'string',
    ])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_open311_mapping',
      'entity_type' => 'taxonomy_term',
      'type' => 'string',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_service_code',
      'entity_type' => 'taxonomy_term',
      'bundle' => 'service_category',
      'label' => 'Service code',
    ])->save();

    FieldStorageConfig::create([
      'field_name' => 'field_category',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'taxonomy_term'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_category',
      'entity_type' => 'node',
      'bundle' => 'service_request',
      'label' => 'Category',
      'required' => TRUE,
      'settings' => [
        'handler' => 'default:taxonomy_term',
        'handler_settings' => [
          'target_bundles' => ['service_category' => 'service_category'],
          'auto_create' => TRUE,
        ],
      ],
    ])->save();

    // Production service_request.field_jurisdiction uses unlimited cardinality.
    FieldStorageConfig::create([
      'field_name' => 'field_jurisdiction',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'cardinality' => FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED,
      'settings' => ['target_type' => 'group'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_jurisdiction',
      'entity_type' => 'node',
      'bundle' => 'service_request',
      'label' => 'Jurisdiction',
      'settings' => [
        'handler' => 'default:group',
        'handler_settings' => ['target_bundles' => ['jur' => 'jur']],
      ],
    ])->save();
  }

  /**
   * Creates jurisdiction, organisation, and category fixtures.
   */
  private function setUpFixtures(): void {
    $admin = $this->createUserWithRole('fixture_admin', 'administrator');
    $this->switchUser($admin);

    $this->jurA = Group::create(['type' => 'jur', 'label' => 'Jurisdiction A']);
    $this->jurA->save();

    $this->childA = Group::create([
      'type' => 'jur',
      'label' => 'Child Jurisdiction A1',
      'field_parent_jurisdiction' => ['target_id' => $this->jurA->id()],
    ]);
    $this->childA->save();

    $this->grandchildA = Group::create([
      'type' => 'jur',
      'label' => 'Grandchild Jurisdiction A1a',
      'field_parent_jurisdiction' => ['target_id' => $this->childA->id()],
    ]);
    $this->grandchildA->save();

    $this->childA2 = Group::create([
      'type' => 'jur',
      'label' => 'Child Jurisdiction A2',
      'field_parent_jurisdiction' => ['target_id' => $this->jurA->id()],
    ]);
    $this->childA2->save();

    $this->jurB = Group::create(['type' => 'jur', 'label' => 'Jurisdiction B']);
    $this->jurB->save();

    $this->orgA = Group::create([
      'type' => 'org',
      'label' => 'Organisation A',
      'field_jurisdiction' => ['target_id' => $this->jurA->id()],
    ]);
    $this->orgA->save();

    $this->orgB = Group::create([
      'type' => 'org',
      'label' => 'Organisation B',
      'field_jurisdiction' => ['target_id' => $this->jurB->id()],
    ]);
    $this->orgB->save();

    $this->publishedA = $this->createCategory('Public A', 'PUB-A', 1, $this->jurA);
    $this->internalA = $this->createCategory('Internal A', 'INT-A', 0, $this->jurA);
    $this->internalChildA = $this->createCategory('Internal Child A', 'INT-A-1', 0, $this->jurA, (int) $this->internalA->id());
    $this->publishedB = $this->createCategory('Public B', 'PUB-B', 1, $this->jurB);
    $this->internalB = $this->createCategory('Internal B', 'INT-B', 0, $this->jurB);
    $this->publishedChildUnderInternalB = $this->createCategory('Child Under Internal B', 'PUB-B-1', 1, $this->jurB, (int) $this->internalB->id());
    $this->globalInternal = $this->createCategory('Internal Global', 'INT-G', 0, NULL);

    $this->unpublishedTag = Term::create([
      'vid' => 'tags',
      'name' => 'Internal Tag',
      'status' => 0,
    ]);
    $this->unpublishedTag->save();
  }

  /**
   * Creates a service_category taxonomy term fixture.
   */
  private function createCategory(
    string $name,
    string $serviceCode,
    int $status,
    ?Group $jurisdiction,
    int $parentTid = 0,
  ): TermInterface {
    $values = [
      'vid' => 'service_category',
      'name' => $name,
      'status' => $status,
      'field_service_code' => $serviceCode,
    ];
    if ($jurisdiction !== NULL) {
      $values['field_jurisdiction'] = ['target_id' => $jurisdiction->id()];
    }
    if ($parentTid > 0) {
      $values['parent'] = ['target_id' => $parentTid];
    }
    $term = Term::create($values);
    $term->save();
    return $term;
  }

  /**
   * Builds a real GeoreportProcessorService using the kernel container.
   */
  private function createGeoreportProcessor(): GeoreportProcessorService {
    return new GeoreportProcessorService(
      $this->container->get('config.factory'),
      $this->container->get('current_user'),
      $this->container->get('datetime.time'),
      $this->container->get('request_stack'),
      $this->container->get('entity_type.manager'),
      $this->container->get('file_url_generator'),
      $this->container->get('module_handler'),
      $this->container->get('entity_field.manager'),
      $this->container->get('stream_wrapper_manager'),
      $this->container->get('token'),
      $this->container->get('language_manager'),
      $this->container->get('database'),
      $this->container->get('file_system'),
      $this->container->get('http_client'),
      $this->container->get('messenger'),
      $this->container->get('account_switcher'),
      new StatusClassifier(
        $this->container->get('config.factory'),
        $this->container->get('entity_type.manager'),
        $this->container->get('cache.default'),
      ),
      $this->container->get('markaspot_group.hierarchy_resolver'),
      $this->container->get('logger.factory')->get('markaspot_open311'),
    );
  }

  /**
   * Builds a GeoreportRequestIndexResource wired to the real processor.
   */
  private function createGeoreportRequestIndexResource(GeoreportProcessorService $processor): GeoreportRequestIndexResource {
    $flood = $this->createStub(FloodInterface::class);
    $flood->method('isAllowed')->willReturn(TRUE);

    return new GeoreportRequestIndexResource(
      [],
      'georeport_request_index',
      [],
      ['json'],
      $this->container->get('logger.factory')->get('markaspot_open311'),
      $this->container->get('current_user'),
      $this->container->get('config.factory'),
      $this->container->get('string_translation'),
      $this->container->get('datetime.time'),
      $this->container->get('request_stack'),
      $this->container->get('entity_type.manager'),
      $processor,
      $this->container->get('language_manager'),
      $this->createStub(SearchApiQueryService::class),
      $flood,
      $this->container->get('markaspot_group.hierarchy_resolver'),
      $this->createStub(WorkspaceVisibilityInterface::class),
      $this->createStub(JurisdictionScopeValidator::class),
      $this->createStub(BoundaryValidator::class),
    );
  }

}
