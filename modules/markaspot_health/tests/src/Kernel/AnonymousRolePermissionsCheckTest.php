<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_health\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\group\Entity\GroupRole;
use Drupal\group\Entity\GroupType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\markaspot_health\HealthCheckResult;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\Role;
use org\bovigo\vfs\vfsStream;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the stored anonymous role permission check.
 *
 * @group markaspot_health
 */
#[RunTestsInSeparateProcesses]
final class AnonymousRolePermissionsCheckTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'node', 'text', 'filter',
    'entity', 'flexible_permissions', 'group', 'gnode', 'markaspot_health',
  ];

  /**
   * The role configuration baselines relative to the profile root.
   */
  private const BASELINES = [
    'user.role.anonymous' => 'config/optional/user.role.anonymous.yml',
    'group.role.jur-anonymous' => 'modules/markaspot_group/config/install/group.role.jur-anonymous.yml',
    'group.role.org-anonymous' => 'modules/markaspot_group/config/install/group.role.org-anonymous.yml',
  ];

  /**
   * The group permission for reading unpublished reports.
   */
  private const DRAFT_PERMISSION = 'view unpublished group_node:service_request entity';

  /**
   * The contents of the shipped baseline files.
   *
   * @var array<string, string>
   */
  private array $baselineFiles = [];

  /**
   * Permissions expected on the loaded role entities before a run.
   *
   * @var array<string, string[]>
   */
  private array $expectedPermissions = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user', 'node', 'group']);
    $this->setInstallProfile('markaspot');

    NodeType::create(['type' => 'service_request', 'name' => 'Service request'])->save();
    $relationshipTypes = $this->container->get('entity_type.manager')->getStorage('group_relationship_type');
    foreach (['jur' => 'Jurisdiction', 'org' => 'Organisation'] as $id => $label) {
      $type = GroupType::create(['id' => $id, 'label' => $label]);
      $type->save();
      $relationship = $relationshipTypes->createFromPlugin($type, 'group_node:service_request');
      $relationship->save();
    }

    $profileRoot = dirname(__DIR__, 5);
    foreach (self::BASELINES as $name => $path) {
      $contents = file_get_contents($profileRoot . '/' . $path);
      $this->assertIsString($contents);
      $this->baselineFiles[$path] = $contents;
      $data = Yaml::decode($contents);
      $this->config($name)->setData($data)->save();
      $this->setRolePermissions($name, $data['permissions']);
    }
  }

  /**
   * The default baselines pass and the result includes the loaded counts.
   */
  public function testProfileBaselinesPass(): void {
    $result = $this->runCheck();

    $this->assertTrue($result->passed);
    $this->assertSame('anonymous-role-permissions', $result->id());
    $this->assertSame('warning', $result->severity);
    $this->assertSame('Anonymous visitors hold only expected permissions (role: 30; group roles: jur-anonymous 2, org-anonymous 1).', $result->message);
    $this->assertSame('/admin/people/permissions/anonymous', $result->fixUrl);
  }

  /**
   * A reviewed addition to the Drupal role passes.
   */
  public function testReviewedRolePermissionPasses(): void {
    $this->addPermission('user.role.anonymous', 'submit flags');

    $result = $this->runCheck();
    $this->assertTrue($result->passed, $result->message);
    $this->assertStringContainsString('role: 31', $result->message);
  }

  /**
   * An unknown permission in stored config is still reported.
   */
  public function testUnknownPermissionIsReported(): void {
    $this->addPermission('user.role.anonymous', 'unregistered permission');

    $result = $this->runCheck();
    $this->assertFalse($result->passed);
    $this->assertStringContainsString('Role anonymous: "unregistered permission" (module: unknown)', $result->message);
    $this->assertSame([
      'role' => 'Role anonymous',
      'permission' => 'unregistered permission',
      'module' => 'unknown',
      'restrict_access' => FALSE,
    ], $result->details[0]);
  }

  /**
   * A defined restricted permission names the module and restriction.
   */
  public function testRestrictedPermissionIsReported(): void {
    $this->addPermission('user.role.anonymous', 'view health checks');

    $result = $this->runCheck();
    $this->assertFalse($result->passed);
    $this->assertStringContainsString('Role anonymous: "view health checks" (module: markaspot_health, restrict access)', $result->message);
    $this->assertTrue($result->details[0]['restrict_access']);
  }

  /**
   * An admin flag fails before any baseline is required.
   */
  public function testAdministratorRoleIsReportedFirst(): void {
    $this->setRolePermissions('user.role.anonymous', []);
    $this->config('user.role.anonymous')->set('is_admin', TRUE)->save();
    $this->container->get('entity_type.manager')->getStorage('user_role')->resetCache(['anonymous']);
    $this->assertTrue(Role::load('anonymous')->isAdmin());

    $result = $this->runCheck(['baseline_root' => 'vfs://root/missing']);
    $this->assertFalse($result->passed);
    $this->assertStringContainsString('Role anonymous is marked as an administrator.', $result->message);
    $this->assertStringContainsString('Clear its is_admin flag.', $result->message);
  }

  /**
   * Removing baseline permissions still passes.
   */
  public function testFewerPermissionsPass(): void {
    $this->setRolePermissions('user.role.anonymous', ['access content']);
    $this->setRolePermissions('group.role.jur-anonymous', []);

    $result = $this->runCheck();
    $this->assertTrue($result->passed, $result->message);
    $this->assertStringContainsString('role: 1; group roles: jur-anonymous 0, org-anonymous 1', $result->message);
  }

  /**
   * Missing or invalid baselines fail closed.
   */
  #[DataProvider('invalidBaselineProvider')]
  public function testInvalidBaselineFails(string $role, ?string $contents): void {
    $path = self::BASELINES[$role];
    $files = $this->baselineFiles;
    if ($contents === NULL) {
      unset($files[$path]);
    }
    else {
      $files[$path] = $contents;
    }
    $root = vfsStream::newDirectory('baseline')->at($this->vfsRoot);
    foreach ($files as $file => $data) {
      $directory = dirname($file);
      if (!$root->hasChild($directory)) {
        vfsStream::newDirectory($directory)->at($root);
      }
      vfsStream::newFile(basename($file))->withContent($data)->at($root->getChild($directory));
    }

    $result = $this->runCheck(['baseline_root' => 'vfs://root/baseline']);
    $this->assertFalse($result->passed);
    $this->assertStringContainsString('Could not check anonymous permissions: ' . $path, $result->message);
  }

  /**
   * Provides invalid baselines for the three required files.
   */
  public static function invalidBaselineProvider(): array {
    return [
      'missing file' => ['user.role.anonymous', NULL],
      'malformed YAML' => ['group.role.jur-anonymous', 'permissions: ['],
      'missing permissions' => ['group.role.org-anonymous', 'id: org-anonymous'],
      'invalid permissions list' => ['user.role.anonymous', 'permissions: [false]'],
    ];
  }

  /**
   * Only a different install profile skips the check.
   */
  public function testOtherProfileSkips(): void {
    $this->setInstallProfile('minimal');

    $result = $this->runCheck(['baseline_root' => 'vfs://root/missing']);
    $this->assertTrue($result->passed);
    $this->assertStringContainsString('check skipped', $result->message);
  }

  /**
   * A missing Drupal role fails before the baseline lookup.
   */
  public function testMissingRoleFails(): void {
    $this->config('user.role.anonymous')->delete();
    unset($this->expectedPermissions['user.role.anonymous']);
    $this->container->get('entity_type.manager')->getStorage('user_role')->resetCache(['anonymous']);
    $this->assertNull(Role::load('anonymous'));

    $result = $this->runCheck(['baseline_root' => 'vfs://root/missing']);
    $this->assertFalse($result->passed);
    $this->assertStringContainsString('role anonymous is missing', $result->message);
  }

  /**
   * Missing Group support fails after reading the baselines.
   */
  public function testMissingGroupFails(): void {
    $this->disableModules(['gnode', 'group']);
    unset($this->expectedPermissions['group.role.jur-anonymous'], $this->expectedPermissions['group.role.org-anonymous']);

    $result = $this->runCheck();
    $this->assertFalse($result->passed);
    $this->assertStringContainsString('the Group module is not enabled', $result->message);
  }

  /**
   * The reviewed permission for viewing a group passes.
   */
  public function testReviewedGroupPermissionPasses(): void {
    $this->addPermission('group.role.jur-anonymous', 'view group');

    $result = $this->runCheck();
    $this->assertTrue($result->passed, $result->message);
    $this->assertStringContainsString('jur-anonymous 3', $result->message);
  }

  /**
   * A group draft permission names the group role and its defining module.
   */
  public function testGroupDraftPermissionIsReported(): void {
    $this->addPermission('group.role.jur-anonymous', self::DRAFT_PERMISSION);

    $result = $this->runCheck();
    $this->assertFalse($result->passed);
    $this->assertStringContainsString('Group role jur-anonymous: "' . self::DRAFT_PERMISSION . '" (module: gnode', $result->message);
    $this->assertSame('gnode', $result->details[0]['module']);
  }

  /**
   * An administrator flag on an anonymous outsider group role fails.
   */
  public function testAdministratorGroupRoleIsReported(): void {
    $this->setRolePermissions('group.role.org-anonymous', []);
    $this->config('group.role.org-anonymous')->set('admin', TRUE)->save();
    $this->container->get('entity_type.manager')->getStorage('group_role')->resetCache(['org-anonymous']);
    $this->assertTrue(GroupRole::load('org-anonymous')->isAdmin());

    $result = $this->runCheck();
    $this->assertFalse($result->passed);
    $this->assertStringContainsString('Group role org-anonymous is marked as an administrator.', $result->message);
  }

  /**
   * An authenticated outsider role carrying drafts is outside the check.
   */
  public function testAuthenticatedOutsiderIsIgnored(): void {
    GroupRole::create([
      'id' => 'jur-outsider',
      'label' => 'Outsider',
      'group_type' => 'jur',
      'scope' => 'outsider',
      'global_role' => 'authenticated',
    ])->save();
    $this->setRolePermissions('group.role.jur-outsider', [self::DRAFT_PERMISSION]);

    $result = $this->runCheck();
    $this->assertTrue($result->passed, $result->message);
    $this->assertStringNotContainsString('jur-outsider', $result->message);
  }

  /**
   * An anonymous outsider role without a baseline gets only reviewed grants.
   */
  public function testGroupRoleWithoutBaseline(): void {
    GroupType::create(['id' => 'extra', 'label' => 'Extra'])->save();
    GroupRole::create([
      'id' => 'extra-anonymous',
      'label' => 'Anonymous',
      'group_type' => 'extra',
      'scope' => 'outsider',
      'global_role' => 'anonymous',
    ])->save();
    $this->setRolePermissions('group.role.extra-anonymous', ['view group']);
    $result = $this->runCheck();
    $this->assertTrue($result->passed, $result->message);
    $this->assertStringContainsString('extra-anonymous 1', $result->message);

    $this->addPermission('group.role.extra-anonymous', 'view group_node:service_request entity');
    $result = $this->runCheck();
    $this->assertFalse($result->passed);
    $this->assertSame('Group role extra-anonymous', $result->details[0]['role']);
    $this->assertSame('view group_node:service_request entity', $result->details[0]['permission']);
  }

  /**
   * Findings are sorted and limited independently in both output fields.
   */
  public function testFindingsAreSortedAndLimited(): void {
    $permissions = [];
    for ($i = 1; $i <= 27; $i++) {
      $permissions[] = sprintf('extra permission %02d', $i);
    }
    $this->setRolePermissions('user.role.anonymous', array_reverse($permissions));

    $result = $this->runCheck();
    $this->assertFalse($result->passed);
    $this->assertSame(27, $result->count);
    $this->assertSame(array_slice($permissions, 0, 25), array_column($result->details, 'permission'));
    $this->assertSame(2, $result->detailsTruncatedCount);
    preg_match_all('/"([^"]+)"/', $result->message, $matches);
    $this->assertSame(array_slice($permissions, 0, 5), $matches[1]);
    $this->assertStringContainsString('and 22 more', $result->message);
  }

  /**
   * Updates the active configuration so undefined test grants are preserved.
   *
   * @param string $name
   *   The active role configuration name.
   * @param string[] $permissions
   *   The permissions to store.
   */
  private function setRolePermissions(string $name, array $permissions): void {
    $this->config($name)->set('permissions', $permissions)->save();
    [$type, , $id] = explode('.', $name, 3);
    $this->container->get('entity_type.manager')->getStorage($type . '_role')->resetCache([$id]);
    $this->expectedPermissions[$name] = $permissions;
  }

  /**
   * Adds a permission while keeping the role's existing grants.
   */
  private function addPermission(string $name, string $permission): void {
    $this->setRolePermissions($name, [...$this->expectedPermissions[$name], $permission]);
  }

  /**
   * Verifies the loaded grants and checks for writes on every plugin run.
   */
  private function runCheck(array $configuration = []): HealthCheckResult {
    foreach ($this->expectedPermissions as $name => $permissions) {
      [$type, , $id] = explode('.', $name, 3);
      $role = $type === 'user' ? Role::load($id) : GroupRole::load($id);
      $this->assertNotNull($role, $name);
      $this->assertEqualsCanonicalizing($permissions, $role->getPermissions(), $name);
    }
    $plugin = $this->container->get('plugin.manager.markaspot_health_check')
      ->createInstance('anonymous_role_permissions', $configuration);
    $storage = $this->container->get('config.storage');
    $snapshot = static function () use ($storage): array {
      $names = array_merge($storage->listAll('user.role.'), $storage->listAll('group.role.'));
      $roles = $storage->readMultiple($names);
      ksort($roles);
      return $roles;
    };
    $rolesBefore = $snapshot();
    $state = $this->container->get('keyvalue')->get('state');
    $stateBefore = $state->getAll();

    $result = $plugin->run();

    $this->assertSame($rolesBefore, $snapshot());
    $this->assertSame($stateBefore, $state->getAll());
    return $result;
  }

}
