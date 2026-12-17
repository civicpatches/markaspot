<?php

declare(strict_types=1);

namespace Drupal\markaspot_nuxt\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Site\Settings;
use Drupal\group\Entity\GroupInterface;
use Drupal\markaspot_group\Service\JurisdictionHierarchyResolverInterface;

/**
 * Resolves feature flags across platform, tenant, and jurisdiction scopes.
 */
class FeatureScopeResolver {

  /**
   * Authoritative scope assignment for dashboard-managed feature flags.
   */
  public const SCOPE_MAP = [
    'onboardingTour' => 'platform',
    'passwordless' => 'platform',
    'loginLink' => 'platform',
    'piiRedaction' => 'platform',
    'privacyBlockOnFlag' => 'platform',
    'privacyNotice' => 'platform',
    'aiAnalysis' => 'tenant',
    'aiProcessing' => 'tenant',
    // Typed status-note text is the operator's brief for the AI draft. One
    // value at the root decides for the whole tenant; effective only together
    // with aiProcessing.
    'aiNoteBrief' => 'tenant',
    'operationsDashboard' => 'tenant',
    'assignmentSyncsOrganisation' => 'tenant',
    'personalAssignment' => 'tenant',
    'delegationNoteRequired' => 'tenant',
    'bulkAssignmentNoteRequired' => 'tenant',
    // Review before publish holds every new report of the tenant, so one
    // value at the root decides for all of its jurisdictions.
    'reviewBeforePublish' => 'tenant',
    'dashboard' => 'tenant',
    // Organisation and facility management operate on the root portfolio, so
    // a child workspace inherits the root's opt-in (same as 'dashboard').
    'organisations' => 'tenant',
    'facilities' => 'tenant',
    'areas' => 'tenant',
    'dashboardRequestCreate' => 'tenant',
    'photoReporting' => 'jurisdiction',
    'classicReporting' => 'jurisdiction',
    'voting' => 'jurisdiction',
    'formFirst' => 'jurisdiction',
    'objectId' => 'jurisdiction',
    'party' => 'jurisdiction',
    'following' => 'jurisdiction',
    'feedback' => 'jurisdiction',
    'contactForm' => 'jurisdiction',
    'statistics' => 'jurisdiction',
    'pwaInstallPrompt' => 'jurisdiction',
    'moderation' => 'jurisdiction',
    'emergency' => 'jurisdiction',
    'funFacts' => 'jurisdiction',
    'search' => 'jurisdiction',
    'boundaries' => 'jurisdiction',
    'forms.allowParentCategorySelection' => 'jurisdiction',
    'forms.lockPhotoLocation' => 'jurisdiction',
    // Distance in whole metres, not a boolean: same scope as the photo
    // location lock. Resolved by readPhotoLocationDeviationHint(), never by
    // the boolean defaults below.
    'forms.photoLocationDeviationHint' => 'jurisdiction',
    // Staff must enter a description when they create a report in the
    // dashboard. Off by default.
    'forms.requireDashboardDescription' => 'jurisdiction',
    // Report form configuration objects. Not booleans: they only take part in
    // the editability check, the citizen settings pass them through as stored.
    'unifiedReporting' => 'jurisdiction',
    'photoRequiredCategories' => 'jurisdiction',
  ];

