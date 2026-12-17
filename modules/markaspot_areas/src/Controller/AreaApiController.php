<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Site\Settings;
use Drupal\group\Entity\GroupInterface;
use Drupal\markaspot_areas\Entity\AreaSetInterface;
use Drupal\markaspot_areas\Exception\AreaAccessDeniedException;
use Drupal\markaspot_areas\Exception\AreaConflictException;
use Drupal\markaspot_areas\Exception\AreaValidationException;
use Drupal\markaspot_areas\Geometry\GeoJsonNormalizer;
use Drupal\markaspot_areas\Geometry\GeoLimits;
use Drupal\markaspot_areas\Geometry\GeometryException;
use Drupal\markaspot_areas\Geometry\NormalizedGeometry;
use Drupal\markaspot_areas\Model\AreaDefinition;
use Drupal\markaspot_areas\Model\AreaResolutionContext;
use Drupal\markaspot_areas\Model\AreaResolutionResult;
use Drupal\markaspot_areas\Model\AreaRule;
use Drupal\markaspot_areas\Model\AreaScope;
use Drupal\markaspot_areas\Model\AreaSetDocument;
use Drupal\markaspot_areas\Model\ImportMapping;
use Drupal\markaspot_areas\Model\ImportValidationResult;
use Drupal\markaspot_areas\Service\AreaAccessPolicy;
use Drupal\markaspot_areas\Service\AreaDecisionRecorder;
use Drupal\markaspot_areas\Service\AreaImportService;
use Drupal\markaspot_areas\Service\AreaResolver;
use Drupal\markaspot_areas\Service\AreaSetManager;
use Drupal\markaspot_areas\Service\AreaTargetValidator;
use Drupal\markaspot_group\Service\JurisdictionHierarchyResolverInterface;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Cookie-authenticated JSON HTTP API for Mark-a-Spot geographic areas.
 *
 * Thin controller wrapping the area services with strict entitlement gating,
 * flood limits, per-root non-blocking locks, bounded stream reads, strict JSON
 * validation, HMAC-signed stateless import previews, and curated diagnostics.
 *
 * @phpstan-consistent-constructor
 */
final class AreaApiController extends ControllerBase {

  /**
   * Maximum signed 32-bit integer accepted for entity and revision IDs.
   */
  private const MAX_INT32 = 2147483647;

  /**
   * Maximum rule priority rank.
   */
  private const MAX_RULE_RANK = 1000000;

  /**
   * Maximum number of category TIDs attached to a single rule.
   */
  private const MAX_CATEGORIES_PER_RULE = 100;

  /**
   * Maximum total category TID references across an entire document.
   */
  private const MAX_CATEGORY_REFS_PER_DOCUMENT = 5000;

  /**
   * Maximum request body size for PUT /draft (4 MiB).
   */
  private const MAX_DRAFT_BODY_BYTES = 4194304;

  /**
   * Maximum request body size for small JSON action endpoints (16 KiB).
   */
  private const MAX_SMALL_JSON_BODY_BYTES = 16384;

  /**
   * Maximum request body size for raw GeoJSON import endpoints (2 MiB).
   */
  private const MAX_IMPORT_BODY_BYTES = 2097152;

  /**
   * Maximum encoded ASCII length of the X-Areas-Import-Meta header (4 KiB).
   */
  private const MAX_IMPORT_META_HEADER_BYTES = 4096;

  /**
   * Maximum length of property names in import metadata.
   */
  private const MAX_PROPERTY_NAME_LENGTH = 128;

  /**
   * Maximum length of revision log messages in Unicode characters.
   */
  private const MAX_LOG_MESSAGE_LENGTH = 500;

  /**
   * Maximum revisions returned per page.
   */
  private const MAX_REVISIONS_LIMIT = 200;

  /**
   * Default revisions returned per page.
   */
  private const DEFAULT_REVISIONS_LIMIT = 50;

  /**
   * Maximum pagination offset on the revisions endpoint.
   */
  private const MAX_REVISIONS_OFFSET = 10000;

  /**
   * Import preview token validity window in seconds (30 minutes).
   */
  private const PREVIEW_TOKEN_TTL_SECONDS = 1800;

  /**
   * Domain separator for import preview HMAC keys.
   */
  private const PREVIEW_TOKEN_DOMAIN = 'markaspot_areas_import_preview_v1';

  /**
   * Flood window in seconds for all API buckets.
   */
  private const FLOOD_WINDOW_SECONDS = 60;

  /**
   * Non-blocking per-root lock TTL in seconds.
   */
  private const LOCK_TTL_SECONDS = 60.0;

  /**
   * Canonical lowercase RFC 4122 UUID pattern for newly created IDs.
   */
  private const CANONICAL_UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

  /**
   * Pattern matching signed import preview tokens.
   */
  private const PREVIEW_TOKEN_PATTERN = '/^v1\.([1-9]\d{0,11})\.([0-9a-f]{64})$/';

  /**
   * Pattern matching unpadded base64url header payloads.
   */
  private const BASE64URL_PATTERN = '/^[A-Za-z0-9_-]{1,4096}$/';

