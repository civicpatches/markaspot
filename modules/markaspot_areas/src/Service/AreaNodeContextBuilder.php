<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\group\Entity\GroupInterface;
use Drupal\markaspot_areas\Field\TrackedGeolocationFieldItemList;
use Drupal\markaspot_areas\Model\AreaResolutionContext;
use Drupal\markaspot_group\Service\JurisdictionHierarchyResolverInterface;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;

/**
 * Builds an AreaResolutionContext from an incoming new service_request node.
 *
 * Strictly separates:
 * - participating root candidates (for early applicability gating),
 * - root jurisdiction ownership (via closed-mode hierarchy resolver),
 * - effective jurisdiction (per markaspot_group.settings strategy),
 * - geographic sub-jurisdiction (from side-effect-free boundary evaluation),
 * - explicit vs. synthetic/placeholder coordinates,
 * - origin of pre-populated field_organisation using explicit staff authority
 * and trusted object-identity facility provenance.
 */
final class AreaNodeContextBuilder {

  /**
   * Constructs an AreaNodeContextBuilder.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\markaspot_group\Service\JurisdictionHierarchyResolverInterface $strictHierarchyResolver
   *   Strict closed-mode jurisdiction hierarchy resolver.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   Config factory.
   * @param \Drupal\markaspot_areas\Service\AreaAccessPolicy $accessPolicy
   *   Central access policy verifying tenant-scoped ORG assignment authority.
   * @param object|null $facilityManager
   *   Optional markaspot_facility.manager service when enabled.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly JurisdictionHierarchyResolverInterface $strictHierarchyResolver,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly AreaAccessPolicy $accessPolicy,
    private readonly ?object $facilityManager = NULL,
  ) {}

  /**
   * Collects all strict participating root jurisdiction candidates.
   *
   * Used BEFORE any boundary scan or area-specific validation so tenants
   * without an active area set remain completely unaffected.
   *
   * @param \Drupal\node\NodeInterface $node
   *   Incoming service_request node.
   *
   * @return int[]
   *   Unique positive candidate root jurisdiction IDs.
   */
  public function collectCandidateRoots(NodeInterface $node): array {
    $candidates = [];

    foreach ($this->extractTargetIds($node, 'field_jurisdiction') as $jurId) {
      $root = $this->strictHierarchyResolver->getRootJurisdictionId($jurId);
      if ($root !== NULL && $root > 0) {
        $candidates[$root] = TRUE;
      }
    }

    foreach ($this->extractCategoryRootIds($node) as $catRoot) {
      if ($catRoot > 0) {
        $candidates[$catRoot] = TRUE;
      }
    }

    if ($candidates === []) {
      $allRoots = array_values(array_unique(array_map(
        'intval',
        $this->strictHierarchyResolver->getAllRootJurisdictionIds(),
      )));
      if (count($allRoots) === 1 && $allRoots[0] > 0) {
        $candidates[$allRoots[0]] = TRUE;
      }
    }

    return array_keys($candidates);
  }

  /**
   * Pre-resolves a single unambiguous root from submitted node scope alone.
   *
   * Runs BEFORE any boundary query so contradictory submitted jurisdictions or
   * multi-root categories never trigger privileged sub-jurisdiction boundary
   * scans and always supply the strictly verified root to the boundary helper.
   *
   * @param \Drupal\node\NodeInterface $node
   *   Incoming service_request node.
   *
   * @return array{root_id: ?int, conflict: bool}
   *   Verified single root ID and whether submitted scope has a conflict.
   */
  public function resolveSubmittedSingleRoot(NodeInterface $node): array {
    $submittedJurIds = $this->extractTargetIds($node, 'field_jurisdiction');
    $submittedRoots = [];
    foreach ($submittedJurIds as $jurId) {
      $root = $this->strictHierarchyResolver->getRootJurisdictionId($jurId);
      if ($root === NULL) {
        return ['root_id' => NULL, 'conflict' => TRUE];
      }
      $submittedRoots[$root] = TRUE;
    }
    if (count($submittedRoots) > 1) {
      return ['root_id' => NULL, 'conflict' => TRUE];
    }
    $submittedRoot = $submittedRoots !== [] ? (int) array_key_first($submittedRoots) : NULL;

    $catRoots = $this->extractCategoryRootIds($node);
    if ($submittedRoot !== NULL) {
      if ($catRoots !== [] && !in_array($submittedRoot, $catRoots, TRUE)) {
        return ['root_id' => NULL, 'conflict' => TRUE];
      }
      return ['root_id' => $submittedRoot, 'conflict' => FALSE];
    }

    if (count($catRoots) > 1) {
      return ['root_id' => NULL, 'conflict' => TRUE];
    }
    if (count($catRoots) === 1) {
      return ['root_id' => $catRoots[0], 'conflict' => FALSE];
    }

    $allRoots = array_values(array_unique(array_map(
      'intval',
      $this->strictHierarchyResolver->getAllRootJurisdictionIds(),
    )));
    if (count($allRoots) === 1 && $allRoots[0] > 0) {
      return ['root_id' => $allRoots[0], 'conflict' => FALSE];
    }

    return ['root_id' => NULL, 'conflict' => FALSE];
  }

