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
      // Match hook_taxonomy_term_access(): elevated jurisdiction staff may view
      // unpublished terms in their inherited taxonomy catalog plus unassigned
      // shared terms, whether or not markaspot_tenant_admin is enabled.
      $tenant_admin_enabled = $modules->moduleExists('markaspot_tenant_admin');
      $staff_ids = TenantAdminHelper::getUserStaffJurisdictionIds($account);
      $jurisdiction_ids = [];
      $vocabularies = ['service_status', 'service_category'];
      if ($tenant_admin_enabled) {
        $vocabularies[] = 'internal_status';
      }
      if ($staff_ids !== []) {
        $resolver = \Drupal::service('markaspot_group.hierarchy_resolver');
        foreach ($staff_ids as $id) {
          $jurisdiction_ids = array_merge($jurisdiction_ids, $resolver->getTermJurisdictionIds($id));
        }
        $jurisdiction_ids = array_values(array_unique(array_map('intval', $jurisdiction_ids)));
      }
      if ($jurisdiction_ids !== []) {
        $subset = new EntityConditionGroup('AND', [
          new EntityCondition('vid', $vocabularies, 'IN'),
          new EntityConditionGroup('OR', [
            new EntityCondition('field_jurisdiction.target_id', $jurisdiction_ids, 'IN'),
            new EntityCondition('field_jurisdiction.target_id', NULL, 'IS NULL'),
          ]),
        ]);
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
