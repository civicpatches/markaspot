<?php

declare(strict_types=1);

namespace Drupal\markaspot_group\Service;

use Drupal\Core\Session\AccountInterface;
use Drupal\group\Entity\GroupMembership;
use Drupal\group\Entity\GroupRelationshipInterface;
use Drupal\user\Entity\User;

/**
 * Helper for resolving tenant admin jurisdiction memberships.
 */
class TenantAdminHelper {

  /**
   * The group role ID that triggers tenant admin Drupal role syncing.
   */
  const GROUP_ROLE_ID = 'jur-tenant_admin';

  /**
   * Jurisdiction role suffixes identifying elevated jurisdiction staff.
   *
   * Matches WorkspaceVisibilityService::ELEVATED_JURISDICTION_ROLE_SUFFIXES
   * and ServiceRequestCategorySelection so read access and category assignment
   * share one authorization boundary (excluding plain jur-member and
   * organisation-derived jur-org_member memberships).
   */
  public const STAFF_ROLE_SUFFIXES = [
    'admin',
    'editorial',
    'moderator',
    'tenant_admin',
  ];

  /**
   * Gets jurisdiction group IDs where the user has the tenant admin group role.
   *
   * No request cache: membership changes must apply immediately.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user account.
   *
   * @return int[]
   *   Array of group entity IDs.
   */
  public static function getUserJurisdictionIds(AccountInterface $account): array {
    $user = User::load($account->id());
    if (!$user) {
      return [];
    }

    // loadByUser with roles filter queries group_roles field directly.
    $memberships = GroupMembership::loadByUser($user, self::getTenantAdminRoleIds());

    $jur_ids = [];
    foreach ($memberships as $membership) {
      assert($membership instanceof GroupRelationshipInterface);
      if (self::isJurisdictionGroup($membership->getGroup())) {
        $jur_ids[] = (int) $membership->getGroupId();
      }
    }

    return $jur_ids;
  }