  /**
   * Builds the AreaResolutionContext for a new incoming service_request node.
   *
   * @param \Drupal\node\NodeInterface $node
   *   New service_request node during presave.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Current acting account.
   * @param array{root_id: ?int, matched_ids: int[], deepest_id: int|false, ambiguous_leaves: bool} $subJurInfo
   *   Output of _markaspot_group_resolve_sub_jurisdictions().
   * @param int[] $rawOrgIdsBeforeFilter
   *   Organisation group IDs present on $node BEFORE presave filtering ran.
   *
   * @return \Drupal\markaspot_areas\Model\AreaResolutionContext
   *   Pure context ready for AreaResolver::resolve().
   */
  public function build(
    NodeInterface $node,
    AccountInterface $account,
    array $subJurInfo,
    array $rawOrgIdsBeforeFilter,
  ): AreaResolutionContext {
    $categoryTid = $this->extractCategoryTid($node);
    [$rootId, $effectiveJurId, $retainedJurIds, $scopeConflict] = $this->resolveJurisdictionScope($node, $subJurInfo);

    $geoSubId = is_int($subJurInfo['deepest_id']) && $subJurInfo['deepest_id'] > 0
      ? $subJurInfo['deepest_id']
      : NULL;
    $ambiguousLeaves = (bool) ($subJurInfo['ambiguous_leaves'] ?? FALSE);

    [$lng, $lat, $hasExplicitCoordinates] = $this->extractCoordinates($node);

    $orgOrigin = $this->classifyOrganisationOrigin(
      $node,
      $account,
      $rawOrgIdsBeforeFilter,
      $rootId,
      $effectiveJurId,
      $retainedJurIds,
    );

    return new AreaResolutionContext(
      $rootId,
      $effectiveJurId,
      $geoSubId,
      $ambiguousLeaves,
      $categoryTid,
      $lng,
      $lat,
      $hasExplicitCoordinates,
      $rawOrgIdsBeforeFilter,
      $orgOrigin,
      $scopeConflict,
    );
  }

  /**
   * Extracts the first category term ID, or NULL when unset.
   */
  private function extractCategoryTid(NodeInterface $node): ?int {
    if (!$node->hasField('field_category') || $node->get('field_category')->isEmpty()) {
      return NULL;
    }
    $tid = (int) ($node->get('field_category')->target_id ?? 0);
    return $tid > 0 ? $tid : NULL;
  }