  /**
   * Current defaults for flags exposed by the dashboard endpoint.
   */
  private const DEFAULTS = [
    'photoReporting' => TRUE,
    'classicReporting' => FALSE,
    'voting' => FALSE,
    'formFirst' => FALSE,
    'objectId' => FALSE,
    'party' => FALSE,
    'following' => FALSE,
    'feedback' => FALSE,
    'contactForm' => FALSE,
    'statistics' => FALSE,
    'pwaInstallPrompt' => FALSE,
    'moderation' => FALSE,
    // Default ON: photo analysis ships in every edition (incl. OSS) and the
    // citizen frontend always treated a missing key as enabled. The resolver
    // materialises every key explicitly, so a FALSE default here would
    // silently switch photo AI off for every tenant that never stored the
    // flag. Costs are capped by the markaspot_ai budgets, not by this flag.
    'aiAnalysis' => TRUE,
    'aiProcessing' => FALSE,
    // Off: the note draft only rewords typed text, as before the switch.
    'aiNoteBrief' => FALSE,
    'operationsDashboard' => FALSE,
    'assignmentSyncsOrganisation' => FALSE,
    // Opt-in per tenant: person assignment is off until a tenant switches it
    // on in the dashboard features settings.
    'personalAssignment' => FALSE,
    'delegationNoteRequired' => FALSE,
    'bulkAssignmentNoteRequired' => FALSE,
    // Off: new reports follow the publish default of the content type.
    'reviewBeforePublish' => FALSE,
    'dashboard' => TRUE,
    // Conservative constant; the effective default is operating-mode aware
    // via featureDefault(): opt-in on SaaS, enabled on self-hosted.
    'organisations' => FALSE,
    // Conservative constant; the effective default is operating-mode aware
    // via featureDefault(): opt-in on SaaS, enabled on self-hosted.
    'facilities' => FALSE,
    'areas' => FALSE,
    'dashboardRequestCreate' => TRUE,
    'onboardingTour' => FALSE,
    'passwordless' => FALSE,
    'loginLink' => TRUE,
    'piiRedaction' => FALSE,
    'privacyBlockOnFlag' => FALSE,
    'privacyNotice' => FALSE,
    'emergency' => FALSE,
    'funFacts' => FALSE,
    'search' => TRUE,
    'boundaries' => FALSE,
    'forms.allowParentCategorySelection' => FALSE,
    'forms.lockPhotoLocation' => FALSE,
    'forms.requireDashboardDescription' => FALSE,
  ];

  /**
   * Feature flags additionally constrained by the workspace tier.
   *
   * AiAnalysis is deliberately NOT tier-gated: photo analysis ships in every
   * edition including OSS, and per-tier cost control happens through the
   * markaspot_ai budget limits instead of a hard feature gate.
   */
  public const TIER_GATED = [
    'operationsDashboard',
    'aiProcessing',
  ];

  /**
   * Tier-specific entitlements for features constrained by TIER_GATED.
   *
   * The ladder is cumulative: upgrading must never remove a feature.
   * Community retains the Operations Dashboard from Professional, while
   * advanced AI processing is a Premium differentiator alongside SMTP/MCP.
   * Quotas are not modelled here because enterprise quantities are contractual.
   */
  public const TIER_FEATURE_ENTITLEMENT = [
    'pro' => self::TIER_GATED,
    'heart' => self::TIER_GATED,
    'community' => ['operationsDashboard'],
    'premium' => self::TIER_GATED,
  ];

  /**
   * Platform flags whose NULL config value derives from the operating mode.
   *
   * NULL means "no operator decision recorded": SaaS installs need these on
   * (OTP login is the primary sign-in path, the tour targets workspaces),
   * self-hosted installs default them off.
   */
  private const MODE_DERIVED_PLATFORM_FLAGS = [
    'onboardingTour',
    'passwordless',
  ];

  /**
   * Largest category ID the dashboard can round-trip (JS safe integer).
   */
  public const MAX_CATEGORY_ID = 9007199254740991;

  /**
   * Largest photo location deviation hint threshold in metres.
   */
  public const MAX_PHOTO_LOCATION_DEVIATION_HINT = 5000;

