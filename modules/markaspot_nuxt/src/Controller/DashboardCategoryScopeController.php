<?php

declare(strict_types=1);

namespace Drupal\markaspot_nuxt\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\markaspot_group\Service\JurisdictionHierarchyResolverInterface;
use Drupal\markaspot_group\Service\TenantAdminHelper;
use Drupal\markaspot_group\Trait\JurisdictionIdResolverTrait;
use Drupal\taxonomy\TermInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Exposes authenticated category allow-list scope for dashboard management.
 *
 * Public settings (/api/mark-a-spot-settings) are publicly cached and only
 * return published categories. Dashboard management needs to enforce
 * per-jurisdiction category restrictions (field_service_categories) without
 * hiding unpublished categories or leaking unpublished category IDs into
 * unauthenticated responses.
 */
class DashboardCategoryScopeController extends ControllerBase {

  use JurisdictionIdResolverTrait;

  /**
   * The fail-closed jurisdiction hierarchy resolver.
   */
  protected JurisdictionHierarchyResolverInterface $hierarchyResolver;

  /**
   * The entity field manager.
   */
  protected EntityFieldManagerInterface $entityFieldManager;

  /**
   * Constructs a DashboardCategoryScopeController.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    JurisdictionHierarchyResolverInterface $hierarchy_resolver,
    ConfigFactoryInterface $config_factory,
    AccountInterface $current_user,
    EntityFieldManagerInterface $entity_field_manager,
  ) {
    $this->entityTypeManager = $entity_type_manager;
    $this->hierarchyResolver = $hierarchy_resolver;
    $this->configFactory = $config_factory;
    $this->currentUser = $current_user;
    $this->entityFieldManager = $entity_field_manager;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('entity_type.manager'),
      $container->get('markaspot_group.organisation_hierarchy_resolver'),
      $container->get('config.factory'),
      $container->get('current_user'),
      $container->get('entity_field.manager'),
    );
  }

  /**
   * Checks whether the account holds staff scope over the jurisdiction.
   *
   * Returns forbidden (403) rather than 404 for unknown, unpublished, or
   * corrupt-hierarchy jurisdictions so a real backend never triggers legacy
   * frontend 404 fallback handling on unauthorized or invalid IDs.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account requesting category scope.
   * @param string $jurisdiction_id
   *   The jurisdiction identifier (numeric ID or slug).
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   The access decision.
   */
  public function accessCheck(AccountInterface $account, string $jurisdiction_id): AccessResultInterface {
    if (!$account->isAuthenticated()) {
      return AccessResult::forbidden('Authentication required.')
        ->addCacheContexts(['user', 'user.roles']);
    }

    $resolved_id = $this->resolveJurisdictionId($jurisdiction_id);
    if ($resolved_id === NULL) {
      return AccessResult::forbidden('Jurisdiction not found.')
        ->addCacheContexts(['url.path', 'user'])
        ->addCacheTags(['group_list']);
    }

    $root_id = $this->resolveRootJurisdictionId($resolved_id);
    if ($root_id === NULL) {
      return AccessResult::forbidden('Jurisdiction hierarchy invalid.')
        ->addCacheContexts(['url.path', 'user'])
        ->addCacheTags(['group:' . $resolved_id, 'group_list']);
    }

    if (
      (int) $account->id() === 1
      || in_array('administrator', $account->getRoles(), TRUE)
      || $account->hasPermission('administer taxonomy')
    ) {
      return AccessResult::allowed()
        ->addCacheContexts(['user', 'user.roles', 'user.permissions'])
        ->addCacheTags(['group:' . $resolved_id, 'group:' . $root_id, 'group_list']);
    }

    $staff_jur_ids = $this->getUserStaffJurisdictionIds($account);
    $cache_tags = [
      'group:' . $resolved_id,
      'group:' . $root_id,
      'group_list',
      'group_relationship_list:plugin:group_membership:entity:' . $account->id(),
      'group_relationship_list:plugin:group_membership:group:' . $resolved_id,
      'group_relationship_list:plugin:group_membership:group:' . $root_id,
    ];
    foreach ($staff_jur_ids as $staff_jur_id) {
      $cache_tags[] = 'group:' . $staff_jur_id;
      $cache_tags[] = 'group_relationship_list:plugin:group_membership:group:' . $staff_jur_id;
    }

    foreach ($staff_jur_ids as $staff_jur_id) {
      try {
        $operated_ids = array_map('intval', $this->hierarchyResolver->getScopeJurisdictionIds($staff_jur_id));
      }
      catch (\Throwable) {
        continue;
      }

      if (in_array($resolved_id, $operated_ids, TRUE)) {
        return AccessResult::allowed()
          ->addCacheContexts(['user', 'user.roles', 'user.permissions', 'user.group_permissions'])
          ->addCacheTags(array_values(array_unique($cache_tags)));
      }
    }

    return AccessResult::forbidden('User does not have staff access for this jurisdiction.')
      ->addCacheContexts(['user', 'user.roles', 'user.permissions', 'user.group_permissions'])
      ->addCacheTags(array_values(array_unique($cache_tags)));
  }