  /**
   * Resolves root jurisdiction, effective jurisdiction, and scope conflicts.
   *
   * @param \Drupal\node\NodeInterface $node
   *   Service request node.
   * @param array{root_id: ?int, matched_ids: int[], deepest_id: int|false, ambiguous_leaves: bool} $subJurInfo
   *   Pure sub-jurisdiction evaluation result.
   *
   * @return array{0: ?int, 1: ?int, 2: int[], 3: bool}
   *   Tuple of [rootJurisdictionId, effectiveJurisdictionId, retainedJurIds,
   *   scopeConflict].
   */
  private function resolveJurisdictionScope(NodeInterface $node, array $subJurInfo): array {
    $submittedJurIds = $this->extractTargetIds($node, 'field_jurisdiction');
    $scopeConflict = FALSE;
    $rootId = NULL;

    if ($submittedJurIds !== []) {
      $roots = [];
      foreach ($submittedJurIds as $jurId) {
        $resolved = $this->strictHierarchyResolver->getRootJurisdictionId($jurId);
        if ($resolved === NULL) {
          $scopeConflict = TRUE;
          continue;
        }
        $roots[$resolved] = TRUE;
      }

      if (count($roots) > 1) {
        $scopeConflict = TRUE;
      }
      elseif (count($roots) === 1) {
        $rootId = (int) array_key_first($roots);
      }
    }

    // Check category jurisdiction consistency or derive root when empty.
    $categoryRoots = $this->extractCategoryRootIds($node);
    if ($rootId !== NULL && $categoryRoots !== [] && !in_array($rootId, $categoryRoots, TRUE)) {
      $scopeConflict = TRUE;
    }
    elseif ($rootId === NULL && !$scopeConflict) {
      if (count($categoryRoots) === 1) {
        $rootId = $categoryRoots[0];
      }
      elseif (count($categoryRoots) > 1) {
        // Multi-root category without explicit field_jurisdiction is ambiguous
        // when at least one participating root governs intake via areas.
        $scopeConflict = TRUE;
      }
      else {
        $allRoots = array_values(array_unique(array_map(
          'intval',
          $this->strictHierarchyResolver->getAllRootJurisdictionIds(),
        )));
        if (count($allRoots) === 1) {
          $rootId = $allRoots[0];
        }
      }
    }

    // Compute effective jurisdiction mirroring markaspot_group strategy.
    $strategy = (string) ($this->configFactory->get('markaspot_group.settings')->get('jurisdiction_field_strategy') ?: 'most_specific');
    $geoSubId = is_int($subJurInfo['deepest_id']) && $subJurInfo['deepest_id'] > 0
      ? $subJurInfo['deepest_id']
      : NULL;

    if ($rootId === NULL) {
      $effectiveJurId = NULL;
      $retainedJurIds = [];
    }
    elseif ($strategy === 'most_specific'
      && $geoSubId !== NULL
      && $this->strictHierarchyResolver->getRootJurisdictionId($geoSubId) === $rootId) {
      // markaspot_group_node_insert() replaces field_jurisdiction with this
      // single matched sub-jurisdiction under most_specific.
      $effectiveJurId = $geoSubId;
      $retainedJurIds = [$geoSubId];
    }
    elseif ($submittedJurIds !== []
      && $this->strictHierarchyResolver->getRootJurisdictionId($submittedJurIds[0]) === $rootId) {
      // markaspot_group_node_insert() keeps all submitted field_jurisdiction
      // targets when no most_specific boundary replacement occurs.
      $effectiveJurId = $submittedJurIds[0];
      $retainedJurIds = $submittedJurIds;
    }
    else {
      $effectiveJurId = $rootId;
      $retainedJurIds = [$rootId];
    }

    return [$rootId, $effectiveJurId, $retainedJurIds, $scopeConflict];
  }

  /**
   * Resolves strict root jurisdiction IDs referenced by the node's category.
   *
   * @return int[]
   *   Unique root jurisdiction IDs (empty if category is global/unscoped).
   */
  private function extractCategoryRootIds(NodeInterface $node): array {
    if (!$node->hasField('field_category') || $node->get('field_category')->isEmpty()) {
      return [];
    }

    $term = $node->get('field_category')->entity;
    if (!$term instanceof TermInterface) {
      $tid = (int) ($node->get('field_category')->target_id ?? 0);
      if ($tid > 0) {
        $term = $this->entityTypeManager->getStorage('taxonomy_term')->load($tid);
      }
    }
    if (!$term instanceof TermInterface
      || !$term->hasField('field_jurisdiction')
      || $term->get('field_jurisdiction')->isEmpty()) {
      return [];
    }

    $roots = [];
    foreach ($term->get('field_jurisdiction')->getValue() as $item) {
      $jurId = (int) ($item['target_id'] ?? 0);
      if ($jurId <= 0) {
        continue;
      }
      $root = $this->strictHierarchyResolver->getRootJurisdictionId($jurId);
      if ($root !== NULL) {
        $roots[$root] = TRUE;
      }
    }

    return array_keys($roots);
  }