  /**
   * Constructs a feature scope resolver.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly JurisdictionHierarchyResolverInterface $hierarchyResolver,
    private readonly ?ModuleHandlerInterface $moduleHandler = NULL,
    private readonly ?JurisdictionHierarchyResolverInterface $strictHierarchyResolver = NULL,
  ) {}

  /**
   * Resolves the effective feature values for a jurisdiction.
   */
  public function resolveEffectiveFeatures(GroupInterface $jur): array {
    $jurisdiction_config = $this->readNuxtConfig($jur);
    $features = is_array($jurisdiction_config['features'] ?? NULL)
      ? $jurisdiction_config['features']
      : [];
    $legacy_forms = is_array($jurisdiction_config['forms'] ?? NULL)
      ? $jurisdiction_config['forms']
      : [];
    $feature_forms = is_array($features['forms'] ?? NULL) ? $features['forms'] : [];
    if ($legacy_forms !== [] || $feature_forms !== []) {
      $features['forms'] = array_replace($legacy_forms, $feature_forms);
    }

    foreach (self::DEFAULTS as $key => $default) {
      $default = $this->featureDefault($key, $default);
      if ($key === 'boundaries'
        && $jur->hasField('field_boundary')
        && !$jur->get('field_boundary')->isEmpty()) {
        $default = TRUE;
      }
      $value = $this->readFeatureValue($jurisdiction_config, $key, $default);
      $this->writeFeatureValue($features, $key, $value);
    }

    $root = $this->getRootJurisdiction($jur);
    $root_config = $this->readNuxtConfig($root);
    foreach (self::SCOPE_MAP as $key => $scope) {
      if ($scope === 'tenant') {
        $value = $this->readFeatureValue($root_config, $key, $this->featureDefault($key, self::DEFAULTS[$key] ?? FALSE));
        $root_value = $this->readDotPath($root_config, 'features.' . $key);
        if (!str_contains($key, '.')) {
          $features[$key] = is_array($root_value) ? $root_value : $value;
        }
        $this->writeFeatureValue($features, $key, $value);
      }
    }

    foreach (self::SCOPE_MAP as $key => $scope) {
      if ($scope !== 'platform') {
        continue;
      }
      $this->writeFeatureValue($features, $key, $this->isPlatformFeatureEnabled($key));
    }

    $moderation_platform_rule = $this->moderationPlatformRule();
    if ($moderation_platform_rule !== NULL) {
      $this->writeFeatureValue($features, 'moderation', $moderation_platform_rule);
    }

    foreach (self::TIER_GATED as $key) {
      if (!$this->isTierFeatureAllowed($key, $jur)) {
        $this->writeFeatureValue($features, $key, FALSE);
      }
    }

    // Citizen forms compare category IDs strictly as numbers; stored lists may
    // carry integer strings from hand-edited configs.
    if (array_key_exists('photoRequiredCategories', $features)) {
      $features['photoRequiredCategories'] = self::readCategoryIdList($features['photoRequiredCategories']);
    }

    // The deviation hint threshold is always delivered as an integer, 0 when
    // off. Same precedence as the boolean form flags: a valid features.forms
    // value wins over a valid legacy top-level forms value.
    $features['forms'] = is_array($features['forms'] ?? NULL) ? $features['forms'] : [];
    $hint = $this->readDotPath($jurisdiction_config, 'features.forms.photoLocationDeviationHint');
    if (!self::isStoredPhotoLocationDeviationHint($hint)) {
      $hint = $this->readDotPath($jurisdiction_config, 'forms.photoLocationDeviationHint');
    }
    $features['forms']['photoLocationDeviationHint'] = self::readPhotoLocationDeviationHint($hint);

    // Hard platform gate, applied last so no stored root or child opt-in can
    // resurrect an enterprise-only feature on the shared platform.
    if ($this->excludesEnterpriseFeatures()) {
      foreach (self::SELF_SERVICE_EXCLUDED as $key) {
        $this->writeFeatureValue($features, $key, FALSE);
      }
    }

    return $features;
  }

  /**
   * Checks whether a feature may be edited in a jurisdiction context.
   */
  public function isEditable(string $key, GroupInterface $jur): bool {
    $scope = self::SCOPE_MAP[$key] ?? NULL;
    if ($scope === 'platform' || in_array($key, self::OPERATOR_MANAGED, TRUE)) {
      return FALSE;
    }
    if ($key === 'moderation' && $this->moderationPlatformRule() !== NULL) {
      return FALSE;
    }
    // Enterprise-only features must never be advertised as editable on the
    // shared platform: a settings PATCH could store the flag, but the hard
    // gate in resolveEffectiveFeatures() would ignore it, which is exactly
    // the silent-drop contract violation we refuse to ship.
    if ($this->excludesEnterpriseFeatures()
      && in_array($key, self::SELF_SERVICE_EXCLUDED, TRUE)) {
      return FALSE;
    }
    if ($scope === 'tenant') {
      $root_id = $this->hierarchyResolver->getRootJurisdictionId((int) $jur->id());
      return $root_id === NULL || $root_id === (int) $jur->id();
    }
    return $scope === 'jurisdiction';
  }

