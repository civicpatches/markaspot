<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_nuxt\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupRole;
use Drupal\group\Entity\GroupType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\markaspot_nuxt\Controller\DashboardCategoryScopeController;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\RoleInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Kernel tests for authenticated child-jurisdiction management category scope.
 */
#[PhpUnitGroup('markaspot_nuxt')]
#[RunTestsInSeparateProcesses]
final class DashboardCategoryScopeKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'filter',
    'options',
    'text',
    'node',
    'taxonomy',
    'language',
    'entity',
    'flexible_permissions',
    'group',
    'gnode',
    'markaspot_group',
    'markaspot_nuxt',
  ];

  /**
   * Disable uid 1 bypass so every role exercises real access checks.
   */
  protected bool $usesSuperUserAccessPolicy = FALSE;

  /**
   * Root jurisdiction A.
   */
  private Group $rootJur;

  /**
   * Child jurisdiction with explicit category allow-list.
   */
  private Group $restrictedChild;

  /**
   * Child jurisdiction inheriting all root categories (no allow-list).
   */
  private Group $unrestrictedChild;

  /**
   * Foreign root jurisdiction B.
   */
  private Group $foreignJur;

  /**
   * Organisation under rootJur (for contractor derived role).
   */
  private Group $orgA;

  /**
   * Category terms in rootJur.
   *
   * @var array<string, \Drupal\taxonomy\Entity\Term>
   */
  private array $categories = [];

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
      Role::create(['id' => $roleId, 'label' => $roleId, 'permissions' => ['access content']])->save();
    }
    Role::create([
      'id' => 'administrator',
      'label' => 'Administrator',
      'is_admin' => TRUE,
      'permissions' => ['administer taxonomy'],
    ])->save();

    if (!FieldStorageConfig::loadByName('user', 'field_all_groups_member')) {
      FieldStorageConfig::create([
        'field_name' => 'field_all_groups_member',
        'entity_type' => 'user',
        'type' => 'boolean',
      ])->save();
    }
    if (!FieldConfig::loadByName('user', 'user', 'field_all_groups_member')) {
      FieldConfig::create([
        'field_name' => 'field_all_groups_member',
        'entity_type' => 'user',
        'bundle' => 'user',
        'label' => 'All groups member',
      ])->save();
    }

    $jurType = GroupType::load('jur') ?? GroupType::create(['id' => 'jur', 'label' => 'Jurisdiction']);
    if ($jurType->isNew()) {
      $jurType->save();
    }
    $orgType = GroupType::load('org') ?? GroupType::create(['id' => 'org', 'label' => 'Organisation']);
    if ($orgType->isNew()) {
      $orgType->save();
    }
    $relStorage = $this->container->get('entity_type.manager')->getStorage('group_relationship_type');
    foreach ([$jurType, $orgType] as $groupType) {
      $relType = $relStorage->createFromPlugin($groupType, 'group_membership');
      if (!$relStorage->load($relType->id())) {
        $relType->save();
      }
    }
    foreach (['jur-admin', 'jur-editorial', 'jur-moderator', 'jur-tenant_admin', 'jur-member', 'jur-org_member'] as $roleId) {
      if (!GroupRole::load($roleId)) {
        GroupRole::create([
          'id' => $roleId,
          'label' => $roleId,
          'group_type' => 'jur',
          'scope' => 'individual',
        ])->save();
      }
    }

    $this->createFields();

    $admin = $this->createAccount('setup_admin', ['administrator']);
    $this->switchUser($admin);

    $this->rootJur = Group::create([
      'type' => 'jur',
      'label' => 'Root City',
      'status' => 1,
      'field_slug' => 'root-city',
    ]);
    $this->rootJur->save();

    $this->foreignJur = Group::create([
      'type' => 'jur',
      'label' => 'Other City',
      'status' => 1,
      'field_slug' => 'other-city',
    ]);
    $this->foreignJur->save();

    $this->orgA = Group::create([
      'type' => 'org',
      'label' => 'Contractor Org',
      'status' => 1,
      'field_jurisdiction' => ['target_id' => $this->rootJur->id()],
    ]);
    $this->orgA->save();

    $this->categories['parent_pub'] = $this->createCategory('Parent Pub', 1, $this->rootJur);
    $this->categories['child_pub_allowed'] = $this->createCategory('Child Pub Allowed', 1, $this->rootJur, (int) $this->categories['parent_pub']->id());
    $this->categories['parent_unpub'] = $this->createCategory('Parent Unpub', 0, $this->rootJur);
    $this->categories['child_unpub_allowed'] = $this->createCategory('Child Unpub Allowed', 0, $this->rootJur, (int) $this->categories['parent_unpub']->id());
    $this->categories['pub_excluded'] = $this->createCategory('Pub Excluded', 1, $this->rootJur);
    $this->categories['unpub_excluded'] = $this->createCategory('Unpub Excluded', 0, $this->rootJur);

    $this->restrictedChild = Group::create([
      'type' => 'jur',
      'label' => 'Restricted District',
      'status' => 1,
      'field_slug' => 'restricted-district',
      'field_parent_jurisdiction' => ['target_id' => $this->rootJur->id()],
      'field_service_categories' => [
        ['target_id' => $this->categories['child_pub_allowed']->id()],
        ['target_id' => $this->categories['child_unpub_allowed']->id()],
      ],
    ]);
    $this->restrictedChild->save();

    $this->unrestrictedChild = Group::create([
      'type' => 'jur',
      'label' => 'Unrestricted District',
      'status' => 1,
      'field_slug' => 'unrestricted-district',
      'field_parent_jurisdiction' => ['target_id' => $this->rootJur->id()],
    ]);
    $this->unrestrictedChild->save();
  }

  /**
   * Verifies child-jurisdiction management allow-list and role access rules.
   */
  public function testChildJurisdictionCategoryScopeAndAccessControl(): void {
    // Moderator in restrictedChild sees allowed published + unpublished + parents.
    $childMod = $this->createAccount('child_mod', ['moderator']);
    $this->restrictedChild->addMember($childMod, ['group_roles' => ['jur-moderator']]);
    $this->switchUser($childMod);

    $controller = $this->createController($childMod);
    $this->assertTrue($controller->accessCheck($childMod, 'restricted-district')->isAllowed());
    $this->assertTrue($controller->accessCheck($childMod, (string) $this->restrictedChild->id())->isAllowed());
    $this->assertTrue($controller->accessCheck($childMod, (string) $this->rootJur->id())->isForbidden());
    $this->assertTrue($controller->accessCheck($childMod, (string) $this->unrestrictedChild->id())->isForbidden());
    $this->assertTrue($controller->accessCheck($childMod, (string) $this->foreignJur->id())->isForbidden());
    $this->assertTrue($controller->accessCheck($childMod, 'does-not-exist')->isForbidden());

    $response = $controller->getScope('restricted-district');
    $this->assertSame(200, $response->getStatusCode());
    $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
    $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

    $expectedAllowed = [
      (int) $this->categories['parent_pub']->id(),
      (int) $this->categories['child_pub_allowed']->id(),
      (int) $this->categories['parent_unpub']->id(),
      (int) $this->categories['child_unpub_allowed']->id(),
    ];
    sort($expectedAllowed, SORT_NUMERIC);

    $payload = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame([
      'jurisdiction_id' => (int) $this->restrictedChild->id(),
      'taxonomy_jurisdiction_id' => (int) $this->rootJur->id(),
      'restricted' => TRUE,
      'allowed_tids' => $expectedAllowed,
    ], $payload);
    $this->assertNotContains((int) $this->categories['pub_excluded']->id(), $payload['allowed_tids']);
    $this->assertNotContains((int) $this->categories['unpub_excluded']->id(), $payload['allowed_tids']);

    // Root editorial_board staff covers root, restrictedChild, and unrestrictedChild.
    $rootEditorial = $this->createAccount('root_editorial', ['editorial_board']);
    $this->rootJur->addMember($rootEditorial, ['group_roles' => ['jur-editorial']]);
    $this->switchUser($rootEditorial);
    $editorialController = $this->createController($rootEditorial);
    $this->assertTrue($editorialController->accessCheck($rootEditorial, (string) $this->rootJur->id())->isAllowed());
    $this->assertTrue($editorialController->accessCheck($rootEditorial, (string) $this->restrictedChild->id())->isAllowed());
    $this->assertTrue($editorialController->accessCheck($rootEditorial, (string) $this->unrestrictedChild->id())->isAllowed());
    $this->assertTrue($editorialController->accessCheck($rootEditorial, (string) $this->foreignJur->id())->isForbidden());

    $unrestrictedPayload = json_decode(
      (string) $editorialController->getScope('unrestricted-district')->getContent(),
      TRUE,
      512,
      JSON_THROW_ON_ERROR,
    );
    $this->assertSame([
      'jurisdiction_id' => (int) $this->unrestrictedChild->id(),
      'taxonomy_jurisdiction_id' => (int) $this->rootJur->id(),
      'restricted' => FALSE,
      'allowed_tids' => NULL,
    ], $unrestrictedPayload);

    // Tenant admin in rootJur also gets full child scope.
    $tenantAdmin = $this->createAccount('root_ta', ['tenant_admin']);
    $this->rootJur->addMember($tenantAdmin, ['group_roles' => ['jur-tenant_admin']]);
    $this->switchUser($tenantAdmin);
    $taController = $this->createController($tenantAdmin);
    $this->assertTrue($taController->accessCheck($tenantAdmin, 'restricted-district')->isAllowed());

    // Anonymous, citizen, plain jur-member, contractor, drifted staff, foreign
    // staff are all strictly forbidden.
    $anon = User::getAnonymousUser();
    $this->switchUser($anon);
    $this->assertTrue($this->createController($anon)->accessCheck($anon, 'restricted-district')->isForbidden());

    $citizen = $this->createAccount('citizen', []);
    $this->switchUser($citizen);
    $this->assertTrue($this->createController($citizen)->accessCheck($citizen, 'restricted-district')->isForbidden());

    $plainMember = $this->createAccount('plain_jur_member', []);
    $this->restrictedChild->addMember($plainMember, ['group_roles' => ['jur-member']]);
    $this->switchUser($plainMember);
    $this->assertTrue($this->createController($plainMember)->accessCheck($plainMember, 'restricted-district')->isForbidden());

    $contractor = $this->createAccount('contractor_u', ['contractor']);
    $this->orgA->addMember($contractor);
    $this->switchUser($contractor);
    $this->assertTrue($this->createController($contractor)->accessCheck($contractor, 'restricted-district')->isForbidden());
    $this->assertTrue($this->createController($contractor)->accessCheck($contractor, 'root-city')->isForbidden());

    $driftedMod = $this->createAccount('drifted_mod', ['moderator']);
    $this->switchUser($driftedMod);
    $this->assertTrue($this->createController($driftedMod)->accessCheck($driftedMod, 'restricted-district')->isForbidden());

    $foreignMod = $this->createAccount('foreign_mod', ['moderator']);
    $this->foreignJur->addMember($foreignMod, ['group_roles' => ['jur-moderator']]);
    $this->switchUser($foreignMod);
    $this->assertTrue($this->createController($foreignMod)->accessCheck($foreignMod, 'restricted-district')->isForbidden());

    // Corrupt hierarchy fails closed even for administrators.
    $brokenChild = Group::create([
      'type' => 'jur',
      'label' => 'Broken Child',
      'status' => 1,
      'field_slug' => 'broken-child',
      'field_parent_jurisdiction' => ['target_id' => $this->orgA->id()],
    ]);
    $brokenChild->save();
    $admin = $this->createAccount('site_admin', ['administrator']);
    $this->switchUser($admin);
    $adminController = $this->createController($admin);
    $this->assertTrue($adminController->accessCheck($admin, 'broken-child')->isForbidden());
    $this->assertSame(403, $adminController->getScope('broken-child')->getStatusCode());
  }

  /**
   * Routed HTTP 200, 403, and HEAD responses carry private, no-store headers.
   */
  public function testRoutedHttp200And403AndHeadEnforcePrivateNoStore(): void {
    $unpublishedChild = Group::create([
      'type' => 'jur',
      'label' => 'Unpublished District',
      'status' => 0,
      'field_slug' => 'unpublished-district',
      'field_parent_jurisdiction' => ['target_id' => $this->rootJur->id()],
    ]);
    $unpublishedChild->save();

    $childMod = $this->createAccount('http_child_mod', ['moderator']);
    $this->restrictedChild->addMember($childMod, ['group_roles' => ['jur-moderator']]);
    $this->switchUser($childMod);

    // 1. Authorized GET -> 200 with private, no-store and expected payload.
    $okResponse = $this->dispatchHttpRequest('GET', '/api/dashboard/category-scope/restricted-district');
    $this->assertSame(200, $okResponse->getStatusCode());
    $this->assertPrivateNoStore($okResponse);
    $okPayload = json_decode((string) $okResponse->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertTrue($okPayload['restricted']);
    $this->assertSame((int) $this->restrictedChild->id(), $okPayload['jurisdiction_id']);
    $this->assertSame((int) $this->rootJur->id(), $okPayload['taxonomy_jurisdiction_id']);

    // 2. Authorized HEAD -> 200 with private, no-store and empty body.
    $headResponse = $this->dispatchHttpRequest('HEAD', '/api/dashboard/category-scope/restricted-district');
    $this->assertSame(200, $headResponse->getStatusCode());
    $this->assertPrivateNoStore($headResponse);
    $this->assertSame('', $headResponse->getContent());

    // 3. Unknown jurisdiction -> 403 with private, no-store (never 404).
    $unknownResponse = $this->dispatchHttpRequest('GET', '/api/dashboard/category-scope/does-not-exist');
    $this->assertSame(403, $unknownResponse->getStatusCode());
    $this->assertPrivateNoStore($unknownResponse);

    // 4. Unpublished jurisdiction -> 403 with private, no-store.
    $unpubResponse = $this->dispatchHttpRequest('GET', '/api/dashboard/category-scope/unpublished-district');
    $this->assertSame(403, $unpubResponse->getStatusCode());
    $this->assertPrivateNoStore($unpubResponse);

    // 5. Foreign jurisdiction -> 403 with private, no-store.
    $foreignResponse = $this->dispatchHttpRequest('GET', '/api/dashboard/category-scope/other-city');
    $this->assertSame(403, $foreignResponse->getStatusCode());
    $this->assertPrivateNoStore($foreignResponse);

    // 6. Disallowed method (POST) -> 405 with private, no-store.
    $postResponse = $this->dispatchHttpRequest('POST', '/api/dashboard/category-scope/restricted-district');
    $this->assertSame(405, $postResponse->getStatusCode());
    $this->assertPrivateNoStore($postResponse);

    // 7. Anonymous -> 403 with private, no-store.
    $anon = User::getAnonymousUser();
    $this->switchUser($anon);
    $anonResponse = $this->dispatchHttpRequest('GET', '/api/dashboard/category-scope/restricted-district');
    $this->assertSame(403, $anonResponse->getStatusCode());
    $this->assertPrivateNoStore($anonResponse);
  }

  /**
   * Dispatches a routed HTTP request through Drupal's kernel.
   */
  private function dispatchHttpRequest(string $method, string $path): Response {
    $request = Request::create($path, $method, [], [], [], [
      'HTTP_ACCEPT' => 'application/json',
    ]);
    $response = $this->container->get('http_kernel')->handle($request);
    $response->prepare($request);
    return $response;
  }

  /**
   * Asserts that a response enforces private, non-cacheable headers and Vary.
   */
  private function assertPrivateNoStore(Response $response): void {
    $cacheControl = strtolower((string) $response->headers->get('Cache-Control'));
    $this->assertStringContainsString('private', $cacheControl);
    $this->assertStringContainsString('no-store', $cacheControl);
    $this->assertStringNotContainsString('public', $cacheControl);
    $this->assertSame('no-cache', strtolower((string) $response->headers->get('Pragma')));
    $vary = array_map('strtolower', $response->getVary());
    $this->assertContains('cookie', $vary);
  }

  /**
   * Instantiates DashboardCategoryScopeController with real kernel services.
   */
  private function createController(AccountInterface $account): DashboardCategoryScopeController {
    return new DashboardCategoryScopeController(
      $this->container->get('entity_type.manager'),
      $this->container->get('markaspot_group.organisation_hierarchy_resolver'),
      $this->container->get('config.factory'),
      $account,
      $this->container->get('entity_field.manager'),
    );
  }

  /**
   * Creates fields for groups and service_category terms.
   */
  private function createFields(): void {
    $storages = [
      [
        'field_name' => 'field_slug',
        'entity_type' => 'group',
        'type' => 'string',
      ],
      [
        'field_name' => 'field_parent_jurisdiction',
        'entity_type' => 'group',
        'type' => 'entity_reference',
        'settings' => ['target_type' => 'group'],
      ],
      [
        'field_name' => 'field_service_categories',
        'entity_type' => 'group',
        'type' => 'entity_reference',
        'cardinality' => -1,
        'settings' => ['target_type' => 'taxonomy_term'],
      ],
      [
        'field_name' => 'field_jurisdiction',
        'entity_type' => 'group',
        'type' => 'entity_reference',
        'settings' => ['target_type' => 'group'],
      ],
      [
        'field_name' => 'field_jurisdiction',
        'entity_type' => 'taxonomy_term',
        'type' => 'entity_reference',
        'settings' => ['target_type' => 'group'],
      ],
    ];
    foreach ($storages as $storageDef) {
      if (!FieldStorageConfig::loadByName($storageDef['entity_type'], $storageDef['field_name'])) {
        FieldStorageConfig::create($storageDef)->save();
      }
    }

    if (!Vocabulary::load('service_category')) {
      Vocabulary::create(['vid' => 'service_category', 'name' => 'Service Category'])->save();
    }

    $fields = [
      [
        'field_name' => 'field_slug',
        'entity_type' => 'group',
        'bundle' => 'jur',
        'label' => 'Slug',
      ],
      [
        'field_name' => 'field_parent_jurisdiction',
        'entity_type' => 'group',
        'bundle' => 'jur',
        'label' => 'Parent jurisdiction',
      ],
      [
        'field_name' => 'field_service_categories',
        'entity_type' => 'group',
        'bundle' => 'jur',
        'label' => 'Service categories',
      ],
      [
        'field_name' => 'field_jurisdiction',
        'entity_type' => 'group',
        'bundle' => 'org',
        'label' => 'Jurisdiction',
      ],
      [
        'field_name' => 'field_jurisdiction',
        'entity_type' => 'taxonomy_term',
        'bundle' => 'service_category',
        'label' => 'Jurisdiction',
      ],
    ];
    foreach ($fields as $fieldDef) {
      if (!FieldConfig::loadByName($fieldDef['entity_type'], $fieldDef['bundle'], $fieldDef['field_name'])) {
        FieldConfig::create($fieldDef)->save();
      }
    }
  }

  /**
   * Creates a service_category term in a jurisdiction.
   */
  private function createCategory(string $name, int $status, Group $jur, int $parentTid = 0): Term {
    $term = Term::create([
      'vid' => 'service_category',
      'name' => $name,
      'status' => $status,
      'parent' => [$parentTid],
      'field_jurisdiction' => ['target_id' => $jur->id()],
    ]);
    $term->save();
    return $term;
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
    $this->container->get('markaspot_group.organisation_hierarchy_resolver')->resetCache();
  }

}
