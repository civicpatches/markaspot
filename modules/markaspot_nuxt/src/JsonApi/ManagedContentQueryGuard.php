<?php

declare(strict_types=1);

namespace Drupal\markaspot_nuxt\JsonApi;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\jsonapi\Access\TemporaryQueryGuard;
use Drupal\jsonapi\JsonApiFilter;
use Drupal\jsonapi\Query\EntityCondition;
use Drupal\jsonapi\Query\EntityConditionGroup;
use Drupal\markaspot_group\Service\TenantAdminHelper;

/**
 * Mirrors scoped draft access for managed template and taxonomy collections.
 *
 * @internal Used only for the corresponding root resource collections.
 * @phpstan-ignore classExtendsInternalClass.classExtendsInternalClass
 */
final class ManagedContentQueryGuard extends TemporaryQueryGuard {

  /**
   * {@inheritdoc}
   */
  protected static function applyAccessConditions(QueryInterface $query, $entity_type_id, $field_prefix, CacheableMetadata $cacheability) {
    if ($field_prefix !== NULL) {
      // Root query grants cannot protect traversed entity references.
      TemporaryQueryGuard::applyAccessConditions($query, $entity_type_id, $field_prefix, $cacheability);
      return;
    }
    parent::applyAccessConditions($query, $entity_type_id, $field_prefix, $cacheability);
  }

  /**
   * {@inheritdoc}
   */
  protected static function getAccessConditionForKnownSubsets(EntityTypeInterface $entity_type, AccountInterface $account, CacheableMetadata $cacheability) {
    $condition = parent::getAccessConditionForKnownSubsets($entity_type, $account, $cacheability);
    if ($condition === NULL || !$account->isAuthenticated()) {
      return $condition;
    }
    $access = static::getAccessResultsFromEntityFilterHook($entity_type, $account);
    $cacheability->addCacheableDependency($access[JsonApiFilter::AMONG_ALL]);
    if ($access[JsonApiFilter::AMONG_ALL]->isForbidden()) {
      return $condition;
    }
    $modules = \Drupal::moduleHandler();
    $subset = NULL;
    if ($entity_type->id() === 'node'
      && $account->hasPermission('access content')
      && $modules->moduleExists('markaspot_boilerplate')) {
      // BoilerplateAccess::alterQuery applies publication, exact jurisdiction,
      // organisation and template-type restrictions before counts and paging.
      $subset = new EntityCondition('type', 'boilerplate');
    }
    elseif ($entity_type->id() === 'taxonomy_term' && $modules->moduleExists('markaspot_group')) {
      // Match hook_taxonomy_term_access() per vocabulary:
      // - service_category uses unified elevated-staff inherited scope whether
      //   or not markaspot_tenant_admin is enabled;
      // - service_status / internal_status preserve their existing policies.
      $tenant_admin_enabled = $modules->moduleExists('markaspot_tenant_admin');
      $resolver = NULL;
      $expand_ids = static function (array $ids) use (&$resolver): array {
        if ($ids === []) {
          return [];
        }
        $resolver ??= \Drupal::service('markaspot_group.hierarchy_resolver');
        $expanded = [];
        foreach ($ids as $id) {
          $expanded = array_merge($expanded, $resolver->getTermJurisdictionIds((int) $id));
        }
        return array_values(array_unique(array_map('intval', $expanded)));
      };

      $subsets = [];

      // 1. Unified elevated-staff scope for service_category.
      $category_jur_ids = $expand_ids(TenantAdminHelper::getUserStaffJurisdictionIds($account));
      if ($category_jur_ids !== []) {
        $subsets[] = new EntityConditionGroup('AND', [
          new EntityCondition('vid', ['service_category'], 'IN'),
          new EntityConditionGroup('OR', [
            new EntityCondition('field_jurisdiction.target_id', $category_jur_ids, 'IN'),
            new EntityCondition('field_jurisdiction.target_id', NULL, 'IS NULL'),
          ]),
        ]);
      }

      // 2. Pre-existing policy for service_status (and internal_status when
      // markaspot_tenant_admin is enabled).
      $status_vocabs = $tenant_admin_enabled
        ? ['service_status', 'internal_status']
        : ['service_status'];
      $status_jur_ids = $tenant_admin_enabled
        ? $expand_ids(TenantAdminHelper::getUserMemberJurisdictionIds($account))
        : (in_array('tenant_admin', $account->getRoles(), TRUE)
          ? array_values(array_unique(array_map('intval', TenantAdminHelper::getUserJurisdictionIds($account))))
          : []);
      if ($status_jur_ids !== []) {
        $subsets[] = new EntityConditionGroup('AND', [
          new EntityCondition('vid', $status_vocabs, 'IN'),
          new EntityConditionGroup('OR', [
            new EntityCondition('field_jurisdiction.target_id', $status_jur_ids, 'IN'),
            new EntityCondition('field_jurisdiction.target_id', NULL, 'IS NULL'),
          ]),
        ]);
      }

      if (count($subsets) === 1) {
        $subset = $subsets[0];
      }
      elseif (count($subsets) > 1) {
        $subset = new EntityConditionGroup('OR', $subsets);
      }
    }
    if ($subset === NULL) {
      return $condition;
    }
    $cacheability->addCacheContexts(['user', 'user.permissions']);
    // Memberships and Group permissions change independently of global roles.
    $cacheability->setCacheMaxAge(0);
    return new EntityConditionGroup('OR', [$condition, $subset]);
  }

}