  /**
   * Constructs an AreaApiController.
   *
   * Properties declared untyped on ControllerBase ($currentUser,
   * $entityTypeManager, $configFactory, $moduleHandler) are assigned in the
   * constructor body rather than promoted with types.
   */
  public function __construct(
    private readonly AreaSetManager $setManager,
    private readonly AreaImportService $importService,
    private readonly AreaResolver $resolver,
    private readonly AreaTargetValidator $targetValidator,
    private readonly AreaAccessPolicy $accessPolicy,
    private readonly AreaDecisionRecorder $decisionRecorder,
    private readonly GeoJsonNormalizer $normalizer,
    private readonly JurisdictionHierarchyResolverInterface $strictHierarchyResolver,
    private readonly FloodInterface $flood,
    private readonly LockBackendInterface $lock,
    private readonly TimeInterface $time,
    AccountProxyInterface $currentUser,
    EntityTypeManagerInterface $entityTypeManager,
    ConfigFactoryInterface $configFactory,
    ModuleHandlerInterface $moduleHandler,
    private readonly ?object $featureScopeResolver = NULL,
  ) {
    $this->currentUser = $currentUser;
    $this->entityTypeManager = $entityTypeManager;
    $this->configFactory = $configFactory;
    $this->moduleHandler = $moduleHandler;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('markaspot_areas.set_manager'),
      $container->get('markaspot_areas.import'),
      $container->get('markaspot_areas.resolver'),
      $container->get('markaspot_areas.target_validator'),
      $container->get('markaspot_areas.access_policy'),
      $container->get('markaspot_areas.decision_recorder'),
      $container->get('markaspot_areas.geojson_normalizer'),
      $container->get('markaspot_group.organisation_hierarchy_resolver'),
      $container->get('flood'),
      $container->get('lock'),
      $container->get('datetime.time'),
      $container->get('current_user'),
      $container->get('entity_type.manager'),
      $container->get('config.factory'),
      $container->get('module_handler'),
      $container->has('markaspot_nuxt.feature_scope_resolver')
        ? $container->get('markaspot_nuxt.feature_scope_resolver')
        : NULL,
    );
  }

  /**
   * GET /api/areas/{root_jurisdiction}.
   */
  public function get(string $root_jurisdiction, Request $request): JsonResponse {
    if ($bad = $this->assertNoReadBody($request)) {
      return $bad;
    }
    $rootId = $this->parsePositiveRouteInt32($root_jurisdiction);
    if ($rootId === NULL) {
      return $this->errorResponse(400, 'invalid_parameter', 'Invalid root jurisdiction identifier.');
    }
    if (!$this->isApiAllowedForRoot($rootId)) {
      return $this->featureDisabledResponse();
    }

    return new JsonResponse($this->buildStatePayload($rootId, $this->currentUser));
  }

  /**
   * PUT /api/areas/{root_jurisdiction}/draft.
   */
  public function saveDraft(string $root_jurisdiction, Request $request): JsonResponse {
    $rootId = $this->parsePositiveRouteInt32($root_jurisdiction);
    if ($rootId === NULL) {
      return $this->errorResponse(400, 'invalid_parameter', 'Invalid root jurisdiction identifier.');
    }
    if (!$this->isApiAllowedForRoot($rootId)) {
      return $this->featureDisabledResponse();
    }

    $account = $this->currentUser;
    if ($limited = $this->checkWriteFlood($account)) {
      return $limited;
    }

    $lockName = $this->acquireRootLock($rootId);
    if ($lockName === NULL) {
      return $this->lockBusyResponse();
    }

    try {
      if (!$this->hasMediaType($request, 'application/json')) {
        return $this->unsupportedMediaTypeResponse('application/json');
      }

      $raw = $this->readBoundedBody($request, self::MAX_DRAFT_BODY_BYTES);
      if ($raw instanceof JsonResponse) {
        return $raw;
      }

      $payload = $this->decodeJsonObject($raw, GeoLimits::MAX_JSON_DEPTH);
      if ($payload instanceof JsonResponse) {
        return $payload;
      }

      if ($err = $this->assertAllowedAndRequiredKeys(
        $payload,
        ['expected_active_revision_id', 'expected_draft_revision_id', 'areas', 'rules', 'log_message'],
        ['expected_active_revision_id', 'expected_draft_revision_id', 'areas', 'rules'],
      )) {
        return $err;
      }

      $expectedActive = $this->parseNullableInt32($payload['expected_active_revision_id'], 'expected_active_revision_id');
      if ($expectedActive instanceof JsonResponse) {
        return $expectedActive;
      }
      $expectedDraft = $this->parseNullableInt32($payload['expected_draft_revision_id'], 'expected_draft_revision_id');
      if ($expectedDraft instanceof JsonResponse) {
        return $expectedDraft;
      }

      if (!is_array($payload['areas']) || !is_array($payload['rules'])) {
        return $this->errorResponse(400, 'invalid_field_type', 'Fields "areas" and "rules" must be JSON arrays.');
      }

      $logMessage = $this->parseOptionalLogMessage($payload, 'Saved draft.');
      if ($logMessage instanceof JsonResponse) {
        return $logMessage;
      }

      $limits = $this->setManager->getLimits();
      if (count($payload['areas']) > $limits->maxFeatures) {
        return $this->errorResponse(422, 'too_many_features', 'Area set exceeds the maximum number of areas.');
      }
      if (count($payload['rules']) > $limits->maxRules) {
        return $this->errorResponse(422, 'too_many_rules', 'Area set exceeds the maximum number of rules.');
      }

      // Pin snapshot immediately and load the working document at most once.
      $areaSet = $this->setManager->loadAreaSet($rootId, $account);
      if ($areaSet?->getActiveRevisionId() !== $expectedActive || $areaSet?->getDraftRevisionId() !== $expectedDraft) {
        return $this->conflictResponse($rootId, $account);
      }

      $workingRevId = $expectedDraft ?? $expectedActive;
      $workingDoc = $workingRevId !== NULL
        ? $this->setManager->loadRevisionDocument($rootId, $workingRevId, $account)
        : AreaSetDocument::empty();

      $builtAreas = $this->parseDraftAreas($payload['areas'], $workingDoc, $workingRevId, $limits, $rootId, $account);
      if ($builtAreas instanceof JsonResponse) {
        return $builtAreas;
      }
      [$areas, $submittedAreaUuids] = $builtAreas;

      $builtRules = $this->parseDraftRules($payload['rules'], $workingDoc, $submittedAreaUuids, $rootId, $account);
      if ($builtRules instanceof JsonResponse) {
        return $builtRules;
      }

      $newDoc = new AreaSetDocument($areas, $builtRules);
      $scope = new AreaScope($rootId);
      try {
        $this->setManager->saveDraft($scope, $newDoc, $expectedDraft, $expectedActive, $account, $logMessage);
      }
      catch (AreaConflictException) {
        return $this->conflictResponse($rootId, $account);
      }
      catch (AreaValidationException $e) {
        $errors = $this->sanitizeDiagnostics($e->getErrors(), $newDoc);
        $topCode = $errors[0]['code'] ?? 'validation_failed';
        return $this->errorResponse(422, $topCode, 'Draft could not be saved due to validation errors.', ['errors' => $errors]);
      }
      catch (GeometryException $e) {
        $errors = $this->sanitizeImportErrors([
          [
            'code' => $e->getErrorCode(),
            'message' => '',
            'feature_index' => $e->getFeatureIndex(),
          ],
        ]);
        $topCode = $errors[0]['code'] ?? 'invalid_geometry';
        return $this->errorResponse(422, $topCode, 'Draft contains invalid geometry.', ['errors' => $errors]);
      }

      return new JsonResponse($this->buildStatePayload($rootId, $account));
    }
    finally {
      $this->lock->release($lockName);
    }
  }

  /**
   * POST /api/areas/{root_jurisdiction}/validate.
   */
  public function validate(string $root_jurisdiction, Request $request): JsonResponse {
    $rootId = $this->parsePositiveRouteInt32($root_jurisdiction);
    if ($rootId === NULL) {
      return $this->errorResponse(400, 'invalid_parameter', 'Invalid root jurisdiction identifier.');
    }
    if (!$this->isApiAllowedForRoot($rootId)) {
      return $this->featureDisabledResponse();
    }

    $account = $this->currentUser;
    if ($limited = $this->checkExpensiveFlood($account, $rootId)) {
      return $limited;
    }

    $lockName = $this->acquireRootLock($rootId);
    if ($lockName === NULL) {
      return $this->lockBusyResponse();
    }

    try {
      if (!$this->hasMediaType($request, 'application/json')) {
        return $this->unsupportedMediaTypeResponse('application/json');
      }

      $raw = $this->readBoundedBody($request, self::MAX_SMALL_JSON_BODY_BYTES);
      if ($raw instanceof JsonResponse) {
        return $raw;
      }

      $payload = $this->decodeJsonObject($raw, 8);
      if ($payload instanceof JsonResponse) {
        return $payload;
      }

      if ($err = $this->assertAllowedAndRequiredKeys(
        $payload,
        ['expected_active_revision_id', 'expected_draft_revision_id'],
        ['expected_active_revision_id', 'expected_draft_revision_id'],
      )) {
        return $err;
      }

      $expectedActive = $this->parseNullableInt32($payload['expected_active_revision_id'], 'expected_active_revision_id');
      if ($expectedActive instanceof JsonResponse) {
        return $expectedActive;
      }
      $expectedDraft = $this->parseNullableInt32($payload['expected_draft_revision_id'], 'expected_draft_revision_id');
      if ($expectedDraft instanceof JsonResponse) {
        return $expectedDraft;
      }

      $areaSet = $this->setManager->loadAreaSet($rootId, $account);
      if ($areaSet?->getActiveRevisionId() !== $expectedActive || $areaSet?->getDraftRevisionId() !== $expectedDraft) {
        return $this->conflictResponse($rootId, $account);
      }

      $workingRevId = $expectedDraft ?? $expectedActive;
      $doc = $workingRevId !== NULL
        ? $this->setManager->loadRevisionDocument($rootId, $workingRevId, $account)
        : AreaSetDocument::empty();

      $rawErrors = $this->setManager->validateForPublish(new AreaScope($rootId), $doc, $account);
      $errors = $this->sanitizeDiagnostics($rawErrors, $doc);

      return new JsonResponse([
        'validated_active_revision_id' => $expectedActive,
        'validated_draft_revision_id' => $expectedDraft,
        'valid' => $errors === [],
        'errors' => $errors,
      ]);
    }
    finally {
      $this->lock->release($lockName);
    }
  }

  /**
   * POST /api/areas/{root_jurisdiction}/publish.
   */
  public function publish(string $root_jurisdiction, Request $request): JsonResponse {
    $rootId = $this->parsePositiveRouteInt32($root_jurisdiction);
    if ($rootId === NULL) {
      return $this->errorResponse(400, 'invalid_parameter', 'Invalid root jurisdiction identifier.');
    }
    if (!$this->isApiAllowedForRoot($rootId)) {
      return $this->featureDisabledResponse();
    }

    $account = $this->currentUser;
    if ($limited = $this->checkExpensiveFlood($account, $rootId)) {
      return $limited;
    }

    $lockName = $this->acquireRootLock($rootId);
    if ($lockName === NULL) {
      return $this->lockBusyResponse();
    }

    try {
      if (!$this->hasMediaType($request, 'application/json')) {
        return $this->unsupportedMediaTypeResponse('application/json');
      }

      $raw = $this->readBoundedBody($request, self::MAX_SMALL_JSON_BODY_BYTES);
      if ($raw instanceof JsonResponse) {
        return $raw;
      }

      $payload = $this->decodeJsonObject($raw, 8);
      if ($payload instanceof JsonResponse) {
        return $payload;
      }

      if ($err = $this->assertAllowedAndRequiredKeys(
        $payload,
        ['expected_active_revision_id', 'expected_draft_revision_id', 'log_message'],
        ['expected_active_revision_id', 'expected_draft_revision_id'],
      )) {
        return $err;
      }

      $expectedActive = $this->parseNullableInt32($payload['expected_active_revision_id'], 'expected_active_revision_id');
      if ($expectedActive instanceof JsonResponse) {
        return $expectedActive;
      }
      if ($payload['expected_draft_revision_id'] === NULL) {
        return $this->errorResponse(422, 'no_draft', 'A draft revision is required before publishing.');
      }
      $expectedDraft = $this->parseNullableInt32($payload['expected_draft_revision_id'], 'expected_draft_revision_id');
      if ($expectedDraft instanceof JsonResponse) {
        return $expectedDraft;
      }
      assert($expectedDraft !== NULL);

      $logMessage = $this->parseOptionalLogMessage($payload, 'Published area set.');
      if ($logMessage instanceof JsonResponse) {
        return $logMessage;
      }

      try {
        $this->setManager->publish(new AreaScope($rootId), $expectedDraft, $expectedActive, $account, $logMessage);
      }
      catch (AreaConflictException) {
        return $this->conflictResponse($rootId, $account);
      }
      catch (AreaValidationException $e) {
        $draftDoc = NULL;
        try {
          $draftDoc = $this->setManager->loadRevisionDocument($rootId, $expectedDraft, $account);
        }
        catch (\Throwable) {
          $draftDoc = NULL;
        }
        $errors = $this->sanitizeDiagnostics($e->getErrors(), $draftDoc);
        return $this->errorResponse(422, 'validation_failed', 'Cannot publish area set due to validation errors.', ['errors' => $errors]);
      }

      return new JsonResponse($this->buildStatePayload($rootId, $account));
    }
    finally {
      $this->lock->release($lockName);
    }
  }

  /**
   * POST /api/areas/{root_jurisdiction}/simulate.
   */
  public function simulate(string $root_jurisdiction, Request $request): JsonResponse {
    $rootId = $this->parsePositiveRouteInt32($root_jurisdiction);
    if ($rootId === NULL) {
      return $this->errorResponse(400, 'invalid_parameter', 'Invalid root jurisdiction identifier.');
    }
    if (!$this->isApiAllowedForRoot($rootId)) {
      return $this->featureDisabledResponse();
    }

    $account = $this->currentUser;
    if ($limited = $this->checkSimulateFlood($account)) {
      return $limited;
    }

    if (!$this->hasMediaType($request, 'application/json')) {
      return $this->unsupportedMediaTypeResponse('application/json');
    }

    $raw = $this->readBoundedBody($request, self::MAX_SMALL_JSON_BODY_BYTES);
    if ($raw instanceof JsonResponse) {
      return $raw;
    }

    $payload = $this->decodeJsonObject($raw, 8);
    if ($payload instanceof JsonResponse) {
      return $payload;
    }

    if ($err = $this->assertAllowedAndRequiredKeys(
      $payload,
      ['lat', 'lng', 'category_tid', 'revision_id', 'compare_active'],
      ['lat', 'lng', 'category_tid', 'revision_id', 'compare_active'],
    )) {
      return $err;
    }

    $lat = $payload['lat'];
    $lng = $payload['lng'];
    if ((!is_int($lat) && !is_float($lat)) || !is_finite((float) $lat) || (float) $lat < -90.0 || (float) $lat > 90.0) {
      return $this->errorResponse(400, 'invalid_coordinates', 'Field "lat" must be a finite number between -90 and 90.');
    }
    if ((!is_int($lng) && !is_float($lng)) || !is_finite((float) $lng) || (float) $lng < -180.0 || (float) $lng > 180.0) {
      return $this->errorResponse(400, 'invalid_coordinates', 'Field "lng" must be a finite number between -180 and 180.');
    }

    $categoryTid = $this->parseNullableInt32($payload['category_tid'], 'category_tid');
    if ($categoryTid instanceof JsonResponse) {
      return $categoryTid;
    }
    $revisionId = $this->parseNullableInt32($payload['revision_id'], 'revision_id');
    if ($revisionId instanceof JsonResponse) {
      return $revisionId;
    }
    if (!is_bool($payload['compare_active'])) {
      return $this->errorResponse(400, 'invalid_field_type', 'Field "compare_active" must be a boolean.');
    }
    $compareActive = $payload['compare_active'];

    if ($categoryTid !== NULL) {
      $eligibleCategories = $this->targetValidator->loadEligibleCategoriesForAdmin($rootId, $account);
      if (!isset($eligibleCategories[$categoryTid])) {
        return $this->errorResponse(422, 'ineligible_category', 'Selected service category is ineligible or unavailable.');
      }
    }

    $loadedDocs = [];
    if ($revisionId !== NULL) {
      try {
        $loadedDocs[$revisionId] = $this->setManager->loadRevisionDocumentForSimulation($rootId, $revisionId, $account);
      }
      catch (\InvalidArgumentException) {
        return $this->errorResponse(404, 'not_found', 'Revision not found.');
      }
    }

    $eligibleOrgs = $this->targetValidator->loadEligibleOrganisationsForAdmin($rootId, $account);
    $context = new AreaResolutionContext(
      $rootId,
      $rootId,
      NULL,
      FALSE,
      $categoryTid,
      (float) $lng,
      (float) $lat,
      TRUE,
    );

    $primary = $this->resolver->resolve($context, $revisionId, $account);
    $activeResult = NULL;
    if ($compareActive) {
      $activeResult = $revisionId === NULL
        ? $primary
        : $this->resolver->resolve($context, NULL, $account);
    }

    $resolveDoc = function (?int $revId) use (&$loadedDocs, $rootId, $account): ?AreaSetDocument {
      if ($revId === NULL) {
        return NULL;
      }
      if (!array_key_exists($revId, $loadedDocs)) {
        try {
          $loadedDocs[$revId] = $this->setManager->loadRevisionDocumentForSimulation($rootId, $revId, $account);
        }
        catch (\Throwable) {
          $loadedDocs[$revId] = NULL;
        }
      }
      return $loadedDocs[$revId];
    };

    return new JsonResponse([
      'result' => $this->serializeSimulationResult($primary, $eligibleOrgs, $resolveDoc($primary->areaSetRevisionId)),
      'active_result' => $activeResult !== NULL
        ? $this->serializeSimulationResult($activeResult, $eligibleOrgs, $resolveDoc($activeResult->areaSetRevisionId))
        : NULL,
    ]);
  }

  /**
   * GET /api/areas/{root_jurisdiction}/revisions.
   */
  public function listRevisions(string $root_jurisdiction, Request $request): JsonResponse {
    if ($bad = $this->assertNoReadBody($request)) {
      return $bad;
    }
    $rootId = $this->parsePositiveRouteInt32($root_jurisdiction);
    if ($rootId === NULL) {
      return $this->errorResponse(400, 'invalid_parameter', 'Invalid root jurisdiction identifier.');
    }
    if (!$this->isApiAllowedForRoot($rootId)) {
      return $this->featureDisabledResponse();
    }

    $query = $request->query->all();
    $limit = self::DEFAULT_REVISIONS_LIMIT;
    if (array_key_exists('limit', $query) && $query['limit'] !== '') {
      if (!is_string($query['limit']) || preg_match('/^[1-9]\d{0,4}$/', $query['limit']) !== 1) {
        return $this->errorResponse(400, 'invalid_parameter', 'Query parameter "limit" must be an integer between 1 and 200.');
      }
      $limit = (int) $query['limit'];
      if ($limit < 1 || $limit > self::MAX_REVISIONS_LIMIT) {
        return $this->errorResponse(400, 'invalid_parameter', 'Query parameter "limit" must be an integer between 1 and 200.');
      }
    }

    $offset = 0;
    if (array_key_exists('offset', $query) && $query['offset'] !== '') {
      if (!is_string($query['offset']) || preg_match('/^(?:0|[1-9]\d{0,6})$/', $query['offset']) !== 1) {
        return $this->errorResponse(400, 'invalid_parameter', 'Query parameter "offset" must be an integer between 0 and 10000.');
      }
      $offset = (int) $query['offset'];
      if ($offset < 0 || $offset > self::MAX_REVISIONS_OFFSET) {
        return $this->errorResponse(400, 'invalid_parameter', 'Query parameter "offset" must be an integer between 0 and 10000.');
      }
    }

    $account = $this->currentUser;
    $page = $this->setManager->listRevisionsPaginated($rootId, $account, $limit, $offset);

    $uids = [];
    foreach ($page['items'] as $row) {
      $uid = (int) ($row['uid'] ?? 0);
      if ($uid > 0) {
        $uids[$uid] = $uid;
      }
    }
    $authorLabels = $this->loadAuthorizedAuthorLabels(array_values($uids), $account);

    $items = [];
    foreach ($page['items'] as $row) {
      $uid = (int) ($row['uid'] ?? 0);
      $items[] = [
        'revision_id' => (int) $row['revision_id'],
        'state' => (string) $row['state'],
        'base_revision_id' => $row['base_revision_id'] !== NULL ? (int) $row['base_revision_id'] : NULL,
        'author_label' => $authorLabels[$uid] ?? NULL,
        'created' => (int) $row['created'],
        'log' => (string) $row['log'],
        'payload_hash' => (string) $row['payload_hash'],
        'is_active' => (bool) $row['is_active'],
        'is_draft' => (bool) $row['is_draft'],
      ];
    }

    return new JsonResponse([
      'root_jurisdiction_id' => $rootId,
      'total' => $page['total'],
      'limit' => $limit,
      'offset' => $offset,
      'items' => $items,
    ]);
  }

  /**
   * GET /api/areas/{root_jurisdiction}/revisions/{revision_id}.
   */
  public function getRevision(string $root_jurisdiction, string $revision_id, Request $request): JsonResponse {
    if ($bad = $this->assertNoReadBody($request)) {
      return $bad;
    }
    $rootId = $this->parsePositiveRouteInt32($root_jurisdiction);
    if ($rootId === NULL) {
      return $this->errorResponse(400, 'invalid_parameter', 'Invalid root jurisdiction identifier.');
    }
    if (!$this->isApiAllowedForRoot($rootId)) {
      return $this->featureDisabledResponse();
    }

    $revId = $this->parsePositiveRouteInt32($revision_id);
    if ($revId === NULL) {
      return $this->errorResponse(404, 'not_found', 'Revision not found.');
    }

    $account = $this->currentUser;
    try {
      $doc = $this->setManager->loadRevisionDocument($rootId, $revId, $account);
    }
    catch (\InvalidArgumentException) {
      return $this->errorResponse(404, 'not_found', 'Revision not found.');
    }

    $storage = $this->entityTypeManager->getStorage('markaspot_area_set');
    assert($storage instanceof RevisionableStorageInterface);
    $revision = $storage->loadRevision($revId);
    if (!$revision instanceof AreaSetInterface || $revision->getRootJurisdictionId() !== $rootId) {
      return $this->errorResponse(404, 'not_found', 'Revision not found.');
    }

    $areaSet = $this->setManager->loadAreaSet($rootId, $account);
    $authorUid = (int) $revision->getRevisionUserId();
    $authorLabels = $authorUid > 0 ? $this->loadAuthorizedAuthorLabels([$authorUid], $account) : [];
    $eligibleOrgs = $this->targetValidator->loadEligibleOrganisationsForAdmin($rootId, $account);

    return new JsonResponse([
      'root_jurisdiction_id' => $rootId,
      'revision_id' => $revId,
      'state' => $revision->getRevisionState(),
      'base_revision_id' => $revision->getBaseRevisionId(),
      'author_label' => $authorLabels[$authorUid] ?? NULL,
      'created' => (int) $revision->getRevisionCreationTime(),
      'log' => (string) ($revision->getRevisionLogMessage() ?? ''),
      'payload_hash' => $revision->getPayloadHash(),
      'is_active' => $areaSet?->getActiveRevisionId() === $revId,
      'is_draft' => $areaSet?->getDraftRevisionId() === $revId,
      'document' => $this->serializeDocument($doc, $eligibleOrgs, $rootId, $account),
    ]);
  }

  /**
   * POST /api/areas/{root_jurisdiction}/revisions/{revision_id}/restore.
   */
  public function restoreRevision(string $root_jurisdiction, string $revision_id, Request $request): JsonResponse {
    $rootId = $this->parsePositiveRouteInt32($root_jurisdiction);
    if ($rootId === NULL) {
      return $this->errorResponse(400, 'invalid_parameter', 'Invalid root jurisdiction identifier.');
    }
    if (!$this->isApiAllowedForRoot($rootId)) {
      return $this->featureDisabledResponse();
    }

    $account = $this->currentUser;
    if ($limited = $this->checkWriteFlood($account)) {
      return $limited;
    }

    $lockName = $this->acquireRootLock($rootId);
    if ($lockName === NULL) {
      return $this->lockBusyResponse();
    }

    try {
      if (!$this->hasMediaType($request, 'application/json')) {
        return $this->unsupportedMediaTypeResponse('application/json');
      }

      $raw = $this->readBoundedBody($request, self::MAX_SMALL_JSON_BODY_BYTES);
      if ($raw instanceof JsonResponse) {
        return $raw;
      }

      $payload = $this->decodeJsonObject($raw, 8);
      if ($payload instanceof JsonResponse) {
        return $payload;
      }

      if ($err = $this->assertAllowedAndRequiredKeys(
        $payload,
        ['expected_active_revision_id', 'expected_draft_revision_id'],
        ['expected_active_revision_id', 'expected_draft_revision_id'],
      )) {
        return $err;
      }

      $expectedActive = $this->parseNullableInt32($payload['expected_active_revision_id'], 'expected_active_revision_id');
      if ($expectedActive instanceof JsonResponse) {
        return $expectedActive;
      }
      $expectedDraft = $this->parseNullableInt32($payload['expected_draft_revision_id'], 'expected_draft_revision_id');
      if ($expectedDraft instanceof JsonResponse) {
        return $expectedDraft;
      }

      $revId = $this->parsePositiveRouteInt32($revision_id);
      if ($revId === NULL) {
        return $this->errorResponse(404, 'not_found', 'Revision not found.');
      }

      try {
        // Note AreaSetManager::restore() parameter order: (active, draft).
        $this->setManager->restore(new AreaScope($rootId), $revId, $expectedActive, $expectedDraft, $account);
      }
      catch (\InvalidArgumentException) {
        return $this->errorResponse(404, 'not_found', 'Revision not found.');
      }
      catch (AreaConflictException) {
        return $this->conflictResponse($rootId, $account);
      }
      catch (AreaValidationException $e) {
        $errors = $this->sanitizeDiagnostics($e->getErrors(), NULL);
        return $this->errorResponse(422, 'validation_failed', 'Revision could not be restored.', ['errors' => $errors]);
      }

      return new JsonResponse($this->buildStatePayload($rootId, $account));
    }
    finally {
      $this->lock->release($lockName);
    }
  }

  /**
   * POST /api/areas/{root_jurisdiction}/import/validate.
   */
  public function importValidate(string $root_jurisdiction, Request $request): JsonResponse {
    $rootId = $this->parsePositiveRouteInt32($root_jurisdiction);
    if ($rootId === NULL) {
      return $this->errorResponse(400, 'invalid_parameter', 'Invalid root jurisdiction identifier.');
    }
    if (!$this->isApiAllowedForRoot($rootId)) {
      return $this->featureDisabledResponse();
    }

    $account = $this->currentUser;
    if ($limited = $this->checkExpensiveFlood($account, $rootId)) {
      return $limited;
    }

    $lockName = $this->acquireRootLock($rootId);
    if ($lockName === NULL) {
      return $this->lockBusyResponse();
    }

    try {
      if (!$this->hasMediaType($request, 'application/geo+json')) {
        return $this->unsupportedMediaTypeResponse('application/geo+json');
      }

      $meta = $this->parseImportMetaHeader($request, FALSE);
      if ($meta instanceof JsonResponse) {
        return $meta;
      }

      $rawGeoJson = $this->readBoundedBody($request, self::MAX_IMPORT_BODY_BYTES);
      if ($rawGeoJson instanceof JsonResponse) {
        return $rawGeoJson;
      }

      $areaSet = $this->setManager->loadAreaSet($rootId, $account);
      $pinnedActive = $areaSet?->getActiveRevisionId();
      $pinnedDraft = $areaSet?->getDraftRevisionId();
      $workingRevId = $pinnedDraft ?? $pinnedActive;
      $baseRevisionId = $meta['base_revision_id'];

      if ($baseRevisionId !== $workingRevId) {
        return $this->conflictResponse($rootId, $account, 'conflict', 'Base revision does not match the current area set state.');
      }

      $mapping = new ImportMapping(
        $meta['source_key_property'],
        $meta['label_property'],
        $meta['remove_missing'],
      );
      try {
        $validation = $this->importService->validateImport(new AreaScope($rootId), $rawGeoJson, $mapping, $baseRevisionId, $account);
      }
      catch (\InvalidArgumentException) {
        return $this->conflictResponse($rootId, $account);
      }

      $previewToken = NULL;
      $previewExpiresAt = NULL;
      if ($validation->isValid()) {
        $previewExpiresAt = $this->time->getRequestTime() + self::PREVIEW_TOKEN_TTL_SECONDS;
        $previewToken = $this->buildImportPreviewToken(
          $previewExpiresAt,
          (int) $account->id(),
          $rootId,
          $pinnedActive,
          $pinnedDraft,
          $baseRevisionId,
          $rawGeoJson,
          $mapping,
          $validation,
        );
      }

      $eligibleOrgs = $this->targetValidator->loadEligibleOrganisationsForAdmin($rootId, $account);
      $orgBundle = $this->getOrgGroupType();
      $orgStatusCache = [];

      $missing = [];
      foreach ($validation->missingAreas as $area) {
        $serialized = $this->serializeArea($area, FALSE);
        $serialized['is_manual_drawn'] = $area->sourceKey === NULL;
        $missing[] = $serialized;
      }

      $affectedRules = [];
      foreach ($validation->affectedRules as $rule) {
        $affectedRules[] = $this->serializeRule($rule, $eligibleOrgs, $rootId, $account, $orgBundle, $orgStatusCache);
      }

      return new JsonResponse([
        'valid' => $validation->isValid(),
        'crs' => $validation->crs,
        'pinned_active_revision_id' => $pinnedActive,
        'pinned_draft_revision_id' => $pinnedDraft,
        'base_revision_id' => $baseRevisionId,
        'preview_token' => $previewToken,
        'preview_expires_at' => $previewExpiresAt,
        'new' => array_map(fn(AreaDefinition $a): array => $this->serializeArea($a, TRUE), $validation->newAreas),
        'changed' => array_map(fn(AreaDefinition $a): array => $this->serializeArea($a, TRUE), $validation->changedAreas),
        'unchanged' => array_map(fn(AreaDefinition $a): array => $this->serializeArea($a, FALSE), $validation->unchangedAreas),
        'missing' => $missing,
        'affected_rules' => $affectedRules,
        'warnings' => $this->sanitizeImportWarnings($validation->warnings),
        'errors' => $this->sanitizeImportErrors($validation->errors),
      ]);
    }
    finally {
      $this->lock->release($lockName);
    }
  }

  /**
   * POST /api/areas/{root_jurisdiction}/import/apply.
   */
  public function importApply(string $root_jurisdiction, Request $request): JsonResponse {
    $rootId = $this->parsePositiveRouteInt32($root_jurisdiction);
    if ($rootId === NULL) {
      return $this->errorResponse(400, 'invalid_parameter', 'Invalid root jurisdiction identifier.');
    }
    if (!$this->isApiAllowedForRoot($rootId)) {
      return $this->featureDisabledResponse();
    }

    $account = $this->currentUser;
    if ($limited = $this->checkExpensiveFlood($account, $rootId)) {
      return $limited;
    }

    $lockName = $this->acquireRootLock($rootId);
    if ($lockName === NULL) {
      return $this->lockBusyResponse();
    }

    try {
      if (!$this->hasMediaType($request, 'application/geo+json')) {
        return $this->unsupportedMediaTypeResponse('application/geo+json');
      }

      $meta = $this->parseImportMetaHeader($request, TRUE);
      if ($meta instanceof JsonResponse) {
        return $meta;
      }

      $baseRevisionId = $meta['base_revision_id'];
      $expectedActive = $meta['expected_active_revision_id'];
      $expectedDraft = $meta['expected_draft_revision_id'];
      if ($baseRevisionId !== ($expectedDraft ?? $expectedActive)) {
        return $this->conflictResponse($rootId, $account, 'preview_mismatch', 'Import preview does not match expected revision state.');
      }

      $submittedToken = $meta['preview_token'];
      preg_match(self::PREVIEW_TOKEN_PATTERN, $submittedToken, $tokenMatch);
      $expires = (int) $tokenMatch[1];
      if ($expires < $this->time->getRequestTime()) {
        return $this->conflictResponse($rootId, $account, 'preview_expired', 'Import preview token has expired. Validate the file again.');
      }

      $rawGeoJson = $this->readBoundedBody($request, self::MAX_IMPORT_BODY_BYTES);
      if ($rawGeoJson instanceof JsonResponse) {
        return $rawGeoJson;
      }

      $areaSet = $this->setManager->loadAreaSet($rootId, $account);
      if ($areaSet?->getActiveRevisionId() !== $expectedActive || $areaSet?->getDraftRevisionId() !== $expectedDraft) {
        return $this->conflictResponse($rootId, $account);
      }

      $mapping = new ImportMapping(
        $meta['source_key_property'],
        $meta['label_property'],
        $meta['remove_missing'],
      );
      $scope = new AreaScope($rootId);
      try {
        $validation = $this->importService->validateImport($scope, $rawGeoJson, $mapping, $baseRevisionId, $account);
      }
      catch (\InvalidArgumentException) {
        return $this->conflictResponse($rootId, $account);
      }

      $expectedToken = $this->buildImportPreviewToken(
        $expires,
        (int) $account->id(),
        $rootId,
        $expectedActive,
        $expectedDraft,
        $baseRevisionId,
        $rawGeoJson,
        $mapping,
        $validation,
      );
      if (!hash_equals($expectedToken, $submittedToken)) {
        return $this->conflictResponse($rootId, $account, 'preview_mismatch', 'Import preview token does not match the submitted file or options.');
      }

      if (!$validation->isValid()) {
        return $this->errorResponse(422, 'validation_failed', 'Import file failed validation.', [
          'errors' => $this->sanitizeImportErrors($validation->errors),
        ]);
      }

      $baseDoc = $baseRevisionId !== NULL
        ? $this->setManager->loadRevisionDocument($rootId, $baseRevisionId, $account)
        : AreaSetDocument::empty();
      $mergedDoc = $this->importService->applyValidatedImport($baseDoc, $validation, $mapping);
      $logMessage = ($meta['log_message'] !== NULL && trim($meta['log_message']) !== '')
        ? trim($meta['log_message'])
        : 'Imported GeoJSON into draft.';

      try {
        $this->setManager->saveDraft($scope, $mergedDoc, $expectedDraft, $expectedActive, $account, $logMessage);
      }
      catch (AreaConflictException) {
        return $this->conflictResponse($rootId, $account);
      }
      catch (AreaValidationException $e) {
        $errors = $this->sanitizeDiagnostics($e->getErrors(), $mergedDoc);
        $topCode = $errors[0]['code'] ?? 'validation_failed';
        return $this->errorResponse(422, $topCode, 'Imported areas could not be saved.', ['errors' => $errors]);
      }

      $createdAreas = [];
      foreach ($validation->newAreas as $area) {
        $createdAreas[] = [
          'source_key' => $area->sourceKey,
          'uuid' => $area->uuid,
        ];
      }

      return new JsonResponse($this->buildStatePayload($rootId, $account) + [
        'created_areas' => $createdAreas,
      ]);
    }
    finally {
      $this->lock->release($lockName);
    }
  }

  /**
   * GET /api/areas/decisions/{report_uuid}.
   */
  public function getDecision(string $report_uuid, Request $request): JsonResponse {
    if ($bad = $this->assertNoReadBody($request)) {
      return $bad;
    }
    $notFound = fn(): JsonResponse => $this->errorResponse(404, 'not_found', 'Report not found.');
    $account = $this->currentUser;
    $normalizedUuid = strtolower($report_uuid);

    $nodeStorage = $this->entityTypeManager->getStorage('node');
    $nids = $nodeStorage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'service_request')
      ->condition('uuid', $normalizedUuid)
      ->range(0, 1)
      ->execute();
    if ($nids === []) {
      return $notFound();
    }

    $node = $nodeStorage->load((int) reset($nids));
    if (!$node instanceof NodeInterface
      || $node->bundle() !== 'service_request'
      || !$node->access('view', $account, TRUE)->isAllowed()) {
      return $notFound();
    }

    $rootId = $this->accessPolicy->resolveSingleNodeRootJurisdiction($node);
    if ($rootId === NULL
      || !$this->accessPolicy->canViewDecisionsForRoot($account, $rootId)
      || !$this->isApiAllowedForRoot($rootId)) {
      return $notFound();
    }

    $decision = $this->decisionRecorder->loadDecisionForAccount($node, $account);
    if ($decision === NULL) {
      return new JsonResponse(['decision' => NULL]);
    }

    $decisionRootId = (int) $decision['root_jurisdiction_id'];
    $areaSetRevId = $decision['area_set_revision_id'];
    $winningRuleUuid = $decision['winning_rule_uuid'];

    $winningAreaLabel = NULL;
    if (is_int($areaSetRevId)
      && is_string($winningRuleUuid)
      && $winningRuleUuid !== ''
      && $this->accessPolicy->canAccessAdminForRoot($account, $decisionRootId)) {
      try {
        $revDoc = $this->setManager->loadRevisionDocument($decisionRootId, $areaSetRevId, $account);
        foreach ($revDoc->rules as $rule) {
          if ($rule->uuid === $winningRuleUuid && $rule->areaUuid !== NULL) {
            $winningAreaLabel = $revDoc->getArea($rule->areaUuid)?->label;
            break;
          }
        }
      }
      catch (\Throwable) {
        $winningAreaLabel = NULL;
      }
    }

    // Verify historical target ORG identity unconditionally (including for
    // decisions-only accounts) without exposing any area set contents.
    $assignedOrgUuid = NULL;
    $assignedOrgGid = NULL;
    $assignedOrgLabel = NULL;
    $expectedOrgUuid = $this->setManager->getVerifiedDecisionTargetOrgUuid($node, $account);
    $recordedOrgGid = $decision['assigned_org_gid'];
    if ($expectedOrgUuid !== NULL && is_int($recordedOrgGid) && $recordedOrgGid > 0) {
      $orgGroup = $this->entityTypeManager->getStorage('group')->load($recordedOrgGid);
      if ($orgGroup instanceof GroupInterface
        && $orgGroup->bundle() === $this->getOrgGroupType()
        && is_string($orgGroup->uuid())
        && hash_equals($expectedOrgUuid, $orgGroup->uuid())
        && $orgGroup->access('view', $account, TRUE)->isAllowed()
        && $orgGroup->hasField('field_jurisdiction')
        && !$orgGroup->get('field_jurisdiction')->isEmpty()) {
        $orgJurId = (int) $orgGroup->get('field_jurisdiction')->target_id;
        if ($this->strictHierarchyResolver->getRootJurisdictionId($orgJurId) === $decisionRootId) {
          $assignedOrgUuid = $orgGroup->uuid();
          $assignedOrgGid = (int) $orgGroup->id();
          $assignedOrgLabel = (string) $orgGroup->label();
        }
      }
    }

    return new JsonResponse([
      'decision' => [
        'vid' => (int) $decision['vid'],
        'area_set_revision_id' => $areaSetRevId,
        'outcome' => (string) $decision['outcome'],
        'reason_code' => (string) $decision['reason_code'],
        'winning_rule_uuid' => $winningRuleUuid,
        'matched_rule_uuids' => array_values(array_map('strval', $decision['matched_rule_uuids'])),
        'assigned_org_uuid' => $assignedOrgUuid,
        'assigned_org_gid' => $assignedOrgGid,
        'assigned_org_label' => $assignedOrgLabel,
        'winning_area_label' => $winningAreaLabel,
        'created' => (int) $decision['created'],
      ],
    ]);
  }

  /**
   * Builds the full workspace state payload for an authorized root admin.
   *
   * @return array<string, mixed>
   *   JSON-serializable state payload.
   */
  private function buildStatePayload(int $rootId, AccountInterface $account): array {
    $areaSet = $this->setManager->loadAreaSet($rootId, $account);
    $activeRevId = $areaSet?->getActiveRevisionId();
    $draftRevId = $areaSet?->getDraftRevisionId();
    $workingRevId = $draftRevId ?? $activeRevId;
    $workingDoc = $workingRevId !== NULL
      ? $this->setManager->loadRevisionDocument($rootId, $workingRevId, $account)
      : AreaSetDocument::empty();

    $activeSummary = NULL;
    if ($activeRevId !== NULL) {
      $activeDoc = $activeRevId === $workingRevId
        ? $workingDoc
        : $this->setManager->loadRevisionDocument($rootId, $activeRevId, $account);
      $summaryAreas = [];
      foreach ($activeDoc->areas as $area) {
        $summaryAreas[] = [
          'uuid' => $area->uuid,
          'source_key' => $area->sourceKey,
          'label' => $area->label,
          'geometry_hash' => $area->geometry->hash,
        ];
      }
      $summaryRules = [];
      foreach ($activeDoc->rules as $rule) {
        $summaryRules[] = [
          'uuid' => $rule->uuid,
          'effect' => $rule->effect,
          'area_uuid' => $rule->areaUuid,
          'target_org_uuid' => $rule->targetOrgUuid,
          'category_tids' => array_values($rule->categoryTids),
          'rank' => $rule->rank,
        ];
      }
      $activeSummary = [
        'revision_id' => $activeRevId,
        'area_count' => count($summaryAreas),
        'rule_count' => count($summaryRules),
        'areas' => $summaryAreas,
        'rules' => $summaryRules,
      ];
    }

    $eligibleOrgs = $this->targetValidator->loadEligibleOrganisationsForAdmin($rootId, $account);
    $eligibleCategories = $this->targetValidator->loadEligibleCategoriesForAdmin($rootId, $account);
    $quickErrors = $this->sanitizeDiagnostics(
      $this->setManager->validateQuickReadiness(new AreaScope($rootId), $workingDoc, $account),
      $workingDoc,
    );
    $limits = $this->setManager->getLimits();

    $orgOptions = [];
    foreach ($eligibleOrgs as $org) {
      $orgOptions[] = [
        'uuid' => (string) $org->uuid(),
        'label' => (string) $org->label(),
      ];
    }

    $categoryOptions = [];
    foreach ($eligibleCategories as $term) {
      $categoryOptions[] = [
        'tid' => (int) $term->id(),
        'uuid' => (string) $term->uuid(),
        'label' => (string) $term->label(),
      ];
    }

    return [
      'root_jurisdiction_id' => $rootId,
      'active_revision_id' => $activeRevId,
      'draft_revision_id' => $draftRevId,
      'working_revision_id' => $workingRevId,
      'has_unpublished_draft' => $draftRevId !== NULL,
      'capabilities' => [
        'view' => $this->accessPolicy->canView($account, $rootId),
        'edit' => $this->accessPolicy->canEdit($account, $rootId),
        'publish' => $this->accessPolicy->canPublish($account, $rootId),
        'view_decisions' => $this->accessPolicy->canViewDecisionsForRoot($account, $rootId),
      ],
      'limits' => [
        'max_bytes' => $limits->maxBytes,
        'max_draft_request_bytes' => self::MAX_DRAFT_BODY_BYTES,
        'max_features' => $limits->maxFeatures,
        'max_polygons_per_feature' => $limits->maxPolygonsPerFeature,
        'max_rings_per_polygon' => $limits->maxRingsPerPolygon,
        'max_points_per_feature' => $limits->maxPointsPerFeature,
        'max_total_points' => $limits->maxTotalPoints,
        'max_rules' => $limits->maxRules,
        'max_categories_per_rule' => self::MAX_CATEGORIES_PER_RULE,
        'max_category_refs_per_document' => self::MAX_CATEGORY_REFS_PER_DOCUMENT,
        'max_segment_comparisons' => $limits->maxSegmentComparisons,
      ],
      'has_conflicting_legacy_eca' => $this->targetValidator->hasConflictingLegacyAssignmentEca(),
      'active_summary' => $activeSummary,
      'document' => $this->serializeDocument($workingDoc, $eligibleOrgs, $rootId, $account),
      'eligible_organisations' => $orgOptions,
      'eligible_categories' => $categoryOptions,
      'quick_validation' => [
        'valid' => $quickErrors === [],
        'errors' => $quickErrors,
      ],
    ];
  }

  /**
   * Checks whether the Areas API is enabled for the given root jurisdiction.
   */
  private function isApiAllowedForRoot(int $rootId): bool {
    if ($rootId <= 0) {
      return FALSE;
    }

    $rootGroup = $this->entityTypeManager->getStorage('group')->load($rootId);
    if (!$rootGroup instanceof GroupInterface) {
      return FALSE;
    }

    if ($this->moduleHandler->moduleExists('markaspot_nuxt')) {
      if ($this->featureScopeResolver === NULL
        || !method_exists($this->featureScopeResolver, 'isAreasEnabledForRoot')) {
        return FALSE;
      }
      return $this->featureScopeResolver->isAreasEnabledForRoot($rootGroup) === TRUE;
    }

    if (!$rootGroup->isPublished()) {
      return FALSE;
    }
    $mode = Settings::get('markaspot_operating_mode');
    if ($mode === 'saas') {
      return FALSE;
    }
    if ($mode === 'self_hosted') {
      return TRUE;
    }
    return !$this->moduleHandler->moduleExists('markaspot_fastmap');
  }

  /**
   * Validates and builds AreaDefinition objects for PUT /draft.
   *
   * Calls GeoJsonNormalizer::normalizeFeatureCollection() zero times when no
   * inline geometries are submitted, or exactly once across all inline
   * geometries so the segment-comparison and point budgets are shared.
   *
   * @param array<int, mixed> $rawAreas
   *   Decoded JSON array of area items (objects as stdClass).
   * @param \Drupal\markaspot_areas\Model\AreaSetDocument $workingDoc
   *   Current working document used for existing area lookups.
   * @param int|null $workingRevId
   *   Current working revision ID for pinning geometry_ref references.
   * @param \Drupal\markaspot_areas\Geometry\GeoLimits $limits
   *   Active structural and geometry limits.
   * @param int $rootId
   *   Verified root jurisdiction group ID.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Authenticated caller account.
   *
   * @return array{0: \Drupal\markaspot_areas\Model\AreaDefinition[], 1: array<string, true>}|\Symfony\Component\HttpFoundation\JsonResponse
   *   Tuple of [areas, uuidSet], or an error response.
   */
  private function parseDraftAreas(
    array $rawAreas,
    AreaSetDocument $workingDoc,
    ?int $workingRevId,
    GeoLimits $limits,
    int $rootId,
    AccountInterface $account,
  ): array|JsonResponse {
    $seenUuids = [];
    $seenSourceKeys = [];
    $slots = [];
    $inlineFeatures = [];
    $inlineSlotMap = [];

    foreach ($rawAreas as $idx => $item) {
      if (!$item instanceof \stdClass) {
        return $this->errorResponse(400, 'invalid_field_type', 'Each area entry must be a JSON object.');
      }
      $vars = get_object_vars($item);
      if ($err = $this->assertAllowedAndRequiredKeys(
        $vars,
        ['uuid', 'source_key', 'label', 'geometry_ref', 'geometry'],
        ['uuid', 'source_key', 'label'],
      )) {
        return $err;
      }

      if (!is_string($vars['uuid'])) {
        return $this->errorResponse(400, 'invalid_field_type', 'Area "uuid" must be a string.');
      }
      $uuid = $vars['uuid'];
      if (isset($seenUuids[$uuid])) {
        return $this->errorResponse(422, 'duplicate_area_uuid', 'Duplicate area identifier in draft payload.');
      }

      $existing = $workingDoc->getArea($uuid);
      if ($existing === NULL) {
        if (preg_match(self::CANONICAL_UUID_PATTERN, $uuid) !== 1) {
          return $this->errorResponse(422, 'invalid_uuid', 'New area identifiers must be canonical lowercase UUIDs.');
        }
      }
      elseif (trim($uuid) === '' || strlen($uuid) > AreaDefinition::MAX_UUID_LENGTH) {
        return $this->errorResponse(422, 'invalid_uuid', 'Invalid area identifier.');
      }
      $seenUuids[$uuid] = TRUE;

      if (!is_string($vars['label'])) {
        return $this->errorResponse(400, 'invalid_field_type', 'Area "label" must be a string.');
      }
      $labelError = AreaImportService::validateLabel($vars['label']);
      if ($labelError !== NULL) {
        return $this->errorResponse(422, $labelError, 'Area label is invalid.');
      }
      $label = trim($vars['label']);

      $sourceKey = $vars['source_key'];
      if ($sourceKey !== NULL && !is_string($sourceKey)) {
        return $this->errorResponse(400, 'invalid_field_type', 'Area "source_key" must be a string or null.');
      }
      if ($existing === NULL) {
        if ($sourceKey !== NULL) {
          return $this->errorResponse(422, 'immutable_source_key', 'New manually saved areas must have source_key set to null.');
        }
      }
      elseif ($sourceKey !== $existing->sourceKey) {
        return $this->errorResponse(422, 'immutable_source_key', 'Existing area source_key values cannot be modified.');
      }
      if ($sourceKey !== NULL) {
        if (isset($seenSourceKeys[$sourceKey])) {
          return $this->errorResponse(422, 'duplicate_source_key', 'Duplicate source_key in draft payload.');
        }
        $seenSourceKeys[$sourceKey] = TRUE;
      }

      $hasRef = array_key_exists('geometry_ref', $vars);
      $hasGeom = array_key_exists('geometry', $vars);
      if ($hasRef === $hasGeom) {
        return $this->errorResponse(422, 'invalid_geometry', 'Each area must specify exactly one of "geometry_ref" or "geometry".');
      }

      if ($hasRef) {
        if ($workingRevId === NULL) {
          return $this->errorResponse(422, 'invalid_geometry_ref', 'Cannot reference existing geometry when no working revision exists.');
        }
        if (!$vars['geometry_ref'] instanceof \stdClass) {
          return $this->errorResponse(400, 'invalid_field_type', 'Field "geometry_ref" must be a JSON object.');
        }
        $refVars = get_object_vars($vars['geometry_ref']);
        if ($err = $this->assertAllowedAndRequiredKeys(
          $refVars,
          ['revision_id', 'geometry_hash'],
          ['revision_id', 'geometry_hash'],
        )) {
          return $err;
        }
        $refRevId = $this->parseRequiredInt32($refVars['revision_id'], 'geometry_ref.revision_id');
        if ($refRevId instanceof JsonResponse) {
          return $refRevId;
        }
        if (!is_string($refVars['geometry_hash']) || $refVars['geometry_hash'] === '') {
          return $this->errorResponse(400, 'invalid_field_type', 'Field "geometry_ref.geometry_hash" must be a non-empty string.');
        }
        if ($existing === NULL
          || $refRevId !== $workingRevId
          || !hash_equals($existing->geometry->hash, $refVars['geometry_hash'])) {
          return $this->conflictResponse($rootId, $account, 'geometry_ref_mismatch', 'Area geometry reference does not match the current revision.');
        }

        $slots[$idx] = [
          'uuid' => $uuid,
          'label' => $label,
          'source_key' => $sourceKey,
          'geometry' => $existing->geometry,
        ];
      }
      else {
        if ($existing !== NULL && !$this->isEditableGeometry($existing->geometry)) {
          return $this->errorResponse(422, 'protected_geometry', 'Complex geometries (MultiPolygon or polygons with holes) can only be updated via GeoJSON import.');
        }
        $validatedCoords = $this->validateInlineSimplePolygon($vars['geometry'], $limits->maxPointsPerFeature);
        if ($validatedCoords instanceof JsonResponse) {
          return $validatedCoords;
        }

        $slots[$idx] = [
          'uuid' => $uuid,
          'label' => $label,
          'source_key' => $sourceKey,
          'geometry' => NULL,
        ];
        $inlineFeatures[] = [
          'type' => 'Feature',
          'properties' => [],
          'geometry' => [
            'type' => 'Polygon',
            'coordinates' => $validatedCoords,
          ],
        ];
        $inlineSlotMap[] = $idx;
      }
    }

    if ($inlineFeatures !== []) {
      try {
        $fcJson = json_encode([
          'type' => 'FeatureCollection',
          'features' => $inlineFeatures,
        ], JSON_THROW_ON_ERROR);
        $parsed = $this->normalizer->normalizeFeatureCollection($fcJson);
      }
      catch (GeometryException $e) {
        $errors = $this->sanitizeImportErrors([[
          'code' => $e->getErrorCode(),
          'message' => '',
          'feature_index' => $e->getFeatureIndex(),
        ]]);
        $topCode = $errors[0]['code'] ?? 'invalid_geometry';
        return $this->errorResponse(422, $topCode, 'Inline area geometry failed validation.', ['errors' => $errors]);
      }

      if ($parsed['errors'] !== [] || count($parsed['features']) !== count($inlineFeatures)) {
        $errors = $this->sanitizeImportErrors($parsed['errors']);
        $topCode = $errors[0]['code'] ?? 'invalid_geometry';
        return $this->errorResponse(422, $topCode, 'Inline area geometry failed validation.', ['errors' => $errors]);
      }

      foreach ($parsed['features'] as $pos => $featureItem) {
        $slots[$inlineSlotMap[$pos]]['geometry'] = $featureItem['geometry'];
      }
    }

    $areas = [];
    $totalPoints = 0;
    foreach ($slots as $slot) {
      $geom = $slot['geometry'];
      assert($geom instanceof NormalizedGeometry);
      $totalPoints += $geom->pointCount;
      if ($totalPoints > $limits->maxTotalPoints) {
        return $this->errorResponse(422, 'too_many_total_points', 'Area set exceeds the maximum total number of vertices.');
      }
      $areas[] = new AreaDefinition(
        $slot['uuid'],
        $slot['label'],
        $geom,
        $slot['source_key'],
      );
    }

    return [$areas, $seenUuids];
  }

  /**
   * Validates a strictly 2D single-ring WGS84 Polygon geometry object.
   *
   * @return array<int, array<int, array{0: int|float, 1: int|float}>>|\Symfony\Component\HttpFoundation\JsonResponse
   *   Validated coordinates array, or an error response.
   */
  private function validateInlineSimplePolygon(mixed $geometry, int $maxPointsPerFeature): array|JsonResponse {
    if (!$geometry instanceof \stdClass) {
      return $this->errorResponse(422, 'invalid_geometry', 'Inline geometry must be a GeoJSON Polygon object.');
    }
    $vars = get_object_vars($geometry);
    if ($err = $this->assertAllowedAndRequiredKeys($vars, ['type', 'coordinates'], ['type', 'coordinates'])) {
      return $err;
    }
    if ($vars['type'] !== 'Polygon') {
      return $this->errorResponse(422, 'unsupported_geometry_type', 'Inline geometry must have type "Polygon".');
    }
    if (!is_array($vars['coordinates']) || count($vars['coordinates']) !== 1 || !is_array($vars['coordinates'][0])) {
      return $this->errorResponse(422, 'invalid_geometry', 'Inline Polygon must contain exactly one linear ring without holes.');
    }

    $ring = $vars['coordinates'][0];
    $count = count($ring);
    if ($count < 4) {
      return $this->errorResponse(422, 'ring_too_short', 'Polygon ring must contain at least 4 positions.');
    }
    if ($count > $maxPointsPerFeature) {
      return $this->errorResponse(422, 'too_many_feature_points', 'Area exceeds the maximum number of vertices.');
    }

    $cleanRing = [];
    foreach ($ring as $pos) {
      if (!is_array($pos) || count($pos) !== 2) {
        return $this->errorResponse(422, 'invalid_coordinate', 'Inline geometry coordinates must be strictly 2D [lng, lat] pairs.');
      }
      [$lng, $lat] = $pos;
      if ((!is_int($lng) && !is_float($lng)) || (!is_int($lat) && !is_float($lat))) {
        return $this->errorResponse(422, 'invalid_coordinate', 'Geometry coordinates must be numbers.');
      }
      $flng = (float) $lng;
      $flat = (float) $lat;
      if (!is_finite($flng) || !is_finite($flat)) {
        return $this->errorResponse(422, 'invalid_coordinate', 'Geometry coordinates must be finite numbers.');
      }
      if ($flng < -180.0 || $flng > 180.0 || $flat < -90.0 || $flat > 90.0) {
        return $this->errorResponse(422, 'coordinate_out_of_range', 'Geometry coordinates are outside valid WGS84 bounds.');
      }
      $cleanRing[] = [$lng, $lat];
    }

    return [$cleanRing];
  }

  /**
   * Validates and builds AreaRule objects for PUT /draft.
   *
   * @param array<int, mixed> $rawRules
   *   Decoded JSON array of rule items (objects as stdClass).
   * @param \Drupal\markaspot_areas\Model\AreaSetDocument $workingDoc
   *   Current working document used for legacy rule comparison.
   * @param array<string, true> $submittedAreaUuids
   *   Set of area UUIDs submitted in the same draft payload.
   * @param int $rootId
   *   Verified root jurisdiction group ID.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Authenticated caller account.
   *
   * @return \Drupal\markaspot_areas\Model\AreaRule[]|\Symfony\Component\HttpFoundation\JsonResponse
   *   Validated rules, or an error response.
   */
  private function parseDraftRules(
    array $rawRules,
    AreaSetDocument $workingDoc,
    array $submittedAreaUuids,
    int $rootId,
    AccountInterface $account,
  ): array|JsonResponse {
    $eligibleOrgs = $this->targetValidator->loadEligibleOrganisationsForAdmin($rootId, $account);
    $eligibleOrgsByUuid = [];
    foreach ($eligibleOrgs as $org) {
      $orgUuid = $org->uuid();
      if (is_string($orgUuid) && $orgUuid !== '') {
        $eligibleOrgsByUuid[$orgUuid] = $org;
      }
    }
    $eligibleCategories = $this->targetValidator->loadEligibleCategoriesForAdmin($rootId, $account);

    $existingRulesByUuid = [];
    foreach ($workingDoc->rules as $existingRule) {
      $existingRulesByUuid[$existingRule->uuid] = $existingRule;
    }

    $seenRuleUuids = [];
    $totalCategoryRefs = 0;
    $rules = [];

    foreach ($rawRules as $item) {
      if (!$item instanceof \stdClass) {
        return $this->errorResponse(400, 'invalid_field_type', 'Each rule entry must be a JSON object.');
      }
      $vars = get_object_vars($item);
      if ($err = $this->assertAllowedAndRequiredKeys(
        $vars,
        ['uuid', 'effect', 'area_uuid', 'target_org_uuid', 'category_tids', 'rank'],
        ['uuid', 'effect', 'area_uuid', 'target_org_uuid', 'category_tids', 'rank'],
      )) {
        return $err;
      }

      if (!is_string($vars['uuid'])) {
        return $this->errorResponse(400, 'invalid_field_type', 'Rule "uuid" must be a string.');
      }
      $uuid = $vars['uuid'];
      if (isset($seenRuleUuids[$uuid])) {
        return $this->errorResponse(422, 'duplicate_rule_uuid', 'Duplicate rule identifier in draft payload.');
      }

      $existingRule = $existingRulesByUuid[$uuid] ?? NULL;
      if ($existingRule === NULL) {
        if (preg_match(self::CANONICAL_UUID_PATTERN, $uuid) !== 1) {
          return $this->errorResponse(422, 'invalid_uuid', 'New rule identifiers must be canonical lowercase UUIDs.');
        }
      }
      $seenRuleUuids[$uuid] = TRUE;

      if (!is_string($vars['effect'])) {
        return $this->errorResponse(400, 'invalid_field_type', 'Rule "effect" must be a string.');
      }
      $effect = $vars['effect'];
      if ($effect !== AreaRule::EFFECT_ASSIGN_ORG) {
        return $this->errorResponse(422, 'unsupported_rule_effect', 'Rule uses an unsupported effect.');
      }

      $areaUuid = $vars['area_uuid'];
      if ($areaUuid !== NULL && !is_string($areaUuid)) {
        return $this->errorResponse(400, 'invalid_field_type', 'Rule "area_uuid" must be a string or null.');
      }
      if ($areaUuid !== NULL && !isset($submittedAreaUuids[$areaUuid])) {
        return $this->errorResponse(422, 'missing_rule_area', 'Rule references an area that does not exist in this draft.');
      }

      if (!is_int($vars['rank'])) {
        return $this->errorResponse(400, 'invalid_field_type', 'Rule "rank" must be an integer.');
      }
      $rank = $vars['rank'];
      if ($rank < 1 || $rank > self::MAX_RULE_RANK) {
        return $this->errorResponse(422, 'invalid_rule_rank', 'Rule rank must be between 1 and 1000000.');
      }

      if (!is_array($vars['category_tids'])) {
        return $this->errorResponse(400, 'invalid_field_type', 'Rule "category_tids" must be a JSON array.');
      }
      if (count($vars['category_tids']) > self::MAX_CATEGORIES_PER_RULE) {
        return $this->errorResponse(422, 'too_many_categories', 'Rule exceeds the maximum number of categories.');
      }

      $tidSet = [];
      foreach ($vars['category_tids'] as $rawTid) {
        if (!is_int($rawTid) || $rawTid < 1 || $rawTid > self::MAX_INT32) {
          return $this->errorResponse(400, 'invalid_field_type', 'Rule "category_tids" entries must be positive integers.');
        }
        $tidSet[$rawTid] = $rawTid;
      }
      $sortedTids = array_values($tidSet);
      sort($sortedTids);
      $totalCategoryRefs += count($sortedTids);
      if ($totalCategoryRefs > self::MAX_CATEGORY_REFS_PER_DOCUMENT) {
        return $this->errorResponse(422, 'too_many_categories', 'Area set exceeds the maximum total number of category references.');
      }

      if (!is_string($vars['target_org_uuid'])) {
        return $this->errorResponse(400, 'invalid_field_type', 'Rule "target_org_uuid" must be a string.');
      }
      $targetOrgUuid = $vars['target_org_uuid'];
      if ($targetOrgUuid === '' || trim($targetOrgUuid) !== $targetOrgUuid) {
        return $this->ineligibleOrgResponse($uuid);
      }

      $isUnchanged = $existingRule !== NULL
        && $existingRule->effect === $effect
        && $existingRule->areaUuid === $areaUuid
        && $existingRule->targetOrgUuid === $targetOrgUuid
        && $existingRule->categoryTids === $sortedTids
        && $existingRule->rank === $rank;

      if (isset($eligibleOrgsByUuid[$targetOrgUuid])) {
        $resolvedOrgGid = (int) $eligibleOrgsByUuid[$targetOrgUuid]->id();
      }
      elseif ($isUnchanged && $this->isLegacyUnchangedOrgAllowed($existingRule->targetOrgGid, $existingRule->targetOrgUuid, $rootId)) {
        $resolvedOrgGid = $existingRule->targetOrgGid;
      }
      else {
        return $this->ineligibleOrgResponse($uuid);
      }

      foreach ($sortedTids as $tid) {
        if (isset($eligibleCategories[$tid])) {
          continue;
        }
        if ($isUnchanged && $this->isLegacyUnchangedCategoryAllowed($tid, $rootId)) {
          continue;
        }
        return $this->errorResponse(
          422,
          'ineligible_category',
          'Rule references an ineligible or unavailable service category.',
          [
            'errors' => [[
              'code' => 'ineligible_category',
              'message' => 'Rule references an ineligible or unavailable service category.',
              'context' => ['rule_uuid' => $uuid, 'tid' => $tid],
            ]],
          ],
        );
      }

      $rules[] = new AreaRule(
        $uuid,
        $effect,
        $areaUuid,
        $targetOrgUuid,
        $resolvedOrgGid,
        $sortedTids,
        $rank,
      );
    }

    return $rules;
  }

  /**
   * Checks if an unchanged legacy rule's non-eligible ORG may stay in draft.
   *
   * Allows only deleted organisations or unpublished organisations strictly
   * belonging to the same verified root jurisdiction. Rejects foreign-root,
   * wrong-bundle, UUID-mismatched, or published-but-ineligible groups.
   */
  private function isLegacyUnchangedOrgAllowed(int $gid, string $uuid, int $rootId): bool {
    if ($gid <= 0) {
      return FALSE;
    }
    $group = $this->entityTypeManager->getStorage('group')->load($gid);
    if (!$group instanceof GroupInterface) {
      return TRUE;
    }
    if ($group->bundle() !== $this->getOrgGroupType()
      || !is_string($group->uuid())
      || !hash_equals($group->uuid(), $uuid)
      || $group->isPublished()
      || !$group->hasField('field_jurisdiction')
      || $group->get('field_jurisdiction')->isEmpty()) {
      return FALSE;
    }
    $orgJurId = (int) $group->get('field_jurisdiction')->target_id;
    return $this->strictHierarchyResolver->getRootJurisdictionId($orgJurId) === $rootId;
  }

  /**
   * Checks whether an unchanged legacy rule's category may stay in draft.
   *
   * Allows only deleted terms or unpublished service_category terms scoped to
   * the same verified root jurisdiction (or unscoped).
   */
  private function isLegacyUnchangedCategoryAllowed(int $tid, int $rootId): bool {
    $term = $this->entityTypeManager->getStorage('taxonomy_term')->load($tid);
    if (!$term instanceof TermInterface) {
      return TRUE;
    }
    if ($term->bundle() !== 'service_category' || $term->isPublished()) {
      return FALSE;
    }
    if ($term->hasField('field_jurisdiction') && !$term->get('field_jurisdiction')->isEmpty()) {
      foreach ($term->get('field_jurisdiction')->getValue() as $item) {
        $jurId = (int) ($item['target_id'] ?? 0);
        if ($jurId > 0 && $this->strictHierarchyResolver->getRootJurisdictionId($jurId) === $rootId) {
          return TRUE;
        }
      }
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Parses and validates the single X-Areas-Import-Meta base64url JSON header.
   *
   * @return array<string, mixed>|\Symfony\Component\HttpFoundation\JsonResponse
   *   Validated canonical metadata array, or an error response.
   */
  private function parseImportMetaHeader(Request $request, bool $forApply): array|JsonResponse {
    $values = $request->headers->all('x-areas-import-meta');
    if (count($values) !== 1 || !is_string($values[0])) {
      return $this->errorResponse(400, 'invalid_import_meta', 'Missing or duplicate X-Areas-Import-Meta header.');
    }

    $rawHeader = $values[0];
    if (strlen($rawHeader) > self::MAX_IMPORT_META_HEADER_BYTES) {
      return $this->errorResponse(413, 'header_too_large', 'X-Areas-Import-Meta header exceeds maximum length.');
    }
    if ($rawHeader === '' || preg_match(self::BASE64URL_PATTERN, $rawHeader) !== 1) {
      return $this->errorResponse(400, 'invalid_import_meta', 'X-Areas-Import-Meta header must be unpadded base64url.');
    }

    $rem = strlen($rawHeader) % 4;
    if ($rem === 1) {
      return $this->errorResponse(400, 'invalid_import_meta', 'X-Areas-Import-Meta header is not valid base64url.');
    }
    $base64 = strtr($rawHeader, '-_', '+/');
    if ($rem > 0) {
      $base64 .= str_repeat('=', 4 - $rem);
    }
    $jsonBytes = base64_decode($base64, TRUE);
    if ($jsonBytes === FALSE || $jsonBytes === '') {
      return $this->errorResponse(400, 'invalid_import_meta', 'X-Areas-Import-Meta header could not be decoded.');
    }
    if (rtrim(strtr(base64_encode($jsonBytes), '+/', '-_'), '=') !== $rawHeader) {
      return $this->errorResponse(400, 'invalid_import_meta', 'X-Areas-Import-Meta header is not canonical base64url.');
    }
    if (!mb_check_encoding($jsonBytes, 'UTF-8')) {
      return $this->errorResponse(400, 'invalid_import_meta', 'X-Areas-Import-Meta header must decode to valid UTF-8.');
    }

    $meta = $this->decodeFlatJsonObjectNoDuplicates($jsonBytes);
    if ($meta === NULL) {
      return $this->errorResponse(400, 'invalid_import_meta', 'X-Areas-Import-Meta header must decode to a flat JSON object with unique keys.');
    }

    $required = $forApply
      ? [
        'source_key_property',
        'label_property',
        'remove_missing',
        'base_revision_id',
        'expected_active_revision_id',
        'expected_draft_revision_id',
        'preview_token',
        'log_message',
      ]
      : [
        'source_key_property',
        'label_property',
        'remove_missing',
        'base_revision_id',
      ];
    if ($err = $this->assertAllowedAndRequiredKeys($meta, $required, $required)) {
      return $err;
    }

    $sourceKeyProp = $meta['source_key_property'];
    if (!is_string($sourceKeyProp)
      || !mb_check_encoding($sourceKeyProp, 'UTF-8')
      || preg_match('/[\x00-\x1F\x7F]/', $sourceKeyProp) === 1
      || trim($sourceKeyProp) === ''
      || mb_strlen(trim($sourceKeyProp), 'UTF-8') > self::MAX_PROPERTY_NAME_LENGTH) {
      return $this->errorResponse(400, 'invalid_import_meta', 'Field "source_key_property" is invalid.');
    }
    $meta['source_key_property'] = trim($sourceKeyProp);

    $labelProp = $meta['label_property'];
    if ($labelProp !== NULL) {
      if (!is_string($labelProp)
        || !mb_check_encoding($labelProp, 'UTF-8')
        || preg_match('/[\x00-\x1F\x7F]/', $labelProp) === 1
        || trim($labelProp) === ''
        || mb_strlen(trim($labelProp), 'UTF-8') > self::MAX_PROPERTY_NAME_LENGTH) {
        return $this->errorResponse(400, 'invalid_import_meta', 'Field "label_property" is invalid.');
      }
      $meta['label_property'] = trim($labelProp);
    }

    if (!is_bool($meta['remove_missing'])) {
      return $this->errorResponse(400, 'invalid_import_meta', 'Field "remove_missing" must be a boolean.');
    }

    $baseRev = $this->parseNullableInt32($meta['base_revision_id'], 'base_revision_id');
    if ($baseRev instanceof JsonResponse) {
      return $baseRev;
    }
    $meta['base_revision_id'] = $baseRev;

    if ($forApply) {
      $expectedActive = $this->parseNullableInt32($meta['expected_active_revision_id'], 'expected_active_revision_id');
      if ($expectedActive instanceof JsonResponse) {
        return $expectedActive;
      }
      $expectedDraft = $this->parseNullableInt32($meta['expected_draft_revision_id'], 'expected_draft_revision_id');
      if ($expectedDraft instanceof JsonResponse) {
        return $expectedDraft;
      }
      $meta['expected_active_revision_id'] = $expectedActive;
      $meta['expected_draft_revision_id'] = $expectedDraft;

      if (!is_string($meta['preview_token']) || preg_match(self::PREVIEW_TOKEN_PATTERN, $meta['preview_token']) !== 1) {
        return $this->errorResponse(400, 'invalid_import_meta', 'Field "preview_token" is invalid.');
      }

      if ($meta['log_message'] !== NULL) {
        if (!is_string($meta['log_message'])
          || !mb_check_encoding($meta['log_message'], 'UTF-8')
          || preg_match('/[\x00-\x1F\x7F]/', $meta['log_message']) === 1
          || mb_strlen($meta['log_message'], 'UTF-8') > self::MAX_LOG_MESSAGE_LENGTH) {
          return $this->errorResponse(400, 'invalid_import_meta', 'Field "log_message" is invalid.');
        }
      }
    }

    return $meta;
  }

  /**
   * Decodes a flat JSON object and rejects arrays, nesting, or duplicate keys.
   *
   * @return array<string, mixed>|null
   *   Decoded associative array, or NULL when invalid.
   */
  private function decodeFlatJsonObjectNoDuplicates(string $raw): ?array {
    try {
      $decoded = json_decode($raw, FALSE, 4, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      return NULL;
    }

    if (!$decoded instanceof \stdClass) {
      return NULL;
    }

    $vars = get_object_vars($decoded);
    foreach ($vars as $value) {
      if (is_array($value) || is_object($value)) {
        return NULL;
      }
    }

    $len = strlen($raw);
    $i = 0;
    $skipWs = static function () use ($raw, $len, &$i): void {
      while ($i < $len && ($raw[$i] === ' ' || $raw[$i] === "\t" || $raw[$i] === "\n" || $raw[$i] === "\r")) {
        $i++;
      }
    };

    $skipWs();
    if ($i >= $len || $raw[$i] !== '{') {
      return NULL;
    }
    $i++;
    $skipWs();
    if ($i < $len && $raw[$i] === '}') {
      return $vars === [] ? [] : NULL;
    }

    $seenKeys = [];
    while ($i < $len) {
      $skipWs();
      if ($i >= $len || $raw[$i] !== '"') {
        return NULL;
      }
      $start = $i;
      $i++;
      while ($i < $len) {
        if ($raw[$i] === '\\') {
          $i += 2;
          continue;
        }
        if ($raw[$i] === '"') {
          $i++;
          break;
        }
        $i++;
      }
      try {
        $key = json_decode(substr($raw, $start, $i - $start), TRUE, 2, JSON_THROW_ON_ERROR);
      }
      catch (\JsonException) {
        return NULL;
      }
      if (!is_string($key) || isset($seenKeys[$key])) {
        return NULL;
      }
      $seenKeys[$key] = TRUE;

      $skipWs();
      if ($i >= $len || $raw[$i] !== ':') {
        return NULL;
      }
      $i++;
      $skipWs();

      if ($i < $len && $raw[$i] === '"') {
        $i++;
        while ($i < $len) {
          if ($raw[$i] === '\\') {
            $i += 2;
            continue;
          }
          if ($raw[$i] === '"') {
            $i++;
            break;
          }
          $i++;
        }
      }
      else {
        while ($i < $len && !in_array($raw[$i], [',', '}', ' ', "\t", "\n", "\r"], TRUE)) {
          $i++;
        }
      }

      $skipWs();
      if ($i >= $len) {
        return NULL;
      }
      if ($raw[$i] === ',') {
        $i++;
        continue;
      }
      if ($raw[$i] === '}') {
        break;
      }
      return NULL;
    }

    return count($seenKeys) === count($vars) ? $vars : NULL;
  }

  /**
   * Computes a domain-separated HMAC-SHA256 stateless import preview token.
   */
  private function buildImportPreviewToken(
    int $expiresUnix,
    int $uid,
    int $rootId,
    ?int $pinnedActiveRevId,
    ?int $pinnedDraftRevId,
    ?int $baseRevId,
    string $rawGeoJson,
    ImportMapping $mapping,
    ImportValidationResult $validation,
  ): string {
    $entries = [];
    foreach ([
      'new' => $validation->newAreas,
      'changed' => $validation->changedAreas,
      'unchanged' => $validation->unchangedAreas,
      'missing' => $validation->missingAreas,
    ] as $status => $areaList) {
      foreach ($areaList as $area) {
        $entries[] = [$status, $area->sourceKey, $area->label, $area->geometry->hash];
      }
    }
    usort($entries, static function (array $a, array $b): int {
      return strcmp($a[0], $b[0])
        ?: (($a[1] === NULL) <=> ($b[1] === NULL))
        ?: strcmp((string) ($a[1] ?? ''), (string) ($b[1] ?? ''))
        ?: strcmp($a[2], $b[2])
        ?: strcmp($a[3], $b[3]);
    });

    $affectedRuleUuids = array_map(static fn(AreaRule $r): string => $r->uuid, $validation->affectedRules);
    sort($affectedRuleUuids);

    $normalizedResultSha256 = hash('sha256', json_encode([
      'valid' => $validation->isValid(),
      'crs' => $validation->crs,
      'entries' => $entries,
      'affected_rule_uuids' => $affectedRuleUuids,
    ], JSON_THROW_ON_ERROR));

    $payload = json_encode([
      'version' => 'v1',
      'expires_unix' => $expiresUnix,
      'uid' => $uid,
      'root_jurisdiction_id' => $rootId,
      'pinned_active_revision_id' => $pinnedActiveRevId,
      'pinned_draft_revision_id' => $pinnedDraftRevId,
      'base_revision_id' => $baseRevId,
      'raw_sha256' => hash('sha256', $rawGeoJson),
      'mapping' => [
        'source_key_property' => trim($mapping->sourceKeyProperty),
        'label_property' => $mapping->labelProperty !== NULL ? trim($mapping->labelProperty) : NULL,
        'remove_missing' => $mapping->removeMissing,
      ],
      'normalizer_version' => GeoJsonNormalizer::NORMALIZER_VERSION,
      'grid_scale' => GeoLimits::GRID_SCALE,
      'normalized_result_sha256' => $normalizedResultSha256,
    ], JSON_THROW_ON_ERROR);

    $key = hash_hmac('sha256', self::PREVIEW_TOKEN_DOMAIN, Settings::getHashSalt(), TRUE);
    $mac = hash_hmac('sha256', $payload, $key);
    return sprintf('v1.%d.%s', $expiresUnix, $mac);
  }

  /**
   * Serializes an AreaSetDocument for API responses.
   *
   * @param \Drupal\markaspot_areas\Model\AreaSetDocument $document
   *   Document to serialize.
   * @param \Drupal\group\Entity\GroupInterface[] $eligibleOrgsByGid
   *   Eligible organisations keyed by GID.
   * @param int $rootId
   *   Verified root jurisdiction group ID.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Authenticated caller account.
   *
   * @return array<string, mixed>
   *   Serialized document array.
   */
  private function serializeDocument(
    AreaSetDocument $document,
    array $eligibleOrgsByGid,
    int $rootId,
    AccountInterface $account,
  ): array {
    $orgBundle = $this->getOrgGroupType();
    $orgStatusCache = [];
    return [
      'schema_version' => AreaSetDocument::SCHEMA_VERSION,
      'areas' => array_map(fn(AreaDefinition $a): array => $this->serializeArea($a, TRUE), $document->areas),
      'rules' => array_map(
        fn(AreaRule $r): array => $this->serializeRule($r, $eligibleOrgsByGid, $rootId, $account, $orgBundle, $orgStatusCache),
        $document->rules,
      ),
    ];
  }

  /**
   * Serializes a single AreaDefinition.
   *
   * @return array<string, mixed>
   *   Serialized area array.
   */
  private function serializeArea(AreaDefinition $area, bool $includeGeometry): array {
    $geom = $area->geometry;
    $ringCount = 0;
    foreach ($geom->polygons as $poly) {
      $ringCount += count($poly);
    }

    $data = [
      'uuid' => $area->uuid,
      'source_key' => $area->sourceKey,
      'label' => $area->label,
      'geometry_type' => $geom->type,
      'geometry_hash' => $geom->hash,
      'bbox' => $geom->getWgs84Bbox(),
      'point_count' => $geom->pointCount,
      'polygon_count' => count($geom->polygons),
      'ring_count' => $ringCount,
      'editable_geometry' => $this->isEditableGeometry($geom),
    ];
    if ($includeGeometry) {
      $data['geometry'] = $geom->toWgs84GeoJson();
    }
    return $data;
  }

  /**
   * Serializes a single AreaRule with non-leaking target_org_status.
   *
   * @param \Drupal\markaspot_areas\Model\AreaRule $rule
   *   Rule to serialize.
   * @param \Drupal\group\Entity\GroupInterface[] $eligibleOrgsByGid
   *   Eligible organisations keyed by GID.
   * @param int $rootId
   *   Verified root jurisdiction group ID.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Authenticated caller account.
   * @param string $orgBundle
   *   Configured organisation group bundle machine name.
   * @param array<string, array{status: string, label: ?string}> $orgStatusCache
   *   Per-request lookup cache.
   *
   * @return array<string, mixed>
   *   Serialized rule array.
   */
  private function serializeRule(
    AreaRule $rule,
    array $eligibleOrgsByGid,
    int $rootId,
    AccountInterface $account,
    string $orgBundle,
    array &$orgStatusCache,
  ): array {
    $cacheKey = $rule->targetOrgGid . ':' . $rule->targetOrgUuid;
    if (!isset($orgStatusCache[$cacheKey])) {
      $eligible = $eligibleOrgsByGid[$rule->targetOrgGid] ?? NULL;
      if ($eligible instanceof GroupInterface
        && is_string($eligible->uuid())
        && hash_equals($eligible->uuid(), $rule->targetOrgUuid)) {
        $orgStatusCache[$cacheKey] = [
          'status' => 'eligible',
          'label' => (string) $eligible->label(),
        ];
      }
      else {
        $status = 'unavailable';
        $label = NULL;
        $group = $rule->targetOrgGid > 0
          ? $this->entityTypeManager->getStorage('group')->load($rule->targetOrgGid)
          : NULL;
        if ($group instanceof GroupInterface
          && $group->bundle() === $orgBundle
          && is_string($group->uuid())
          && hash_equals($group->uuid(), $rule->targetOrgUuid)
          && !$group->isPublished()
          && $group->access('view', $account, TRUE)->isAllowed()
          && $group->hasField('field_jurisdiction')
          && !$group->get('field_jurisdiction')->isEmpty()) {
          $orgJurId = (int) $group->get('field_jurisdiction')->target_id;
          if ($this->strictHierarchyResolver->getRootJurisdictionId($orgJurId) === $rootId) {
            $status = 'inactive';
            $label = (string) $group->label();
          }
        }
        $orgStatusCache[$cacheKey] = [
          'status' => $status,
          'label' => $label,
        ];
      }
    }

    return [
      'uuid' => $rule->uuid,
      'effect' => $rule->effect,
      'area_uuid' => $rule->areaUuid,
      'target_org_uuid' => $rule->targetOrgUuid,
      'target_org_label' => $orgStatusCache[$cacheKey]['label'],
      'target_org_status' => $orgStatusCache[$cacheKey]['status'],
      'category_tids' => $rule->categoryTids,
      'rank' => $rule->rank,
    ];
  }

  /**
   * Serializes a simulation AreaResolutionResult with curated text only.
   *
   * @param \Drupal\markaspot_areas\Model\AreaResolutionResult $result
   *   Resolution result from the resolver.
   * @param \Drupal\group\Entity\GroupInterface[] $eligibleOrgsByGid
   *   Eligible organisations keyed by GID.
   * @param \Drupal\markaspot_areas\Model\AreaSetDocument|null $document
   *   Authorized document for the simulated revision, used to project the
   *   winning area's UUID and label when the winning rule targets an area.
   *
   * @return array<string, mixed>
   *   Serialized simulation result.
   */
  private function serializeSimulationResult(AreaResolutionResult $result, array $eligibleOrgsByGid, ?AreaSetDocument $document = NULL): array {
    $orgUuid = NULL;
    $orgGid = NULL;
    $orgLabel = NULL;
    if ($result->orgGid !== NULL && isset($eligibleOrgsByGid[$result->orgGid])) {
      $org = $eligibleOrgsByGid[$result->orgGid];
      $orgUuid = (string) $org->uuid();
      $orgGid = (int) $org->id();
      $orgLabel = (string) $org->label();
    }

    $winningAreaUuid = NULL;
    $winningAreaLabel = NULL;
    if ($document !== NULL && is_string($result->winningRuleUuid) && $result->winningRuleUuid !== '') {
      foreach ($document->rules as $rule) {
        if ($rule->uuid === $result->winningRuleUuid && $rule->areaUuid !== NULL) {
          $area = $document->getArea($rule->areaUuid);
          if ($area !== NULL) {
            $winningAreaUuid = $area->uuid;
            $winningAreaLabel = $area->label;
          }
          break;
        }
      }
    }

    return [
      'outcome' => $result->outcome,
      'revision_id' => $result->areaSetRevisionId,
      'reason_code' => $result->reasonCode,
      'message' => $this->describeResolutionReason($result->reasonCode),
      'winning_rule_uuid' => $result->winningRuleUuid,
      'winning_area_uuid' => $winningAreaUuid,
      'winning_area_label' => $winningAreaLabel,
      'matched_rule_uuids' => array_values($result->matchedRuleUuids),
      'target_org_uuid' => $orgUuid,
      'target_org_gid' => $orgGid,
      'target_org_label' => $orgLabel,
    ];
  }

  /**
   * Maps a resolver reason code to a curated English message.
   */
  private function describeResolutionReason(string $reasonCode): string {
    return match ($reasonCode) {
      'area_match' => 'Matched an area routing rule.',
      'no_area_match_fallback' => 'No area matched; routed to the configured fallback organisation.',
      'boundary_tie_fallback' => 'Point lies on a boundary shared by competing rules; routed to the fallback organisation.',
      'target_inactive_fallback' => 'Winning organisation is currently unavailable; routed to the fallback organisation.',
      'no_active_area_set' => 'No published area set is active for this jurisdiction.',
      'no_applicable_rules' => 'No area routing rules apply to the selected category.',
      'fallback_unavailable' => 'No valid fallback organisation is available for this location.',
      'invalid_coordinates' => 'Coordinates are invalid.',
      'missing_coordinates' => 'Coordinates are required for area routing.',
      'active_revision_corrupted' => 'The active area set revision could not be loaded.',
      'revision_not_found' => 'The requested area set revision was not found.',
      'scope_conflict' => 'Jurisdiction scope is inconsistent.',
      'unauthorized_organisation' => 'Pre-populated organisation is not authorized.',
      'simulation_access_denied' => 'Not authorized to simulate this revision.',
      'preserved_manual_org' => 'An authorized manual organisation assignment is preserved.',
      'preserved_facility_org' => 'A facility organisation assignment is preserved.',
      default => 'Routing evaluation could not be completed.',
    };
  }

  /**
   * Projects validation diagnostics into uniform, curated, non-leaking items.
   *
   * @param array<int, array{code: string, message: string, context?: array<string, mixed>}> $errors
   *   Raw validation errors from AreaSetManager.
   * @param \Drupal\markaspot_areas\Model\AreaSetDocument|null $document
   *   Document whose UUIDs may be referenced in context.
   *
   * @return array<int, array<string, mixed>>
   *   Sanitized diagnostics.
   */
  private function sanitizeDiagnostics(array $errors, ?AreaSetDocument $document): array {
    $allowedAreaUuids = [];
    $allowedRuleUuids = [];
    if ($document !== NULL) {
      foreach ($document->areas as $area) {
        $allowedAreaUuids[$area->uuid] = TRUE;
      }
      foreach ($document->rules as $rule) {
        $allowedRuleUuids[$rule->uuid] = TRUE;
      }
    }

    $sanitized = [];
    foreach ($errors as $error) {
      $rawCode = (string) ($error['code'] ?? '');
      $rawCtx = is_array($error['context'] ?? NULL) ? $error['context'] : [];

      if (in_array($rawCode, [
        'missing_target_org',
        'target_org_missing',
        'target_org_wrong_type',
        'target_org_uuid_mismatch',
        'target_org_unpublished',
        'target_org_unscoped',
        'target_org_foreign_tenant',
        'target_org_not_root_scoped',
        'target_org_jurisdiction_mismatch',
      ], TRUE)) {
        $code = 'ineligible_target_organisation';
        $message = 'Rule references an ineligible or unavailable target organisation.';
      }
      elseif (in_array($rawCode, [
        'category_missing',
        'category_wrong_vocabulary',
        'category_foreign_tenant',
        'category_unpublished',
      ], TRUE)) {
        $code = 'ineligible_category';
        $message = 'Rule references an ineligible or unavailable service category.';
      }
      else {
        [$code, $message] = match ($rawCode) {
          'conflicting_legacy_eca' => [
            'conflicting_legacy_eca',
            'Cannot publish while a conflicting legacy organisation-assignment automation rule is active.',
          ],
          'too_many_features' => ['too_many_features', 'Area set exceeds the maximum number of areas.'],
          'too_many_rules' => ['too_many_rules', 'Area set exceeds the maximum number of rules.'],
          'duplicate_area_uuid' => ['duplicate_area_uuid', 'Duplicate area identifier detected.'],
          'duplicate_rule_uuid' => ['duplicate_rule_uuid', 'Duplicate rule identifier detected.'],
          'too_many_polygons' => ['too_many_polygons', 'Area exceeds the maximum number of component polygons.'],
          'too_many_rings' => ['too_many_rings', 'Area exceeds the maximum number of rings per polygon.'],
          'too_many_feature_points', 'too_many_points' => [
            'too_many_feature_points',
            'Area exceeds the maximum number of vertices.',
          ],
          'too_many_total_points' => ['too_many_total_points', 'Area set exceeds the maximum total number of vertices.'],
          'payload_too_large', 'cumulative_payload_too_large' => [
            'payload_too_large',
            'Serialized area set exceeds the maximum allowed size.',
          ],
          'comparison_budget_exceeded' => [
            'comparison_budget_exceeded',
            'Geometry validation exceeded the complexity budget.',
          ],
          'invalid_area_geometry' => ['invalid_area_geometry', 'Area geometry is invalid.'],
          'conflict_check_failed' => ['conflict_check_failed', 'Geometry overlap verification failed.'],
          'unsupported_rule_effect' => ['unsupported_rule_effect', 'Rule uses an unsupported effect.'],
          'invalid_rule_rank' => ['invalid_rule_rank', 'Rule rank must be a positive integer.'],
          'missing_rule_area' => ['missing_rule_area', 'Rule references an area that does not exist in this area set.'],
          'conflicting_fallback_rules' => [
            'conflicting_fallback_rules',
            'Multiple fallback rules point to different organisations.',
          ],
          'missing_fallback_org' => [
            'missing_fallback_org',
            'Routed categories require an explicit valid fallback organisation.',
          ],
          'rule_interior_conflict' => [
            'rule_interior_conflict',
            'Two rules with different target organisations overlap at the same rank.',
          ],
          default => ['validation_error', 'Area set validation failed.'],
        };
      }

      $ctx = [];
      foreach (['area_uuid', 'area_a_uuid', 'area_b_uuid'] as $key) {
        if (isset($rawCtx[$key]) && is_string($rawCtx[$key]) && isset($allowedAreaUuids[$rawCtx[$key]])) {
          $ctx[$key] = $rawCtx[$key];
        }
      }
      foreach (['rule_uuid', 'rule_a_uuid', 'rule_b_uuid'] as $key) {
        if (isset($rawCtx[$key]) && is_string($rawCtx[$key]) && isset($allowedRuleUuids[$rawCtx[$key]])) {
          $ctx[$key] = $rawCtx[$key];
        }
      }
      if (isset($rawCtx['tid']) && is_int($rawCtx['tid']) && $rawCtx['tid'] > 0) {
        $ctx['tid'] = $rawCtx['tid'];
      }
      if (isset($rawCtx['rank']) && is_int($rawCtx['rank']) && $rawCtx['rank'] > 0) {
        $ctx['rank'] = $rawCtx['rank'];
      }

      $item = ['code' => $code, 'message' => $message];
      if ($ctx !== []) {
        $item['context'] = $ctx;
      }
      $sanitized[] = $item;
    }

    return $sanitized;
  }

  /**
   * Sanitizes import and geometry normalizer errors into curated messages.
   *
   * @param array<int, array{code: string, message: string, feature_index: ?int}> $errors
   *   Raw import errors.
   *
   * @return array<int, array{code: string, message: string, feature_index: ?int}>
   *   Sanitized import errors.
   */
  private function sanitizeImportErrors(array $errors): array {
    $sanitized = [];
    foreach ($errors as $error) {
      $rawCode = (string) ($error['code'] ?? '');
      [$code, $message] = match ($rawCode) {
        'payload_too_large', 'cumulative_payload_too_large' => [
          'payload_too_large',
          'Payload exceeds the maximum allowed size.',
        ],
        'invalid_json' => ['invalid_json', 'GeoJSON could not be parsed as valid JSON.'],
        'invalid_geojson_root' => ['invalid_geojson_root', 'GeoJSON must be a FeatureCollection object.'],
        'empty_feature_collection' => ['empty_feature_collection', 'GeoJSON FeatureCollection contains no features.'],
        'too_many_features' => ['too_many_features', 'Area set exceeds the maximum number of areas.'],
        'too_many_rules' => ['too_many_rules', 'Area set exceeds the maximum number of rules.'],
        'too_many_polygons' => ['too_many_polygons', 'Feature exceeds the maximum number of component polygons.'],
        'too_many_rings' => ['too_many_rings', 'Polygon exceeds the maximum number of rings.'],
        'too_many_feature_points', 'too_many_points' => [
          'too_many_feature_points',
          'Feature exceeds the maximum number of vertices.',
        ],
        'too_many_total_points' => ['too_many_total_points', 'Area set exceeds the maximum total number of vertices.'],
        'comparison_budget_exceeded' => [
          'comparison_budget_exceeded',
          'Geometry validation exceeded the complexity budget.',
        ],
        'invalid_feature' => ['invalid_feature', 'GeoJSON item is not a valid Feature object.'],
        'conflicting_crs' => ['conflicting_crs', 'Feature CRS conflicts with document CRS.'],
        'unsupported_crs' => ['unsupported_crs', 'Unsupported CRS. Supported CRS: EPSG:4326, EPSG:25832, EPSG:25833.'],
        'missing_geometry' => ['missing_geometry', 'Feature is missing a geometry object.'],
        'invalid_geometry', 'invalid_polygon', 'empty_geometry', 'empty_polygon' => [
          $rawCode,
          'Feature geometry is invalid or empty.',
        ],
        'unsupported_geometry_type' => [
          'unsupported_geometry_type',
          'Only Polygon and MultiPolygon geometries are supported.',
        ],
        'malformed_multipolygon_nesting' => [
          'malformed_multipolygon_nesting',
          'MultiPolygon coordinates have invalid nesting depth.',
        ],
        'ring_too_short' => ['ring_too_short', 'Polygon ring must have at least 4 coordinate positions.'],
        'unclosed_ring' => ['unclosed_ring', 'Polygon ring must start and end at the same coordinate.'],
        'collapsed_ring' => ['collapsed_ring', 'Polygon ring collapses to fewer than 3 distinct vertices.'],
        'self_touching_ring' => ['self_touching_ring', 'Polygon ring touches itself.'],
        'backtracking_ring' => ['backtracking_ring', 'Polygon ring contains a backtracking edge.'],
        'self_intersecting_ring' => ['self_intersecting_ring', 'Polygon ring intersects itself.'],
        'zero_area_ring' => ['zero_area_ring', 'Polygon ring has zero area.'],
        'hole_outside_exterior' => ['hole_outside_exterior', 'Polygon hole lies outside its exterior ring.'],
        'hole_intersects_exterior' => ['hole_intersects_exterior', 'Polygon hole touches or crosses its exterior ring.'],
        'overlapping_holes' => ['overlapping_holes', 'Polygon holes intersect or touch each other.'],
        'nested_holes' => ['nested_holes', 'Polygon contains nested holes.'],
        'multipolygon_component_overlap' => [
          'multipolygon_component_overlap',
          'MultiPolygon components have overlapping interiors.',
        ],
        'invalid_coordinate' => ['invalid_coordinate', 'Feature contains an invalid coordinate.'],
        'coordinate_out_of_range' => ['coordinate_out_of_range', 'Feature coordinate is outside valid bounds.'],
        'missing_key_mapping' => ['missing_key_mapping', 'A source key property must be selected.'],
        'missing_source_key' => ['missing_source_key', 'Feature is missing the required source key property.'],
        'source_key_too_long' => ['source_key_too_long', 'Feature source key exceeds maximum length.'],
        'duplicate_source_key' => ['duplicate_source_key', 'Feature duplicates a source key already used in the file.'],
        'invalid_source_key_encoding', 'invalid_source_key_control_chars' => [
          $rawCode,
          'Feature source key contains invalid UTF-8 or control characters.',
        ],
        'invalid_label_encoding', 'invalid_label_control_chars' => [
          $rawCode,
          'Feature label contains invalid UTF-8 or control characters.',
        ],
        'label_too_long' => ['label_too_long', 'Feature label exceeds maximum length.'],
        default => ['import_validation_error', 'GeoJSON feature could not be validated.'],
      };

      $sanitized[] = [
        'code' => $code,
        'message' => $message,
        'feature_index' => isset($error['feature_index']) && is_int($error['feature_index']) ? $error['feature_index'] : NULL,
      ];
    }
    return $sanitized;
  }

  /**
   * Sanitizes import warnings into curated messages.
   *
   * @param array<int, array{code: string, message: string, feature_indices?: int[]}> $warnings
   *   Raw import warnings.
   *
   * @return array<int, array{code: string, message: string, feature_indices: int[]}>
   *   Sanitized import warnings.
   */
  private function sanitizeImportWarnings(array $warnings): array {
    $sanitized = [];
    foreach ($warnings as $warning) {
      $rawCode = (string) ($warning['code'] ?? '');
      [$code, $message] = match ($rawCode) {
        'shared_edge_segmentation_mismatch' => [
          'shared_edge_segmentation_mismatch',
          'Adjacent features share a boundary with different vertex segmentation in source UTM coordinates; verify alignment after projection.',
        ],
        default => ['import_warning', 'Review imported geometry before publishing.'],
      };
      $indices = [];
      if (isset($warning['feature_indices']) && is_array($warning['feature_indices'])) {
        foreach ($warning['feature_indices'] as $idx) {
          if (is_int($idx) && $idx >= 0) {
            $indices[] = $idx;
          }
        }
      }
      $sanitized[] = [
        'code' => $code,
        'message' => $message,
        'feature_indices' => $indices,
      ];
    }
    return $sanitized;
  }

  /**
   * Whether a normalized geometry is a simple single-ring 2D Polygon.
   */
  private function isEditableGeometry(NormalizedGeometry $geometry): bool {
    return $geometry->type === 'Polygon'
      && count($geometry->polygons) === 1
      && count($geometry->polygons[0]) === 1;
  }

  /**
   * Loads display names for user IDs the caller is permitted to view.
   *
   * @param int[] $uids
   *   Distinct positive user IDs.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Authenticated caller account.
   *
   * @return array<int, string>
   *   Map of uid => label.
   */
  private function loadAuthorizedAuthorLabels(array $uids, AccountInterface $account): array {
    if ($uids === []) {
      return [];
    }
    $labels = [];
    foreach ($this->entityTypeManager->getStorage('user')->loadMultiple($uids) as $user) {
      if ($user instanceof UserInterface && $user->access('view label', $account, TRUE)->isAllowed()) {
        $labels[(int) $user->id()] = (string) $user->getDisplayName();
      }
    }
    return $labels;
  }

  /**
   * Checks the shared expensive flood bucket (30/60s per uid, 60/60s per root).
   */
  private function checkExpensiveFlood(AccountInterface $account, int $rootId): ?JsonResponse {
    $uidId = 'uid:' . (int) $account->id();
    $rootKey = 'root:' . $rootId;
    if (!$this->flood->isAllowed('markaspot_areas.expensive', 30, self::FLOOD_WINDOW_SECONDS, $uidId)
      || !$this->flood->isAllowed('markaspot_areas.expensive', 60, self::FLOOD_WINDOW_SECONDS, $rootKey)) {
      return $this->errorResponse(
        429,
        'rate_limited',
        'Too many requests. Please try again shortly.',
        [],
        ['Retry-After' => (string) self::FLOOD_WINDOW_SECONDS],
      );
    }
    $this->flood->register('markaspot_areas.expensive', self::FLOOD_WINDOW_SECONDS, $uidId);
    $this->flood->register('markaspot_areas.expensive', self::FLOOD_WINDOW_SECONDS, $rootKey);
    return NULL;
  }

  /**
   * Checks the write flood bucket (60/60s per uid).
   */
  private function checkWriteFlood(AccountInterface $account): ?JsonResponse {
    $uidId = 'uid:' . (int) $account->id();
    if (!$this->flood->isAllowed('markaspot_areas.write', 60, self::FLOOD_WINDOW_SECONDS, $uidId)) {
      return $this->errorResponse(
        429,
        'rate_limited',
        'Too many requests. Please try again shortly.',
        [],
        ['Retry-After' => (string) self::FLOOD_WINDOW_SECONDS],
      );
    }
    $this->flood->register('markaspot_areas.write', self::FLOOD_WINDOW_SECONDS, $uidId);
    return NULL;
  }

  /**
   * Checks the simulate flood bucket (120/60s per uid).
   */
  private function checkSimulateFlood(AccountInterface $account): ?JsonResponse {
    $uidId = 'uid:' . (int) $account->id();
    if (!$this->flood->isAllowed('markaspot_areas.simulate', 120, self::FLOOD_WINDOW_SECONDS, $uidId)) {
      return $this->errorResponse(
        429,
        'rate_limited',
        'Too many requests. Please try again shortly.',
        [],
        ['Retry-After' => (string) self::FLOOD_WINDOW_SECONDS],
      );
    }
    $this->flood->register('markaspot_areas.simulate', self::FLOOD_WINDOW_SECONDS, $uidId);
    return NULL;
  }

  /**
   * Acquires the non-blocking per-root operation lock.
   */
  private function acquireRootLock(int $rootId): ?string {
    $lockName = 'markaspot_areas_op:' . $rootId;
    return $this->lock->acquire($lockName, self::LOCK_TTL_SECONDS) ? $lockName : NULL;
  }

  /**
   * Verifies that the request carries a single matching Content-Type header.
   */
  private function hasMediaType(Request $request, string $expected): bool {
    $values = $request->headers->all('content-type');
    if (count($values) !== 1 || !is_string($values[0])) {
      return FALSE;
    }
    $parts = explode(';', $values[0], 2);
    if (strtolower(trim($parts[0])) !== $expected) {
      return FALSE;
    }
    if (isset($parts[1])) {
      $param = strtolower(trim($parts[1]));
      if ($param === '' || preg_match('/^charset=utf-8\z/', $param) !== 1) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Rejects unexpected request bodies on GET/HEAD endpoints (matches ingress).
   */
  private function assertNoReadBody(Request $request): ?JsonResponse {
    $transferEncodings = $request->headers->all('transfer-encoding');
    foreach ($transferEncodings as $value) {
      if (is_string($value) && trim($value) !== '') {
        return $this->errorResponse(400, 'body_not_allowed', 'Request body is not allowed for this method.');
      }
    }
    $contentLengths = $request->headers->all('content-length');
    if (count($contentLengths) > 1) {
      return $this->errorResponse(400, 'invalid_content_length', 'Duplicate Content-Length header.');
    }
    if (count($contentLengths) === 1 && is_string($contentLengths[0]) && $contentLengths[0] !== '' && $contentLengths[0] !== '0') {
      return $this->errorResponse(400, 'body_not_allowed', 'Request body is not allowed for this method.');
    }
    $stream = $request->getContent(TRUE);
    if (is_resource($stream)) {
      $peek = stream_get_contents($stream, 1);
      if (is_string($peek) && $peek !== '') {
        return $this->errorResponse(400, 'body_not_allowed', 'Request body is not allowed for this method.');
      }
    }
    return NULL;
  }

  /**
   * Reads the raw request body stream with strict framing and byte caps.
   */
  private function readBoundedBody(Request $request, int $maxBytes): string|JsonResponse {
    $transferEncodings = $request->headers->all('transfer-encoding');
    foreach ($transferEncodings as $value) {
      if (is_string($value) && trim($value) !== '') {
        return $this->errorResponse(411, 'length_required', 'Transfer-Encoding is not supported; Content-Length header is required.');
      }
    }
    $contentLengths = $request->headers->all('content-length');
    if (count($contentLengths) > 1) {
      return $this->errorResponse(400, 'invalid_content_length', 'Duplicate Content-Length header.');
    }
    if (count($contentLengths) === 0 || !is_string($contentLengths[0]) || $contentLengths[0] === '') {
      return $this->errorResponse(411, 'length_required', 'Content-Length header is required.');
    }
    if (preg_match('/^(?:0|[1-9]\d{0,15})\z/', $contentLengths[0]) !== 1) {
      return $this->errorResponse(400, 'invalid_content_length', 'Malformed Content-Length header.');
    }
    $declared = (int) $contentLengths[0];
    if ($declared > $maxBytes) {
      return $this->errorResponse(413, 'payload_too_large', 'Request payload exceeds maximum allowed size.');
    }

    $stream = $request->getContent(TRUE);
    if (!is_resource($stream)) {
      return $this->errorResponse(400, 'invalid_body', 'Request body could not be read.');
    }
    $raw = stream_get_contents($stream, $maxBytes + 1);
    if (!is_string($raw)) {
      return $this->errorResponse(400, 'invalid_body', 'Request body could not be read.');
    }
    if (strlen($raw) > $maxBytes) {
      return $this->errorResponse(413, 'payload_too_large', 'Request payload exceeds maximum allowed size.');
    }
    if (strlen($raw) !== $declared) {
      return $this->errorResponse(400, 'invalid_content_length', 'Request body length does not match Content-Length header.');
    }
    return $raw;
  }

  /**
   * Decodes a JSON object root while keeping nested objects as stdClass.
   *
   * @return array<string, mixed>|\Symfony\Component\HttpFoundation\JsonResponse
   *   Top-level property map, or a 400 error response.
   */
  private function decodeJsonObject(string $raw, int $depth): array|JsonResponse {
    if ($raw === '' || !mb_check_encoding($raw, 'UTF-8')) {
      return $this->errorResponse(400, 'invalid_json', 'Request body must be valid UTF-8 JSON.');
    }
    try {
      $decoded = json_decode($raw, FALSE, $depth, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      return $this->errorResponse(400, 'invalid_json', 'Request body could not be parsed as valid JSON.');
    }
    if (!$decoded instanceof \stdClass) {
      return $this->errorResponse(400, 'invalid_json', 'Request body must be a JSON object.');
    }
    return get_object_vars($decoded);
  }

  /**
   * Rejects unknown keys with 422 and omitted required keys with 400.
   *
   * @param array<string, mixed> $data
   *   Decoded object properties.
   * @param string[] $allowed
   *   All allowed keys.
   * @param string[] $required
   *   Keys that must be explicitly present.
   */
  private function assertAllowedAndRequiredKeys(array $data, array $allowed, array $required): ?JsonResponse {
    $allowedSet = array_flip($allowed);
    foreach (array_keys($data) as $key) {
      if (!isset($allowedSet[$key])) {
        return $this->errorResponse(422, 'unknown_field', 'Request payload contains an unexpected field.');
      }
    }
    foreach ($required as $key) {
      if (!array_key_exists($key, $data)) {
        return $this->errorResponse(400, 'missing_field', 'Request payload is missing a required field.');
      }
    }
    return NULL;
  }

  /**
   * Parses a strictly typed nullable positive 32-bit integer.
   */
  private function parseNullableInt32(mixed $value, string $field): int|null|JsonResponse {
    if ($value === NULL) {
      return NULL;
    }
    return $this->parseRequiredInt32($value, $field);
  }

  /**
   * Parses a strictly typed required positive 32-bit integer.
   */
  private function parseRequiredInt32(mixed $value, string $field): int|JsonResponse {
    if (!is_int($value) || $value < 1 || $value > self::MAX_INT32) {
      return $this->errorResponse(400, 'invalid_field_type', sprintf('Field "%s" must be an integer between 1 and %d.', $field, self::MAX_INT32));
    }
    return $value;
  }

  /**
   * Parses a positive 32-bit integer from a validated route parameter.
   */
  private function parsePositiveRouteInt32(string $raw): ?int {
    if (preg_match('/^[1-9]\d{0,9}$/', $raw) !== 1) {
      return NULL;
    }
    $value = (int) $raw;
    return ($value >= 1 && $value <= self::MAX_INT32) ? $value : NULL;
  }

  /**
   * Parses and normalizes an optional revision log_message field.
   *
   * @param array<string, mixed> $payload
   *   Decoded top-level JSON payload.
   * @param string $default
   *   Default revision log message when omitted or null.
   */
  private function parseOptionalLogMessage(array $payload, string $default): string|JsonResponse {
    if (!array_key_exists('log_message', $payload) || $payload['log_message'] === NULL) {
      return $default;
    }
    $raw = $payload['log_message'];
    if (!is_string($raw)) {
      return $this->errorResponse(400, 'invalid_field_type', 'Field "log_message" must be a string or null.');
    }
    if (!mb_check_encoding($raw, 'UTF-8')
      || preg_match('/[\x00-\x1F\x7F]/', $raw) === 1
      || mb_strlen($raw, 'UTF-8') > self::MAX_LOG_MESSAGE_LENGTH) {
      return $this->errorResponse(422, 'invalid_log_message', 'Field "log_message" must be valid UTF-8 up to 500 characters without control characters.');
    }
    $trimmed = trim($raw);
    return $trimmed !== '' ? $trimmed : $default;
  }

  /**
   * Returns the configured organisation group bundle machine name.
   */
  private function getOrgGroupType(): string {
    $configured = $this->configFactory->get('markaspot_group.settings')->get('org_group_type');
    return is_string($configured) && $configured !== '' ? $configured : 'org';
  }

  /**
   * Returns a uniform 422 response for an ineligible target organisation.
   */
  private function ineligibleOrgResponse(string $ruleUuid): JsonResponse {
    $message = 'Rule references an ineligible or unavailable target organisation.';
    return $this->errorResponse(422, 'ineligible_target_organisation', $message, [
      'errors' => [[
        'code' => 'ineligible_target_organisation',
        'message' => $message,
        'context' => ['rule_uuid' => $ruleUuid],
      ]],
    ]);
  }

  /**
   * Returns a 409 conflict response, attaching current_state only if allowed.
   */
  private function conflictResponse(
    int $rootId,
    AccountInterface $account,
    string $code = 'conflict',
    string $message = 'Area set changed concurrently. Reload the current state and try again.',
  ): JsonResponse {
    $extra = [];
    if ($this->accessPolicy->canAccessAdminForRoot($account, $rootId)) {
      try {
        $areaSet = $this->setManager->loadAreaSet($rootId, $account);
        $extra['current_state'] = [
          'active_revision_id' => $areaSet?->getActiveRevisionId(),
          'draft_revision_id' => $areaSet?->getDraftRevisionId(),
        ];
      }
      catch (AreaAccessDeniedException) {
        // Omit current_state when access is no longer granted.
      }
    }
    return $this->errorResponse(409, $code, $message, $extra);
  }

  /**
   * Returns a 403 response when the feature is disabled for the root tenant.
   */
  private function featureDisabledResponse(): JsonResponse {
    return $this->errorResponse(403, 'feature_disabled', 'Geographic routing areas are not enabled for this jurisdiction.');
  }

  /**
   * Returns a 415 response for an unsupported Content-Type header.
   */
  private function unsupportedMediaTypeResponse(string $expected): JsonResponse {
    return $this->errorResponse(415, 'unsupported_media_type', sprintf('Content-Type must be %s.', $expected));
  }

  /**
   * Returns a 429 response when a per-root operation lock is busy.
   */
  private function lockBusyResponse(): JsonResponse {
    return $this->errorResponse(
      429,
      'operation_in_progress',
      'Another operation is currently running for this jurisdiction. Please retry shortly.',
      [],
      ['Retry-After' => '2'],
    );
  }

  /**
   * Builds a plain JSON error response with the standard envelope.
   *
   * @param int $status
   *   HTTP status code.
   * @param string $code
   *   Stable machine-readable error code.
   * @param string $message
   *   Curated, non-leaking human-readable error message.
   * @param array<string, mixed> $extra
   *   Optional extra structured fields (e.g. errors, current_state).
   * @param array<string, string> $headers
   *   Optional HTTP headers (e.g. Retry-After).
   */
  private function errorResponse(int $status, string $code, string $message, array $extra = [], array $headers = []): JsonResponse {
    return new JsonResponse(['error' => $message, 'code' => $code] + $extra, $status, $headers);
  }

}
