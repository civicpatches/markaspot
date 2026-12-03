<?php

declare(strict_types=1);

namespace Drupal\markaspot_health\Plugin\HealthCheck;

use Drupal\Component\Serialization\Exception\InvalidDataTypeException;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\Exception\UnknownExtensionException;
use Drupal\Core\Extension\ProfileExtensionList;
use Drupal\group\Access\GroupPermissionHandlerInterface;
use Drupal\group\Entity\GroupRoleInterface;
use Drupal\group\PermissionScopeInterface;
use Drupal\markaspot_health\HealthCheckPluginBase;
use Drupal\markaspot_health\HealthCheckResult;
use Drupal\user\PermissionHandlerInterface;
use Drupal\user\RoleInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Reports unexpected permissions stored on roles for anonymous visitors.
 *
 * @HealthCheck(
 *   id = "anonymous_role_permissions",
 *   label = @Translation("Anonymous visitors hold unexpected permissions"),
 *   severity = "warning",
 *   description = @Translation("Compares stored permissions on the anonymous role and anonymous outsider group roles with the profile baselines and reviewed permissions."),
 *   fix_hint = @Translation("Remove the permission from the anonymous role or the named group role, or clear the administrator flag. If anonymous visitors on every site are meant to hold it, ask the Mark-a-Spot maintainers to add it to the expected set."),
 *   fix_url = "/admin/people/permissions/anonymous",
 * )
 */
final class AnonymousRolePermissionsCheck extends HealthCheckPluginBase {

  /**
   * Reviewed permissions for the Drupal role.
   */
  private const ROLE_ADDITIONS = [
    // Flag reports for moderation.
    'submit flags',
    // Edit owned report images, which requires an authenticated owner.
    'edit own request_image media',
    // Submit the site-wide contact form.
    'access site-wide contact form',
    // Submit the contact form through the API.
    'access markaspot contact api',
    // Enter text in the plain text format.
    'use text format plain_text',
    // Fill the party selection field when creating a report.
    'create field_party',
    // Create an entry for a competition.
    'add citizen entity entities',
  ];

  /**
   * Reviewed permissions for anonymous outsider group roles.
   */
  private const GROUP_ROLE_ADDITIONS = [
    // View the group itself.
    'view group',
    // Read published boilerplate in the group.
    'view group_node:boilerplate entity',
  ];

  /**
   * Drupal role baseline relative to the profile root.
   */
  private const ROLE_BASELINE = 'config/optional/user.role.anonymous.yml';

  /**
   * Group role baselines relative to the profile root, keyed by role ID.
   */
  private const GROUP_ROLE_BASELINES = [
    'jur-anonymous' => 'modules/markaspot_group/config/install/group.role.jur-anonymous.yml',
    'org-anonymous' => 'modules/markaspot_group/config/install/group.role.org-anonymous.yml',
  ];

  /**
   * Maximum number of unexpected permissions in the message.
   */
  private const MESSAGE_LIMIT = 5;

  /**
   * Maximum number of unexpected permissions in the details.
   */
  private const DETAILS_LIMIT = 25;