  /**
   * Checks whether the node carries genuine explicit coordinates.
   *
   * Shared single source of truth used both before boundary resolution in
   * AreaIntakeHandler and when constructing AreaResolutionContext so synthetic
   * field default coordinates can never establish geographic child-jurisdiction
   * scope or authorization.
   */
  public function hasExplicitCoordinates(NodeInterface $node): bool {
    return $this->extractCoordinates($node)[2];
  }

  /**
   * Extracts coordinates and detects whether they are explicit user input.
   *
   * Distinguishes real submitted coordinates (including legitimate points that
   * happen to fall on the map center) from missing coordinates, (0, 0)
   * placeholders, Open311 synthetic default coordinates, or unmoved defaults
   * when markaspot_validation enforces defaultLocation rejection.
   *
   * @return array{0: ?float, 1: ?float, 2: bool}
   *   Tuple of [lng, lat, hasExplicitCoordinates].
   */
  private function extractCoordinates(NodeInterface $node): array {
    if (!$node->hasField('field_geolocation') || $node->get('field_geolocation')->isEmpty()) {
      return [NULL, NULL, FALSE];
    }

    $field = $node->get('field_geolocation');
    $first = $field->first();
    if ($first === NULL) {
      return [NULL, NULL, FALSE];
    }

    $rawLat = $first->get('lat')->getValue();
    $rawLng = $first->get('lng')->getValue();
    if ($rawLat === NULL || $rawLat === '' || $rawLng === NULL || $rawLng === '') {
      return [NULL, NULL, FALSE];
    }

    if (!is_numeric($rawLat) || !is_numeric($rawLng)) {
      return [NULL, NULL, FALSE];
    }

    $lat = (float) $rawLat;
    $lng = (float) $rawLng;
    if (!is_finite($lat) || !is_finite($lng) || ($lat === 0.0 && $lng === 0.0)) {
      return [$lng, $lat, FALSE];
    }

    // TrackedGeolocationFieldItemList records exact provenance across Drupal
    // Entity API, JSON:API, and Open311: omitted coordinates filled via
    // applyDefaultValue() are synthetic, whereas explicitly supplied values
    // (including genuine coordinates equal to the map center) are accepted.
    if ($field instanceof TrackedGeolocationFieldItemList && $field->isSyntheticDefaultValue()) {
      return [$lng, $lat, FALSE];
    }

    return [$lng, $lat, TRUE];
  }

