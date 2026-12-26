<?php

declare(strict_types=1);

namespace Drupal\markaspot_open311\Query;

use Drupal\Core\Config\Config;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\markaspot_group\Service\JurisdictionHierarchyResolverInterface;
use Drupal\markaspot_group\Service\JurisdictionScopeValidator;
use Drupal\markaspot_group\Service\WorkspaceVisibilityInterface;
use Drupal\markaspot_nuxt\Service\FeatureScopeResolver;
use Drupal\markaspot_open311\Exception\GeoreportException;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Scopes GeoReport collection queries to what the caller may read.
 *
 * The request list and the map points share these operations, so both always
 * apply the same jurisdiction and workspace rules.
 */
class ReportReadScope {

  public function __construct(
    protected readonly AccountInterface $currentUser,
    protected readonly RequestStack $requestStack,
    protected readonly WorkspaceVisibilityInterface $workspaceVisibility,
    protected readonly Config $apiKeyAuthConfig,
    protected readonly ?Config $config = NULL,
    protected readonly ?EntityTypeManagerInterface $entityTypeManager = NULL,
    protected readonly ?JurisdictionHierarchyResolverInterface $hierarchyResolver = NULL,
    protected readonly ?JurisdictionScopeValidator $jurisdictionScopeValidator = NULL,
    protected readonly ?FeatureScopeResolver $featureScopeResolver = NULL,
  ) {}

  /**
   * Restricts API-key reads to the owner's jurisdiction memberships.
   */
  public function applyApiKeyJurisdictionReadScope(QueryInterface $query, array $parameters, ?int $resolvedJurisdictionId): void {
    if (!$this->currentRequestUsesApiKey()
      || !$this->jurisdictionScopeValidator
      || $this->currentUser->isAnonymous()) {
      return;
    }

    if (!$resolvedJurisdictionId && self::hasJurisdictionClaim($parameters)) {
      $this->jurisdictionScopeValidator->logViolation(
        (int) $this->currentUser->id(),
        NULL,
        $this->jurisdictionScopeValidator->getAllowedJurisdictionIds($this->currentUser),
        400,
        'invalid_claim'
      );
      throw new GeoreportException('Invalid jurisdiction_id.', 400);
    }

    if ($resolvedJurisdictionId) {
      $this->jurisdictionScopeValidator
        ->resolveSubmissionJurisdiction($resolvedJurisdictionId, $this->currentUser);
      return;
    }

    $allowedJurisdictionIds = $this->jurisdictionScopeValidator
      ->getAllowedJurisdictionIds($this->currentUser);
    if (count($allowedJurisdictionIds) > 1
      && !$this->isRequestIdLookup($parameters)
      && $this->featureScopeResolver?->isSelfServicePlatform() === TRUE) {
      $this->jurisdictionScopeValidator->logViolation(
        (int) $this->currentUser->id(),
        NULL,
        $allowedJurisdictionIds,
        400,
        'unscoped_list_read',
      );
      throw new GeoreportException('jurisdiction_id required', 400);
    }

    if ($allowedJurisdictionIds === []) {
      $query->condition('nid', [0], 'IN');
      return;
    }

    $scopeJurisdictionIds = [];
    foreach ($allowedJurisdictionIds as $jurisdictionId) {
      $scopeJurisdictionIds = array_merge(
        $scopeJurisdictionIds,
        $this->hierarchyResolver
          ? $this->hierarchyResolver->getScopeJurisdictionIds($jurisdictionId)
          : []
      );
    }

    $scopeJurisdictionIds = array_values(array_unique(array_map(
      'intval',
      $scopeJurisdictionIds
    )));
    $scopeJurisdictionIds = array_values(array_diff(
      $scopeJurisdictionIds,
      $this->workspaceVisibility->getRestrictedJurisdictionIds(),
    ));
    $query->condition('field_jurisdiction', $scopeJurisdictionIds ?: [0], 'IN');
  }

  /**
   * Restricts anonymous-equivalent reads to publicly visible workspaces.
   */
  public function applyAnonymousWorkspaceReadScope(QueryInterface $query): void {
    $isAnonymous = $this->currentUser->isAnonymous();
    if (!$isAnonymous && !$this->currentRequestUsesApiKey()) {
      return;
    }

    $restricted = $this->workspaceVisibility
      ->getRestrictedJurisdictionIds();
    if ($isAnonymous
      && $this->featureScopeResolver?->isSelfServicePlatform() === TRUE) {
      $query->condition(
        'field_jurisdiction',
        $this->getAnonymousVisibleJurisdictionIds($restricted) ?: [0],
        'IN',
      );
    }
    elseif ($isAnonymous && $restricted === []) {
      // Municipal stacks historically had no anonymous jurisdiction filter.
      // Preserve that behavior until an operator explicitly restricts one.
      return;
    }

    if ($restricted !== []) {
      // field_jurisdiction is multi-value. A row-level NOT IN would let a
      // request assigned to both restricted and public workspaces through via
      // its public row. The tagged SQL anti-subquery excludes the whole NID
      // when any target is restricted. Unassigned municipal requests have no
      // matching subquery row and therefore remain visible off-platform.
      $query->addTag('markaspot_open311_workspace_visibility');
      $query->addMetaData(
        'markaspot_open311_restricted_jurisdiction_ids',
        $restricted,
      );
    }
  }