  /**
   * Reads a boolean from the effective feature set.
   */
  public function isEnabledEffective(string $dotPath, GroupInterface $jur, ?bool $default = NULL): bool {
    $path = str_starts_with($dotPath, 'features.')
      ? substr($dotPath, strlen('features.'))
      : $dotPath;
    $scope_key = str_ends_with($path, '.enabled')
      ? substr($path, 0, -strlen('.enabled'))
      : $path;
    $scope = self::SCOPE_MAP[$scope_key] ?? NULL;

    if ($scope === 'platform') {
      return $this->isPlatformFeatureEnabled($scope_key, $default);
    }
    if ($scope_key === 'moderation') {
      $moderation_platform_rule = $this->moderationPlatformRule();
      if ($moderation_platform_rule !== NULL) {
        return $moderation_platform_rule;
      }
    }

    $source = $scope === 'tenant' ? $this->getRootJurisdiction($jur) : $jur;
    $default ??= $this->featureDefault($scope_key, self::DEFAULTS[$scope_key] ?? FALSE);
    $value = $this->readFeatureValue($this->readNuxtConfig($source), $scope_key, $default);
    if (in_array($scope_key, self::TIER_GATED, TRUE)
      && !$this->isTierFeatureAllowed($scope_key, $jur)) {
      return FALSE;
    }
    // Hard platform gate: enterprise-only features stay off on the shared
    // platform even when a stored opt-in exists (see SELF_SERVICE_EXCLUDED).
    if (in_array($scope_key, self::SELF_SERVICE_EXCLUDED, TRUE)
      && $this->excludesEnterpriseFeatures()) {
      return FALSE;
    }
    return $value;
  }

  /**
   * Reads a platform feature flag from central configuration.
   *
   * A NULL config value on a mode-derived flag means "no operator decision
   * recorded" and resolves from markaspot_operating_mode (saas => TRUE).
   * A NULL privacyNotice keeps the pre-scope-split behaviour: the citizen
   * frontend always showed the disclosure when no tenant had decided, so
   * the visible notice stays on while the stricter GDPR consent coupling
   * only engages on an explicit operator TRUE (see
   * isPlatformFeatureExplicitlyEnabled()). Any other missing or non-boolean
   * value falls back to the caller-supplied default, then to the shared
   * flag defaults.
   */
  public function isPlatformFeatureEnabled(string $key, ?bool $default = NULL): bool {
    $value = $this->readPlatformFeatureRaw($key);
    if ($value === NULL && in_array($key, self::MODE_DERIVED_PLATFORM_FLAGS, TRUE)) {
      return Settings::get('markaspot_operating_mode', 'self_hosted') === 'saas';
    }
    if ($value === NULL && $key === 'privacyNotice') {
      return TRUE;
    }
    if (is_bool($value)) {
      return $value;
    }
    return $default ?? $this->featureDefault($key, self::DEFAULTS[$key] ?? FALSE);
  }

  /**
   * Value of markaspot_nuxt.settings:enterprise_showcase that engages it.
   */
  public const ENTERPRISE_SHOWCASE_ENABLED = 'enabled';

  /**
   * Features excluded from the self-service platform altogether.
   *
   * Product decision (2026-07-30, US-HOA strategy section 11): contractor
   * management, vendor routing and facility/QR management are exclusive to
   * enterprise stacks. On the shared SaaS platform they are FORCED OFF, a
   * stored features.* opt-in does not bring them back; customers who need
   * them buy a dedicated stack. This is a platform gate like TIER_GATED,
   * not a default.
   */
  public const SELF_SERVICE_EXCLUDED = [
    'organisations',
    'facilities',
    'areas',
  ];

  /**
   * Tenant flags that only the operator may change.
   *
   * The dashboard flag gates every dashboard route, including the settings
   * page that sets it: a tenant admin switching it off locks themselves out
   * with no way back through the UI. Operators change it on the group entity.
   */
  public const OPERATOR_MANAGED = [
    'dashboard',
    'areas',
  ];

  /**
   * Detects the shared self-service platform.
   *
   * An explicitly configured operating mode always wins: development
   * environments run the fastmap module alongside a self_hosted setting and
   * must keep enterprise platform defaults. The module backstop only
   * classifies containers that never declared a mode. Tierless TIER_GATED
   * features deliberately retain their stricter, independent FastMap
   * backstop in isTierFeatureAllowed().
   */
  public function isSelfServicePlatform(): bool {
    $mode = Settings::get('markaspot_operating_mode');
    if ($mode === 'saas') {
      return TRUE;
    }
    if ($mode === 'self_hosted') {
      return FALSE;
    }
    return $this->moduleHandler !== NULL
      && $this->moduleHandler->moduleExists('markaspot_fastmap');
  }

