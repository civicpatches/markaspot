<?php

declare(strict_types=1);

namespace Drupal\markaspot_group\Plugin\EntityReferenceSelection;

use Drupal\Component\Utility\Html;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\Attribute\EntityReferenceSelection;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Plugin\EntityReferenceSelection\DefaultSelection;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\group\Entity\GroupInterface;
use Drupal\group\Entity\GroupMembership;
use Drupal\markaspot_group\Service\JurisdictionHierarchyResolver;
use Drupal\markaspot_group\Service\WorkspaceVisibilityService;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\taxonomy\Plugin\EntityReferenceSelection\TermSelection;
use Drupal\taxonomy\TermInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Allows jurisdiction staff to reference unpublished internal categories.
 *
 * Core's TermSelection restricts unpublished taxonomy terms to accounts with
 * 'administer taxonomy'. Staff roles intentionally lack that global permission
 * so taxonomy visibility stays scoped per jurisdiction. This handler preserves
 * core behavior for published terms, administrators, and anonymous or
 * non-staff accounts while allowing elevated jurisdiction staff to assign
 * unpublished service_category terms that belong to the report's jurisdiction
 * ancestor chain (or intentionally unassigned shared categories) on service
 * requests within their operated jurisdiction subtree.
 */
#[EntityReferenceSelection(
  id: 'service_request_category:taxonomy_term',
  label: new TranslatableMarkup('Service Request Category selection'),
  entity_types: ['taxonomy_term'],
  group: 'service_request_category',
  weight: 5,
)]
final class ServiceRequestCategorySelection extends TermSelection {

  /**
   * Maximum entities loaded per query batch during post-filtered selection.
   */
  private const MAX_QUERY_BATCH_SIZE = 100;

  /**
   * Minimum entities loaded per query batch when a positive limit is requested.
   */
  private const MIN_LIMITED_BATCH_SIZE = 10;

  /**
   * The fail-closed jurisdiction hierarchy resolver.
   */
  protected JurisdictionHierarchyResolver $hierarchyResolver;

  /**
   * The configuration factory.
   */
  protected ConfigFactoryInterface $configFactory;

  /**
   * Constructs a ServiceRequestCategorySelection object.
   *
   * @param array<string, mixed> $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin ID for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager service.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   The module handler service.
   * @param \Drupal\Core\Session\AccountInterface $current_user
   *   The current user.
   * @param \Drupal\Core\Entity\EntityFieldManagerInterface $entity_field_manager
   *   The entity field manager.
   * @param \Drupal\Core\Entity\EntityTypeBundleInfoInterface $entity_type_bundle_info
   *   The entity type bundle info service.
   * @param \Drupal\Core\Entity\EntityRepositoryInterface $entity_repository
   *   The entity repository.
   * @param \Drupal\markaspot_group\Service\JurisdictionHierarchyResolver $hierarchy_resolver
   *   The fail-closed jurisdiction hierarchy resolver.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The configuration factory.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    EntityTypeManagerInterface $entity_type_manager,
    ModuleHandlerInterface $module_handler,
    AccountInterface $current_user,
    EntityFieldManagerInterface $entity_field_manager,
    EntityTypeBundleInfoInterface $entity_type_bundle_info,
    EntityRepositoryInterface $entity_repository,
    JurisdictionHierarchyResolver $hierarchy_resolver,
    ConfigFactoryInterface $config_factory,
  ) {
    parent::__construct(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $entity_type_manager,
      $module_handler,
      $current_user,
      $entity_field_manager,
      $entity_type_bundle_info,
      $entity_repository,
    );

    $this->hierarchyResolver = $hierarchy_resolver;
    $this->configFactory = $config_factory;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get('module_handler'),
      $container->get('current_user'),
      $container->get('entity_field.manager'),
      $container->get('entity_type.bundle.info'),
      $container->get('entity.repository'),
      $container->get('markaspot_group.organisation_hierarchy_resolver'),
      $container->get('config.factory'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getReferenceableEntities($match = NULL, $match_operator = 'CONTAINS', $limit = 0): array {
    $has_admin_access = $this->currentUser->hasPermission('administer taxonomy');
    $has_match = $match !== NULL && $match !== '';

    if ($has_match || $limit > 0) {
      if ($has_admin_access) {
        return DefaultSelection::getReferenceableEntities($match, $match_operator, $limit);
      }

      return $this->getFilteredQueryEntities($match, $match_operator, (int) $limit);
    }

    $configuration = $this->getConfiguration();
    $target_bundles = $configuration['target_bundles'] ?? NULL;
    if ($target_bundles === []) {
      return [];
    }

    $bundles = $this->entityTypeBundleInfo->getBundleInfo('taxonomy_term');
    $bundle_names = is_array($target_bundles) ? $target_bundles : array_keys($bundles);

    $allowed_jur_ids = ($has_admin_access || !$this->allowsServiceCategoryBundle())
      ? []
      : $this->resolveAllowedUnpublishedJurisdictionIds();
    $has_jurisdiction_field = $this->hasServiceCategoryJurisdictionField();
    $entity_langcode = $this->resolveEntityLangcode();

    $options = [];
    $disallowed_terms = [];
    /** @var \Drupal\taxonomy\TermStorageInterface $term_storage */
    $term_storage = $this->entityTypeManager->getStorage('taxonomy_term');