  /**
   * Applies caller-appropriate behavior for invalid jurisdiction claims.
   */
  public function applyInvalidJurisdictionClaimScope(QueryInterface $query, array $parameters, ?int $resolvedJurisdictionId): void {
    if (!self::hasJurisdictionClaim($parameters)) {
      return;
    }

    $valid = $resolvedJurisdictionId !== NULL
      && $this->isJurisdictionGroupId($resolvedJurisdictionId);
    if ($valid) {
      return;
    }

    if (!$this->currentUser->isAnonymous()
      && !$this->currentRequestUsesApiKey()) {
      throw new GeoreportException('Invalid jurisdiction_id.', 400);
    }

    // Anonymous callers get an empty scoped result instead of an existence
    // oracle for numeric tenant IDs.
    $query->condition('nid', [0], 'IN');
  }

  /**
   * Checks whether an anonymous-equivalent claim must resolve as empty.
   */
  public function anonymousJurisdictionClaimIsUnreadable(array $parameters, ?int $resolvedJurisdictionId): bool {
    if ((!$this->currentUser->isAnonymous() && !$this->currentRequestUsesApiKey())
      || !self::hasJurisdictionClaim($parameters)) {
      // Outside self-service, an unclaimed municipal list must remain
      // unscoped. Explicit claims still honor an operator-set restriction.
      return FALSE;
    }

    if ($resolvedJurisdictionId === NULL || !$this->isJurisdictionGroupId($resolvedJurisdictionId)) {
      return TRUE;
    }

    return !$this->workspaceVisibility->canAnonymousView($resolvedJurisdictionId);
  }

  /**
   * Checks whether the current request authenticated through an API key.
   */
  public function currentRequestUsesApiKey(): bool {
    $request = $this->requestStack->getCurrentRequest();
    if (!$request) {
      return FALSE;
    }

    $headerName = $this->apiKeyAuthConfig->get('api_key_request_header_name');
    $postName = $this->apiKeyAuthConfig->get('api_key_post_parameter_name');
    $queryName = $this->apiKeyAuthConfig->get('api_key_get_parameter_name');

    return ($queryName && !empty($request->query->get($queryName)))
      || ($postName && !empty($request->request->get($postName)))
      || ($headerName && !empty($request->headers->get($headerName)));
  }

  /**
   * Checks if request data contains a non-empty jurisdiction claim.
   */
  public static function hasJurisdictionClaim(array $requestData): bool {
    foreach (['jurisdiction_id', 'jurisdiction', 'gid'] as $key) {
      if (array_key_exists($key, $requestData) && trim((string) $requestData[$key]) !== '') {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Gets public jurisdiction IDs without loading group entities.
   *
   * @param int[] $restricted
   *   Explicitly restricted jurisdiction IDs.
   *
   * @return int[]
   *   Public jurisdiction group IDs.
   */
  protected function getAnonymousVisibleJurisdictionIds(array $restricted): array {
    if ($this->entityTypeManager === NULL) {
      return [];
    }
    $ids = $this->entityTypeManager->getStorage('group')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', $this->jurisdictionGroupType())
      ->execute();

    return array_values(array_diff(
      array_map('intval', $ids),
      $restricted,
    ));
  }

  /**
   * Checks whether the request targets explicit service request IDs.
   */
  protected function isRequestIdLookup(array $parameters): bool {
    return isset($parameters['id']) || isset($parameters['nids']);
  }

  /**
   * Checks whether an ID resolves to a jurisdiction group.
   */
  protected function isJurisdictionGroupId(int $groupId): bool {
    $group = $this->entityTypeManager?->getStorage('group')->load($groupId);
    return $group && $group->bundle() === $this->jurisdictionGroupType();
  }

  /**
   * Returns the configured jurisdiction group bundle.
   */
  protected function jurisdictionGroupType(): string {
    $configured = $this->config?->get('jurisdiction_group_type');

    return is_string($configured) && $configured !== '' ? $configured : 'jur';
  }

}