  /**
   * Returns the management category allow-list for a jurisdiction.
   *
   * @param string $jurisdiction_id
   *   The jurisdiction identifier (numeric ID or slug).
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   Private, non-cacheable JSON payload describing category restrictions.
   */
  public function getScope(string $jurisdiction_id): JsonResponse {
    $resolved_id = $this->resolveJurisdictionId($jurisdiction_id);
    $root_id = $resolved_id !== NULL ? $this->resolveRootJurisdictionId($resolved_id) : NULL;
    if ($resolved_id === NULL || $root_id === NULL) {
      return $this->jsonResponse(['error' => 'Jurisdiction not found.'], 403);
    }

    $allowed_ids = $this->hierarchyResolver->getAllowedCategoryIds($resolved_id);
    if ($allowed_ids === NULL) {
      return $this->jsonResponse([
        'jurisdiction_id' => $resolved_id,
        'taxonomy_jurisdiction_id' => $root_id,
        'restricted' => FALSE,
        'allowed_tids' => NULL,
      ]);
    }

    $properties = ['vid' => 'service_category'];
    $storage_definitions = $this->entityFieldManager->getFieldStorageDefinitions('taxonomy_term');
    if (isset($storage_definitions['field_jurisdiction'])) {
      $properties['field_jurisdiction'] = $root_id;
    }

    $root_terms = $this->entityTypeManager->getStorage('taxonomy_term')
      ->loadByProperties($properties);

    $terms_by_tid = [];
    foreach ($root_terms as $term) {
      if ($term instanceof TermInterface) {
        $terms_by_tid[(int) $term->id()] = $term;
      }
    }

    $allowed_set = [];
    foreach ($allowed_ids as $tid) {
      $tid_int = (int) $tid;
      if ($tid_int <= 0 || !isset($terms_by_tid[$tid_int])) {
        continue;
      }

      $term = $terms_by_tid[$tid_int];
      if (!$term->access('view', $this->currentUser)) {
        continue;
      }

      $allowed_set[$tid_int] = TRUE;

      // Walk up ancestor parents within the same root catalog so hierarchy
      // stays intact for dashboard category trees.
      $cursor = $term;
      $visited = [$tid_int => TRUE];
      while ($cursor->hasField('parent') && !$cursor->get('parent')->isEmpty()) {
        $parent_id = (int) $cursor->get('parent')->target_id;
        if ($parent_id <= 0 || isset($visited[$parent_id]) || !isset($terms_by_tid[$parent_id])) {
          break;
        }
        $visited[$parent_id] = TRUE;
        $parent_term = $terms_by_tid[$parent_id];
        if (!$parent_term->access('view', $this->currentUser)) {
          break;
        }
        $allowed_set[$parent_id] = TRUE;
        $cursor = $parent_term;
      }
    }

    $resolved_tids = array_keys($allowed_set);
    sort($resolved_tids, SORT_NUMERIC);

    return $this->jsonResponse([
      'jurisdiction_id' => $resolved_id,
      'taxonomy_jurisdiction_id' => $root_id,
      'restricted' => TRUE,
      'allowed_tids' => $resolved_tids,
    ]);
  }

  /**
   * Resolves elevated staff jurisdiction IDs for an account.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user account.
   *
   * @return int[]
   *   Direct elevated jurisdiction group IDs.
   */
  protected function getUserStaffJurisdictionIds(AccountInterface $account): array {
    return TenantAdminHelper::getUserStaffJurisdictionIds($account);
  }

  /**
   * Resolves the root jurisdiction ID, failing closed on errors.
   */
  private function resolveRootJurisdictionId(int $jurisdiction_id): ?int {
    try {
      $root_id = $this->hierarchyResolver->getRootJurisdictionId($jurisdiction_id);
    }
    catch (\Throwable) {
      return NULL;
    }

    return ($root_id !== NULL && $root_id > 0) ? $root_id : NULL;
  }

  /**
   * Builds a private, non-cacheable JSON response.
   *
   * @param array<string, mixed> $data
   *   Response body.
   * @param int $status
   *   HTTP status code.
   */
  private function jsonResponse(array $data, int $status = 200): JsonResponse {
    return new JsonResponse($data, $status, ['Cache-Control' => 'private, no-store']);
  }

}
