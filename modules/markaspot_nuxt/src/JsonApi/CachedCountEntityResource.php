<?php

declare(strict_types=1);

namespace Drupal\markaspot_nuxt\JsonApi;

use Drupal\Core\Http\Exception\CacheableBadRequestHttpException;
use Drupal\Component\Assertion\Inspector;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Entity\Query\Sql\Query;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\jsonapi\Access\TemporaryQueryGuard;
use Drupal\jsonapi\Controller\EntityResource;
use Drupal\jsonapi\JsonApiResource\Data;
use Drupal\jsonapi\JsonApiResource\IncludedData;
use Drupal\jsonapi\JsonApiResource\NullIncludedData;
use Drupal\jsonapi\JsonApiResource\ResourceObjectData;
use Drupal\jsonapi\Query\OffsetPage;
use Drupal\jsonapi\Query\Filter;
use Drupal\jsonapi\Query\Sort;
use Drupal\jsonapi\ResourceType\ResourceType;
use Drupal\jsonapi\Revisions\ResourceVersionRouteEnhancer;
use Drupal\group\Entity\GroupInterface;
use Drupal\markaspot_request_index\RequestIndexReader;
use Drupal\node\NodeInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Performance-optimised JSON:API collection handler for service_request.
 *
 * Caches collection reads and binds validated staff intake on creates.
 *
 * Collection overrides of @internal EntityResource methods:
 *
 * 1. getCollectionQuery() — wraps the query in a DeferredAccessQueryWrapper
 *    which runs a fast Phase-1 candidate fetch (no access joins, no aggregate
 *    sort) and then a narrow Phase-2 access-checked query. This reduces
 *    collection latency from 932-1439ms to ~2ms on a 155k-node tenant.
 *
 * 2. getCollectionCountQuery() — wraps the count query in a
 *    CountCacheQueryWrapper that caches the result per user+filter so the
 *    expensive count query is not re-run on every page navigation. With a
 *    countCap query parameter it counts at most countCap + 1 visible rows.
 *
 * 3. getCollection() — answers mapPoints=1 with the plain map points of every
 *    report the same query finds. Any other request goes to the parent.
 *
 * INTENTIONAL USE OF @internal API:
 * Drupal\jsonapi\Controller\EntityResource is marked @internal. We accept
 * this consciously because:
 * - The profile pins Core versions via the markaspot-cloud base image; any
 *   Core update goes through image CI and DDEV smoke tests before prod.
 * - The method signatures are extremely stable (unchanged since JSON:API was
 *   added to Core in 8.7).
 * - The performance gains (getCollection: ~1s → ~2ms; count: 4-6s cached)
 *   far outweigh the maintenance risk.
 *
 * When updating Core, verify these parent signatures remain unchanged:
 *   protected function getCollectionQuery(
 *     ResourceType $resource_type,
 *     array $params,
 *     CacheableMetadata $query_cacheability
 *   ): QueryInterface
 *   protected function getCollectionCountQuery(
 *     ResourceType $resource_type,
 *     array $params,
 *     CacheableMetadata $query_cacheability
 *   ): QueryInterface
 *   public function getCollection(
 *     ResourceType $resource_type,
 *     Request $request
 *   ): Response
 * getMapPoints() repeats the parent's parameter parsing and its handling of
 * filters on config entities; compare both with getCollection() as well.
 *
 * The create overrides must preserve Core validation before save and clear
 * the optional staff-intake object context on every exit.
 *
 * @internal This class is part of the markaspot_nuxt module internals.
 *
 * @phpstan-ignore classExtendsInternalClass.classExtendsInternalClass
 */
final class CachedCountEntityResource extends EntityResource {

  /**
   * Largest countCap a request may ask for.
   *
   * @var int
   */
  private const MAX_COUNT_CAP = 10000;

  /**
   * Whether Core's query guard secures sorted queries, once detected.
   */
  private static ?bool $coreSecuresSortedQueries = NULL;

  /**
   * Clears the primary-object binding on every create exit, including errors.
   */
  public function createIndividual(ResourceType $resource_type, Request $request) {
    try {
      return parent::createIndividual($resource_type, $request);
    }
    finally {
      // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection (Core controller constructor remains compatible)
      if (\Drupal::hasService('markaspot_dashboard.staff_intake_context')) {
        // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection
        \Drupal::service('markaspot_dashboard.staff_intake_context')->clear($request);
      }
    }
  }

