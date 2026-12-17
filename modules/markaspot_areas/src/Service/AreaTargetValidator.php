<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\group\Entity\GroupInterface;
use Drupal\markaspot_areas\Model\AreaRule;
use Drupal\markaspot_group\Service\JurisdictionHierarchyResolverInterface;
use Drupal\taxonomy\TermInterface;

/**
 * Single source of truth for validating area routing targets and ECA safety.
 *
 * Used identically by administrative target pickers, saveDraft(), publish(),
 * and runtime AreaResolver::resolve() so a rule target accepted on publish is
 * guaranteed to pass _markaspot_group_filter_organisation_field_by_jurisdiction
 * for every jurisdiction in the root tree.
 */
final class AreaTargetValidator {

  /**
   * Constructs an AreaTargetValidator.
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
   *   Account switcher for account-aware accessCheck(TRUE) queries.
   * @param \Drupal\markaspot_areas\Service\AreaAccessPolicy $accessPolicy
   *   Central root-jurisdiction authorization policy.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly JurisdictionHierarchyResolverInterface $strictHierarchyResolver,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly AccountProxyInterface $currentUser,
    private readonly AccountSwitcherInterface $accountSwitcher,
    private readonly AreaAccessPolicy $accessPolicy,
  ) {}

  /**
   * Validates whether a rule's target ORG is eligible at publish/runtime.
   *
   * Mirrors _markaspot_group_org_group_matches_jurisdiction() strictly and
   * additionally requires the target ORG to be published and match its UUID.
   *
   * @param \Drupal\markaspot_areas\Model\AreaRule $rule
   *   Rule whose target ORG is checked.
   * @param int $rootJurisdictionId
   *   Owning root jurisdiction group ID.
   * @param int|null $effectiveJurisdictionId
   *   Optional effective jurisdiction ID (runtime check); when NULL (publish
   *   time), the ORG must be scoped directly to $rootJurisdictionId so it
   *   remains valid regardless of jurisdiction_field_strategy ('root' or
   *   'most_specific').
   *
   * @return string|null
   *   NULL if valid; otherwise a machine-readable error code.
   */
  public function validateTargetOrganisation(AreaRule $rule, int $rootJurisdictionId, ?int $effectiveJurisdictionId = NULL): ?string {
    if ($rule->targetOrgGid <= 0 || $rule->targetOrgUuid === '') {
      return 'missing_target_org';
    }

    $group = $this->entityTypeManager->getStorage('group')->load($rule->targetOrgGid);
    if (!$group instanceof GroupInterface) {
      return 'target_org_missing';
    }

    if ($group->bundle() !== $this->getOrgGroupType()) {
      return 'target_org_wrong_type';
    }

    if ($group->uuid() !== $rule->targetOrgUuid) {
      return 'target_org_uuid_mismatch';
    }

    if (!$group->isPublished()) {
      return 'target_org_unpublished';
    }

    if (!$group->hasField('field_jurisdiction') || $group->get('field_jurisdiction')->isEmpty()) {
      return 'target_org_unscoped';
    }

    $orgJurId = (int) $group->get('field_jurisdiction')->target_id;
    $orgRootId = $this->strictHierarchyResolver->getRootJurisdictionId($orgJurId);
    if ($orgRootId !== $rootJurisdictionId) {
      return 'target_org_foreign_tenant';
    }

    if ($effectiveJurisdictionId === NULL) {
      // Publish-time guarantee: root-scoped ORGs pass the group filter under
      // both 'root' and 'most_specific' jurisdiction_field_strategy modes.
      if ($orgJurId !== $rootJurisdictionId) {
        return 'target_org_not_root_scoped';
      }
      return NULL;
    }

    // Runtime parity with _markaspot_group_org_group_matches_jurisdiction().
    if ($orgJurId !== $effectiveJurisdictionId && $orgJurId !== $rootJurisdictionId) {
      return 'target_org_jurisdiction_mismatch';
    }

    return NULL;
  }

  /**
   * Validates category term IDs against the root jurisdiction scope.
   *
   * @param int[] $categoryTids
   *   Term IDs to check.
   * @param int $rootJurisdictionId
   *   Owning root jurisdiction group ID.
   *
   * @return array<int, string>
   *   Map of invalid tid => error code (empty when all valid).
   */
  public function validateCategoryTerms(array $categoryTids, int $rootJurisdictionId): array {
    if ($categoryTids === []) {
      return [];
    }

    $termStorage = $this->entityTypeManager->getStorage('taxonomy_term');
    $loaded = $termStorage->loadMultiple($categoryTids);
    $errors = [];

    foreach ($categoryTids as $tid) {
      $term = $loaded[$tid] ?? NULL;
      if (!$term instanceof TermInterface) {
        $errors[$tid] = 'category_missing';
        continue;
      }
      if ($term->bundle() !== 'service_category') {
        $errors[$tid] = 'category_wrong_vocabulary';
        continue;
      }
      if (!$term->isPublished()) {
        $errors[$tid] = 'category_unpublished';
        continue;
      }
      if ($term->hasField('field_jurisdiction') && !$term->get('field_jurisdiction')->isEmpty()) {
        $termJurIds = array_map(
          'intval',
          array_column($term->get('field_jurisdiction')->getValue(), 'target_id')
        );
        $belongsToRoot = FALSE;
        foreach ($termJurIds as $termJurId) {
          if ($this->strictHierarchyResolver->getRootJurisdictionId($termJurId) === $rootJurisdictionId) {
            $belongsToRoot = TRUE;
            break;
          }
        }
        if (!$belongsToRoot) {
          $errors[$tid] = 'category_foreign_tenant';
        }
      }
    }

    return $errors;
  }

