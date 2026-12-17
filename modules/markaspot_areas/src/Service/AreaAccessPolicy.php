<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\group\Entity\GroupInterface;
use Drupal\group\Entity\GroupMembership;
use Drupal\group\Entity\GroupRelationshipInterface;
use Drupal\markaspot_areas\Exception\AreaAccessDeniedException;
use Drupal\markaspot_group\Service\JurisdictionHierarchyResolverInterface;
use Drupal\node\NodeInterface;

/**
 * Central root-jurisdiction authorization policy for Mark-a-Spot Areas.
 *
 * Enforces strict root-admin boundaries:
 * - Exactly four independent permissions (view, edit, publish, view decisions);
 *   no global bypass permission and no implicit widening across permissions.
 * - Sub-jurisdiction admins cannot view, edit, or publish root area sets.
 * - Generic OrganisationManagementAccess or plain group membership does NOT
 *   grant area administration permissions.
 * - Requires both the exact Drupal permission and an explicit individual admin
 *   group role on the verified root jurisdiction.
 */
final class AreaAccessPolicy {

  /**
   * Module permission constants.
   */
  public const PERM_VIEW = 'view markaspot areas';
  public const PERM_EDIT = 'edit markaspot areas';
  public const PERM_PUBLISH = 'publish markaspot areas';
  public const PERM_VIEW_DECISIONS = 'view markaspot areas decisions';

  /**
   * Constructs an AreaAccessPolicy.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\markaspot_group\Service\JurisdictionHierarchyResolverInterface $strictHierarchyResolver
   *   Strict closed-mode jurisdiction hierarchy resolver.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   Config factory.
   * @param \Drupal\Core\Session\AccountProxyInterface $currentUser
   *   Current user proxy.
   * @param \Drupal\Core\Session\AccountSwitcherInterface $accountSwitcher
   *   Account switcher for running accessCheck(TRUE) queries as an account.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly JurisdictionHierarchyResolverInterface $strictHierarchyResolver,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly AccountProxyInterface $currentUser,
    private readonly AccountSwitcherInterface $accountSwitcher,
  ) {}

  /**
   * Checks whether an account can view/simulate area sets for a root tenant.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Account to check.
   * @param int $rootJurisdictionId
   *   Root jurisdiction group ID.
   *
   * @return bool
   *   TRUE when authorized.
   */
  public function canView(AccountInterface $account, int $rootJurisdictionId): bool {
    return $this->hasRootPermission($account, $rootJurisdictionId, self::PERM_VIEW);
  }

  /**
   * Checks whether an account can edit drafts or import GeoJSON for a root.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Account to check.
   * @param int $rootJurisdictionId
   *   Root jurisdiction group ID.
   *
   * @return bool
   *   TRUE when authorized.
   */
  public function canEdit(AccountInterface $account, int $rootJurisdictionId): bool {
    return $this->hasRootPermission($account, $rootJurisdictionId, self::PERM_EDIT);
  }

  /**
   * Checks whether an account can publish or restore area sets for a root.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Account to check.
   * @param int $rootJurisdictionId
   *   Root jurisdiction group ID.
   *
   * @return bool
   *   TRUE when authorized.
   */
  public function canPublish(AccountInterface $account, int $rootJurisdictionId): bool {
    return $this->hasRootPermission($account, $rootJurisdictionId, self::PERM_PUBLISH);
  }

  /**
   * Checks whether an account holds any administrative area access on a root.
   *
   * Used strictly to list a root in the admin overview or load AreaSet headers
   * for an already-authorized editor/publisher; never grants write operations.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Account to check.
   * @param int $rootJurisdictionId
   *   Root jurisdiction group ID.
   *
   * @return bool
   *   TRUE when account can view, edit, or publish on this root.
   */
  public function canAccessAdminForRoot(AccountInterface $account, int $rootJurisdictionId): bool {
    return $this->canView($account, $rootJurisdictionId)
      || $this->canEdit($account, $rootJurisdictionId)
      || $this->canPublish($account, $rootJurisdictionId);
  }

  /**
   * Checks whether an account may inspect routing decisions for a root tenant.
   *
   * Requires both PERM_VIEW_DECISIONS and an explicit admin group role on the
   * verified root jurisdiction.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Account to check.
   * @param int $rootJurisdictionId
   *   Root jurisdiction group ID.
   *
   * @return bool
   *   TRUE when authorized.
   */
  public function canViewDecisionsForRoot(AccountInterface $account, int $rootJurisdictionId): bool {
    return $this->hasRootPermission($account, $rootJurisdictionId, self::PERM_VIEW_DECISIONS);
  }