  /**
   * Checks if a user has the tenant admin group role in any jur group.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user account.
   * @param int|null $exclude_relationship_id
   *   A relationship ID to exclude (e.g., the one being deleted).
   *
   * @return bool
   *   TRUE if the user has the role in at least one jur group.
   */
  public static function userHasJurAdminInAnyGroup(AccountInterface $account, ?int $exclude_relationship_id = NULL): bool {
    $user = User::load($account->id());
    if (!$user) {
      return FALSE;
    }

    $memberships = GroupMembership::loadByUser($user, self::getTenantAdminRoleIds());

    foreach ($memberships as $membership) {
      assert($membership instanceof GroupRelationshipInterface);
      if ($exclude_relationship_id && (int) $membership->id() === $exclude_relationship_id) {
        continue;
      }
      if (self::isJurisdictionGroup($membership->getGroup())) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Removes the tenant-admin group role from one jurisdiction membership.
   *
   * The membership itself is retained. Only the elevated jur-tenant_admin role
   * is stripped so manual removal of the Drupal tenant_admin role leaves both
   * authorization layers in sync.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user account.
   * @param int $jurisdiction_id
   *   The jurisdiction group ID whose tenant-admin group role should be
   *   removed.
   *
   * @return bool
   *   TRUE when a membership was changed, FALSE otherwise.
   */
  public static function stripGroupRole(AccountInterface $account, int $jurisdiction_id): bool {
    $user = User::load($account->id());
    if (!$user || $jurisdiction_id <= 0) {
      return FALSE;
    }

    $memberships = GroupMembership::loadByUser($user, self::getTenantAdminRoleIds());
    foreach ($memberships as $membership) {
      assert($membership instanceof GroupRelationshipInterface);
      $group = $membership->getGroup();
      if (!self::isJurisdictionGroup($group) || (int) $group->id() !== $jurisdiction_id) {
        continue;
      }

      $role_values = $membership->get('group_roles')->getValue();
      $filtered = self::filterTenantAdminRoleValues($role_values);

      if (count($filtered) === count($role_values)) {
        return FALSE;
      }

      $membership->set('group_roles', $filtered);
      $membership->save();
      return TRUE;
    }

    return FALSE;
  }

  /**
   * Filters tenant-admin role values while preserving all other roles.
   *
   * @param array<int, array<string, mixed>> $role_values
   *   Raw group_roles field values.
   *
   * @return array<int, array<string, mixed>>
   *   Values without the jur-tenant_admin group role.
   */
  public static function filterTenantAdminRoleValues(array $role_values): array {
    $tenant_admin_role_ids = self::getTenantAdminRoleIds();
    return array_values(array_filter(
      $role_values,
      static fn(array $item): bool => !in_array($item['target_id'] ?? NULL, $tenant_admin_role_ids, TRUE)
    ));
  }

  /**
   * Gets tenant-admin role IDs for the configured and legacy jur bundles.
   *
   * @return string[]
   *   Unique group role IDs that represent tenant administration.
   */
  public static function getTenantAdminRoleIds(): array {
    return array_values(array_unique([
      self::getJurisdictionGroupType() . '-tenant_admin',
      self::GROUP_ROLE_ID,
    ]));
  }

  /**
   * Drops tenant administrator roles handed out through direct writes.
   *
   * The member matrix and invitations only let platform administrators assign
   * a tenant administrator role. The Group UI forms and JSON:API write
   * memberships directly, so a tenant administrator role newly added there is
   * removed again unless a platform administrator saves the membership.
   * Programmatic writes (tenant setup, imports, sign-up) are not affected.
   *
   * @param \Drupal\group\Entity\GroupRelationshipInterface $relationship
   *   The membership about to be saved.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account saving it.
   * @param string|null $routeName
   *   The current route name.
   *
   * @return string[]
   *   The tenant administrator role IDs that were dropped.
   */
  public static function guardTenantAdminRoles(GroupRelationshipInterface $relationship, AccountInterface $account, ?string $routeName): array {
    $routeName = (string) $routeName;
    if ($relationship->getPluginId() !== 'group_membership'
      || !$relationship->hasField('group_roles')
      || (!str_starts_with($routeName, 'jsonapi.') && !str_starts_with($routeName, 'entity.group_relationship.'))
      || (int) $account->id() === 1
      || in_array('administrator', $account->getRoles(), TRUE)) {
      return [];
    }
    $submitted = array_column($relationship->get('group_roles')->getValue(), 'target_id');
    $original = $relationship->isNew() ? NULL : $relationship->getOriginal();
    $stored = $original instanceof GroupRelationshipInterface && $original->hasField('group_roles')
      ? array_column($original->get('group_roles')->getValue(), 'target_id')
      : [];
    // Match the suffix like the member matrix and invitations do.
    $adminRoles = array_filter($submitted, static fn($roleId): bool => is_string($roleId) && str_ends_with($roleId, '-tenant_admin'));
    $dropped = array_values(array_diff($adminRoles, $stored));
    if ($dropped !== []) {
      $relationship->set('group_roles', array_values(array_diff($submitted, $dropped)));
    }
    return $dropped;
  }

  /**
   * Checks whether a group uses the configured jurisdiction group type.
   *
   * @param mixed $group
   *   The candidate group.
   *
   * @return bool
   *   TRUE when the group bundle is the configured jurisdiction type.
   */
  protected static function isJurisdictionGroup(mixed $group): bool {
    return is_object($group)
      && method_exists($group, 'bundle')
      && $group->bundle() === self::getJurisdictionGroupType();
  }

  /**
   * Gets the configured jurisdiction group type.
   *
   * @return string
   *   The configured jurisdiction group type machine name.
   */
  protected static function getJurisdictionGroupType(): string {
    try {
      if (\Drupal::hasService('config.factory')) {
        $configured = \Drupal::config('markaspot_open311.settings')
          ->get('jurisdiction_group_type');
        return is_string($configured) && $configured !== '' ? $configured : 'jur';
      }
    }
    catch (\Throwable) {
      // Unit tests may provide a reduced container without config services.
    }

    return 'jur';
  }

  /**
   * Removes tenant-admin group roles from all jurisdiction memberships.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user account.
   *
   * @return int
   *   The number of memberships changed.
   */
  public static function stripAllGroupRoles(AccountInterface $account): int {
    $changed = 0;
    foreach (self::getUserJurisdictionIds($account) as $jurisdiction_id) {
      if (self::stripGroupRole($account, $jurisdiction_id)) {
        $changed++;
      }
    }
    return $changed;
  }

  /**
   * Gets jurisdiction group role IDs identifying elevated jurisdiction staff.
   *
   * @return string[]
   *   Unique group role IDs for configured and legacy jurisdiction bundles.
   */
  public static function getStaffJurisdictionRoleIds(): array {
    $type = self::getJurisdictionGroupType();
    $role_ids = [];
    foreach (self::STAFF_ROLE_SUFFIXES as $suffix) {
      $role_ids[] = $type . '-' . $suffix;
      $role_ids[] = 'jur-' . $suffix;
    }

    return array_values(array_unique($role_ids));
  }

  /**
   * Gets jurisdiction group IDs where the user holds an elevated staff role.
   *
   * No request cache: role downgrades and membership revocations must take
   * effect immediately (matching getUserJurisdictionIds() and
   * ServiceRequestCategorySelection::resolveStaffJurisdictionIds()).
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user account.
   *
   * @return int[]
   *   Unique positive jurisdiction group entity IDs.
   */
  public static function getUserStaffJurisdictionIds(AccountInterface $account): array {
    $uid = (int) $account->id();
    if ($uid <= 0 || $account->isAnonymous()) {
      return [];
    }

    $user = User::load($uid);
    if (!$user) {
      return [];
    }

    // Minimal installs or early kernel/install states without a group_membership
    // plugin installed yet do not define group_roles on group_relationship.
    if (\Drupal::hasService('entity_field.manager')) {
      $definitions = \Drupal::service('entity_field.manager')
        ->getFieldStorageDefinitions('group_relationship');
      if (!isset($definitions['group_roles'])) {
        return [];
      }
    }

    $memberships = GroupMembership::loadByUser($user, self::getStaffJurisdictionRoleIds());

    $jur_ids = [];
    foreach ($memberships as $membership) {
      assert($membership instanceof GroupRelationshipInterface);
      if (self::isJurisdictionGroup($membership->getGroup())) {
        $group_id = (int) $membership->getGroupId();
        if ($group_id > 0) {
          $jur_ids[] = $group_id;
        }
      }
    }

    return array_values(array_unique($jur_ids));
  }

  /**
   * Gets jurisdiction group IDs where the user has any group membership.
   *
   * This intentionally does not filter by group role. It is used for read
   * visibility where all jurisdiction staff should share the same taxonomy
   * term scope, while write access keeps using tenant-admin semantics.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user account.
   *
   * @return int[]
   *   Array of jurisdiction group entity IDs.
   */
  public static function getUserMemberJurisdictionIds(AccountInterface $account): array {
    $cache = &drupal_static(__METHOD__, []);
    $uid = (int) $account->id();
    if (isset($cache[$uid])) {
      return $cache[$uid];
    }

    if ($uid <= 0) {
      return $cache[$uid] = [];
    }

    $user = User::load($uid);
    if (!$user) {
      return $cache[$uid] = [];
    }

    $memberships = GroupMembership::loadByUser($user);

    $jur_ids = [];
    foreach ($memberships as $membership) {
      assert($membership instanceof GroupRelationshipInterface);
      if (self::isJurisdictionGroup($membership->getGroup())) {
        $jur_ids[] = (int) $membership->getGroupId();
      }
    }

    return $cache[$uid] = array_values(array_unique($jur_ids));
  }

  /**
   * Gets jurisdiction group role IDs allowed to manage node published status.
   *
   * Returns the group roles whose members may toggle the `status`
   * (published/unpublished) field on node entities scoped to their
   * jurisdiction. Used by the entity_field_access hook to keep publish
   * rights local to a tenant rather than granting them globally via the
   * core `administer node published status` permission.
   *
   * @return string[]
   *   Unique group role IDs.
   */
  public static function getJurisdictionPublishGroupRoleIds(): array {
    $type = self::getJurisdictionGroupType();
    return array_values(array_unique([
      $type . '-tenant_admin',
      $type . '-moderator',
      self::GROUP_ROLE_ID,
    ]));
  }

  /**
   * Gets jurisdiction IDs where the user has a publish-capable group role.
   *
   * Wider than getUserJurisdictionIds(): includes group members with the
   * `jur-moderator` role (daily triage staff) alongside `jur-tenant_admin`.
   * Used to scope status-field access for service_request + page bundles.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user account.
   *
   * @return int[]
   *   Array of jurisdiction group entity IDs.
   */
  public static function getUserPublishCapableJurisdictionIds(AccountInterface $account): array {
    $cache = &drupal_static(__METHOD__, []);
    $uid = (int) $account->id();
    if (isset($cache[$uid])) {
      return $cache[$uid];
    }

    $user = User::load($uid);
    if (!$user) {
      return $cache[$uid] = [];
    }

    $memberships = GroupMembership::loadByUser($user, self::getJurisdictionPublishGroupRoleIds());

    $jur_ids = [];
    foreach ($memberships as $membership) {
      assert($membership instanceof GroupRelationshipInterface);
      if (self::isJurisdictionGroup($membership->getGroup())) {
        $jur_ids[] = (int) $membership->getGroupId();
      }
    }

    return $cache[$uid] = $jur_ids;
  }

}
