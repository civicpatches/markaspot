<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_group\Kernel;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Render\RenderContext;
use Drupal\Core\Session\AccountInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupMembership;
use Drupal\group\Entity\GroupRole;
use Drupal\group\Entity\GroupType;
use Drupal\jsonapi\Query\EntityCondition;
use Drupal\jsonapi\Query\EntityConditionGroup;
use Drupal\jsonapi\Query\Filter;
use Drupal\KernelTests\KernelTestBase;
use Drupal\markaspot_nuxt\JsonApi\ManagedContentQueryGuard;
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
 * Verifies unified unpublished category read access without markaspot_tenant_admin.
 */
#[PhpUnitGroup('markaspot_group')]
#[RunTestsInSeparateProcesses]
final class CategoryStaffReadAccessGroupOnlyKernelTest extends KernelTestBase {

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
    'serialization',
    'jsonapi',
    'entity',
    'flexible_permissions',
    'group',
    'gnode',
    'markaspot_group',
  ];

  /**
   * Disable uid 1 bypass so every role exercises real access checks.
   */
  protected bool $usesSuperUserAccessPolicy = FALSE;

  /**
   * Root jurisdiction A.
   */
  private Group $jurA;

  /**
   * Child jurisdiction below jurA.
   */
  private Group $childA;

  /**
   * Foreign root jurisdiction B.
   */
  private Group $jurB;

  /**
   * Organisation assigned to jurisdiction A (for contractor derived role).
   */
  private Group $orgA;

  /**
   * Published category in jurA.
   */
  private TermInterface $publishedA;

  /**
   * Unpublished category in jurA.
   */
  private TermInterface $unpublishedA;

  /**
   * Unpublished category in foreign jurB.
   */
  private TermInterface $unpublishedB;

  /**
   * Shared unpublished category with no jurisdiction.
   */
  private TermInterface $unpublishedShared;

  /**
   * Published category in foreign jurB (for query isolation cacheability test).
   */
  private TermInterface $publishedB;

  /**
   * Unpublished service_status in jurA (pre-existing tenant_admin-only boundary).
   */
  private TermInterface $unpublishedStatusA;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    foreach (['user', 'node', 'taxonomy_term', 'group', 'group_relationship', 'group_config_wrapper'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'field', 'filter', 'node', 'taxonomy', 'group']);

    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    User::create(['uid' => 1, 'name' => 'root', 'status' => 1])->save();

    foreach ([RoleInterface::ANONYMOUS_ID, RoleInterface::AUTHENTICATED_ID] as $roleId) {
      $role = Role::load($roleId) ?? Role::create(['id' => $roleId, 'label' => $roleId]);
      $role->grantPermission('access content')->save();
    }
    foreach (['moderator', 'editorial_board', 'tenant_admin', 'contractor'] as $roleId) {
      Role::create([
        'id' => $roleId,
        'label' => $roleId,
        'permissions' => ['access content'],
      ])->save();
    }
    Role::create([
      'id' => 'administrator',
      'label' => 'Administrator',
      'is_admin' => TRUE,
      'permissions' => ['administer taxonomy'],
    ])->save();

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
    foreach ([$jurType, $orgType] as $groupType) {
      $relType = $relStorage->createFromPlugin($groupType, 'group_membership');
      if (!$relStorage->load($relType->id())) {
        $relType->save();
      }
    }
    foreach (['jur-admin', 'jur-editorial', 'jur-moderator', 'jur-tenant_admin', 'jur-member', 'jur-org_member'] as $roleId) {
      GroupRole::create([
        'id' => $roleId,
        'label' => $roleId,
        'group_type' => 'jur',
        'scope' => 'individual',
      ])->save();
    }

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
    ])->save();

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
    ])->save();

    Vocabulary::create(['vid' => 'service_category', 'name' => 'Service Category'])->save();
    Vocabulary::create(['vid' => 'service_status', 'name' => 'Service Status'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_jurisdiction',
      'entity_type' => 'taxonomy_term',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'group'],
    ])->save();
    foreach (['service_category', 'service_status'] as $vocab) {
      FieldConfig::create([
        'field_name' => 'field_jurisdiction',
        'entity_type' => 'taxonomy_term',
        'bundle' => $vocab,
        'label' => 'Jurisdiction',
      ])->save();
    }

    $admin = $this->createAccount('setup_admin', ['administrator']);
    $this->switchUser($admin);

    $this->jurA = Group::create(['type' => 'jur', 'label' => 'Jurisdiction A', 'status' => 1]);
    $this->jurA->save();
    $this->childA = Group::create([
      'type' => 'jur',
      'label' => 'Child A',
      'status' => 1,
      'field_parent_jurisdiction' => ['target_id' => $this->jurA->id()],
    ]);
    $this->childA->save();
    $this->jurB = Group::create(['type' => 'jur', 'label' => 'Jurisdiction B', 'status' => 1]);
    $this->jurB->save();
    $this->orgA = Group::create([
      'type' => 'org',
      'label' => 'Organisation A',
      'status' => 1,
      'field_jurisdiction' => ['target_id' => $this->jurA->id()],
    ]);
    $this->orgA->save();

    $this->publishedA = Term::create([
      'vid' => 'service_category',
      'name' => 'Published A',
      'status' => 1,
      'field_jurisdiction' => ['target_id' => $this->jurA->id()],
    ]);
    $this->publishedA->save();
    $this->unpublishedA = Term::create([
      'vid' => 'service_category',
      'name' => 'Unpublished A',
      'status' => 0,
      'field_jurisdiction' => ['target_id' => $this->jurA->id()],
    ]);
    $this->unpublishedA->save();
    $this->unpublishedB = Term::create([
      'vid' => 'service_category',
      'name' => 'Unpublished B',
      'status' => 0,
      'field_jurisdiction' => ['target_id' => $this->jurB->id()],
    ]);
    $this->unpublishedB->save();
    $this->unpublishedShared = Term::create([
      'vid' => 'service_category',
      'name' => 'Unpublished Shared',
      'status' => 0,
    ]);
    $this->unpublishedShared->save();
    $this->publishedB = Term::create([
      'vid' => 'service_category',
      'name' => 'Published B',
      'status' => 1,
      'field_jurisdiction' => ['target_id' => $this->jurB->id()],
    ]);
    $this->publishedB->save();
    $this->unpublishedStatusA = Term::create([
      'vid' => 'service_status',
      'name' => 'Unpublished Status A',
      'status' => 0,
      'field_jurisdiction' => ['target_id' => $this->jurA->id()],
    ]);
    $this->unpublishedStatusA->save();
  }

  /**
   * Verifies entity view access and ManagedContentQueryGuard without tenant_admin.
   */
  public function testUnpublishedCategoryReadAccessMatrixWithoutTenantAdmin(): void {
    $this->assertFalse($this->container->get('module_handler')->moduleExists('markaspot_tenant_admin'));

    // Eligible root and child staff roles can view + query own/inherited
    // unpublished categories and shared ones, never foreign ones.
    $staffRoles = [
      'moderator' => 'jur-moderator',
      'editorial_board' => 'jur-editorial',
      'tenant_admin' => 'jur-tenant_admin',
    ];
    foreach ($staffRoles as $drupalRole => $groupRole) {
      foreach (['root' => $this->jurA, 'child' => $this->childA] as $scope => $group) {
        $staff = $this->createAccount($drupalRole . '_' . $scope, [$drupalRole]);
        $group->addMember($staff, ['group_roles' => [$groupRole]]);
        $this->switchUser($staff);

        $this->assertTrue($this->publishedA->access('view', $staff), "$drupalRole ($scope) views publishedA");
        $this->assertTrue($this->unpublishedA->access('view', $staff), "$drupalRole ($scope) views unpublishedA");
        $this->assertTrue($this->unpublishedShared->access('view', $staff), "$drupalRole ($scope) views shared unpublished");
        $this->assertFalse($this->unpublishedB->access('view', $staff), "$drupalRole ($scope) denied foreign unpublishedB");

        // Pre-existing service_status unpublished rule remains tenant_admin-only
        // on direct jurisdiction in group-only mode.
        $expectedStatusAccess = $drupalRole === 'tenant_admin' && $scope === 'root';
        $this->assertSame(
          $expectedStatusAccess,
          $this->unpublishedStatusA->access('view', $staff),
          "$drupalRole ($scope) unpublished service_status access must preserve pre-existing group-only rule.",
        );

        $visibleIds = $this->queryGuardedCategoryIds($staff);
        $this->assertContains((int) $this->publishedA->id(), $visibleIds);
        $this->assertContains((int) $this->unpublishedA->id(), $visibleIds);
        $this->assertContains((int) $this->unpublishedShared->id(), $visibleIds);
        $this->assertNotContains((int) $this->unpublishedB->id(), $visibleIds);
      }
    }

    // Foreign jurisdiction staff cannot view or query jurA unpublished terms.
    $foreignMod = $this->createAccount('foreign_mod', ['moderator']);
    $this->jurB->addMember($foreignMod, ['group_roles' => ['jur-moderator']]);
    $this->switchUser($foreignMod);
    $this->assertFalse($this->unpublishedA->access('view', $foreignMod));
    $this->assertTrue($this->unpublishedB->access('view', $foreignMod));
    $foreignIds = $this->queryGuardedCategoryIds($foreignMod);
    $this->assertNotContains((int) $this->unpublishedA->id(), $foreignIds);
    $this->assertContains((int) $this->unpublishedB->id(), $foreignIds);

    // Plain jur-member is denied unpublished terms.
    $plainMember = $this->createAccount('plain_member', []);
    $this->jurA->addMember($plainMember, ['group_roles' => ['jur-member']]);
    $this->switchUser($plainMember);
    $this->assertFalse($this->unpublishedA->access('view', $plainMember));
    $this->assertFalse($this->unpublishedShared->access('view', $plainMember));
    $this->assertSame([(int) $this->publishedA->id()], $this->queryGuardedCategoryIds($plainMember));

    // Contractor with org-derived jur-org_member is denied unpublished terms.
    $contractor = $this->createAccount('contractor_a', ['contractor']);
    $this->orgA->addMember($contractor);
    $derived = GroupMembership::loadSingle($this->jurA, $contractor);
    $this->assertNotFalse($derived);
    $this->assertSame(['jur-org_member'], array_keys($derived->getRoles(FALSE)));
    $this->switchUser($contractor);
    $this->assertFalse($this->unpublishedA->access('view', $contractor));
    $this->assertFalse($this->unpublishedShared->access('view', $contractor));
    $this->assertSame([(int) $this->publishedA->id()], $this->queryGuardedCategoryIds($contractor));

    // Drifted staff without memberships, citizen, and anonymous are all denied.
    foreach (['moderator', 'editorial_board', 'tenant_admin'] as $role) {
      $drifted = $this->createAccount('drifted_' . $role, [$role]);
      $this->switchUser($drifted);
      $this->assertFalse($this->unpublishedA->access('view', $drifted));
      $this->assertFalse($this->unpublishedShared->access('view', $drifted));
      $driftedIds = $this->queryGuardedCategoryIds($drifted);
      $this->assertNotContains((int) $this->unpublishedA->id(), $driftedIds);
      $this->assertNotContains((int) $this->unpublishedShared->id(), $driftedIds);
    }

    $citizen = $this->createAccount('citizen_plain', []);
    $this->switchUser($citizen);
    $this->assertFalse($this->unpublishedA->access('view', $citizen));
    $this->assertEqualsCanonicalizing(
      [(int) $this->publishedA->id(), (int) $this->publishedB->id()],
      $this->queryGuardedCategoryIds($citizen),
    );

    $anon = User::getAnonymousUser();
    $this->switchUser($anon);
    $this->assertFalse($this->unpublishedA->access('view', $anon));
    $this->assertEqualsCanonicalizing(
      [(int) $this->publishedA->id(), (int) $this->publishedB->id()],
      $this->queryGuardedCategoryIds($anon),
    );
  }

  /**
   * Same-permission moderators in different jurisdictions bubble distinct cache metadata.
   */
  public function testGroupOnlyQueryAlterBubblesCacheMetadataForSamePermissionModerators(): void {
    $modA = $this->createAccount('cache_mod_a', ['moderator']);
    $this->jurA->addMember($modA, ['group_roles' => ['jur-moderator']]);

    $modB = $this->createAccount('cache_mod_b', ['moderator']);
    $this->jurB->addMember($modB, ['group_roles' => ['jur-moderator']]);

    $renderer = $this->container->get('renderer');

    // Moderator A sees jurA terms and bubbles jurA membership cache metadata.
    $this->switchUser($modA);
    $contextA = new RenderContext();
    $idsA = $renderer->executeInRenderContext($contextA, fn(): array => $this->queryGuardedCategoryIds($modA));
    $metaA = $contextA->pop();
    $this->assertContains((int) $this->publishedA->id(), $idsA);
    $this->assertContains((int) $this->unpublishedA->id(), $idsA);
    $this->assertNotContains((int) $this->publishedB->id(), $idsA);
    $this->assertNotContains((int) $this->unpublishedB->id(), $idsA);
    $this->assertContains('user', $metaA->getCacheContexts());
    $this->assertContains('user.roles', $metaA->getCacheContexts());
    $this->assertContains('user.group_permissions', $metaA->getCacheContexts());
    $this->assertContains('user.is_group_member:' . $this->jurA->id(), $metaA->getCacheContexts());
    $this->assertContains('group:' . $this->jurA->id(), $metaA->getCacheTags());
    $this->assertContains('group_list', $metaA->getCacheTags());
    $this->assertContains('group_relationship_list:plugin:group_membership:entity:' . $modA->id(), $metaA->getCacheTags());
    $this->assertContains('group_relationship_list:plugin:group_membership:group:' . $this->jurA->id(), $metaA->getCacheTags());

    // Moderator B (identical Drupal permissions, different membership) sees jurB.
    $this->switchUser($modB);
    $contextB = new RenderContext();
    $idsB = $renderer->executeInRenderContext($contextB, fn(): array => $this->queryGuardedCategoryIds($modB));
    $metaB = $contextB->pop();
    $this->assertContains((int) $this->publishedB->id(), $idsB);
    $this->assertContains((int) $this->unpublishedB->id(), $idsB);
    $this->assertNotContains((int) $this->publishedA->id(), $idsB);
    $this->assertNotContains((int) $this->unpublishedA->id(), $idsB);
    $this->assertContains('user.is_group_member:' . $this->jurB->id(), $metaB->getCacheContexts());
    $this->assertContains('group:' . $this->jurB->id(), $metaB->getCacheTags());
    $this->assertContains('group_relationship_list:plugin:group_membership:entity:' . $modB->id(), $metaB->getCacheTags());

    // Anonymous queries must not bubble user context into shared public caches.
    $anon = User::getAnonymousUser();
    $this->switchUser($anon);
    $contextAnon = new RenderContext();
    $renderer->executeInRenderContext($contextAnon, fn(): array => $this->queryGuardedCategoryIds($anon));
    $this->assertTrue($contextAnon->isEmpty(), 'Anonymous taxonomy queries must not bubble user cache contexts.');
  }

  /**
   * Executes a guarded JSON:API-style taxonomy collection query for $account.
   *
   * @return int[]
   *   Term IDs returned by the guarded query and passing entity view access.
   */
  private function queryGuardedCategoryIds(AccountInterface $account): array {
    $etm = $this->container->get('entity_type.manager');
    $storage = $etm->getStorage('taxonomy_term');
    $query = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('vid', 'service_category');
    $cacheability = new CacheableMetadata();
    ManagedContentQueryGuard::setFieldManager($this->container->get('entity_field.manager'));
    ManagedContentQueryGuard::setModuleHandler($this->container->get('module_handler'));
    // The guard's subset only applies to a filter with a condition. Requests
    // without one pass no filter at all, never an empty group.
    ManagedContentQueryGuard::applyAccessControls(
      new Filter(new EntityConditionGroup('AND', [new EntityCondition('vid', 'service_category')])),
      $query,
      $cacheability,
    );

    $ids = array_values(array_map('intval', $query->execute()));
    $visible = [];
    foreach ($storage->loadMultiple($ids) as $term) {
      if ($term->access('view', $account)) {
        $visible[] = (int) $term->id();
      }
    }
    sort($visible, SORT_NUMERIC);
    return $visible;
  }

  /**
   * Creates an active user with given Drupal roles.
   *
   * @param string $name
   *   Account name.
   * @param string[] $roles
   *   Drupal role IDs.
   */
  private function createAccount(string $name, array $roles): UserInterface {
    $user = User::create([
      'name' => $name,
      'status' => 1,
      'roles' => $roles,
    ]);
    $user->save();
    return $user;
  }

  /**
   * Switches active user and clears entity/access caches.
   */
  private function switchUser(AccountInterface $account): void {
    $this->container->get('current_user')->setAccount($account);
    drupal_static_reset();
    $this->container->get('entity_type.manager')->getAccessControlHandler('taxonomy_term')->resetCache();
    $this->container->get('entity_type.manager')->getStorage('taxonomy_term')->resetCache();
  }

}
