<?php

declare(strict_types=1);

namespace Drupal\markaspot_nuxt\JsonApi;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\jsonapi\Access\TemporaryQueryGuard;
use Drupal\jsonapi\Query\Filter;

/**
 * Widens Core's access subsets for the entities of a collection only.
 *
 * The guards of this module add subsets for Group members to Core's
 * published/own subset. That is safe for the queried entities, because the
 * template rules and Group's query access constrain them as well. Both only
 * cover the queried table. For an entity that a filter reaches through a
 * reference, node grants alone remain, and those may ignore the publication
 * status. So references keep Core's subset.
 *
 * Up to Drupal 11.4.14 Core uses applyAccessConditions() for both and passes a
 * prefix for references. Since 11.4.15 it calls applyAccessConditions() for the
 * queried entities only and getAccessCondition() for each reference.
 *
 * @internal Kept alongside the existing Core EntityResource integration.
 * @phpstan-ignore classExtendsInternalClass.classExtendsInternalClass
 */
abstract class RootSubsetQueryGuard extends TemporaryQueryGuard {

  /**
   * {@inheritdoc}
   */
  protected static function applyAccessConditions(QueryInterface $query, $entity_type_id, $field_prefix, CacheableMetadata $cacheability) {
    if ($field_prefix !== NULL) {
      // A reference on an older core. It asks getAccessCondition() below.
      parent::applyAccessConditions($query, $entity_type_id, $field_prefix, $cacheability);
      return;
    }
    // "parent::" keeps the called guard, and with it the subsets it adds in
    // getAccessConditionForKnownSubsets().
    $condition = parent::getAccessCondition($entity_type_id, $cacheability);
    if ($condition !== NULL) {
      $query->condition((new Filter($condition))->queryCondition($query));
    }
  }

  /**
   * Gets the access condition of an entity reached through a reference.
   *
   * {@inheritdoc}
   */
  protected static function getAccessCondition($entity_type_id, CacheableMetadata $cacheability) {
    // Unlike "parent::", naming the class drops the called guard: Core
    // decides alone, without the subsets for Group members.
    return TemporaryQueryGuard::getAccessCondition($entity_type_id, $cacheability);
  }

}
