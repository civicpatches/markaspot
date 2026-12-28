<?php

declare(strict_types=1);

namespace Drupal\markaspot_nuxt\JsonApi;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\jsonapi\JsonApiFilter;
use Drupal\jsonapi\Query\EntityCondition;
use Drupal\jsonapi\Query\EntityConditionGroup;
use Drupal\jsonapi\Query\Filter;

/**
 * Includes Group-authorised drafts in JSON:API's filter subsets.
 *
 * Core's published/own subsets do not model Group permissions. Add only the
 * service requests in organisations or jurisdictions with draft permission.
 * Node query access and Core's referenced-entity filter guards still apply.
 *
 * @internal Kept alongside the existing Core EntityResource integration.
 * @phpstan-ignore classExtendsInternalClass.classExtendsInternalClass
 */
final class OrganisationQueryGuard extends RootSubsetQueryGuard {

  /**
   * {@inheritdoc}
   */
  protected static function applyAccessConditions(QueryInterface $query, $entity_type_id, $field_prefix, CacheableMetadata $cacheability) {
    parent::applyAccessConditions($query, $entity_type_id, $field_prefix, $cacheability);
    // References get the scope from getAccessCondition(). Intersect the root
    // independently of client conjunctions, for result rows and COUNT alike.
    $scope = $field_prefix === NULL ? self::getPrivateFilterScope($entity_type_id, $cacheability) : NULL;
    if ($scope !== NULL) {
      $query->condition((new Filter($scope))->queryCondition($query));
    }
  }

  /**
   * {@inheritdoc}
   */
  protected static function getAccessCondition($entity_type_id, CacheableMetadata $cacheability) {
    $condition = parent::getAccessCondition($entity_type_id, $cacheability);
    $scope = self::getPrivateFilterScope($entity_type_id, $cacheability);
    if ($condition === NULL || $scope === NULL) {
      return $condition ?? $scope;
    }
    return new EntityConditionGroup('AND', [$condition, $scope]);
  }

  /**
   * Gets the reports that a filter on a private field may look at.
   *
   * @return \Drupal\jsonapi\Query\EntityConditionGroup|null
   *   The condition, or NULL if the request filters by no private field.
   *
   * @see _markaspot_group_enable_private_service_request_filter_scope()
   */
  private static function getPrivateFilterScope(string $entity_type_id, CacheableMetadata $cacheability): ?EntityConditionGroup {
    $scope = \Drupal::requestStack()->getCurrentRequest()?->attributes->get('_markaspot_private_organisation_filter_scope');
    if ($entity_type_id !== 'node' || !is_array($scope)) {
      return NULL;
    }
    $cacheability->addCacheContexts(['user', 'user.permissions', 'user.node_grants:view']);
    $cacheability->addCacheTags(['group_list']);
    $cacheability->setCacheMaxAge(0);

    $allowed = [];
    if (!empty($scope['elevated_jurisdiction_ids'])) {
      $allowed[] = new EntityCondition('field_jurisdiction.target_id', $scope['elevated_jurisdiction_ids'], 'IN');
    }
    foreach ($scope['organisation_scopes'] ?? [] as $pair) {
      if (!empty($pair['jurisdiction_ids']) && !empty($pair['organisation_ids'])) {
        $allowed[] = new EntityConditionGroup('AND', [
          new EntityCondition('field_jurisdiction.target_id', $pair['jurisdiction_ids'], 'IN'),
          new EntityCondition('field_organisation.target_id', $pair['organisation_ids'], 'IN'),
        ]);
      }
    }
    return $allowed === []
      ? new EntityConditionGroup('AND', [new EntityCondition('nid', 0)])
      : new EntityConditionGroup('OR', $allowed);
  }

  /**
   * {@inheritdoc}
   */
  protected static function getAccessConditionForKnownSubsets(EntityTypeInterface $entity_type, AccountInterface $account, CacheableMetadata $cacheability) {
    $condition = parent::getAccessConditionForKnownSubsets($entity_type, $account, $cacheability);
    if ($condition === NULL || $entity_type->id() !== 'node') {
      return $condition;
    }

    if (!$account->isAuthenticated() || !$account->hasPermission('access content')) {
      return $condition;
    }
    // Adding a subset must never override an explicit module veto.
    $access = static::getAccessResultsFromEntityFilterHook($entity_type, $account);
    $cacheability->addCacheableDependency($access[JsonApiFilter::AMONG_ALL]);
    if ($access[JsonApiFilter::AMONG_ALL]->isForbidden()) {
      return $condition;
    }
    $grants = node_access_grants('view', $account);
    $scope_conditions = [];
    foreach ([
      'markaspot_contractor_organisation' => 'field_organisation.target_id',
      'markaspot_jurisdiction' => 'field_jurisdiction.target_id',
    ] as $realm => $field) {
      if (!empty($grants[$realm])) {
        $scope_conditions[] = new EntityCondition($field, $grants[$realm], 'IN');
      }
    }
    if ($scope_conditions === []) {
      return $condition;
    }
    $cacheability->addCacheContexts(['user', 'user.permissions', 'user.node_grants:view']);
    // Effective Group permissions and memberships can change independently of
    // Drupal roles. Avoid caching a response with a stale Group subset.
    $cacheability->setCacheMaxAge(0);

    return new EntityConditionGroup('OR', [
      $condition,
      new EntityConditionGroup('AND', [
        new EntityCondition('type', 'service_request'),
        new EntityConditionGroup('OR', $scope_conditions),
      ]),
    ]);
  }

}