  /**
   * Checks whether an account holds decision-view access on at least one root.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Account to check.
   *
   * @return bool
   *   TRUE when authorized on at least one verified root jurisdiction.
   */
  public function hasAnyDecisionRootAccess(AccountInterface $account): bool {
    if ($account->isAnonymous() || !$account->hasPermission(self::PERM_VIEW_DECISIONS)) {
      return FALSE;
    }

    foreach (GroupMembership::loadByUser($account) as $membership) {
      $group = $membership->getGroup();
      if ($group instanceof GroupInterface
        && $this->isRootJurisdictionGroup($group)
        && $this->canViewDecisionsForRoot($account, (int) $group->id())) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Checks whether an account may inspect the recorded decision on a report.
   *
   * Enforces:
   * - Explicit PERM_VIEW_DECISIONS permission (no global bypass).
   * - Current view access on the current default node.
   * - Explicit 'view revision' entity access on the exact recorded revision
   *   whenever the decision belongs to a non-default revision.
   * - Report's CURRENT persisted root jurisdiction equals the recorded
   *   decision root (prevents exposure after cross-tenant moves).
   * - Explicit root-admin group membership on that verified root.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Account to check.
   * @param \Drupal\node\NodeInterface $currentNode
   *   Current default revision of the service_request node.
   * @param \Drupal\node\NodeInterface $decisionRevision
   *   Exact node revision recorded on the decision row.
   * @param int $decisionRootJurisdictionId
   *   Root jurisdiction recorded on the decision row.
   *
   * @return bool
   *   TRUE when authorized.
   */
  public function canViewDecision(
    AccountInterface $account,
    NodeInterface $currentNode,
    NodeInterface $decisionRevision,
    int $decisionRootJurisdictionId,
  ): bool {
    if ($currentNode->bundle() !== 'service_request'
      || $decisionRevision->bundle() !== 'service_request'
      || (int) $currentNode->id() !== (int) $decisionRevision->id()) {
      return FALSE;
    }

    if (!$account->hasPermission(self::PERM_VIEW_DECISIONS)) {
      return FALSE;
    }

    if (!$currentNode->access('view', $account, TRUE)->isAllowed()) {
      return FALSE;
    }

    // Inspecting routing decisions requires BOTH current view
    // access and explicit entity revision access on the recorded revision
    // (including when the decision belongs to the current revision).
    if (!$decisionRevision->access('view revision', $account, TRUE)->isAllowed()) {
      return FALSE;
    }

    // Derive current root strictly from ALL current field_jurisdiction values
    // (never from a historical revision) to prevent leaks after tenant moves.
    if (!$currentNode->hasField('field_jurisdiction') || $currentNode->get('field_jurisdiction')->isEmpty()) {
      return FALSE;
    }
    $jurValues = $currentNode->get('field_jurisdiction')->getValue();
    $matchedRoot = FALSE;
    foreach ($jurValues as $item) {
      $jurId = (int) ($item['target_id'] ?? 0);
      if ($jurId <= 0) {
        return FALSE;
      }
      if ($this->strictHierarchyResolver->getRootJurisdictionId($jurId) !== $decisionRootJurisdictionId) {
        return FALSE;
      }
      $matchedRoot = TRUE;
    }

    if (!$matchedRoot) {
      return FALSE;
    }

    return $this->isExplicitRootAdmin($account, $decisionRootJurisdictionId);
  }

  /**
   * Checks whether an account has explicit staff authority to pre-assign ORGs.
   *
   * Prevents ordinary authenticated citizens, read-only members, foreign-tenant
   * staff, or child-district staff outside the report's scope from overriding
   * area routing via pre-populated field_organisation values.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Acting account.
   * @param int $rootJurisdictionId
   *   Verified root jurisdiction ID.
   * @param int[] $orgGids
   *   Pre-populated organisation group IDs (already verified in $rootId).
   * @param int|null $effectiveJurisdictionId
   *   Effective report jurisdiction ID (defaults to $rootJurisdictionId).
   *
   * @return bool
   *   TRUE when the account is authorized to manually assign ORGs here.
   */
  public function canAssignOrganisationInRoot(
    AccountInterface $account,
    int $rootJurisdictionId,
    array $orgGids,
    ?int $effectiveJurisdictionId = NULL,
  ): bool {
    if ($account->isAnonymous() || !$this->isVerifiedRootJurisdiction($rootJurisdictionId)) {
      return FALSE;
    }

    if ($account->hasPermission('bypass group access') || $account->hasPermission('administer nodes')) {
      return TRUE;
    }

    if ($this->isExplicitRootAdmin($account, $rootJurisdictionId)) {
      return TRUE;
    }

    $groupStorage = $this->entityTypeManager->getStorage('group');

    // Walk strictly UP from the report's effective jurisdiction to its root
    // (never downward into unrelated child districts).
    $startJurId = ($effectiveJurisdictionId !== NULL && $effectiveJurisdictionId > 0)
      ? $effectiveJurisdictionId
      : $rootJurisdictionId;
    $scopeChainIds = $this->buildVerifiedAncestorChain($startJurId, $rootJurisdictionId);

    $hasGlobalAssignPerm = $account->hasPermission('assign service requests')
      || $account->hasPermission('edit any service_request content');
    $roleStorage = $this->entityTypeManager->getStorage('group_role');

    foreach ($groupStorage->loadMultiple($scopeChainIds) as $jurGroup) {
      if (!$jurGroup instanceof GroupInterface) {
        continue;
      }
      if ($jurGroup->hasPermission('update any group_node:service_request entity', $account)
        || $jurGroup->hasPermission('create group_node:service_request entity', $account)) {
        return TRUE;
      }
      if (!$hasGlobalAssignPerm) {
        continue;
      }
      $membership = GroupMembership::loadSingle($jurGroup, $account);
      if ($membership instanceof GroupRelationshipInterface) {
        $roleIds = array_column($membership->get('group_roles')->getValue(), 'target_id');
        foreach ($roleIds as $roleId) {
          if (!is_string($roleId)) {
            continue;
          }
          if (str_ends_with($roleId, '-moderator')
            || str_ends_with($roleId, '-editorial')
            || str_ends_with($roleId, '-tenant_admin')
            || str_ends_with($roleId, '-admin')) {
            return TRUE;
          }
          $roleEntity = $roleStorage->load($roleId);
          if ($roleEntity !== NULL && method_exists($roleEntity, 'isAdmin') && $roleEntity->isAdmin()) {
            return TRUE;
          }
        }
      }
    }

    // Alternatively, check explicit service-request create/update authority
    // inside EVERY targeted ORG group (view-only membership never suffices),
    // verifying each ORG belongs to the exact root or jurisdiction scope being
    // authorized so membership in one district's ORG can never authorize a
    // sibling jurisdiction.
    $uniqueOrgGids = array_values(array_unique(array_filter(array_map('intval', $orgGids), static fn(int $id): bool => $id > 0)));
    if ($uniqueOrgGids !== []) {
      $loadedOrgs = $groupStorage->loadMultiple($uniqueOrgGids);
      if (count($loadedOrgs) === count($uniqueOrgGids)) {
        $allAuthorized = TRUE;
        foreach ($loadedOrgs as $orgGroup) {
          if (!$orgGroup instanceof GroupInterface
            || !$orgGroup->hasField('field_jurisdiction')
            || $orgGroup->get('field_jurisdiction')->isEmpty()
            || !GroupMembership::loadSingle($orgGroup, $account) instanceof GroupRelationshipInterface
            || (!$orgGroup->hasPermission('update any group_node:service_request entity', $account)
              && !$orgGroup->hasPermission('create group_node:service_request entity', $account))) {
            $allAuthorized = FALSE;
            break;
          }
          $orgJurId = (int) $orgGroup->get('field_jurisdiction')->target_id;
          $matchesScope = $orgJurId === $rootJurisdictionId
            || ($effectiveJurisdictionId !== NULL && $orgJurId === $effectiveJurisdictionId);
          if (!$matchesScope) {
            $allAuthorized = FALSE;
            break;
          }
        }
        if ($allAuthorized) {
          return TRUE;
        }
      }
    }

    return FALSE;
  }

  /**
   * Resolves a single strict root jurisdiction ID for a service request node.
   *
   * Returns NULL when the node has no jurisdiction or spans multiple roots.
   */
  public function resolveSingleNodeRootJurisdiction(NodeInterface $node): ?int {
    if (!$node->hasField('field_jurisdiction') || $node->get('field_jurisdiction')->isEmpty()) {
      return NULL;
    }

    $roots = [];
    foreach ($node->get('field_jurisdiction')->getValue() as $item) {
      $jurId = (int) ($item['target_id'] ?? 0);
      if ($jurId <= 0) {
        return NULL;
      }
      $rootId = $this->strictHierarchyResolver->getRootJurisdictionId($jurId);
      if ($rootId === NULL || $rootId <= 0) {
        return NULL;
      }
      $roots[$rootId] = TRUE;
    }

    return count($roots) === 1 ? (int) array_key_first($roots) : NULL;
  }

  /**
   * Checks whether an account may view field_organisation on a governed report.
   *
   * Keeps internal geographic routing recipients confidential on public
   * representations (Open311, JSON:API, anonymous views) while allowing
   * authorized tenant staff and assigned-organisation members full access.
   */
  public function canViewOrganisationForNode(AccountInterface $account, NodeInterface $node): bool {
    if ($account->isAnonymous() || $node->bundle() !== 'service_request') {
      return FALSE;
    }

    if ((int) $account->id() === 1
      || $account->hasPermission('bypass node access')
      || $account->hasPermission('bypass group access')
      || $account->hasPermission('administer nodes')) {
      return TRUE;
    }

    $rootId = $this->resolveSingleNodeRootJurisdiction($node);
    if ($rootId === NULL) {
      return FALSE;
    }

    if ($this->isExplicitRootAdmin($account, $rootId) || $this->canAccessAdminForRoot($account, $rootId)) {
      return TRUE;
    }

    $groupStorage = $this->entityTypeManager->getStorage('group');

    // Allow staff holding an editorial, moderation, or admin role on any
    // jurisdiction in the report's ancestor chain (plain view-only members and
    // jur-org_member placeholders are excluded so they only see reports of
    // their own assigned organisation below).
    $jurValues = $node->hasField('field_jurisdiction') ? $node->get('field_jurisdiction')->getValue() : [];
    $startJurId = !empty($jurValues[0]['target_id']) ? (int) $jurValues[0]['target_id'] : $rootId;
    $chainIds = $this->buildVerifiedAncestorChain($startJurId, $rootId);
    foreach ($groupStorage->loadMultiple($chainIds) as $jurGroup) {
      if ($jurGroup instanceof GroupInterface
        && $this->hasStaffJurisdictionMembership($jurGroup, $account)) {
        return TRUE;
      }
    }

    // Allow members of an organisation actually assigned to this report.
    if ($node->hasField('field_organisation') && !$node->get('field_organisation')->isEmpty()) {
      $orgIds = array_values(array_unique(array_filter(
        array_map('intval', array_column($node->get('field_organisation')->getValue(), 'target_id')),
        static fn(int $id): bool => $id > 0,
      )));
      foreach ($groupStorage->loadMultiple($orgIds) as $orgGroup) {
        if ($orgGroup instanceof GroupInterface
          && GroupMembership::loadSingle($orgGroup, $account) instanceof GroupRelationshipInterface) {
          return TRUE;
        }
      }
    }

    return FALSE;
  }

  /**
   * Checks whether an account may run JSON:API filters on field_organisation.
   *
   * JSON:API field filter access is field-wide rather than per-entity, so on
   * sites with active geographic routing a non-global account must hold staff
   * access on every active-area root jurisdiction before filtering across
   * published service requests by field_organisation.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The caller account.
   * @param int[] $activeRootIds
   *   Root jurisdiction IDs that currently have an active area set.
   */
  public function canFilterOrganisationField(AccountInterface $account, array $activeRootIds = []): bool {
    if ($account->isAnonymous()) {
      return FALSE;
    }

    if ((int) $account->id() === 1
      || $account->hasPermission('bypass node access')
      || $account->hasPermission('bypass group access')
      || $account->hasPermission('administer nodes')) {
      return TRUE;
    }

    if ($activeRootIds === []) {
      return FALSE;
    }

    $groupStorage = $this->entityTypeManager->getStorage('group');
    foreach ($activeRootIds as $rootId) {
      if ($rootId <= 0) {
        return FALSE;
      }
      if ($this->isExplicitRootAdmin($account, $rootId) || $this->canAccessAdminForRoot($account, $rootId)) {
        continue;
      }
      $rootGroup = $groupStorage->load($rootId);
      if (!$rootGroup instanceof GroupInterface
        || !$this->hasStaffJurisdictionMembership($rootGroup, $account)) {
        return FALSE;
      }
    }

    return TRUE;
  }

  /**
   * Checks whether an account holds staff-level permissions on a jurisdiction.
   */
  private function hasStaffJurisdictionMembership(GroupInterface $jurGroup, AccountInterface $account): bool {
    if (!GroupMembership::loadSingle($jurGroup, $account) instanceof GroupRelationshipInterface) {
      return FALSE;
    }

    return $jurGroup->hasPermission('update any group_node:service_request entity', $account)
      || $jurGroup->hasPermission('view unpublished group_node:service_request entity', $account)
      || $jurGroup->hasPermission('administer group', $account)
      || $jurGroup->hasPermission('administer members', $account);
  }

  /**
   * Asserts view access or throws AreaAccessDeniedException.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Account to check.
   * @param int $rootJurisdictionId
   *   Root jurisdiction ID.
   */
  public function assertCanView(AccountInterface $account, int $rootJurisdictionId): void {
    if (!$this->canView($account, $rootJurisdictionId)) {
      throw new AreaAccessDeniedException('Not authorized to view area sets for this root jurisdiction.');
    }
  }

  /**
   * Asserts edit access or throws AreaAccessDeniedException.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Account to check.
   * @param int $rootJurisdictionId
   *   Root jurisdiction ID.
   */
  public function assertCanEdit(AccountInterface $account, int $rootJurisdictionId): void {
    if (!$this->canEdit($account, $rootJurisdictionId)) {
      throw new AreaAccessDeniedException('Not authorized to edit area sets for this root jurisdiction.');
    }
  }

  /**
   * Asserts publish/restore access or throws AreaAccessDeniedException.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Account to check.
   * @param int $rootJurisdictionId
   *   Root jurisdiction ID.
   */
  public function assertCanPublish(AccountInterface $account, int $rootJurisdictionId): void {
    if (!$this->canPublish($account, $rootJurisdictionId)) {
      throw new AreaAccessDeniedException('Not authorized to publish or restore area sets for this root jurisdiction.');
    }
  }

  /**
   * Asserts any administrative area access (view, edit, or publish) on a root.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Account to check.
   * @param int $rootJurisdictionId
   *   Root jurisdiction ID.
   */
  public function assertCanAccessAdminForRoot(AccountInterface $account, int $rootJurisdictionId): void {
    if (!$this->canAccessAdminForRoot($account, $rootJurisdictionId)) {
      throw new AreaAccessDeniedException('Not authorized to access area sets for this root jurisdiction.');
    }
  }

  /**
   * Lists all root jurisdictions the account may access in Areas admin.
   *
   * Uses accessCheck(TRUE) for admin listing compliance.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Account requesting the list.
   *
   * @return \Drupal\group\Entity\GroupInterface[]
   *   Accessible root jurisdiction groups keyed by group ID.
   */
  public function loadAccessibleRootJurisdictions(AccountInterface $account): array {
    $jurType = $this->getJurisdictionGroupType();
    $groupStorage = $this->entityTypeManager->getStorage('group');

    $switched = (int) $account->id() !== (int) $this->currentUser->id();
    if ($switched) {
      $this->accountSwitcher->switchTo($account);
    }
    try {
      $ids = $groupStorage->getQuery()
        ->accessCheck(TRUE)
        ->condition('type', $jurType)
        ->execute();
    }
    finally {
      if ($switched) {
        $this->accountSwitcher->switchBack();
      }
    }

    if ($ids === []) {
      return [];
    }

    $result = [];
    foreach ($groupStorage->loadMultiple($ids) as $group) {
      if (!$group instanceof GroupInterface) {
        continue;
      }
      $gid = (int) $group->id();
      if ($this->isRootJurisdictionGroup($group)
        && $group->access('view', $account, TRUE)->isAllowed()
        && $this->canAccessAdminForRoot($account, $gid)) {
        $result[$gid] = $group;
      }
    }

    ksort($result);
    return $result;
  }

  /**
   * Verifies that $rootJurisdictionId is a real, parentless root jurisdiction.
   *
   * @param int $rootJurisdictionId
   *   Candidate group ID.
   *
   * @return bool
   *   TRUE if the group exists, is a jurisdiction, and has no parent.
   */
  public function isVerifiedRootJurisdiction(int $rootJurisdictionId): bool {
    if ($rootJurisdictionId <= 0) {
      return FALSE;
    }

    $resolved = $this->strictHierarchyResolver->getRootJurisdictionId($rootJurisdictionId);
    if ($resolved !== $rootJurisdictionId) {
      return FALSE;
    }

    $group = $this->entityTypeManager->getStorage('group')->load($rootJurisdictionId);
    return $group instanceof GroupInterface && $this->isRootJurisdictionGroup($group);
  }

  /**
   * Shared strict root-permission verification helper.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Account to check.
   * @param int $rootJurisdictionId
   *   Root jurisdiction group ID.
   * @param string $requiredPermission
   *   Exact Drupal permission required for this operation.
   *
   * @return bool
   *   TRUE when authorized.
   */
  private function hasRootPermission(AccountInterface $account, int $rootJurisdictionId, string $requiredPermission): bool {
    if (!$this->isVerifiedRootJurisdiction($rootJurisdictionId)) {
      return FALSE;
    }

    if (!$account->hasPermission($requiredPermission)) {
      return FALSE;
    }

    return $this->isExplicitRootAdmin($account, $rootJurisdictionId);
  }

  /**
   * Checks explicit root-level admin membership (excludes sub-jur admins).
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Account to verify.
   * @param int $rootJurisdictionId
   *   Verified root jurisdiction group ID.
   *
   * @return bool
   *   TRUE when the account holds an explicit admin role on the root group.
   */
  private function isExplicitRootAdmin(AccountInterface $account, int $rootJurisdictionId): bool {
    if ($account->isAnonymous()) {
      return FALSE;
    }

    $group = $this->entityTypeManager->getStorage('group')->load($rootJurisdictionId);
    if (!$group instanceof GroupInterface || !$this->isRootJurisdictionGroup($group)) {
      return FALSE;
    }

    $membership = GroupMembership::loadSingle($group, $account);
    if (!$membership instanceof GroupRelationshipInterface) {
      return FALSE;
    }

    $jurType = $group->bundle();
    $allowedRoles = array_unique([
      $jurType . '-tenant_admin',
      $jurType . '-admin',
      'jur-tenant_admin',
      'jur-admin',
    ]);

    // Inspect ONLY explicitly assigned individual group roles on the
    // membership entity, never implicit insider roles or plain membership.
    $assignedRoleIds = array_column($membership->get('group_roles')->getValue(), 'target_id');
    return array_intersect($assignedRoleIds, $allowedRoles) !== [];
  }

  /**
   * Checks whether a loaded group entity is a root jurisdiction (no parent).
   *
   * @param \Drupal\group\Entity\GroupInterface $group
   *   Group entity.
   *
   * @return bool
   *   TRUE when bundle matches jurisdiction type and parent field is empty.
   */
  private function isRootJurisdictionGroup(GroupInterface $group): bool {
    if ($group->bundle() !== $this->getJurisdictionGroupType()) {
      return FALSE;
    }
    if ($group->hasField('field_parent_jurisdiction') && !$group->get('field_parent_jurisdiction')->isEmpty()) {
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Builds the verified ancestor chain from $startJurId up to $rootId.
   *
   * Stops at $rootId (inclusive) and returns [$rootId] if $startJurId does not
   * belong to $rootId's verified tree.
   *
   * @return int[]
   *   Unique jurisdiction IDs along the upward chain.
   */
  private function buildVerifiedAncestorChain(int $startJurId, int $rootId): array {
    if ($this->strictHierarchyResolver->getRootJurisdictionId($startJurId) !== $rootId) {
      return [$rootId];
    }

    $groupStorage = $this->entityTypeManager->getStorage('group');
    $chain = [];
    $visited = [];
    $currentId = $startJurId;
    while ($currentId > 0 && !isset($visited[$currentId])) {
      $visited[$currentId] = TRUE;
      $chain[] = $currentId;
      if ($currentId === $rootId) {
        break;
      }
      $group = $groupStorage->load($currentId);
      if (!$group instanceof GroupInterface
        || !$group->hasField('field_parent_jurisdiction')
        || $group->get('field_parent_jurisdiction')->isEmpty()) {
        break;
      }
      $currentId = (int) $group->get('field_parent_jurisdiction')->target_id;
    }

    if (!in_array($rootId, $chain, TRUE)) {
      $chain[] = $rootId;
    }
    return $chain;
  }

  /**
   * Returns the configured jurisdiction group bundle machine name.
   *
   * Mirrors JurisdictionHierarchyResolver::getJurisdictionGroupType() so custom
   * jurisdiction bundles behave identically across both services.
   *
   * @return string
   *   Group type ID (default 'jur').
   */
  private function getJurisdictionGroupType(): string {
    $configured = $this->configFactory->get('markaspot_open311.settings')->get('jurisdiction_group_type');
    return is_string($configured) && $configured !== '' ? $configured : 'jur';
  }

}