  /**
   * Checks whether any active ECA assignment/notification model conflicts.
   *
   * Mirrors markaspot_group's ECA detection so both process_apply_group and
   * custom ECA models running service_request_sync_organisations block
   * publication rather than racing area routing or sending synchronous emails.
   *
   * @return bool
   *   TRUE if a conflicting legacy assignment/notification ECA is active.
   */
  public function hasConflictingLegacyAssignmentEca(): bool {
    $legacyConfig = $this->configFactory->get('eca.eca.process_apply_group');
    if (!$legacyConfig->isNew() && $legacyConfig->get('status') === TRUE) {
      return TRUE;
    }

    foreach ($this->configFactory->listAll('eca.eca.') as $configName) {
      $config = $this->configFactory->get($configName);
      if ($config->get('status') !== TRUE) {
        continue;
      }
      $actions = $config->get('actions');
      if (!is_array($actions)) {
        continue;
      }
      foreach ($actions as $action) {
        if (is_array($action) && (($action['plugin'] ?? '') === 'service_request_sync_organisations')) {
          return TRUE;
        }
      }
    }

    return FALSE;
  }

  /**
   * Loads published root-scoped organisation groups for admin UI selection.
   *
   * Uses accessCheck(TRUE) and explicit entity view access.
   *
   * @param int $rootJurisdictionId
   *   Verified root jurisdiction ID.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   Acting account (defaults to current user).
   *
   * @return \Drupal\group\Entity\GroupInterface[]
   *   Eligible organisation groups keyed by GID.
   */
  public function loadEligibleOrganisationsForAdmin(int $rootJurisdictionId, ?AccountInterface $account = NULL): array {
    $actor = $account ?? $this->currentUser->getAccount();
    $this->accessPolicy->assertCanAccessAdminForRoot($actor, $rootJurisdictionId);
    $orgType = $this->getOrgGroupType();
    $storage = $this->entityTypeManager->getStorage('group');

    $switched = (int) $actor->id() !== (int) $this->currentUser->id();
    if ($switched) {
      $this->accountSwitcher->switchTo($actor);
    }
    try {
      $ids = $storage->getQuery()
        ->accessCheck(TRUE)
        ->condition('type', $orgType)
        ->condition('status', 1)
        ->condition('field_jurisdiction', $rootJurisdictionId)
        ->sort('label', 'ASC')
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
    foreach ($storage->loadMultiple($ids) as $group) {
      if ($group instanceof GroupInterface && $group->access('view', $actor, TRUE)->isAllowed()) {
        $result[(int) $group->id()] = $group;
      }
    }
    return $result;
  }

  /**
   * Loads service_category terms eligible for a root jurisdiction for admin UI.
   *
   * Uses accessCheck(TRUE) and explicit entity view access.
   *
   * @param int $rootJurisdictionId
   *   Verified root jurisdiction ID.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   Acting account (defaults to current user).
   *
   * @return \Drupal\taxonomy\TermInterface[]
   *   Eligible terms keyed by TID.
   */
  public function loadEligibleCategoriesForAdmin(int $rootJurisdictionId, ?AccountInterface $account = NULL): array {
    $actor = $account ?? $this->currentUser->getAccount();
    $this->accessPolicy->assertCanAccessAdminForRoot($actor, $rootJurisdictionId);
    $storage = $this->entityTypeManager->getStorage('taxonomy_term');

    $switched = (int) $actor->id() !== (int) $this->currentUser->id();
    if ($switched) {
      $this->accountSwitcher->switchTo($actor);
    }
    try {
      $ids = $storage->getQuery()
        ->accessCheck(TRUE)
        ->condition('vid', 'service_category')
        ->condition('status', 1)
        ->sort('weight', 'ASC')
        ->sort('name', 'ASC')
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
    foreach ($storage->loadMultiple($ids) as $term) {
      if (!$term instanceof TermInterface || !$term->access('view', $actor, TRUE)->isAllowed()) {
        continue;
      }
      if (!$term->hasField('field_jurisdiction') || $term->get('field_jurisdiction')->isEmpty()) {
        $result[(int) $term->id()] = $term;
        continue;
      }
      $termJurIds = array_map(
        'intval',
        array_column($term->get('field_jurisdiction')->getValue(), 'target_id')
      );
      foreach ($termJurIds as $termJurId) {
        if ($this->strictHierarchyResolver->getRootJurisdictionId($termJurId) === $rootJurisdictionId) {
          $result[(int) $term->id()] = $term;
          break;
        }
      }
    }

    return $result;
  }

  /**
   * Returns the configured organisation group bundle machine name.
   *
   * @return string
   *   Group type ID (default 'org').
   */
  private function getOrgGroupType(): string {
    $configured = $this->configFactory->get('markaspot_group.settings')->get('org_group_type');
    return is_string($configured) && $configured !== '' ? $configured : 'org';
  }

}