  /**
   * Detects an operator-run stack that showcases the enterprise edition.
   *
   * The demo.mark-a-spot.com stack runs in saas mode for tenant isolation,
   * yet it is sold as the enterprise demo and must show organisations,
   * facilities and the tier-gated tools. The flag lives in stack
   * configuration that only platform operators can write (drush or site
   * config), never in the per-jurisdiction features.* values that tenant
   * admins edit. It is off unless set, so a forgotten flag keeps the
   * stricter self-service gate.
   *
   * The value is the exact string 'enabled', not a boolean: drush config:set
   * casts the string 'false' to TRUE for boolean schema keys, which would
   * switch the showcase on while an operator tries to switch it off. Any
   * other value, including 'false', '0' or TRUE, keeps it off.
   */
  public function isEnterpriseShowcase(): bool {
    return $this->configFactory
      ->get('markaspot_nuxt.settings')
      ->get('enterprise_showcase') === self::ENTERPRISE_SHOWCASE_ENABLED;
  }

  /**
   * Whether this stack grants enterprise-only features.
   *
   * TRUE on enterprise/self-hosted stacks and on an operated enterprise
   * showcase. Only enterprise feature gates consult it; tenant isolation,
   * privacy filters and the platform moderation default keep using
   * isSelfServicePlatform() and stay strict on a showcase.
   */
  public function allowsEnterpriseFeatures(): bool {
    return !$this->isSelfServicePlatform() || $this->isEnterpriseShowcase();
  }