    foreach ($bundle_names as $bundle) {
      $vocabulary = Vocabulary::load($bundle);
      if (!$vocabulary) {
        continue;
      }

      /** @var \Drupal\taxonomy\TermInterface[] $terms */
      $terms = $term_storage->loadTree($vocabulary->id(), 0, NULL, TRUE);
      if ($terms === []) {
        continue;
      }

      foreach ($terms as $term) {
        if (!$has_admin_access) {
          $parent_id = (int) ($term->get('parent')->target_id ?? 0);
          $parent_disallowed = $parent_id > 0 && isset($disallowed_terms[$parent_id]);
          if (
            $parent_disallowed
            || !$this->isTermReferenceable($term, $allowed_jur_ids, $has_jurisdiction_field, $entity_langcode)
          ) {
            $disallowed_terms[(int) $term->id()] = TRUE;
            continue;
          }
        }

        $depth = property_exists($term, 'depth') ? (int) $term->depth : 0;
        $label = (string) ($this->entityRepository->getTranslationFromContext($term)->label() ?? '');
        $options[$vocabulary->id()][$term->id()] = str_repeat('-', $depth) . Html::escape($label);
      }
    }

    return $options;
  }

  /**
   * {@inheritdoc}
   */
  public function countReferenceableEntities($match = NULL, $match_operator = 'CONTAINS'): int {
    if ($this->currentUser->hasPermission('administer taxonomy')) {
      return (int) parent::countReferenceableEntities($match, $match_operator);
    }

    if ($match !== NULL && $match !== '') {
      return $this->countFilteredQueryEntities($match, $match_operator);
    }

    $total = 0;
    foreach ($this->getReferenceableEntities(NULL, $match_operator, 0) as $entities) {
      $total += count($entities);
    }
    return $total;
  }

  /**
   * {@inheritdoc}
   */
  public function validateReferenceableEntities(array $ids): array {
    $valid_ids = parent::validateReferenceableEntities($ids);
    if ($valid_ids === [] || $this->currentUser->hasPermission('administer taxonomy')) {
      return $valid_ids;
    }

    $allowed_jur_ids = $this->allowsServiceCategoryBundle()
      ? $this->resolveAllowedUnpublishedJurisdictionIds()
      : [];
    $has_jurisdiction_field = $this->hasServiceCategoryJurisdictionField();
    $entity_langcode = $this->resolveEntityLangcode();

    $terms = $this->entityTypeManager->getStorage('taxonomy_term')->loadMultiple($valid_ids);
    $filtered = [];
    foreach ($valid_ids as $key => $tid) {
      $term = $terms[$tid] ?? NULL;
      if (
        $term instanceof TermInterface
        // The default translation decides whether a category is internal. A
        // report must stay submittable when only a translation is unpublished;
        // the option lists above still hide that translation's label.
        && ($term->getUntranslated()->isPublished()
          || $this->isTermReferenceable($term, $allowed_jur_ids, $has_jurisdiction_field, $entity_langcode))
      ) {
        $filtered[$key] = $tid;
      }
    }

    return $filtered;
  }

  /**
   * {@inheritdoc}
   */
  protected function buildEntityQuery($match = NULL, $match_operator = 'CONTAINS') {
    $query = DefaultSelection::buildEntityQuery($match, $match_operator);

    if ($this->currentUser->hasPermission('administer taxonomy')) {
      return $query;
    }

    if (!$this->allowsServiceCategoryBundle() || !$this->hasServiceCategoryJurisdictionField()) {
      $query->condition('status', 1);
      return $query;
    }

    $allowed_jur_ids = $this->resolveAllowedUnpublishedJurisdictionIds();
    if ($allowed_jur_ids === []) {
      $query->condition('status', 1);
      return $query;
    }

    $jurisdiction_scope = $query->orConditionGroup()
      ->condition('field_jurisdiction', $allowed_jur_ids, 'IN')
      ->notExists('field_jurisdiction');

    $unpublished = $query->andConditionGroup()
      ->condition('status', 0)
      ->condition('vid', 'service_category')
      ->condition($jurisdiction_scope);

    $status_or = $query->orConditionGroup()
      ->condition('status', 1)
      ->condition($unpublished);
    $query->condition($status_or);

    return $query;
  }

  /**
   * Executes batched query selection with translation-consistent filtering.
   *
   * Uses bounded, deterministically ordered batches so limited autocomplete
   * queries do not load the entire matching vocabulary into memory while still
   * filling the requested limit when leading candidates are filtered out.
   *
   * @param string|null $match
   *   Optional label match string.
   * @param string $match_operator
   *   Match operator.
   * @param int $limit
   *   Maximum number of results to return, or 0 for unlimited.
   *
   * @return array<string, array<int|string, string>>
   *   Referenceable labels keyed by vocabulary and term ID.
   */
  protected function getFilteredQueryEntities(?string $match, string $match_operator, int $limit): array {
    $allowed_jur_ids = $this->allowsServiceCategoryBundle()
      ? $this->resolveAllowedUnpublishedJurisdictionIds()
      : [];
    $has_jurisdiction_field = $this->hasServiceCategoryJurisdictionField();
    $entity_langcode = $this->resolveEntityLangcode();

    $batch_size = $limit > 0
      ? min(max($limit * 2, self::MIN_LIMITED_BATCH_SIZE), self::MAX_QUERY_BATCH_SIZE)
      : self::MAX_QUERY_BATCH_SIZE;
    $term_storage = $this->entityTypeManager->getStorage('taxonomy_term');

    $options = [];
    $count = 0;
    $offset = 0;

    while (TRUE) {
      $ids = $this->buildEntityQuery($match, $match_operator)
        ->sort('tid', 'ASC')
        ->range($offset, $batch_size)
        ->execute();
      if ($ids === []) {
        break;
      }

      $terms = $term_storage->loadMultiple($ids);
      foreach ($ids as $entity_id) {
        $term = $terms[$entity_id] ?? NULL;
        if (
          !$term instanceof TermInterface
          || !$this->isTermReferenceable($term, $allowed_jur_ids, $has_jurisdiction_field, $entity_langcode)
        ) {
          continue;
        }

        $label = (string) ($this->entityRepository->getTranslationFromContext($term)->label() ?? '');
        $options[$term->bundle()][$entity_id] = Html::escape($label);
        $count++;
        if ($limit > 0 && $count >= $limit) {
          return $options;
        }
      }

      if (count($ids) < $batch_size) {
        break;
      }
      $offset += $batch_size;
    }

    return $options;
  }

  /**
   * Counts eligible query matches in bounded batches without buffering labels.
   *
   * @param string $match
   *   Label match string.
   * @param string $match_operator
   *   Match operator.
   *
   * @return int
   *   Total number of referenceable terms matching the query.
   */
  protected function countFilteredQueryEntities(string $match, string $match_operator): int {
    $allowed_jur_ids = $this->allowsServiceCategoryBundle()
      ? $this->resolveAllowedUnpublishedJurisdictionIds()
      : [];
    $has_jurisdiction_field = $this->hasServiceCategoryJurisdictionField();
    $entity_langcode = $this->resolveEntityLangcode();

    $term_storage = $this->entityTypeManager->getStorage('taxonomy_term');
    $total = 0;
    $offset = 0;

    while (TRUE) {
      $ids = $this->buildEntityQuery($match, $match_operator)
        ->sort('tid', 'ASC')
        ->range($offset, self::MAX_QUERY_BATCH_SIZE)
        ->execute();
      if ($ids === []) {
        break;
      }

      $terms = $term_storage->loadMultiple($ids);
      foreach ($ids as $entity_id) {
        $term = $terms[$entity_id] ?? NULL;
        if (
          $term instanceof TermInterface
          && $this->isTermReferenceable($term, $allowed_jur_ids, $has_jurisdiction_field, $entity_langcode)
        ) {
          $total++;
        }
      }

      if (count($ids) < self::MAX_QUERY_BATCH_SIZE) {
        break;
      }
      $offset += self::MAX_QUERY_BATCH_SIZE;
    }

    return $total;
  }

  /**
   * Checks whether a term may be referenced in the current user's scope.
   *
   * @param \Drupal\taxonomy\TermInterface $term
   *   The candidate taxonomy term.
   * @param int[] $allowed_jur_ids
   *   Allowed category-owner jurisdiction IDs for unpublished categories.
   * @param bool $has_jurisdiction_field
   *   Whether service_category defines field_jurisdiction.
   * @param string|null $entity_langcode
   *   Concrete language code of the referencing entity, if available.
   *
   * @return bool
   *   TRUE if the term is publicly published or an allowed unpublished
   *   category.
   */
  protected function isTermReferenceable(
    TermInterface $term,
    array $allowed_jur_ids,
    bool $has_jurisdiction_field,
    ?string $entity_langcode,
  ): bool {
    if ($this->isPubliclyPublished($term, $entity_langcode)) {
      return TRUE;
    }

    if (
      $allowed_jur_ids === []
      || $term->bundle() !== 'service_category'
      || !$has_jurisdiction_field
      || !$term->hasField('field_jurisdiction')
    ) {
      return FALSE;
    }

    $jurisdiction_field = $term->get('field_jurisdiction');
    if ($jurisdiction_field->isEmpty()) {
      return TRUE;
    }

    foreach ($jurisdiction_field as $item) {
      $term_jur_id = (int) ($item->target_id ?? 0);
      if ($term_jur_id <= 0 || !in_array($term_jur_id, $allowed_jur_ids, TRUE)) {
        return FALSE;
      }
    }

    return TRUE;
  }

  /**
   * Checks whether a term is publicly published in the active language context.
   *
   * Both the canonical default translation and the active contextual
   * translation (plus the referencing entity's translation when present) must
   * be published. Unpublishing the default translation marks the category
   * internal across all languages; unpublishing a single translation hides
   * that translation from non-staff accounts until published.
   *
   * @param \Drupal\taxonomy\TermInterface $term
   *   The candidate taxonomy term.
   * @param string|null $entity_langcode
   *   Concrete language code of the referencing entity, if available.
   *
   * @return bool
   *   TRUE when the term is publicly published in this context.
   */
  protected function isPubliclyPublished(TermInterface $term, ?string $entity_langcode): bool {
    $default_term = $term->getUntranslated();
    if (!$default_term->isPublished()) {
      return FALSE;
    }

    $context_term = $this->entityRepository->getTranslationFromContext($term);
    if ($context_term instanceof TermInterface && !$context_term->isPublished()) {
      return FALSE;
    }

    if (
      $entity_langcode !== NULL
      && $term->hasTranslation($entity_langcode)
      && !$term->getTranslation($entity_langcode)->isPublished()
    ) {
      return FALSE;
    }

    return TRUE;
  }

  /**
   * Checks whether the field configuration allows the service_category bundle.
   */
  protected function allowsServiceCategoryBundle(): bool {
    $target_bundles = $this->getConfiguration()['target_bundles'] ?? NULL;
    if ($target_bundles === NULL) {
      return TRUE;
    }
    return is_array($target_bundles) && in_array('service_category', $target_bundles, TRUE);
  }

  /**
   * Checks whether service_category defines field_jurisdiction.
   */
  protected function hasServiceCategoryJurisdictionField(): bool {
    $definitions = $this->entityFieldManager->getFieldDefinitions('taxonomy_term', 'service_category');
    return isset($definitions['field_jurisdiction']);
  }

  /**
   * Resolves a concrete language code from the referencing entity context.
   */
  protected function resolveEntityLangcode(): ?string {
    $entity = $this->getConfiguration()['entity'] ?? NULL;
    if (!$entity instanceof NodeInterface) {
      return NULL;
    }

    $langcode = $entity->language()->getId();
    if (in_array($langcode, [LanguageInterface::LANGCODE_NOT_SPECIFIED, LanguageInterface::LANGCODE_NOT_APPLICABLE], TRUE)) {
      return NULL;
    }

    return $langcode;
  }

  /**
   * Resolves category-owner jurisdiction IDs allowed for unpublished terms.
   *
   * Separates report-jurisdiction authority (downward subtree of elevated
   * staff memberships) from category-ownership inheritance (upward ancestor
   * chain to root) so sibling jurisdictions are never treated as
   * interchangeable and multi-valued or cleared report jurisdictions cannot
   * widen scope.
   *
   * @return int[]
   *   Allowed category-owner jurisdiction IDs, or an empty array when
   *   unpublished categories must remain forbidden.
   */
  protected function resolveAllowedUnpublishedJurisdictionIds(): array {
    $direct_staff_jur_ids = $this->resolveStaffJurisdictionIds();
    if ($direct_staff_jur_ids === []) {
      return [];
    }

    $operated_jur_ids = $this->resolveOperatedJurisdictionIds($direct_staff_jur_ids);
    if ($operated_jur_ids === []) {
      return [];
    }

    $entity = $this->getConfiguration()['entity'] ?? NULL;
    if (!$entity instanceof NodeInterface || $entity->bundle() !== 'service_request') {
      return $this->resolveCategoryOwnerJurisdictionIds($operated_jur_ids);
    }

    $submitted_ids = $this->extractNodeJurisdictionIds($entity);
    if ($submitted_ids === NULL) {
      return [];
    }

    $original_ids = [];
    if (!$entity->isNew()) {
      $original = $this->loadOriginalNode($entity);
      if (!$original instanceof NodeInterface) {
        return [];
      }

      $original_ids = $this->extractNodeJurisdictionIds($original);
      if ($original_ids === NULL) {
        return [];
      }

      // Every persisted jurisdiction on an existing report must be inside the
      // acting staff member's operated subtree so clearing or re-targeting
      // field_jurisdiction on a foreign report cannot escape scope.
      if ($original_ids !== [] && array_diff($original_ids, $operated_jur_ids) !== []) {
        return [];
      }
    }

    $effective_ids = $submitted_ids !== [] ? $submitted_ids : $original_ids;
    if ($effective_ids === []) {
      // New reports may not have field_jurisdiction populated before presave;
      // persisted reports with no jurisdiction fail closed.
      return $entity->isNew()
        ? $this->resolveCategoryOwnerJurisdictionIds($operated_jur_ids)
        : [];
    }

    // Every effective target jurisdiction must be within operated authority
    // and all targets must share one valid root jurisdiction.
    if (array_diff($effective_ids, $operated_jur_ids) !== []) {
      return [];
    }

    $root_ids = [];
    foreach ($effective_ids as $jur_id) {
      $root_id = $this->resolveRootJurisdictionId($jur_id);
      if ($root_id === NULL) {
        return [];
      }
      $root_ids[$root_id] = $root_id;
    }

    if (count($root_ids) !== 1) {
      return [];
    }

    return $this->resolveCategoryOwnerJurisdictionIds($effective_ids);
  }

  /**
   * Resolves direct jurisdiction IDs where the current user holds staff roles.
   *
   * Requires an elevated jurisdiction staff group role rather than plain
   * membership or organisation-derived membership so ordinary members and
   * contractors do not gain internal category privileges.
   *
   * @return int[]
   *   Unique positive jurisdiction group IDs.
   */
  protected function resolveStaffJurisdictionIds(): array {
    if ($this->currentUser->isAnonymous() || (int) $this->currentUser->id() <= 0) {
      return [];
    }

    $jur_type = $this->getJurisdictionGroupType();
    $staff_role_ids = [];
    foreach (WorkspaceVisibilityService::ELEVATED_JURISDICTION_ROLE_SUFFIXES as $suffix) {
      $staff_role_ids[] = $jur_type . '-' . $suffix;
      $staff_role_ids[] = 'jur-' . $suffix;
    }
    $staff_role_ids = array_values(array_unique($staff_role_ids));

    $jur_ids = [];
    foreach (GroupMembership::loadByUser($this->currentUser, $staff_role_ids) as $membership) {
      $group = $membership->getGroup();
      if ($group instanceof GroupInterface && $group->bundle() === $jur_type) {
        $group_id = (int) $group->id();
        if ($group_id > 0) {
          $jur_ids[] = $group_id;
        }
      }
    }

    return array_values(array_unique($jur_ids));
  }

  /**
   * Resolves the downward subtree of jurisdictions staff may operate on.
   *
   * @param int[] $direct_staff_jur_ids
   *   Direct elevated jurisdiction group IDs.
   *
   * @return int[]
   *   Unique positive jurisdiction IDs in the operated subtree.
   */
  protected function resolveOperatedJurisdictionIds(array $direct_staff_jur_ids): array {
    $operated = [];
    foreach ($direct_staff_jur_ids as $staff_jur_id) {
      try {
        foreach ($this->hierarchyResolver->getScopeJurisdictionIds($staff_jur_id) as $scope_id) {
          $scope_int = (int) $scope_id;
          if ($scope_int > 0) {
            $operated[] = $scope_int;
          }
        }
      }
      catch (\Throwable) {
        return [];
      }
    }

    return array_values(array_unique($operated));
  }

  /**
   * Resolves upward category-owner jurisdiction IDs without expanding siblings.
   *
   * @param int[] $target_jur_ids
   *   Validated jurisdiction group IDs.
   *
   * @return int[]
   *   Unique positive jurisdiction IDs (each target plus its ancestors up to
   *   its validated root), or an empty array on any hierarchy failure.
   */
  protected function resolveCategoryOwnerJurisdictionIds(array $target_jur_ids): array {
    $owners = [];
    foreach ($target_jur_ids as $jur_id) {
      $root_id = $this->resolveRootJurisdictionId($jur_id);
      if ($root_id === NULL) {
        return [];
      }

      try {
        $ancestors = $this->hierarchyResolver->getAncestorIds($jur_id);
      }
      catch (\Throwable) {
        return [];
      }

      if ($jur_id !== $root_id && !in_array($root_id, $ancestors, TRUE)) {
        return [];
      }

      $owners[] = $jur_id;
      foreach ($ancestors as $ancestor_id) {
        $ancestor_int = (int) $ancestor_id;
        if ($ancestor_int > 0) {
          $owners[] = $ancestor_int;
        }
      }
    }

    return array_values(array_unique($owners));
  }

  /**
   * Resolves the validated root jurisdiction ID, failing closed on errors.
   */
  protected function resolveRootJurisdictionId(int $jur_id): ?int {
    try {
      $root_id = $this->hierarchyResolver->getRootJurisdictionId($jur_id);
    }
    catch (\Throwable) {
      return NULL;
    }

    return ($root_id !== NULL && $root_id > 0) ? $root_id : NULL;
  }

  /**
   * Extracts all target jurisdiction IDs from a service request node.
   *
   * @return int[]|null
   *   Unique positive jurisdiction IDs, or NULL if any delta is invalid.
   */
  protected function extractNodeJurisdictionIds(NodeInterface $node): ?array {
    if (!$node->hasField('field_jurisdiction')) {
      return [];
    }

    $ids = [];
    foreach ($node->get('field_jurisdiction') as $item) {
      $target_id = (int) ($item->target_id ?? 0);
      if ($target_id <= 0) {
        return NULL;
      }
      $ids[] = $target_id;
    }

    return array_values(array_unique($ids));
  }

  /**
   * Loads the persisted state of an existing service request node.
   */
  protected function loadOriginalNode(NodeInterface $entity): ?NodeInterface {
    $original = $entity->getOriginal();
    if ($original instanceof NodeInterface) {
      return $original;
    }

    $nid = $entity->id();
    if ($nid === NULL) {
      return NULL;
    }

    $loaded = $this->entityTypeManager->getStorage('node')->loadUnchanged($nid);
    return $loaded instanceof NodeInterface ? $loaded : NULL;
  }

  /**
   * Gets the configured jurisdiction group bundle name.
   */
  protected function getJurisdictionGroupType(): string {
    $configured = $this->configFactory
      ->get('markaspot_open311.settings')
      ->get('jurisdiction_group_type');
    return is_string($configured) && $configured !== '' ? $configured : 'jur';
  }

}