  /**
   * Constructs the plugin.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    $plugin_definition,
    private EntityTypeManagerInterface $entityTypeManager,
    private ProfileExtensionList $profiles,
    private string $appRoot,
    private string|false|null $installProfile,
    private PermissionHandlerInterface $userPermissions,
    private ?GroupPermissionHandlerInterface $groupPermissions,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get('extension.list.profile'),
      $container->getParameter('app.root'),
      $container->getParameter('install_profile'),
      $container->get('user.permissions'),
      $container->has('group.permissions') ? $container->get('group.permissions') : NULL,
    );
  }

  /**
   * {@inheritdoc}
   */
  public function run(array $context = []): HealthCheckResult {
    if ($this->installProfile !== 'markaspot') {
      return $this->pass('Mark-a-Spot is not the active installation profile; check skipped.');
    }

    $anonymous = $this->entityTypeManager->getStorage('user_role')->load(RoleInterface::ANONYMOUS_ID);
    if (!$anonymous instanceof RoleInterface) {
      return $this->fail(0, 'Could not check anonymous permissions: role anonymous is missing.');
    }
    if ($anonymous->isAdmin()) {
      return $this->fail(1, 'Role anonymous is marked as an administrator. Clear its is_admin flag.');
    }

    try {
      // Resolve the extension without populating the State path cache.
      $root = $this->configuration['baseline_root'] ?? $this->appRoot . '/' . $this->profiles->get('markaspot')->getPath();
    }
    catch (UnknownExtensionException) {
      return $this->fail(0, 'Could not check anonymous permissions: the Mark-a-Spot profile path is unavailable.');
    }
    $baselines = [];
    foreach ([RoleInterface::ANONYMOUS_ID => self::ROLE_BASELINE] + self::GROUP_ROLE_BASELINES as $roleId => $path) {
      $permissions = $this->readBaseline($root . '/' . $path);
      if ($permissions === NULL) {
        return $this->fail(0, sprintf('Could not check anonymous permissions: %s has no readable, valid permissions list.', $path));
      }
      $baselines[$roleId] = $permissions;
    }

    if ($this->groupPermissions === NULL || !$this->entityTypeManager->hasDefinition('group_role')) {
      return $this->fail(0, 'Could not check anonymous permissions: the Group module is not enabled.');
    }

    $rolePermissions = $anonymous->getPermissions();
    $unexpected = array_diff($rolePermissions, $baselines[RoleInterface::ANONYMOUS_ID], self::ROLE_ADDITIONS);
    $details = $unexpected === [] ? [] : $this->permissionDetails('Role anonymous', $unexpected, $this->userPermissions->getPermissions());

    $groupCounts = [];
    $adminMessages = [];
    $groupRoles = $this->entityTypeManager->getStorage('group_role')->loadMultiple();
    ksort($groupRoles, SORT_STRING);
    foreach ($groupRoles as $roleId => $role) {
      if (!$role instanceof GroupRoleInterface || $role->getScope() !== PermissionScopeInterface::OUTSIDER_ID || $role->getGlobalRoleId() !== RoleInterface::ANONYMOUS_ID) {
        continue;
      }
      if ($role->isAdmin()) {
        $adminMessages[] = sprintf('Group role %s is marked as an administrator. Clear its administrator flag.', $roleId);
      }
      $permissions = $role->getPermissions();
      $groupCounts[] = sprintf('%s %d', $roleId, count($permissions));
      $unexpected = array_diff($permissions, $baselines[$roleId] ?? [], self::GROUP_ROLE_ADDITIONS);
      if ($unexpected !== []) {
        $type = $role->getGroupType();
        $definitions = $type === NULL ? $this->groupPermissions->getPermissions() : $this->groupPermissions->getPermissionsByGroupType($type);
        $details = array_merge($details, $this->permissionDetails('Group role ' . $roleId, $unexpected, $definitions));
      }
    }

    if ($details === [] && $adminMessages === []) {
      return $this->pass(sprintf(
        'Anonymous visitors hold only expected permissions (role: %d; group roles: %s).',
        count($rolePermissions),
        $groupCounts === [] ? 'none' : implode(', ', $groupCounts),
      ));
    }

    return $this->reportFindings($details, $adminMessages);
  }

  /**
   * Reads a baseline and validates its permission list.
   *
   * @return string[]|null
   *   The permission list, or NULL if the baseline is invalid or unreadable.
   */
  private function readBaseline(string $path): ?array {
    $contents = is_file($path) ? @file_get_contents($path) : FALSE;
    if ($contents === FALSE) {
      return NULL;
    }
    try {
      $data = Yaml::decode($contents);
    }
    catch (InvalidDataTypeException) {
      return NULL;
    }

    $permissions = is_array($data) ? ($data['permissions'] ?? NULL) : NULL;
    if (!is_array($permissions) || !array_is_list($permissions) || array_filter($permissions, 'is_string') !== $permissions) {
      return NULL;
    }
    return $permissions;
  }

  /**
   * Attaches the permission provider and restriction metadata to each finding.
   *
   * @param string $role
   *   The role type and ID.
   * @param string[] $permissions
   *   The unexpected permissions.
   * @param array $definitions
   *   Permission definitions from the corresponding handler.
   *
   * @return array<int, array{role: string, permission: string, module: string, restrict_access: bool}>
   *   Detail rows.
   */
  private function permissionDetails(string $role, array $permissions, array $definitions): array {
    $details = [];
    foreach (array_unique($permissions) as $permission) {
      $details[] = [
        'role' => $role,
        'permission' => $permission,
        'module' => $definitions[$permission]['provider'] ?? 'unknown',
        'restrict_access' => !empty($definitions[$permission]['restrict access']),
      ];
    }
    return $details;
  }

  /**
   * Formats the sorted findings and limits the message and details.
   *
   * @param array<int, array{role: string, permission: string, module: string, restrict_access: bool}> $details
   *   Unexpected permission findings.
   * @param string[] $adminMessages
   *   Messages about administrator flags.
   */
  private function reportFindings(array $details, array $adminMessages): HealthCheckResult {
    usort($details, static fn(array $a, array $b): int =>
      [$a['permission'], $a['role']] <=> [$b['permission'], $b['role']]);
    $count = count($details);
    $messages = $adminMessages;
    if ($count > 0) {
      $examples = array_map(
        static fn(array $row): string => sprintf(
          '%s: "%s" (module: %s%s)',
          $row['role'],
          $row['permission'],
          $row['module'],
          $row['restrict_access'] ? ', restrict access' : '',
        ),
        array_slice($details, 0, self::MESSAGE_LIMIT),
      );
      if ($count > self::MESSAGE_LIMIT) {
        $examples[] = sprintf('and %d more', $count - self::MESSAGE_LIMIT);
      }
      $messages[] = 'Anonymous visitors hold unexpected permissions: ' . implode('; ', $examples) . '.';
    }
    return $this->fail(
      $count + count($adminMessages),
      implode(' ', $messages),
      array_slice($details, 0, self::DETAILS_LIMIT),
      max(0, $count - self::DETAILS_LIMIT),
    );
  }

}
