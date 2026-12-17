<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Routing\Access\AccessInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\markaspot_areas\Service\AreaAccessPolicy;
use Symfony\Component\Routing\Route;

/**
 * Route access checker enforcing strict root-jurisdiction AreaAccessPolicy.
 */
final class AreaRouteAccessCheck implements AccessInterface {

  /**
   * Constructs an AreaRouteAccessCheck.
   *
   * @param \Drupal\markaspot_areas\Service\AreaAccessPolicy $accessPolicy
   *   Central area access policy.
   */
  public function __construct(
    private readonly AreaAccessPolicy $accessPolicy,
  ) {}

  /**
   * Checks access to Mark-a-Spot Areas admin and API routes.
   *
   * @param \Symfony\Component\Routing\Route $route
   *   Matched route.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Current user account.
   * @param string|int|null $root_jurisdiction
   *   Optional root jurisdiction route parameter.
   * @param \Drupal\Core\Routing\RouteMatchInterface|null $route_match
   *   Optional current route match.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   Access result with strict cache metadata.
   */
  public function access(
    Route $route,
    AccountInterface $account,
    string|int|null $root_jurisdiction = NULL,
    ?RouteMatchInterface $route_match = NULL,
  ): AccessResultInterface {
    $requirement = (string) $route->getRequirement('_markaspot_areas_access');
    $isApiRoute = ($route_match !== NULL && str_starts_with((string) $route_match->getRouteName(), 'markaspot_areas.api.'))
      || str_starts_with($route->getPath(), '/api/areas/');

    if ($requirement === 'decision') {
      if (!$account->hasPermission(AreaAccessPolicy::PERM_VIEW_DECISIONS)) {
        return AccessResult::forbidden('Missing Mark-a-Spot Areas decision permission.')
          ->addCacheContexts(['user.permissions'])
          ->setCacheMaxAge(0);
      }
      $allowed = $this->accessPolicy->hasAnyDecisionRootAccess($account);
      return ($allowed
        ? AccessResult::allowed()
        : AccessResult::forbidden('Missing explicit root-jurisdiction administrator role.'))
        ->addCacheContexts(['user.permissions', 'user'])
        ->addCacheTags(['group_list', 'group_relationship_list'])
        ->setCacheMaxAge(0);
    }

    if ($requirement === 'overview') {
      $hasAnyPerm = $account->hasPermission(AreaAccessPolicy::PERM_VIEW)
        || $account->hasPermission(AreaAccessPolicy::PERM_EDIT)
        || $account->hasPermission(AreaAccessPolicy::PERM_PUBLISH);
      if (!$hasAnyPerm) {
        $result = AccessResult::forbidden('Missing Mark-a-Spot Areas permission.')
          ->addCacheContexts(['user.permissions']);
        return $isApiRoute ? $result->setCacheMaxAge(0) : $result;
      }
      // Scoped users must explicitly administer at least one root jurisdiction.
      $roots = $this->accessPolicy->loadAccessibleRootJurisdictions($account);
      $result = AccessResult::allowedIf($roots !== [])
        ->addCacheContexts(['user.permissions', 'user'])
        ->addCacheTags(['group_list', 'group_relationship_list']);
      return $isApiRoute ? $result->setCacheMaxAge(0) : $result;
    }

    if ($root_jurisdiction === NULL || !ctype_digit((string) $root_jurisdiction)) {
      $result = AccessResult::forbidden('Invalid root jurisdiction identifier.')
        ->addCacheContexts(['user.permissions', 'user']);
      return $isApiRoute ? $result->setCacheMaxAge(0) : $result;
    }

    $rootId = (int) $root_jurisdiction;
    $allowed = match ($requirement) {
      'view' => $this->accessPolicy->canView($account, $rootId),
      'admin' => $this->accessPolicy->canAccessAdminForRoot($account, $rootId),
      'edit' => $this->accessPolicy->canEdit($account, $rootId),
      'publish' => $this->accessPolicy->canPublish($account, $rootId),
      default => FALSE,
    };

    $result = AccessResult::allowedIf($allowed)
      ->addCacheContexts(['user.permissions', 'user'])
      ->addCacheTags(['group:' . $rootId, 'group_relationship_list']);
    return $isApiRoute ? $result->setCacheMaxAge(0) : $result;
  }

}