  /**
   * Classifies pre-populated field_organisation values by origin.
   *
   * @param \Drupal\node\NodeInterface $node
   *   Incoming service request node.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Acting account.
   * @param int[] $rawOrgIds
   *   Organisation IDs present on $node before presave jurisdiction filtering.
   * @param int|null $rootId
   *   Resolved root jurisdiction ID.
   * @param int|null $effectiveJurId
   *   Resolved effective jurisdiction ID.
   * @param int[] $retainedJurIds
   *   Every jurisdiction ID that will remain on field_jurisdiction after save.
   *
   * @return string
   *   One of AreaResolutionContext::ORG_ORIGIN_*.
   */
  private function classifyOrganisationOrigin(
    NodeInterface $node,
    AccountInterface $account,
    array $rawOrgIds,
    ?int $rootId,
    ?int $effectiveJurId,
    array $retainedJurIds = [],
  ): string {
    if ($rawOrgIds === []) {
      return AreaResolutionContext::ORG_ORIGIN_EMPTY;
    }

    // 1. Trusted object-identity provenance from FacilityManager:
    // works identically for root and child-owned facility catalogues and cannot
    // be forged by submitting a catalogue ID without FacilityManager stamping.
    if ($this->matchesExclusiveFacilityOrganisation($node, $rawOrgIds)) {
      return AreaResolutionContext::ORG_ORIGIN_FACILITY;
    }

    if ($rootId === NULL || $account->isAnonymous()) {
      return AreaResolutionContext::ORG_ORIGIN_UNAUTHORIZED;
    }

    // Respect field-level edit access when field_permissions restricts edits.
    if ($node->hasField('field_organisation') && !$node->get('field_organisation')->access('edit', $account)) {
      return AreaResolutionContext::ORG_ORIGIN_UNAUTHORIZED;
    }

    // Validate every pre-populated ORG belongs to this root and is compatible
    // with EVERY retained jurisdiction (not merely the first/effective one).
    $scopesToAuthorize = $retainedJurIds !== []
      ? $retainedJurIds
      : ($effectiveJurId !== NULL ? [$effectiveJurId] : []);
    $orgType = (string) ($this->configFactory->get('markaspot_group.settings')->get('org_group_type') ?: 'org');
    $groups = $this->entityTypeManager->getStorage('group')->loadMultiple($rawOrgIds);
    foreach ($rawOrgIds as $orgGid) {
      $group = $groups[$orgGid] ?? NULL;
      if (!$group instanceof GroupInterface
        || $group->bundle() !== $orgType
        || !$group->hasField('field_jurisdiction')
        || $group->get('field_jurisdiction')->isEmpty()) {
        return AreaResolutionContext::ORG_ORIGIN_UNAUTHORIZED;
      }

      $orgJurId = (int) $group->get('field_jurisdiction')->target_id;
      $orgRootId = $this->strictHierarchyResolver->getRootJurisdictionId($orgJurId);
      if ($orgRootId !== $rootId) {
        return AreaResolutionContext::ORG_ORIGIN_UNAUTHORIZED;
      }

      foreach ($scopesToAuthorize as $jurScopeId) {
        if ($orgJurId !== $jurScopeId && $orgJurId !== $rootId) {
          return AreaResolutionContext::ORG_ORIGIN_UNAUTHORIZED;
        }
      }
    }

    // 2. Require explicit tenant-scoped staff assignment authority on EVERY
    // retained jurisdiction so neither ordinary citizens nor district-only or
    // ORG-only members submitting multiple sibling districts can widen report
    // access scope. Multi-jurisdiction submissions require jurisdiction-level
    // staff authority on each retained jurisdiction (not ORG membership alone).
    $orgGidsForPolicy = count($scopesToAuthorize) > 1 ? [] : $rawOrgIds;
    if ($scopesToAuthorize === []) {
      if (!$this->accessPolicy->canAssignOrganisationInRoot($account, $rootId, $orgGidsForPolicy, NULL)) {
        return AreaResolutionContext::ORG_ORIGIN_UNAUTHORIZED;
      }
    }
    else {
      foreach ($scopesToAuthorize as $jurScopeId) {
        if (!$this->accessPolicy->canAssignOrganisationInRoot($account, $rootId, $orgGidsForPolicy, $jurScopeId)) {
          return AreaResolutionContext::ORG_ORIGIN_UNAUTHORIZED;
        }
      }
    }

    return AreaResolutionContext::ORG_ORIGIN_MANUAL_AUTHORIZED;
  }

  /**
   * Checks trusted object-identity facility assignment provenance.
   *
   * @param \Drupal\node\NodeInterface $node
   *   Incoming node.
   * @param int[] $rawOrgIds
   *   Pre-populated organisation IDs.
   *
   * @return bool
   *   TRUE only when FacilityManager itself stamped this exact organisation ID
   *   on this exact node instance during presave.
   */
  private function matchesExclusiveFacilityOrganisation(NodeInterface $node, array $rawOrgIds): bool {
    if ($this->facilityManager === NULL
      || count($rawOrgIds) !== 1
      || !method_exists($this->facilityManager, 'getAssignedOrganisationId')) {
      return FALSE;
    }

    $stampedOrgId = $this->facilityManager->getAssignedOrganisationId($node);
    return is_int($stampedOrgId) && $stampedOrgId > 0 && $stampedOrgId === $rawOrgIds[0];
  }

  /**
   * Extracts deduplicated positive target IDs preserving stored field order.
   *
   * Matches markaspot_group's first-value selection semantics.
   *
   * @return int[]
   *   Unique positive target IDs in stored order.
   */
  private function extractTargetIds(NodeInterface $node, string $fieldName): array {
    if (!$node->hasField($fieldName) || $node->get($fieldName)->isEmpty()) {
      return [];
    }

    return array_values(array_unique(array_filter(
      array_map('intval', array_column($node->get($fieldName)->getValue(), 'target_id')),
      static fn(int $id): bool => $id > 0,
    )));
  }

}