  /**
   * Attaches the required internal remark to a bulk organisation change.
   *
   * Core still authorizes, validates and saves the complete resource update.
   * Single-report responsibility actions use their existing dedicated routes.
   */
  public function patchIndividual(ResourceType $resource_type, EntityInterface $entity, Request $request) {
    if ($entity instanceof NodeInterface && $entity->bundle() === 'service_request'
      && $entity->hasField('field_organisation') && $entity->hasField('field_jurisdiction')) {
      $body = json_decode($request->getContent(), TRUE);
      $relationships = $body['data']['relationships'] ?? [];
      $organisation_field = $resource_type->getPublicName('field_organisation');
      if (is_array($relationships) && array_key_exists($organisation_field, $relationships)
        && $entity->get('field_organisation')->access('edit', $this->user)
        && $this->requiresBulkAssignmentNote($resource_type, $entity, $relationships)) {
        return $this->patchOrganisationWithNote($resource_type, $entity, $request, $body, $organisation_field);
      }
    }
    return parent::patchIndividual($resource_type, $entity, $request);
  }

  /**
   * Checks both tenant policies if the jurisdiction changes.
   */
  private function requiresBulkAssignmentNote(ResourceType $resource_type, NodeInterface $node, array $relationships): bool {
    // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection (Core controller constructor remains compatible)
    $resolver = \Drupal::service('markaspot_nuxt.feature_scope_resolver');
    $jurisdiction = $node->get('field_jurisdiction')->entity;
    if ($jurisdiction instanceof GroupInterface
      && $resolver->isEnabledEffective('bulkAssignmentNoteRequired', $jurisdiction, FALSE)) {
      return TRUE;
    }

    $field = $resource_type->getPublicName('field_jurisdiction');
    $target = $relationships[$field]['data'] ?? NULL;
    if (!is_array($target) || !$node->get('field_jurisdiction')->access('edit', $this->user)) {
      return FALSE;
    }
    $ids = array_filter(array_column(isset($target['id']) ? [$target] : $target, 'id'), 'is_string');
    if ($ids === []) {
      return FALSE;
    }
    foreach ($this->entityTypeManager->getStorage('group')->loadByProperties(['uuid' => $ids, 'type' => 'jur']) as $new_jurisdiction) {
      if ($new_jurisdiction instanceof GroupInterface
        && $new_jurisdiction->access('view', $this->user)
        && $resolver->isEnabledEffective('bulkAssignmentNoteRequired', $new_jurisdiction, FALSE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Serializes note-aware resource updates and stages the note for Core's save.
   */
  private function patchOrganisationWithNote(ResourceType $resource_type, NodeInterface $node, Request $request, array $body, string $organisation_field) {
    // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection (Core controller constructor remains compatible)
    $lock_backend = \Drupal::lock();
    $lock = 'markaspot_nuxt:bulk-responsibility:' . $node->id();
    if (!$lock_backend->acquire($lock)) {
      throw new ConflictHttpException('This responsibility is currently being updated. Please retry.');
    }

    try {
      $fresh = $this->entityTypeManager->getStorage('node')->loadUnchanged($node->id());
      $langcode = $node->language()->getId();
      if (!$fresh instanceof NodeInterface || !$fresh->hasTranslation($langcode)) {
        throw new ConflictHttpException('The report has changed. Please retry.');
      }
      $fresh = $fresh->getTranslation($langcode);
      if ($fresh->getRevisionId() !== $node->getRevisionId()
        || $fresh->get('field_organisation')->getValue() !== $node->get('field_organisation')->getValue()) {
        throw new ConflictHttpException('The report has changed. Please retry.');
      }
      if (!$fresh->access('update', $this->user)) {
        throw new AccessDeniedHttpException('The report may not be updated.');
      }

      $relationships = $body['data']['relationships'];
      if ($this->changesOrganisation($fresh, $relationships[$organisation_field]['data'] ?? NULL)) {
        $note = $body['meta']['bulk_assignment_note'] ?? NULL;
        if (!is_string($note) || trim($note) === '' || mb_strlen(trim($note)) > 2000) {
          throw new UnprocessableEntityHttpException('A note of 1 to 2000 characters is required for bulk reassignment.');
        }
        // Match the dashboard's permission for appending an internal remark.
        // Direct writes to the field remain subject to its own edit access.
        if (!$fresh->hasField('field_internal_remark') || !$this->user->hasPermission('manage dashboard notes')) {
          throw new AccessDeniedHttpException('An internal note may not be added.');
        }
        $remark_field = $resource_type->getPublicName('field_internal_remark');
        if (array_key_exists($remark_field, $relationships)
          || isset($body['data']['attributes'][$remark_field])) {
          throw new UnprocessableEntityHttpException('Existing notes cannot be replaced during bulk reassignment.');
        }
        $remark = $this->entityTypeManager->getStorage('paragraph')->create([
          'type' => 'internal_remark',
          'langcode' => $langcode,
          'field_internal_remark_text' => ['value' => trim($note), 'format' => 'plain_text'],
          'field_author' => $this->user->id(),
        ]);
        // The entity reference saves the new paragraph inside the node's
        // storage transaction. No note is written if Core rejects the patch.
        $fresh->get('field_internal_remark')->appendItem(['entity' => $remark]);
      }

      return parent::patchIndividual($resource_type, $fresh, $request);
    }
    finally {
      $lock_backend->release($lock);
    }
  }

  /**
   * Compares the relationship identifier set with the assigned organisations.
   */
  private function changesOrganisation(NodeInterface $node, mixed $data): bool {
    if ($data !== NULL && !is_array($data)) {
      // Let JSON:API handle malformed relationship data.
      return FALSE;
    }
    $identifiers = isset($data['id']) ? [$data] : ($data ?? []);
    $incoming = array_column($identifiers, 'id');
    if (count($incoming) !== count(array_unique($incoming))) {
      throw new UnprocessableEntityHttpException('Select each responsible organisation once.');
    }
    $current = array_map(
      static fn(EntityInterface $organisation): string => $organisation->uuid(),
      $node->get('field_organisation')->referencedEntities(),
    );
    sort($incoming, SORT_STRING);
    sort($current, SORT_STRING);
    return $incoming !== $current;
  }

  /**
   * Binds only Core's primary object after all validation has succeeded.
   *
   * Core calls this with the deserialized primary object before save() starts
   * its SQL transaction. A constraint could run before other constraints, so
   * consumption here deliberately follows the entire parent validation.
   */
  protected static function validate(EntityInterface $entity, ?array $field_names = NULL) {
    parent::validate($entity, $field_names);
    // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection (Core's validation method is static)
    if ($entity instanceof NodeInterface && \Drupal::hasService('markaspot_dashboard.staff_intake_ticket')) {
      // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection
      $request = \Drupal::requestStack()->getCurrentRequest();
      if ($request) {
        // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection
        \Drupal::service('markaspot_dashboard.staff_intake_ticket')->bindValidatedPrimary($request, $entity);
      }
    }
  }

  /**
   * {@inheritdoc}
   *
   * With mapPoints=1 the service request collection answers with plain map
   * points instead of JSON:API resources. Every other request, including one
   * with another mapPoints value, passes through unchanged.
   */
  public function getCollection(ResourceType $resource_type, Request $request) {
    if ($resource_type->getTypeName() === 'node--service_request' && self::requestWantsMapPoints($request)) {
      return $this->getMapPoints($resource_type, $request);
    }
    return parent::getCollection($resource_type, $request);
  }

  /**
   * Answers a collection request with the map points of all matching reports.
   *
   * The points come from the query of the list: same filter parsing, same
   * guard, same access checks. Sort and page are parsed like in the list and
   * then dropped, since neither changes which reports match.
   *
   * Two deliberate differences:
   * - Reports without a jurisdiction are left out. Entity access falls back to
   *   the jurisdiction of their category, which the query cannot see, so the
   *   query may return such a report although the account may not view it.
   * - The access-checked query runs directly, without the two-phase wrapper.
   *   The wrapper guesses a window of candidates to fill one page. A range as
   *   large as this one it hands to the same query unchanged, but whether all
   *   visible IDs come back should not depend on the limits it uses for that.
   *
   * The response is not cacheable on purpose: it is a plain JsonResponse, which
   * neither page cache stores.
   */
  private function getMapPoints(ResourceType $resource_type, Request $request): JsonResponse {
    // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection (Core decorator retains the parent's constructor contract)
    $builder = \Drupal::service('markaspot_nuxt.map_points_builder');
    assert($builder instanceof MapPointsBuilder);
    $builder->assertAccess();
    if ($request->query->has(ResourceVersionRouteEnhancer::RESOURCE_VERSION_QUERY_PARAMETER)) {
      // Earlier revisions have their own access rules.
      throw new BadRequestHttpException('mapPoints cannot be combined with resourceVersion.', NULL, 0, ['Cache-Control' => MapPointsBuilder::CACHE_CONTROL]);
    }

    $params = $this->getJsonApiParams($request, $resource_type);
    unset($params[Sort::KEY_NAME], $params[OffsetPage::KEY_NAME]);
    $query_cacheability = new CacheableMetadata();
    $query = $this->getCollectionQuery($resource_type, $params, $query_cacheability);
    if ($query instanceof DeferredAccessQueryWrapper) {
      $query = $query->getAccessCheckedQuery();
    }
    // The range counts reports, not joined rows: with a range Core groups an
    // entity query by entity, so several jurisdictions do not use it up.
    $query->exists('field_jurisdiction')->range(0, $builder->fetchLimit());

    try {
      $result = $this->executeQueryInRenderContext($query, $query_cacheability);
    }
    catch (\LogicException $e) {
      // Same answer as the list for a filter on a config entity type.
      if (preg_match('/^Getting the base fields is not supported for entity type (.*)\./', $e->getMessage(), $matches) !== 1) {
        throw $e;
      }
      $cacheability = (new CacheableMetadata())->addCacheContexts(['url.path', 'url.query_args:filter']);
      throw new CacheableBadRequestHttpException($cacheability, sprintf("Filtering on config entities is not supported by Drupal's entity API. You tried to filter on a %s config entity.", $matches[1]));
    }

    return new JsonResponse($builder->build($result), 200, ['Cache-Control' => MapPointsBuilder::CACHE_CONTROL]);
  }

  /**
   * {@inheritdoc}
   *
   * Wraps the collection query in a DeferredAccessQueryWrapper for
   * node--service_request resources. Other resource types pass through
   * unchanged.
   *
   * NO user-scope guard (unlike getCollectionCountQuery): the two-phase wrapper
   * does not cache anything, so there is no cache-flooding risk for anonymous
   * traffic. Phase 2 enforces the full access-checked query for every user,
   * making this safe for all roles including anonymous.
   *
   * IMPORTANT: getCollectionCountQuery() calls
   *   $this->getCollectionQuery(...)->range()->count()
   * so this method is also invoked from the count path. The wrapper handles
   * count() correctly by setting an isCount flag that causes execute() to
   * pass straight through to the inner query.
   */
  protected function getCollectionQuery(ResourceType $resource_type, array $params, CacheableMetadata $query_cacheability) {
    if (in_array($resource_type->getTypeName(), [
      'node--boilerplate',
      'taxonomy_term--service_status',
      'taxonomy_term--service_category',
      'taxonomy_term--internal_status',
    ], TRUE)) {
      return $this->getGuardedCollectionQuery($resource_type, $params, $query_cacheability, ManagedContentQueryGuard::class);
    }

    if ($resource_type->getTypeName() === 'group--org') {
      // Keep Core's bundle, paging and accessCheck(TRUE), with Group's query
      // grants as the root access guard. References keep Core's safeguards.
      return $this->getGuardedCollectionQuery($resource_type, $params, $query_cacheability, GroupRootQueryGuard::class);
    }

    if ($resource_type->getTypeName() !== 'node--service_request') {
      return parent::getCollectionQuery($resource_type, $params, $query_cacheability);
    }

    // The dashboard needs indexed numeric record order without exposing the
    // internal nid attribute. Validate request_id normally, then replace only
    // the explicitly requested virtual sort with the internal primary key.
    // The 400s below depend on the sort parameter; without this context a
    // rejected request would be cached for the whole collection route.
    $query_cacheability->addCacheContexts(['url.query_args:sort']);
    $record_order_positions = [];
    $localized_sort_positions = [];
    $localized_paths = [
      'category_order' => 'field_category.name',
      'status_order' => 'field_status.name',
      'organisation_order' => 'field_organisation.label',
      'address_order' => 'field_address.address_line1',
    ];
    if (($params[Sort::KEY_NAME] ?? NULL) instanceof Sort) {
      $sort_fields = array_values($params[Sort::KEY_NAME]->fields());
      foreach ($sort_fields as $position => &$sort_field) {
        if (($sort_field[Sort::PATH_KEY] ?? '') === 'request_order') {
          $record_order_positions[] = $position;
          $sort_field[Sort::PATH_KEY] = 'request_id';
        }
        elseif (isset($localized_paths[$sort_field[Sort::PATH_KEY] ?? ''])) {
          $localized_sort_positions[] = $position;
          $sort_field[Sort::PATH_KEY] = $localized_paths[$sort_field[Sort::PATH_KEY]];
        }
      }
      unset($sort_field);
      if (count($localized_sort_positions) > 4) {
        throw new CacheableBadRequestHttpException($query_cacheability, 'At most four localized dashboard sort keys are supported.');
      }
      $params[Sort::KEY_NAME] = new Sort($sort_fields);
    }

    // Build the normal access-checked, bundle-scoped query, then apply the
    // filter and sort with Group-aware subsets instead of Core's
    // published/own subset.
    $inner = $this->getGuardedCollectionQuery($resource_type, $params, $query_cacheability, OrganisationQueryGuard::class);

    // The inner query must be a Sql\Query for CandidateEntityQuery::fromQuery()
    // to work. On alternative storage backends (e.g. search_api) the inner
    // query is not a Sql\Query, so fall back to the unmodified query.
    if (!($inner instanceof Query)) {
      if ($record_order_positions || $localized_sort_positions) {
        throw new CacheableBadRequestHttpException($query_cacheability, 'Dashboard sorting requires SQL entity storage.');
      }
      return $inner;
    }

    if ($localized_sort_positions) {
      $inner = LocalizedSortQuery::wrap($inner, $localized_sort_positions);
    }
    CandidateEntityQuery::useRecordOrderSort($inner, $record_order_positions);
    $sorts = CandidateEntityQuery::readSort($inner);
    if ($sorts && !in_array('nid', array_column($sorts, 'field'), TRUE)) {
      // A total order is also required beyond the two-phase window, including
      // full CSV exports. Core does not append a primary-key tiebreaker.
      $inner->sort('nid', $sorts[0]['direction'] ?? 'ASC');
    }

    // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection (Core decorator retains the parent's constructor contract)
    $field_manager = \Drupal::service('entity_field.manager');
    // The request index is optional: markaspot_request_index provides the
    // reader only while it is installed.
    // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection (Core decorator retains the parent's constructor contract)
    $index_reader = \Drupal::hasService('markaspot_request_index.reader')
      // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection (Core decorator retains the parent's constructor contract)
      ? \Drupal::service('markaspot_request_index.reader')
      : NULL;
    return new DeferredAccessQueryWrapper($inner, $field_manager, $index_reader instanceof RequestIndexReader ? $index_reader : NULL);
  }

  /**
   * Builds a collection query whose filter and sort go through a profile guard.
   *
   * Core applies its published/own subset to filtered queries and, since
   * Drupal 11.4.15 (SA-CORE-2026-020), also to queries sorted by a field
   * other than the ID or UUID. That subset does not know Group permissions,
   * so staff would lose the drafts they may view in every sorted dashboard
   * list. Core therefore gets neither the filter nor the sort. The guard
   * applies both with its Group-aware subset, keeping Core's rule that
   * inaccessible entities must not take up positions in a sorted list.
   *
   * @param \Drupal\jsonapi\ResourceType\ResourceType $resource_type
   *   The JSON:API resource type.
   * @param array $params
   *   The parsed collection parameters.
   * @param \Drupal\Core\Cache\CacheableMetadata $query_cacheability
   *   Collects the cacheability of the access conditions.
   * @param class-string<\Drupal\jsonapi\Access\TemporaryQueryGuard> $guard
   *   The profile guard for the resource type's root entities.
   *
   * @return \Drupal\Core\Entity\Query\QueryInterface
   *   The access-checked, bundle-scoped and paged entity query.
   */
  private function getGuardedCollectionQuery(ResourceType $resource_type, array $params, CacheableMetadata $query_cacheability, string $guard): QueryInterface {
    $filter = $params[Filter::KEY_NAME] ?? NULL;
    unset($params[Filter::KEY_NAME]);
    $core_secures_sort = self::coreSecuresSortedQueries();
    $sort = NULL;
    if ($core_secures_sort) {
      $sort = $params[Sort::KEY_NAME] ?? NULL;
      unset($params[Sort::KEY_NAME]);
    }
    $query = parent::getCollectionQuery($resource_type, $params, $query_cacheability);
    $guard::setFieldManager($this->fieldManager);
    // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection (Core decorator retains the parent's constructor contract)
    $guard::setModuleHandler(\Drupal::moduleHandler());

    if (!$core_secures_sort) {
      // Before 11.4.15 Core's guard neither adds the filter nor looks at sorts.
      if ($filter instanceof Filter) {
        $query->condition($filter->queryCondition($query));
        $guard::applyAccessControls($filter, $query, $query_cacheability);
      }
      return $query;
    }

    // Same sort handling as Core's EntityResource::getCollectionQuery().
    $sort_fields = [];
    if ($sort instanceof Sort) {
      foreach ($sort->fields() as $field) {
        $path = $this->fieldResolver->resolveInternalEntityQueryPath($resource_type, $field[Sort::PATH_KEY]);
        $query->sort($path, $field[Sort::DIRECTION_KEY] ?? 'ASC', $field[Sort::LANGUAGE_KEY] ?? NULL);
        $sort_fields[] = $path;
      }
    }
    // Adds the secured filter and, for sorted queries without a filter, the
    // guard's access subset.
    // @phpstan-ignore arguments.count, argument.type (Drupal 11.4.15 signature; older cores return above)
    $guard::applyAccessControls($filter instanceof Filter ? $filter : NULL, $query, $query_cacheability, $sort_fields);
    return $query;
  }

  /**
   * Whether Core's query guard applies the filter and secures sorted queries.
   *
   * Drupal 11.4.15 moved the filter condition into
   * TemporaryQueryGuard::applyAccessControls() and gave it a $sort_fields
   * parameter. Earlier releases expect the caller to add the filter.
   */
  private static function coreSecuresSortedQueries(): bool {
    return self::$coreSecuresSortedQueries ??= (new \ReflectionMethod(TemporaryQueryGuard::class, 'applyAccessControls'))->getNumberOfParameters() >= 4;
  }

  /**
   * {@inheritdoc}
   *
   * Wraps the inner count query in a cache layer for node--service_request
   * resources. Other resource types pass through unchanged.
   *
   * The filter portion of $params is the only cache key dimension that varies
   * per request for a given user context. Sort and page are irrelevant for the
   * count result and are intentionally excluded from the cache key so that
   * paginating through a result set still benefits from cached counts.
   *
   * With a valid countCap (1 to MAX_COUNT_CAP, not combined with skipCount)
   * the count is capped: DeferredAccessQueryWrapper::capCount() fetches at
   * most countCap + 1 visible IDs from the same access-checked query, and the
   * cap is part of the cache key.
   *
   * Cache dependencies (\Drupal::cache() / \Drupal::currentUser()) are resolved
   * at call time rather than injected into the constructor. This is pragmatic:
   * adding constructor arguments to the decorated service would require
   * rebuilding its DI definition (the parent has 14 injected services), whereas
   * these two global accessors are stable and already used extensively inside
   * the @internal parent class itself.
   *
   * Authenticated users only. The dashboard (the consumer this cache exists
   * for) is session-gated behind the Nuxt proxy. Anonymous traffic gains
   * nothing from cached counts but, on deployments where /jsonapi is directly
   * reachable, attacker-controlled filter combinations would mint unbounded
   * permanent cache entries (security review findings 1+3).
   */
  protected function getCollectionCountQuery(ResourceType $resource_type, array $params, CacheableMetadata $query_cacheability) {
    if ($resource_type->getTypeName() !== 'node--service_request') {
      return parent::getCollectionCountQuery($resource_type, $params, $query_cacheability);
    }

    $query_cacheability->addCacheContexts([
      'url.query_args:skipCount',
      'url.query_args:skip-count',
      'url.query_args:countCap',
    ]);

    // Sorts do not change the count. Without them a capped count may stop at
    // the cap, and an unfiltered count gets no sorted-list subset, whose
    // Group part would make the count uncacheable (max-age 0).
    unset($params[Sort::KEY_NAME]);

    // A capped count fetches at most countCap + 1 IDs of the access-checked
    // collection query instead of counting every visible row.
    // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection (intentional, this decorates an internal Core service)
    $count_cap = self::requestedCountCap(\Drupal::request());
    $inner = NULL;
    if ($count_cap !== NULL) {
      $rows = $this->getCollectionQuery($resource_type, $params, $query_cacheability);
      if ($rows instanceof DeferredAccessQueryWrapper) {
        $inner = $rows->capCount($count_cap);
      }
      else {
        // Non-SQL storage keeps the exact count; the response caps it.
        $count_cap = NULL;
      }
    }
    $inner ??= parent::getCollectionCountQuery($resource_type, $params, $query_cacheability);

    // Authenticated users only. The dashboard (the consumer this cache
    // exists for) is session-gated behind the Nuxt proxy. Anonymous traffic
    // gains nothing from cached counts but, on deployments where /jsonapi is
    // directly reachable, attacker-controlled filter combinations would mint
    // unbounded permanent cache entries (security review findings 1+3).
    // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection (intentional, see method docblock)
    if (!\Drupal::currentUser()->isAuthenticated()) {
      return $inner;
    }

    // Unfiltered counts carry no sort and therefore no guard subset.
    // Vary private counts by effective permissions, not only uid/role names:
    // changing a Group role must not leave its old draft total readable.
    $permission_contexts = ['user.permissions', 'user.group_permissions'];
    $query_cacheability->addCacheContexts($permission_contexts);
    // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection (Core decorator retains the parent's constructor contract)
    $permission_keys = \Drupal::service('cache_contexts_manager')->convertTokensToKeys($permission_contexts);
    $query_cacheability->addCacheableDependency($permission_keys);
    foreach ($permission_contexts as $context) {
      // Retained context keys do not include their own cacheability metadata
      // in convertTokensToKeys(). Honour dynamic permission calculators too.
      // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection (Core decorator retains the parent's constructor contract)
      $query_cacheability->addCacheableDependency(\Drupal::service('cache_context.' . $context)->getCacheableMetadata());
    }

    // Requests carrying an API key can be narrowed to anonymous-equivalent
    // form_only visibility even when a Drupal session cookie binds the account
    // to a staff user. Bypass the per-user count cache in both read and write
    // directions so restricted totals cannot leak into or poison the cache.
    // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection (intentional, see method docblock)
    $uses_public_api_key = \Drupal::hasService('markaspot_group.workspace_visibility')
      // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection (intentional, see method docblock)
      && \Drupal::service('markaspot_group.workspace_visibility')->requestUsesPublicApiKey();
    if ($uses_public_api_key) {
      $query_cacheability->setCacheMaxAge(0);
    }

    // Organisation-scoped and API-key-carrying queries must never reuse cached
    // totals, but an explicit skip-count request must still avoid executing
    // the count query.
    $skip_count = self::requestWantsSkippedCount();
    $cache_enabled = !$uses_public_api_key && $query_cacheability->getCacheMaxAge() !== 0;
    if (!$cache_enabled && !$skip_count) {
      return $inner;
    }

    // $params['filter'] is a \Drupal\jsonapi\Query\Filter VALUE OBJECT (built
    // by Filter::createFromQueryParameter()), not an array. serialize() is
    // deterministic for identical query strings, so hashing it is fine — but
    // it must never meet an array type hint. Hash here, pass the string.
    // Including context keys also leaves pre-fix warm cache entries unused.
    // A capped count is cached under its own key per cap; uncapped keys stay
    // as before, so neither kind is ever served for the other.
    $hash_parts = [
      $params['filter'] ?? [],
      $permission_keys->getKeys(),
    ];
    if ($count_cap !== NULL) {
      $hash_parts[] = 'countCap:' . $count_cap;
    }
    $filter_hash = hash('xxh64', serialize($hash_parts));

    return new CountCacheQueryWrapper(
      $inner,
      // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection (intentional, see method docblock)
      \Drupal::cache(),
      // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection (intentional, see method docblock)
      \Drupal::currentUser(),
      $resource_type->getTypeName(),
      $filter_hash,
      $skip_count,
      $cache_enabled,
    );
  }

  /**
   * {@inheritdoc}
   *
   * Keeps negative count sentinels out of the Core pager link context. Core's
   * implementation assumes every included count is a real total and would
   * otherwise calculate a bogus `links.last` URL from `meta.count = -1`.
   *
   * A count above a valid countCap is reported as countCap + 1 with
   * `meta.countCapped`, also without a `links.last` URL.
   */
  protected function respondWithCollection(ResourceObjectData $primary_data, Data $includes, Request $request, ResourceType $resource_type, OffsetPage $page_param) {
    assert(Inspector::assertAllObjects([$includes], IncludedData::class, NullIncludedData::class));
    $link_context = [
      'has_next_page' => $primary_data->hasNextPage(),
    ];
    $meta = [];
    $count_skipped = FALSE;
    if ($resource_type->includeCount()) {
      $total_count = $primary_data->getTotalCount();
      $count_cap = $resource_type->getTypeName() === 'node--service_request'
        ? self::requestedCountCap($request)
        : NULL;
      if ($count_cap !== NULL && (int) $total_count > $count_cap) {
        // The capped query already stops at countCap + 1; clamping also covers
        // an exact count from a path that could not cap.
        $meta['count'] = $count_cap + 1;
        $meta['countCapped'] = TRUE;
      }
      elseif ((int) $total_count >= 0) {
        $meta['count'] = $total_count;
        $link_context['total_count'] = $total_count;
      }
      else {
        $meta['count'] = $total_count;
        $count_skipped = TRUE;
      }
    }
    $collection_links = self::getPagerLinks($request, $page_param, $link_context);
    $response = $this->buildWrappedResponse($primary_data, $request, $includes, 200, [], $collection_links, $meta);
    if ($count_skipped) {
      $response->getCacheableMetadata()->setCacheMaxAge(0);
    }

    $list_tag = $this->entityTypeManager->getDefinition($resource_type->getEntityTypeId())
      ->getListCacheTags();
    $response->getCacheableMetadata()->addCacheTags($list_tag);
    foreach ($primary_data as $entity) {
      $response->addCacheableDependency($entity);
    }
    return $response;
  }

  /**
   * Whether the current JSON:API request asks to skip uncached counts.
   */
  private static function requestWantsSkippedCount(?Request $request = NULL): bool {
    // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection (intentional, this decorates an internal Core service)
    $query = ($request ?? \Drupal::request())->query->all();
    $raw = $query['skipCount'] ?? $query['skip-count'] ?? NULL;
    if (!is_scalar($raw)) {
      return FALSE;
    }
    return filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === TRUE;
  }

  /**
   * Whether the request asks for map points: exactly mapPoints=1.
   */
  private static function requestWantsMapPoints(Request $request): bool {
    // all() instead of get(), which rejects a non-scalar value with a 400.
    return ($request->query->all()['mapPoints'] ?? NULL) === '1';
  }

  /**
   * Returns the valid countCap of a counting request, or NULL to ignore it.
   *
   * Only a plain integer from 1 to MAX_COUNT_CAP is honoured, and only when
   * the count is not skipped. The count path and the response both decide
   * through this method, so an ignored cap is ignored in both.
   */
  private static function requestedCountCap(Request $request): ?int {
    $raw = $request->query->all()['countCap'] ?? NULL;
    if (!is_string($raw) || preg_match('/^[1-9][0-9]{0,4}$/', $raw) !== 1) {
      return NULL;
    }
    $cap = (int) $raw;
    if ($cap > self::MAX_COUNT_CAP || self::requestWantsSkippedCount($request)) {
      return NULL;
    }
    return $cap;
  }

}