  /**
   * Authoritatively evaluates whether geographic routing areas are enabled.
   *
   * Fails closed on missing module, shared self-service stacks (unless run as
   * an enterprise showcase), missing strict hierarchy resolver, non-root or
   * unpublished groups, disabled organisations, or malformed untranslated
   * field_nuxt_config JSON.
   */
  public function isAreasEnabledForRoot(?GroupInterface $rootGroup): bool {
    if ($this->moduleHandler?->moduleExists('markaspot_areas') !== TRUE) {
      return FALSE;
    }
    if (!$this->allowsEnterpriseFeatures()) {
      return FALSE;
    }
    if ($this->strictHierarchyResolver === NULL || !$rootGroup instanceof GroupInterface) {
      return FALSE;
    }

    $source = $rootGroup;
    if (!$rootGroup->isDefaultTranslation()) {
      $untranslated = $rootGroup->getUntranslated();
      if (!$untranslated instanceof GroupInterface) {
        return FALSE;
      }
      $source = $untranslated;
    }

    $configured_type = $this->configFactory->get('markaspot_open311.settings')->get('jurisdiction_group_type');
    $jur_type = is_string($configured_type) && $configured_type !== '' ? $configured_type : 'jur';
    if ($source->bundle() !== $jur_type || !$source->isPublished()) {
      return FALSE;
    }

    $root_id = (int) $source->id();
    if ($root_id <= 0 || $this->strictHierarchyResolver->getRootJurisdictionId($root_id) !== $root_id) {
      return FALSE;
    }

    if ($this->isEnabledEffective('organisations', $source) !== TRUE) {
      return FALSE;
    }

    if (!$source->hasField('field_nuxt_config') || $source->get('field_nuxt_config')->isEmpty()) {
      return TRUE;
    }

    $field = $source->get('field_nuxt_config');
    $items = method_exists($field, 'getValue') ? $field->getValue() : [];
    $raw = $items[0]['value'] ?? ($field->value ?? NULL);
    if ($raw === NULL || $raw === '') {
      return TRUE;
    }
    if (!is_string($raw)) {
      return FALSE;
    }

    try {
      // Decode objects as stdClass so JSON [] is rejected rather than merged
      // with JSON {} into an empty PHP array.
      $decoded = json_decode($raw, FALSE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      return FALSE;
    }

    if (!$decoded instanceof \stdClass) {
      return FALSE;
    }
    if (!property_exists($decoded, 'features')) {
      return TRUE;
    }
    if (!$decoded->features instanceof \stdClass) {
      return FALSE;
    }
    if (!property_exists($decoded->features, 'areas')) {
      return TRUE;
    }

    $areas = $decoded->features->areas;
    if (is_bool($areas)) {
      return $areas;
    }
    if ($areas instanceof \stdClass) {
      $vars = get_object_vars($areas);
      if (count($vars) === 1 && array_key_exists('enabled', $vars) && is_bool($vars['enabled'])) {
        return $vars['enabled'];
      }
    }

    return FALSE;
  }

  /**
   * Whether SELF_SERVICE_EXCLUDED features are forced off on this stack.
   */
  private function excludesEnterpriseFeatures(): bool {
    return !$this->allowsEnterpriseFeatures();
  }

  /**
   * Resolves the effective default for a feature key.
   *
   * Most keys use the DEFAULTS constant as-is. The SELF_SERVICE_EXCLUDED
   * features default to the platform split: enabled on enterprise stacks,
   * off on the shared platform (where resolveEffectiveFeatures() also forces
   * them off regardless of stored values).
   */
  private function featureDefault(string $key, bool $default): bool {
    if (in_array($key, self::SELF_SERVICE_EXCLUDED, TRUE)) {
      return !$this->excludesEnterpriseFeatures();
    }
    return $default;
  }

  /**
   * Checks whether the operator explicitly enabled a platform flag.
   *
   * Consumers with side effects beyond display (e.g. the GDPR consent
   * requirement coupled to privacyNotice) must only engage on a recorded
   * operator decision, never on a derived default.
   */
  public function isPlatformFeatureExplicitlyEnabled(string $key): bool {
    return $this->readPlatformFeatureRaw($key) === TRUE;
  }

  /**
   * Returns the raw stored platform flag value, or NULL when unset.
   */
  private function readPlatformFeatureRaw(string $key): ?bool {
    $platform_features = $this->configFactory
      ->get('markaspot_nuxt.settings')
      ->get('platform_features');
    $platform_features = is_array($platform_features) ? $platform_features : [];
    $value = $platform_features[$key] ?? NULL;
    return is_bool($value) ? $value : NULL;
  }

  /**
   * Resolves the optional platform-wide citizen flagging rule.
   */
  private function moderationPlatformRule(): ?bool {
    $value = $this->readPlatformFeatureRaw('moderation');
    if ($value !== NULL) {
      return $value;
    }
    return $this->isSelfServicePlatform() ? TRUE : NULL;
  }

  /**
   * Checks whether one tier-gated feature is allowed for a jurisdiction.
   *
   * A child's explicit tier wins so one Premium community cannot elevate its
   * siblings. Only an empty child tier inherits from the portfolio root. When
   * neither carries a tier, the operating-mode/FastMap backstop applies to all
   * tier-gated features together.
   */
  public function isTierFeatureAllowed(string $key, GroupInterface $jur): bool {
    if (!in_array($key, self::TIER_GATED, TRUE)) {
      return FALSE;
    }

    $tier = $this->resolveTier($jur);
    if ($tier !== NULL) {
      $entitled_features = self::TIER_FEATURE_ENTITLEMENT[$tier] ?? [];
      return in_array($key, $entitled_features, TRUE);
    }

    // No tier recorded: only genuine enterprise/self-hosted installs get the
    // full feature set. The fastmap module marks the workspace-SaaS platform
    // even when the operating-mode environment variable is missing, so a
    // misconfigured SaaS container cannot fall back to "everything allowed"
    // (tierless demo workspaces must stay on the free gate). An operated
    // enterprise showcase is the one deliberate exception; a workspace with a
    // recorded tier never reaches this branch.
    if ($this->isEnterpriseShowcase()) {
      return TRUE;
    }
    if (Settings::get('markaspot_operating_mode', 'self_hosted') === 'saas') {
      return FALSE;
    }
    return $this->moduleHandler === NULL
      || !$this->moduleHandler->moduleExists('markaspot_fastmap');
  }

  /**
   * Checks whether all currently tier-gated features are allowed.
   *
   * Kept as a backwards-compatible aggregate for consumers that genuinely
   * require the complete tier-gated set. Feature-specific consumers must use
   * isTierFeatureAllowed() instead.
   */
  public function canUseTierGatedFeatures(GroupInterface $jur): bool {
    foreach (self::TIER_GATED as $key) {
      if (!$this->isTierFeatureAllowed($key, $jur)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Resolves the child-first tier, inheriting from the root only when empty.
   */
  private function resolveTier(GroupInterface $jur): ?string {
    $tier = $this->readTier($jur);
    if ($tier !== NULL) {
      return $tier;
    }

    $root = $this->getRootJurisdiction($jur);
    if ((int) $root->id() === (int) $jur->id()) {
      return NULL;
    }
    return $this->readTier($root);
  }

  /**
   * Reads a non-empty tier value from a jurisdiction.
   */
  private function readTier(GroupInterface $jur): ?string {
    if (!$jur->hasField('field_tier') || $jur->get('field_tier')->isEmpty()) {
      return NULL;
    }
    return (string) $jur->get('field_tier')->value;
  }

  /**
   * Checks whether this installation uses organisation groups at all.
   *
   * Organisation management only exists in enterprise/self-hosted setups;
   * the SaaS platform has no org creation or administration. The check is
   * data-driven (are there any org groups?) instead of relying on the
   * operating-mode environment, so the dashboard never offers org-coupled
   * toggles that have nothing to act on.
   */
  public function hasOrganisationFeatures(): bool {
    $ids = $this->entityTypeManager->getStorage('group')->getQuery()
      ->condition('type', 'org')
      ->accessCheck(FALSE)
      ->range(0, 1)
      ->execute();
    return $ids !== [];
  }

  /**
   * Loads the root jurisdiction, falling back to the supplied group.
   */
  private function getRootJurisdiction(GroupInterface $jur): GroupInterface {
    $root_id = $this->hierarchyResolver->getRootJurisdictionId((int) $jur->id());
    if ($root_id === NULL || $root_id === (int) $jur->id()) {
      return $jur;
    }
    $root = $this->entityTypeManager->getStorage('group')->load($root_id);
    return $root instanceof GroupInterface ? $root : $jur;
  }

  /**
   * Reads decoded Nuxt configuration from the untranslated group entity.
   */
  private function readNuxtConfig(GroupInterface $jur): array {
    $source = $jur;
    if (!$jur->isDefaultTranslation()) {
      $untranslated = $jur->getUntranslated();
      if ($untranslated instanceof GroupInterface) {
        $source = $untranslated;
      }
    }
    if (!$source->hasField('field_nuxt_config') || $source->get('field_nuxt_config')->isEmpty()) {
      return [];
    }
    $field = $source->get('field_nuxt_config');
    $items = method_exists($field, 'getValue') ? $field->getValue() : [];
    $raw = $items[0]['value'] ?? ($field->value ?? NULL);
    if (!is_string($raw) || $raw === '') {
      return [];
    }
    $decoded = json_decode($raw, TRUE);
    return is_array($decoded) ? $decoded : [];
  }

  /**
   * Reads a feature value, including legacy form and boundary defaults.
   */
  private function readFeatureValue(array $config, string $key, bool $default): bool {
    if ($key === 'boundaries') {
      $stored = $this->readDotPath($config, 'features.boundaries');
      if ($stored === NULL) {
        return $default;
      }
    }
    if (str_starts_with($key, 'forms.')) {
      // Form flags live below features.forms; older configs kept them in a
      // top-level forms object, which still counts without a feature value.
      $legacy = $this->readDotPath($config, $key);
      $stored = $this->readDotPath($config, 'features.' . $key);
      return is_bool($stored) ? $stored : (is_bool($legacy) ? $legacy : $default);
    }
    $stored = $this->readDotPath($config, 'features.' . $key);
    if (is_bool($stored)) {
      return $stored;
    }
    if (is_array($stored) && is_bool($stored['enabled'] ?? NULL)) {
      return $stored['enabled'];
    }
    return $default;
  }

  /**
   * Writes a resolved boolean while preserving nested response shapes.
   */
  private function writeFeatureValue(array &$features, string $key, bool $value): void {
    if ($key === 'facilities' || $key === 'areas') {
      $features[$key] = $value;
      return;
    }
    if (in_array($key, ['emergency', 'funFacts', 'search', 'boundaries', 'privacyNotice'], TRUE)) {
      $existing = is_array($features[$key] ?? NULL) ? $features[$key] : [];
      $features[$key] = ['enabled' => $value] + $existing;
      return;
    }
    if (str_starts_with($key, 'forms.')) {
      $features['forms'] = is_array($features['forms'] ?? NULL) ? $features['forms'] : [];
      $features['forms'][substr($key, strlen('forms.'))] = $value;
      return;
    }
    if (is_array($features[$key] ?? NULL)) {
      $features[$key] = ['enabled' => $value] + $features[$key];
      return;
    }
    $features[$key] = $value;
  }

  /**
   * Reads a stored category ID list leniently.
   *
   * Keeps IDs that parseCategoryId() accepts, drops everything else, and
   * returns unique IDs in ascending order. Reading never fails: a single
   * malformed entry must not hide the valid ones.
   *
   * @param mixed $value
   *   The stored value.
   *
   * @return int[]
   *   The valid category IDs.
   */
  public static function readCategoryIdList(mixed $value): array {
    if (!is_array($value)) {
      return [];
    }
    $ids = [];
    foreach ($value as $id) {
      $id = self::parseCategoryId($id);
      if ($id !== NULL) {
        $ids[$id] = $id;
      }
    }
    sort($ids);
    return array_values($ids);
  }

  /**
   * Parses one category ID.
   *
   * Accepts positive integers and integer strings up to MAX_CATEGORY_ID, the
   * largest value the dashboard can hold without rounding.
   *
   * @param mixed $id
   *   The raw value.
   *
   * @return int|null
   *   The ID, or NULL when the value is not a valid category ID.
   */
  public static function parseCategoryId(mixed $id): ?int {
    if (is_string($id) && preg_match('/^[1-9][0-9]{0,15}$/', $id)) {
      $id = (int) $id;
    }
    return is_int($id) && $id > 0 && $id <= self::MAX_CATEGORY_ID ? $id : NULL;
  }

  /**
   * Reads a stored photo location deviation hint threshold.
   *
   * Only an integer from 0 to MAX_PHOTO_LOCATION_DEVIATION_HINT counts.
   * Anything else, including numeric strings and fractions, reads as 0 (off).
   *
   * @param mixed $value
   *   The stored value.
   *
   * @return int
   *   The threshold in metres, 0 when off.
   */
  public static function readPhotoLocationDeviationHint(mixed $value): int {
    return self::isStoredPhotoLocationDeviationHint($value) ? $value : 0;
  }

  /**
   * Parses a submitted photo location deviation hint threshold.
   *
   * Accepts integers and strings of digits from 0 to
   * MAX_PHOTO_LOCATION_DEVIATION_HINT. Rejects fractions (also 200.0),
   * negative numbers, booleans, NULL, other strings and larger values; it
   * never clamps.
   *
   * @param mixed $value
   *   The submitted value.
   *
   * @return int|null
   *   The threshold in metres, or NULL when the value is invalid.
   */
  public static function parsePhotoLocationDeviationHint(mixed $value): ?int {
    if (is_string($value) && preg_match('/^0*[0-9]{1,4}$/D', $value)) {
      $value = (int) $value;
    }
    return self::isStoredPhotoLocationDeviationHint($value) ? $value : NULL;
  }

  /**
   * Checks whether a value is a valid stored deviation hint threshold.
   *
   * @phpstan-assert-if-true int $value
   */
  private static function isStoredPhotoLocationDeviationHint(mixed $value): bool {
    return is_int($value) && $value >= 0 && $value <= self::MAX_PHOTO_LOCATION_DEVIATION_HINT;
  }

  /**
   * Whether the vision module that powers AI photo analysis is installed.
   */
  public function hasVisionModule(): bool {
    return $this->moduleHandler === NULL
      || $this->moduleHandler->moduleExists('markaspot_vision');
  }

  /**
   * Walks a dot-separated path into an array.
   */
  private function readDotPath(array $data, string $path): mixed {
    $value = $data;
    foreach (explode('.', $path) as $segment) {
      if (!is_array($value) || !array_key_exists($segment, $value)) {
        return NULL;
      }
      $value = $value[$segment];
    }
    return $value;
  }

}
