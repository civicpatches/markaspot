<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_passwordless\Kernel;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupRole;
use Drupal\group\Entity\GroupType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\markaspot_passwordless\Controller\PasswordlessAuthController;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies markaspot_areas auth permission filtering and explicit root IDs.
 */
#[PhpUnitGroup('markaspot_passwordless')]
#[RunTestsInSeparateProcesses]
final class PasswordlessAreasAuthKernelTest extends KernelTestBase {

  /**
   * The four narrow area permission keys shared by both auth paths.
   */
  private const AREAS_KEYS = [
    'view markaspot areas',
    'edit markaspot areas',
    'publish markaspot areas',
    'view markaspot areas decisions',
  ];

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'node',
    'file',
    'image',
    'media',
    'taxonomy',
    'options',
    'datetime',
    'language',
    'entity',
    'entity_reference_revisions',
    'paragraphs',
    'flexible_permissions',
    'group',
    'gnode',
    'field_permissions',
    'serialization',
    'jsonapi',
    'jsonapi_extras',
    'jsonapi_resources',
    'color_field',
    'geolocation',
    'markaspot_validation',
    'markaspot_group',
    'markaspot_nuxt',
    'markaspot_passwordless',
    'service_request',
  ];

  /**
   * Super-user account (uid 1).
   */
  private User $uidOne;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // Keep enabled profile modules discoverable for permission providers.
    $container->setParameter('install_profile', NULL);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    foreach (['user', 'node', 'group', 'group_relationship', 'group_config_wrapper'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('markaspot_passwordless', ['markaspot_passwordless_codes']);
    $this->installConfig(['system', 'user', 'field', 'group']);

    if (!FieldStorageConfig::loadByName('user', 'field_all_groups_member')) {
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
    }

    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    $this->uidOne = User::create([
      'uid' => 1,
      'name' => 'admin_root',
      'mail' => 'admin@example.test',
      'status' => 1,
    ]);
    $this->uidOne->save();

    GroupType::create(['id' => 'jur', 'label' => 'Jurisdiction', 'creator_membership' => FALSE])->save();
    GroupType::create(['id' => 'org', 'label' => 'Organisation', 'creator_membership' => FALSE])->save();
    $relStorage = $this->container->get('entity_type.manager')->getStorage('group_relationship_type');
    foreach (['jur', 'org'] as $gt) {
      if (!$relStorage->load($gt . '-group_membership')) {
        $relStorage->createFromPlugin(GroupType::load($gt), 'group_membership')->save();
      }
    }

    Role::create(['id' => 'global_sync_admin', 'label' => 'Global Sync Admin'])->save();
    GroupRole::create([
      'id' => 'jur-tenant_admin',
      'label' => 'Tenant Admin',
      'group_type' => 'jur',
      'scope' => 'individual',
    ])->save();
    GroupRole::create([
      'id' => 'jur-org_member',
      'label' => 'Organisation Member',
      'group_type' => 'jur',
      'scope' => 'individual',
    ])->save();
    GroupRole::create(['id' => 'jur-admin', 'label' => 'Admin', 'group_type' => 'jur', 'scope' => 'individual'])->save();
    GroupRole::create(['id' => 'jur-member', 'label' => 'Member', 'group_type' => 'jur', 'scope' => 'individual'])->save();
    GroupRole::create([
      'id' => 'jur-sync_admin',
      'label' => 'Synced Admin',
      'group_type' => 'jur',
      'scope' => 'insider',
      'global_role' => 'global_sync_admin',
      'admin' => TRUE,
    ])->save();
    GroupRole::create(['id' => 'org-admin', 'label' => 'Org Admin', 'group_type' => 'org', 'scope' => 'individual'])->save();

    if (!FieldStorageConfig::loadByName('group', 'field_parent_jurisdiction')) {
      FieldStorageConfig::create([
        'field_name' => 'field_parent_jurisdiction',
        'entity_type' => 'group',
        'type' => 'entity_reference',
        'settings' => ['target_type' => 'group'],
      ])->save();
    }
    if (!FieldConfig::loadByName('group', 'jur', 'field_parent_jurisdiction')) {
      FieldConfig::create([
        'field_name' => 'field_parent_jurisdiction',
        'entity_type' => 'group',
        'bundle' => 'jur',
        'label' => 'Parent jurisdiction',
      ])->save();
    }
    if (!FieldStorageConfig::loadByName('group', 'field_jurisdiction')) {
      FieldStorageConfig::create([
        'field_name' => 'field_jurisdiction',
        'entity_type' => 'group',
        'type' => 'entity_reference',
        'settings' => ['target_type' => 'group'],
      ])->save();
    }
    if (!FieldConfig::loadByName('group', 'org', 'field_jurisdiction')) {
      FieldConfig::create([
        'field_name' => 'field_jurisdiction',
        'entity_type' => 'group',
        'bundle' => 'org',
        'label' => 'Jurisdiction',
      ])->save();
    }
  }

  /**
   * Tests UID 1 does not receive areas keys when markaspot_areas is disabled.
   *
   * Uses a freshly created controller whose lazy ControllerBase::$moduleHandler
   * property is initially NULL.
   */
  public function testDisabledModuleFiltersAreasPermissionsForUidOne(): void {
    $controller = PasswordlessAuthController::create($this->container);
    $prop = new \ReflectionProperty(ControllerBase::class, 'moduleHandler');
    $this->assertNull($prop->getValue($controller));

    $buildPayload = new \ReflectionMethod($controller, 'buildAuthUserPayload');
    $controllerPayload = $buildPayload->invoke($controller, $this->uidOne, $this->uidOne);

    /** @var \Drupal\markaspot_passwordless\Service\OtpService $otp */
    $otp = $this->container->get('markaspot_passwordless.otp');
    $otpPerms = (new \ReflectionMethod($otp, 'getFrontendPermissions'))->invoke($otp, $this->uidOne);

    foreach (self::AREAS_KEYS as $key) {
      $this->assertNotContains($key, $controllerPayload['permissions']);
      $this->assertNotContains($key, $otpPerms);
    }
    $this->assertArrayNotHasKey('explicit_root_admin_group_ids', $controllerPayload);

    // Also verify OtpService::verifyCode() omits explicit_root_admin_group_ids.
    $code = '654321';
    $this->container->get('database')->insert('markaspot_passwordless_codes')->fields([
      'email' => 'admin@example.test',
      'code' => password_hash($code, PASSWORD_BCRYPT),
      'attempts' => 0,
      'created' => time(),
      'expires' => time() + 600,
      'verified' => 0,
      'jurisdiction_id' => 0,
    ])->execute();
    $verified = $otp->verifyCode('admin@example.test', $code, 0);
    $this->assertTrue($verified['success']);
    $this->assertArrayNotHasKey('explicit_root_admin_group_ids', $verified['user']);
  }

  /**
   * Tests parity of the 4 keys and explicit_root_admin_group_ids when enabled.
   */
  public function testEnabledModuleEmitsExplicitRootAdminsOnly(): void {
    $this->enableModules(['markaspot_areas']);

    Role::create([
      'id' => 'areas_partial',
      'label' => 'Areas Partial',
      'permissions' => ['view markaspot areas', 'view markaspot areas decisions'],
    ])->save();

    $staff = User::create([
      'name' => 'staff_user',
      'mail' => 'staff@example.test',
      'status' => 1,
      'roles' => ['global_sync_admin', 'areas_partial'],
    ]);
    $staff->save();

    $rootA = Group::create(['type' => 'jur', 'label' => 'Root A', 'status' => 1]);
    $rootA->save();
    $rootB = Group::create(['type' => 'jur', 'label' => 'Root B', 'status' => 1]);
    $rootB->save();
    $rootC = Group::create(['type' => 'jur', 'label' => 'Root C Synced', 'status' => 1]);
    $rootC->save();
    $rootD = Group::create(['type' => 'jur', 'label' => 'Root D Member', 'status' => 1]);
    $rootD->save();
    $childA = Group::create([
      'type' => 'jur',
      'label' => 'Child A',
      'status' => 1,
      'field_parent_jurisdiction' => $rootA->id(),
    ]);
    $childA->save();
    $broken = Group::create([
      'type' => 'jur',
      'label' => 'Broken Parent',
      'status' => 1,
      'field_parent_jurisdiction' => 999999,
    ]);
    $broken->save();
    $orgA = Group::create([
      'type' => 'org',
      'label' => 'Org A',
      'status' => 1,
      'field_jurisdiction' => $rootA->id(),
    ]);
    $orgA->save();

    // Explicit tenant_admin on rootA -> included.
    $rootA->addMember($staff, ['group_roles' => ['jur-tenant_admin']]);
    // Explicit admin on rootB -> included.
    $rootB->addMember($staff, ['group_roles' => ['jur-admin']]);
    // Membership on rootC without explicit admin role (synced insider only).
    $rootC->addMember($staff);
    // Plain member on rootD -> excluded.
    $rootD->addMember($staff, ['group_roles' => ['jur-member']]);
    // Explicit admin on childA -> excluded (not a root).
    $childA->addMember($staff, ['group_roles' => ['jur-tenant_admin']]);
    // Explicit admin on broken-parent jurisdiction -> excluded.
    $broken->addMember($staff, ['group_roles' => ['jur-tenant_admin']]);
    // Explicit admin on org -> excluded.
    $orgA->addMember($staff, ['group_roles' => ['org-admin']]);

    $expectedIds = [(int) $rootA->id(), (int) $rootB->id()];
    sort($expectedIds);

    $controller = PasswordlessAuthController::create($this->container);
    $controllerPayload = (new \ReflectionMethod($controller, 'buildAuthUserPayload'))->invoke($controller, $staff, $staff);

    /** @var \Drupal\markaspot_passwordless\Service\OtpService $otp */
    $otp = $this->container->get('markaspot_passwordless.otp');
    $code = '123456';
    $this->container->get('database')->insert('markaspot_passwordless_codes')->fields([
      'email' => 'staff@example.test',
      'code' => password_hash($code, PASSWORD_BCRYPT),
      'attempts' => 0,
      'created' => time(),
      'expires' => time() + 600,
      'verified' => 0,
      'jurisdiction_id' => 0,
    ])->execute();
    $verified = $otp->verifyCode('staff@example.test', $code, 0);
    $this->assertTrue($verified['success']);
    $otpPayload = $verified['user'];

    $this->assertSame($expectedIds, $controllerPayload['explicit_root_admin_group_ids']);
    $this->assertSame($expectedIds, $otpPayload['explicit_root_admin_group_ids']);

    $controllerAreaPerms = array_values(array_intersect(self::AREAS_KEYS, $controllerPayload['permissions']));
    $otpAreaPerms = array_values(array_intersect(self::AREAS_KEYS, $otpPayload['permissions']));
    $this->assertSame(['view markaspot areas', 'view markaspot areas decisions'], $controllerAreaPerms);
    $this->assertSame($controllerAreaPerms, $otpAreaPerms);

    // Ensure groups[].roles still exposes synchronized role on rootC unchanged.
    $rootCRoleIds = [];
    foreach ($controllerPayload['groups'] as $groupItem) {
      if ((int) $groupItem['id'] === (int) $rootC->id()) {
        $rootCRoleIds = array_column($groupItem['roles'], 'id');
      }
    }
    $this->assertContains('jur-sync_admin', $rootCRoleIds);
  }

}
