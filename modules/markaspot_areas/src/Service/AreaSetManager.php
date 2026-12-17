<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\markaspot_areas\Entity\AreaSetInterface;
use Drupal\markaspot_areas\Exception\AreaConflictException;
use Drupal\markaspot_areas\Exception\AreaValidationException;
use Drupal\markaspot_areas\Geometry\GeoLimits;
use Drupal\markaspot_areas\Geometry\GeometryException;
use Drupal\markaspot_areas\Geometry\NormalizedGeometry;
use Drupal\markaspot_areas\Geometry\TopologyEngine;
use Drupal\markaspot_areas\Model\AreaDefinition;
use Drupal\markaspot_areas\Model\AreaRule;
use Drupal\markaspot_areas\Model\AreaScope;
use Drupal\markaspot_areas\Model\AreaSetDocument;
use Drupal\node\NodeInterface;

/**
 * Manages versioned AreaSet entities with atomic DB concurrency control.
 *
 * Guarantees:
 * - Exactly one markaspot_area_set entity per root jurisdiction.
 * - Strict separation between account-aware administrative reads (enforcing
 *   AreaAccessPolicy + accessCheck(TRUE)) and the private runtime active
 *   document loader.
 * - Immutable revision payloads with canonically oriented, bounded geometries.
 * - Atomic SQL compare-and-swap on BOTH active_revision_id and
 *   draft_revision_id inside a database transaction on every write.
 * - Transaction-safe caching: uncommitted writes are never cached, and
 *   invalidation fires via post-transaction callbacks on root commit/rollback.
 * - Corrupted or missing active revision pointers fail closed (never silently
 *   falling through to legacy category routing).
 */
final class AreaSetManager {

  /**
   * Hard cap on accumulated validation diagnostics per validation pass.
   */
  private const MAX_VALIDATION_ERRORS = 50;

  /**
   * Constructs an AreaSetManager.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Database\Connection $database
   *   Database connection.
   * @param \Drupal\markaspot_areas\Service\AreaRuntimeDocumentLoader $runtimeLoader
   *   Private runtime active-document loader (for cache invalidation).
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   Time service.
   * @param \Drupal\markaspot_areas\Service\AreaAccessPolicy $accessPolicy
   *   Access policy service.
   * @param \Drupal\markaspot_areas\Service\AreaTargetValidator $targetValidator
   *   Target and ECA validator.
   * @param \Drupal\markaspot_areas\Geometry\TopologyEngine $topologyEngine
   *   Topology engine for publish-time DE-9IM conflict verification.
   * @param \Drupal\Core\Session\AccountProxyInterface $currentUser
   *   Current user proxy.
   * @param \Drupal\Core\Session\AccountSwitcherInterface $accountSwitcher
   *   Account switcher for accessCheck(TRUE) administrative queries.
   * @param \Drupal\markaspot_areas\Geometry\GeoLimits|null $limits
   *   Optional limits.
   * @param \Drupal\markaspot_areas\Service\AreaDecisionRecorder|null $decisionRecorder
   *   Optional decision recorder for authoritative target ORG verification.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly AreaRuntimeDocumentLoader $runtimeLoader,
    private readonly TimeInterface $time,
    private readonly AreaAccessPolicy $accessPolicy,
    private readonly AreaTargetValidator $targetValidator,
    private readonly TopologyEngine $topologyEngine,
    private readonly AccountProxyInterface $currentUser,
    private readonly AccountSwitcherInterface $accountSwitcher,
    private readonly ?GeoLimits $limits = NULL,
    private readonly ?AreaDecisionRecorder $decisionRecorder = NULL,
  ) {}

  /**
   * Loads the AreaSet header row for a root jurisdiction (authorized).
   *
   * Uses accessCheck(TRUE) under the requesting account so administrative
   * entity reads always honor AreaSetAccessControlHandler and AreaAccessPolicy.
   *
   * @param int $rootJurisdictionId
   *   Root jurisdiction group ID.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Requesting account.
   *
   * @return \Drupal\markaspot_areas\Entity\AreaSetInterface|null
   *   AreaSet entity, or NULL if none exists yet.
   */
  public function loadAreaSet(int $rootJurisdictionId, AccountInterface $account): ?AreaSetInterface {
    $this->accessPolicy->assertCanAccessAdminForRoot($account, $rootJurisdictionId);

    $storage = $this->getStorage();
    $switched = (int) $account->id() !== (int) $this->currentUser->id();
    if ($switched) {
      $this->accountSwitcher->switchTo($account);
    }
    try {
      $ids = $storage->getQuery()
        ->accessCheck(TRUE)
        ->condition('root_jurisdiction_id', $rootJurisdictionId)
        ->range(0, 1)
        ->execute();
    }
    finally {
      if ($switched) {
        $this->accountSwitcher->switchBack();
      }
    }

    if ($ids === []) {
      return NULL;
    }

    $entity = $storage->loadUnchanged((int) reset($ids));
    return ($entity instanceof AreaSetInterface && $entity->access('view', $account, TRUE)->isAllowed())
      ? $entity
      : NULL;
  }

  /**
   * Checks rapidly whether any candidate root jurisdiction has an active set.
   *
   * Used by Phase 1 intake applicability gating so tenants without an active
   * area set incur zero extra boundary queries or validation behavior.
   *
   * @param int[] $rootJurisdictionIds
   *   Candidate root jurisdiction IDs.
   *
   * @return bool
   *   TRUE if at least one candidate root has active_revision_id IS NOT NULL.
   */
  public function hasAnyActiveAreaSetForRoots(array $rootJurisdictionIds): bool {
    $cleanIds = array_values(array_unique(array_filter(
      array_map('intval', $rootJurisdictionIds),
      static fn(int $id): bool => $id > 0,
    )));
    if ($cleanIds === []) {
      return FALSE;
    }

    $found = $this->database->select('markaspot_area_set', 's')
      ->fields('s', ['id'])
      ->condition('s.root_jurisdiction_id', $cleanIds, 'IN')
      ->isNotNull('s.active_revision_id')
      ->range(0, 1)
      ->execute()
      ?->fetchField();

    return $found !== FALSE && $found !== NULL;
  }

  /**
   * Fast existence check: does ANY root jurisdiction have an active area set?
   *
   * @return bool
   *   TRUE when at least one published active area set exists.
   */
  public function hasAnyActiveAreaSet(): bool {
    return $this->getActiveRootJurisdictionIds() !== [];
  }

  /**
   * Returns all root jurisdiction IDs that currently have an active area set.
   *
   * @return int[]
   *   Sorted unique positive root jurisdiction IDs.
   */
  public function getActiveRootJurisdictionIds(): array {
    $ids = $this->database->select('markaspot_area_set', 's')
      ->fields('s', ['root_jurisdiction_id'])
      ->isNotNull('s.active_revision_id')
      ->execute()
      ->fetchCol();

    $result = array_values(array_unique(array_filter(
      array_map('intval', $ids),
      static fn(int $id): bool => $id > 0,
    )));
    sort($result);
    return $result;
  }

  /**
   * Loads an immutable revision document for an authorized admin.
   *
   * @param int $rootJurisdictionId
   *   Owning root jurisdiction ID.
   * @param int $revisionId
   *   Revision ID to load.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Requesting account (must hold view, edit, or publish access on $rootId).
   *
   * @return \Drupal\markaspot_areas\Model\AreaSetDocument
   *   Deserialized document.
   */
  public function loadRevisionDocument(int $rootJurisdictionId, int $revisionId, AccountInterface $account): AreaSetDocument {
    $this->accessPolicy->assertCanAccessAdminForRoot($account, $rootJurisdictionId);
    return $this->loadRevisionDocumentInternal($rootJurisdictionId, $revisionId);
  }

  /**
   * Loads an immutable revision document for authorized simulation.
   *
   * Requires explicit PERM_VIEW on the verified root jurisdiction.
   *
   * @param int $rootJurisdictionId
   *   Owning root jurisdiction ID.
   * @param int $revisionId
   *   Revision ID to simulate.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Simulating account.
   *
   * @return \Drupal\markaspot_areas\Model\AreaSetDocument
   *   Deserialized document.
   */
  public function loadRevisionDocumentForSimulation(int $rootJurisdictionId, int $revisionId, AccountInterface $account): AreaSetDocument {
    $this->accessPolicy->assertCanView($account, $rootJurisdictionId);
    return $this->loadRevisionDocumentInternal($rootJurisdictionId, $revisionId);
  }

  /**
   * Lists revision metadata for a root jurisdiction (newest first).
   *
   * @param int $rootJurisdictionId
   *   Root jurisdiction ID.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Requesting account.
   *
   * @return array<int, array<string, mixed>>
   *   Ordered revision metadata records.
   */
  public function listRevisions(int $rootJurisdictionId, AccountInterface $account): array {
    $areaSet = $this->loadAreaSet($rootJurisdictionId, $account);
    if ($areaSet === NULL) {
      return [];
    }

    $activeRevId = $areaSet->getActiveRevisionId();
    $draftRevId = $areaSet->getDraftRevisionId();

    $rows = $this->database->select('markaspot_area_set_revision', 'r')
      ->fields('r', [
        'revision_id',
        'revision_state',
        'base_revision_id',
        'revision_user',
        'revision_created',
        'revision_log_message',
        'payload_hash',
      ])
      ->condition('r.id', (int) $areaSet->id())
      ->orderBy('r.revision_id', 'DESC')
      ->execute()
      ?->fetchAll(\PDO::FETCH_ASSOC) ?? [];

    return $this->formatRevisionRows($rows, $activeRevId, $draftRevId);
  }

  /**
   * Lists revision metadata for a root jurisdiction with SQL pagination.
   *
   * @param int $rootJurisdictionId
   *   Root jurisdiction ID.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Requesting account.
   * @param int $limit
   *   Maximum rows to return (clamped to 1..200).
   * @param int $offset
   *   Zero-based row offset (clamped to >= 0).
   *
   * @return array{total: int, items: array<int, array<string, mixed>>}
   *   Total revision count and requested page of metadata records.
   */
  public function listRevisionsPaginated(
    int $rootJurisdictionId,
    AccountInterface $account,
    int $limit = 50,
    int $offset = 0,
  ): array {
    $areaSet = $this->loadAreaSet($rootJurisdictionId, $account);
    if ($areaSet === NULL) {
      return ['total' => 0, 'items' => []];
    }

    $clampedLimit = max(1, min(200, $limit));
    $clampedOffset = max(0, $offset);
    $entityId = (int) $areaSet->id();

    $total = (int) ($this->database->select('markaspot_area_set_revision', 'r')
      ->condition('r.id', $entityId)
      ->countQuery()
      ->execute()
      ?->fetchField() ?? 0);

    if ($total === 0 || $clampedOffset >= $total) {
      return ['total' => $total, 'items' => []];
    }

    $rows = $this->database->select('markaspot_area_set_revision', 'r')
      ->fields('r', [
        'revision_id',
        'revision_state',
        'base_revision_id',
        'revision_user',
        'revision_created',
        'revision_log_message',
        'payload_hash',
      ])
      ->condition('r.id', $entityId)
      ->orderBy('r.revision_id', 'DESC')
      ->range($clampedOffset, $clampedLimit)
      ->execute()
      ?->fetchAll(\PDO::FETCH_ASSOC) ?? [];

    return [
      'total' => $total,
      'items' => $this->formatRevisionRows($rows, $areaSet->getActiveRevisionId(), $areaSet->getDraftRevisionId()),
    ];
  }

  /**
   * Resolves the verified historical target ORG UUID for a recorded decision.
   *
   * Derives the revision, winning rule, and assigned organisation GID strictly
   * from the persisted decision authorized via AreaDecisionRecorder (never from
   * caller-supplied selectors) without exposing any area set contents.
   *
   * @param \Drupal\node\NodeInterface $node
   *   Service request node (or loaded revision).
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Requesting account.
   *
   * @return string|null
   *   Verified historical target organisation UUID, or NULL when unavailable.
   */
  public function getVerifiedDecisionTargetOrgUuid(NodeInterface $node, AccountInterface $account): ?string {
    if ($this->decisionRecorder === NULL) {
      return NULL;
    }

    $decision = $this->decisionRecorder->loadDecisionForAccount($node, $account);
    if ($decision === NULL) {
      return NULL;
    }

    $rootId = (int) ($decision['root_jurisdiction_id'] ?? 0);
    $revisionId = $decision['area_set_revision_id'] ?? NULL;
    $winningRuleUuid = $decision['winning_rule_uuid'] ?? NULL;
    $assignedOrgGid = $decision['assigned_org_gid'] ?? NULL;

    if ($rootId <= 0
      || !is_int($revisionId) || $revisionId <= 0
      || !is_string($winningRuleUuid) || $winningRuleUuid === ''
      || !is_int($assignedOrgGid) || $assignedOrgGid <= 0) {
      return NULL;
    }

    try {
      $document = $this->loadRevisionDocumentInternal($rootId, $revisionId);
    }
    catch (\Throwable) {
      return NULL;
    }

    foreach ($document->rules as $rule) {
      if ($rule->uuid === $winningRuleUuid) {
        return ($rule->targetOrgGid === $assignedOrgGid && $rule->targetOrgUuid !== '')
          ? $rule->targetOrgUuid
          : NULL;
      }
    }

    return NULL;
  }

  /**
   * Returns the effective geometry and structural limits for this manager.
   *
   * @return \Drupal\markaspot_areas\Geometry\GeoLimits
   *   Configured or default limits.
   */
  public function getLimits(): GeoLimits {
    return $this->limits ?? new GeoLimits();
  }

  /**
   * Collects structural and serialized size limit violations on a document.
   *
   * Shared by saveDraft()/restore() and AreaImportService::validateImport() so
   * a valid import preview cannot fail persistence due to merged feature,
   * point, or payload size limits.
   *
   * @param \Drupal\markaspot_areas\Model\AreaSetDocument $document
   *   Candidate document to check.
   *
   * @return array<int, array{code: string, message: string, context?: array<string, mixed>}>
   *   List of structural limit errors (empty when within all limits).
   */
  public function collectStructuralLimitErrors(AreaSetDocument $document): array {
    $limits = $this->getLimits();
    $errors = [];

    if (count($document->areas) > $limits->maxFeatures) {
      $errors[] = [
        'code' => 'too_many_features',
        'message' => sprintf('Maximum of %d areas exceeded.', $limits->maxFeatures),
      ];
    }
    if (count($document->rules) > $limits->maxRules) {
      $errors[] = [
        'code' => 'too_many_rules',
        'message' => sprintf('Maximum of %d rules exceeded.', $limits->maxRules),
      ];
    }

    $totalPoints = 0;
    foreach ($document->areas as $area) {
      if (count($area->geometry->polygons) > $limits->maxPolygonsPerFeature && count($errors) < self::MAX_VALIDATION_ERRORS) {
        $errors[] = [
          'code' => 'too_many_polygons',
          'message' => sprintf('Maximum of %d polygons per feature exceeded.', $limits->maxPolygonsPerFeature),
          'context' => ['area_uuid' => $area->uuid],
        ];
      }
      foreach ($area->geometry->polygons as $poly) {
        if (count($poly) > $limits->maxRingsPerPolygon && count($errors) < self::MAX_VALIDATION_ERRORS) {
          $errors[] = [
            'code' => 'too_many_rings',
            'message' => sprintf('Maximum of %d rings per polygon exceeded.', $limits->maxRingsPerPolygon),
            'context' => ['area_uuid' => $area->uuid],
          ];
          break;
        }
      }
      if ($area->geometry->pointCount > $limits->maxPointsPerFeature && count($errors) < self::MAX_VALIDATION_ERRORS) {
        $errors[] = [
          'code' => 'too_many_points',
          'message' => sprintf('Maximum of %d points per feature exceeded.', $limits->maxPointsPerFeature),
          'context' => ['area_uuid' => $area->uuid],
        ];
      }
      $totalPoints += $area->geometry->pointCount;
    }

    if ($totalPoints > $limits->maxTotalPoints && count($errors) < self::MAX_VALIDATION_ERRORS) {
      $errors[] = [
        'code' => 'too_many_total_points',
        'message' => sprintf('Maximum of %d total points exceeded.', $limits->maxTotalPoints),
      ];
    }

    if ($errors === []) {
      $serializedBytes = strlen($document->toJson());
      if ($serializedBytes > $limits->maxBytes) {
        $errors[] = [
          'code' => 'payload_too_large',
          'message' => sprintf('Serialized area set size (%d bytes) exceeds maximum of %d bytes.', $serializedBytes, $limits->maxBytes),
        ];
      }
    }

    return $errors;
  }

  /**
   * Formats raw revision metadata rows into normalized arrays.
   *
   * @param array<int, array<string, mixed>> $rows
   *   Database rows from markaspot_area_set_revision.
   * @param int|null $activeRevId
   *   Current active revision ID.
   * @param int|null $draftRevId
   *   Current draft revision ID.
   *
   * @return array<int, array<string, mixed>>
   *   Formatted revision records.
   */
  private function formatRevisionRows(array $rows, ?int $activeRevId, ?int $draftRevId): array {
    $list = [];
    foreach ($rows as $row) {
      $revId = (int) $row['revision_id'];
      $list[] = [
        'revision_id' => $revId,
        'state' => (string) ($row['revision_state'] ?? AreaSetInterface::STATE_DRAFT),
        'base_revision_id' => $row['base_revision_id'] !== NULL ? (int) $row['base_revision_id'] : NULL,
        'uid' => (int) ($row['revision_user'] ?? 0),
        'created' => (int) ($row['revision_created'] ?? 0),
        'log' => (string) ($row['revision_log_message'] ?? ''),
        'payload_hash' => (string) ($row['payload_hash'] ?? ''),
        'is_active' => $activeRevId === $revId,
        'is_draft' => $draftRevId === $revId,
      ];
    }
    return $list;
  }

  /**
   * Saves a new immutable draft revision with atomic concurrency protection.
   *
   * Requires explicit PERM_EDIT on the verified root jurisdiction.
   *
   * @param \Drupal\markaspot_areas\Model\AreaScope $scope
   *   Root jurisdiction scope.
   * @param \Drupal\markaspot_areas\Model\AreaSetDocument $document
   *   Updated document to store as draft.
   * @param int|null $expectedDraftRevisionId
   *   Expected current draft revision ID (NULL if no draft exists).
   * @param int|null $expectedActiveRevisionId
   *   Expected current active revision ID (NULL if never published).
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Acting account (must have edit permission for $scope).
   * @param string $logMessage
   *   Optional revision log message.
   *
   * @return \Drupal\markaspot_areas\Entity\AreaSetInterface
   *   Reloaded AreaSet entity pointing to the new draft revision.
   */
  public function saveDraft(
    AreaScope $scope,
    AreaSetDocument $document,
    ?int $expectedDraftRevisionId,
    ?int $expectedActiveRevisionId,
    AccountInterface $account,
    string $logMessage = 'Saved draft.',
  ): AreaSetInterface {
    $this->accessPolicy->assertCanEdit($account, $scope->rootJurisdictionId);
    return $this->persistDraftInternal(
      $scope,
      $document,
      $expectedDraftRevisionId,
      $expectedActiveRevisionId,
      $account,
      $logMessage,
    );
  }

  /**
   * Validates all publish invariants on a document for an authorized admin.
   *
   * Canonically orients every area polygon before DE-9IM interior overlap
   * verification, memoizes geometry pair comparisons, enforces complete
   * per-feature limits, caps accumulated diagnostics, and aborts immediately
   * upon comparison budget exhaustion.
   *
   * @param \Drupal\markaspot_areas\Model\AreaScope $scope
   *   Owning root jurisdiction.
   * @param \Drupal\markaspot_areas\Model\AreaSetDocument $document
   *   Candidate document.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Acting account (must hold view, edit, or publish access on $scope).
   *
   * @return array<int, array{code: string, message: string, context?: array<string, mixed>}>
   *   List of blocking validation errors (empty when publishable).
   */
  public function validateForPublish(AreaScope $scope, AreaSetDocument $document, AccountInterface $account): array {
    $this->accessPolicy->assertCanAccessAdminForRoot($account, $scope->rootJurisdictionId);
    return $this->validateAndCanonicalizeForPublish($scope, $document)['errors'];
  }

  /**
   * Runs fast non-geometric readiness checks for an authorized admin.
   *
   * Checks legacy ECA conflicts, structural limits, target ORG/category
   * validity, and mandatory fallback ORGs without running the O(N^2) geometry
   * conflict sweep on ordinary page loads.
   *
   * @param \Drupal\markaspot_areas\Model\AreaScope $scope
   *   Owning root jurisdiction.
   * @param \Drupal\markaspot_areas\Model\AreaSetDocument $document
   *   Candidate document.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Acting account (must hold view, edit, or publish access on $scope).
   *
   * @return array<int, array{code: string, message: string, context?: array<string, mixed>}>
   *   List of non-geometric blocking errors.
   */
  public function validateQuickReadiness(AreaScope $scope, AreaSetDocument $document, AccountInterface $account): array {
    $this->accessPolicy->assertCanAccessAdminForRoot($account, $scope->rootJurisdictionId);
    return $this->validateAndCanonicalizeForPublish($scope, $document, FALSE)['errors'];
  }

  /**
   * Publishes a verified draft revision atomically for a root jurisdiction.
   *
   * Requires explicit PERM_PUBLISH on $scope. Re-validates and
   * canonicalizes geometry inside the transaction, executes atomic CAS
   * on both pointers, and defers cache invalidation to root transaction
   * completion (commit OR rollback).
   *
   * @param \Drupal\markaspot_areas\Model\AreaScope $scope
   *   Root jurisdiction scope.
   * @param int $expectedDraftRevisionId
   *   Draft revision ID to publish.
   * @param int|null $expectedActiveRevisionId
   *   Currently active revision ID (NULL on initial publish).
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Acting account (must have publish permission for $scope).
   * @param string $logMessage
   *   Optional publish log message.
   *
   * @return \Drupal\markaspot_areas\Entity\AreaSetInterface
   *   Reloaded AreaSet pointing to the newly active revision.
   */
  public function publish(
    AreaScope $scope,
    int $expectedDraftRevisionId,
    ?int $expectedActiveRevisionId,
    AccountInterface $account,
    string $logMessage = 'Published area set.',
  ): AreaSetInterface {
    $this->accessPolicy->assertCanPublish($account, $scope->rootJurisdictionId);

    $storage = $this->getStorage();
    $now = $this->time->getRequestTime();
    $entityId = NULL;
    $rootId = $scope->rootJurisdictionId;

    $transaction = $this->database->startTransaction();
    try {
      $areaSet = $this->loadAreaSetForWrite($rootId);
      if ($areaSet === NULL) {
        throw new AreaConflictException('No area set exists for this root jurisdiction.');
      }

      if ($areaSet->getDraftRevisionId() !== $expectedDraftRevisionId
        || $areaSet->getActiveRevisionId() !== $expectedActiveRevisionId) {
        throw new AreaConflictException('Area set changed concurrently; reload draft and active state before publishing.');
      }

      $draftRevision = $storage->loadRevision($expectedDraftRevisionId);
      if (!$draftRevision instanceof AreaSetInterface || $draftRevision->getRootJurisdictionId() !== $rootId) {
        throw new AreaConflictException('Draft revision does not belong to this root jurisdiction.');
      }

      $document = AreaSetDocument::fromJson($draftRevision->getPayloadJson());
      $validated = $this->validateAndCanonicalizeForPublish($scope, $document, TRUE);
      if ($validated['errors'] !== []) {
        throw new AreaValidationException(
          sprintf('Cannot publish area set: %d validation error(s) found.', count($validated['errors'])),
          $validated['errors'],
        );
      }

      $canonicalDoc = $validated['document'];
      $entityId = (int) $areaSet->id();
      $payloadJson = $canonicalDoc->toJson();
      $payloadHash = hash('sha256', $payloadJson);

      $publishedRevId = $this->insertImmutableRevision(
        $areaSet,
        AreaSetInterface::STATE_ACTIVE,
        $expectedActiveRevisionId,
        $payloadJson,
        $payloadHash,
        $account,
        $now,
        $logMessage,
      );

      $this->compareAndSwapPointers(
        $entityId,
        $expectedActiveRevisionId,
        $expectedDraftRevisionId,
        $publishedRevId,
        NULL,
        $publishedRevId,
        [
          'revision_state' => AreaSetInterface::STATE_ACTIVE,
          'base_revision_id' => $expectedActiveRevisionId,
          'payload_json' => $payloadJson,
          'payload_hash' => $payloadHash,
          'changed' => $now,
        ],
      );

      // Register post-transaction invalidation strictly on root commit or
      // rollback so nested transactions can never leave rolled-back state
      // cached in memory or persistent cache.
      $this->database->transactionManager()->addPostTransactionCallback(
        function (bool $success) use ($rootId, $entityId): void {
          $this->getStorage()->resetCache([$entityId]);
          $this->invalidateActiveCache($rootId);
        }
      );
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      $this->runtimeLoader->clearStaticCache($rootId);
      throw $e;
    }

    unset($transaction);
    $this->runtimeLoader->clearStaticCache($rootId);
    $storage->resetCache([$entityId]);

    $reloaded = $storage->load($entityId);
    assert($reloaded instanceof AreaSetInterface);
    return $reloaded;
  }

  /**
   * Restores a historical revision as a new editable draft (never activates).
   *
   * Requires explicit PERM_PUBLISH on $scope and persists through the internal
   * draft helper so publishers do not need PERM_EDIT just to restore.
   *
   * @param \Drupal\markaspot_areas\Model\AreaScope $scope
   *   Root jurisdiction scope.
   * @param int $historicalRevisionId
   *   Historical revision ID to copy geometries and rules from.
   * @param int|null $expectedActiveRevisionId
   *   Expected currently active revision ID.
   * @param int|null $expectedDraftRevisionId
   *   Expected currently editable draft revision ID (if any).
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Acting account (must have publish permission for $scope).
   *
   * @return \Drupal\markaspot_areas\Entity\AreaSetInterface
   *   Reloaded AreaSet entity pointing to the new restore draft.
   */
  public function restore(
    AreaScope $scope,
    int $historicalRevisionId,
    ?int $expectedActiveRevisionId,
    ?int $expectedDraftRevisionId,
    AccountInterface $account,
  ): AreaSetInterface {
    $this->accessPolicy->assertCanPublish($account, $scope->rootJurisdictionId);

    $document = $this->loadRevisionDocumentInternal($scope->rootJurisdictionId, $historicalRevisionId);
    return $this->persistDraftInternal(
      $scope,
      $document,
      $expectedDraftRevisionId,
      $expectedActiveRevisionId,
      $account,
      sprintf('Restored draft from revision %d.', $historicalRevisionId),
    );
  }

  /**
   * Clears in-request and persistent active document caches for a root tenant.
   *
   * @param int $rootJurisdictionId
   *   Root jurisdiction ID.
   */
  public function invalidateActiveCache(int $rootJurisdictionId): void {
    $this->runtimeLoader->invalidateRootCache($rootJurisdictionId);
  }

  /**
   * Internal draft persistence shared by saveDraft() and restore().
   *
   * Callers MUST enforce AreaAccessPolicy before invoking this helper.
   */
  private function persistDraftInternal(
    AreaScope $scope,
    AreaSetDocument $document,
    ?int $expectedDraftRevisionId,
    ?int $expectedActiveRevisionId,
    AccountInterface $account,
    string $logMessage,
  ): AreaSetInterface {
    $this->assertDocumentStructuralLimits($document);

    $payloadJson = $document->toJson();
    $payloadHash = hash('sha256', $payloadJson);
    $now = $this->time->getRequestTime();
    $storage = $this->getStorage();
    $rootId = $scope->rootJurisdictionId;

    $entityId = NULL;
    $transaction = $this->database->startTransaction();
    try {
      $existing = $this->loadAreaSetForWrite($rootId);

      if ($existing === NULL) {
        if ($expectedDraftRevisionId !== NULL || $expectedActiveRevisionId !== NULL) {
          throw new AreaConflictException('Expected existing area set revisions, but no area set exists yet.');
        }

        /** @var \Drupal\markaspot_areas\Entity\AreaSetInterface $entity */
        $entity = $storage->create([
          'root_jurisdiction_id' => $rootId,
          'label' => 'Area set for root jurisdiction ' . $rootId,
          'active_revision_id' => NULL,
          'draft_revision_id' => NULL,
          'revision_state' => AreaSetInterface::STATE_DRAFT,
          'base_revision_id' => NULL,
          'payload_json' => $payloadJson,
          'payload_hash' => $payloadHash,
        ]);
        $entity->setRevisionUserId((int) $account->id());
        $entity->setRevisionCreationTime($now);
        $entity->setRevisionLogMessage($logMessage);
        $entity->save();

        $entityId = (int) $entity->id();
        $newDraftRevId = (int) $entity->getRevisionId();

        $this->database->update('markaspot_area_set')
          ->fields(['draft_revision_id' => $newDraftRevId])
          ->condition('id', $entityId)
          ->execute();
      }
      else {
        $entityId = (int) $existing->id();
        $newDraftRevId = $this->insertImmutableRevision(
          $existing,
          AreaSetInterface::STATE_DRAFT,
          $expectedActiveRevisionId,
          $payloadJson,
          $payloadHash,
          $account,
          $now,
          $logMessage,
        );

        $defaultRevId = $expectedActiveRevisionId ?? $newDraftRevId;
        $defaultRevisionFields = $expectedActiveRevisionId === NULL
          ? [
            'revision_state' => AreaSetInterface::STATE_DRAFT,
            'base_revision_id' => NULL,
            'payload_json' => $payloadJson,
            'payload_hash' => $payloadHash,
            'changed' => $now,
          ]
          : NULL;
        $this->compareAndSwapPointers(
          $entityId,
          $expectedActiveRevisionId,
          $expectedDraftRevisionId,
          $expectedActiveRevisionId,
          $newDraftRevId,
          $defaultRevId,
          $defaultRevisionFields,
        );
      }
    }
    catch (IntegrityConstraintViolationException $e) {
      $transaction->rollBack();
      throw new AreaConflictException('Concurrent creation conflict for this root jurisdiction.', 0, $e);
    }
    catch (EntityStorageException $e) {
      $transaction->rollBack();
      if ($this->isUniqueConstraintException($e)) {
        throw new AreaConflictException('Concurrent creation conflict for this root jurisdiction.', 0, $e);
      }
      throw $e;
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }

    unset($transaction);
    $storage->resetCache([$entityId]);

    $reloaded = $storage->load($entityId);
    assert($reloaded instanceof AreaSetInterface);
    return $reloaded;
  }

  /**
   * Validates publish invariants and optionally runs canonical geometry checks.
   *
   * @param \Drupal\markaspot_areas\Model\AreaScope $scope
   *   Owning root jurisdiction.
   * @param \Drupal\markaspot_areas\Model\AreaSetDocument $document
   *   Candidate document.
   * @param bool $includeGeometryAndConflicts
   *   TRUE for full publish validation; FALSE for quick non-geometric checks.
   *
   * @return array{errors: array<int, array{code: string, message: string, context?: array<string, mixed>}>, document: \Drupal\markaspot_areas\Model\AreaSetDocument}
   *   Validation errors plus canonically oriented document.
   */
  private function validateAndCanonicalizeForPublish(
    AreaScope $scope,
    AreaSetDocument $document,
    bool $includeGeometryAndConflicts = TRUE,
  ): array {
    $errors = [];
    $limits = $this->limits ?? new GeoLimits();
    $addError = static function (array $error) use (&$errors): bool {
      if (count($errors) >= self::MAX_VALIDATION_ERRORS) {
        return FALSE;
      }
      $errors[] = $error;
      return TRUE;
    };

    if ($this->targetValidator->hasConflictingLegacyAssignmentEca()) {
      $addError([
        'code' => 'conflicting_legacy_eca',
        'message' => 'Cannot publish area rules while legacy ECA model "process_apply_group" is active.',
      ]);
    }

    if (count($document->areas) > $limits->maxFeatures) {
      $addError([
        'code' => 'too_many_features',
        'message' => sprintf('Area set contains %d areas; maximum is %d.', count($document->areas), $limits->maxFeatures),
      ]);
    }

    if (count($document->rules) > $limits->maxRules) {
      $addError([
        'code' => 'too_many_rules',
        'message' => sprintf('Area set contains %d rules; maximum is %d.', count($document->rules), $limits->maxRules),
      ]);
    }

    $totalPoints = 0;
    $seenAreaUuids = [];
    $comparisons = 0;
    $budgetExhausted = FALSE;
    $canonicalAreas = [];
    $canonicalGeometries = [];

    foreach ($document->areas as $area) {
      if (isset($seenAreaUuids[$area->uuid])) {
        $addError([
          'code' => 'duplicate_area_uuid',
          'message' => sprintf('Duplicate area UUID "%s".', $area->uuid),
        ]);
      }
      $seenAreaUuids[$area->uuid] = TRUE;
      $totalPoints += $area->geometry->pointCount;

      if (count($area->geometry->polygons) > $limits->maxPolygonsPerFeature) {
        $addError([
          'code' => 'too_many_polygons',
          'message' => sprintf('Area "%s" exceeds maximum of %d polygons.', $area->label, $limits->maxPolygonsPerFeature),
          'context' => ['area_uuid' => $area->uuid],
        ]);
      }
      foreach ($area->geometry->polygons as $poly) {
        if (count($poly) > $limits->maxRingsPerPolygon) {
          $addError([
            'code' => 'too_many_rings',
            'message' => sprintf('Area "%s" exceeds maximum of %d rings per polygon.', $area->label, $limits->maxRingsPerPolygon),
            'context' => ['area_uuid' => $area->uuid],
          ]);
          break;
        }
      }
      if ($area->geometry->pointCount > $limits->maxPointsPerFeature) {
        $addError([
          'code' => 'too_many_feature_points',
          'message' => sprintf('Area "%s" exceeds maximum of %d vertices.', $area->label, $limits->maxPointsPerFeature),
          'context' => ['area_uuid' => $area->uuid],
        ]);
      }

      if ($includeGeometryAndConflicts && !$budgetExhausted) {
        try {
          $orientedPolygons = $this->topologyEngine->validateAndOrientPolygons($area->geometry->polygons, $comparisons);
          $canonicalGeom = new NormalizedGeometry($area->geometry->type, $orientedPolygons);
          $canonicalGeometries[$area->uuid] = $canonicalGeom;
          $canonicalAreas[] = new AreaDefinition(
            $area->uuid,
            $area->label,
            $canonicalGeom,
            $area->sourceKey,
          );
        }
        catch (GeometryException $e) {
          if ($e->getErrorCode() === 'comparison_budget_exceeded') {
            $budgetExhausted = TRUE;
            $addError([
              'code' => 'comparison_budget_exceeded',
              'message' => $e->getMessage(),
              'context' => ['area_uuid' => $area->uuid],
            ]);
          }
          else {
            $addError([
              'code' => 'invalid_area_geometry',
              'message' => sprintf('Area "%s" has invalid geometry: %s', $area->label, $e->getMessage()),
              'context' => ['area_uuid' => $area->uuid],
            ]);
          }
          $canonicalAreas[] = $area;
        }
        catch (\Throwable $e) {
          $addError([
            'code' => 'invalid_area_geometry',
            'message' => sprintf('Area "%s" has invalid geometry: %s', $area->label, $e->getMessage()),
            'context' => ['area_uuid' => $area->uuid],
          ]);
          $canonicalAreas[] = $area;
        }
      }
      else {
        $canonicalAreas[] = $area;
      }
    }

    if ($totalPoints > $limits->maxTotalPoints) {
      $addError([
        'code' => 'too_many_total_points',
        'message' => sprintf('Area set has %d points; maximum is %d.', $totalPoints, $limits->maxTotalPoints),
      ]);
    }

    $seenRuleUuids = [];
    $areaRules = [];
    $validFallbackCategories = [];
    $hasValidGeneralFallback = FALSE;
    $routedCategories = [];
    $hasGeneralAreaRule = FALSE;

    foreach ($document->rules as $rule) {
      if (isset($seenRuleUuids[$rule->uuid])) {
        $addError([
          'code' => 'duplicate_rule_uuid',
          'message' => sprintf('Duplicate rule UUID "%s".', $rule->uuid),
        ]);
      }
      $seenRuleUuids[$rule->uuid] = TRUE;

      if ($rule->effect !== AreaRule::EFFECT_ASSIGN_ORG) {
        $addError([
          'code' => 'unsupported_rule_effect',
          'message' => sprintf('Rule "%s" uses unsupported effect "%s".', $rule->uuid, $rule->effect),
          'context' => ['rule_uuid' => $rule->uuid],
        ]);
        continue;
      }

      if ($rule->rank < 1) {
        $addError([
          'code' => 'invalid_rule_rank',
          'message' => sprintf('Rule "%s" rank must be >= 1.', $rule->uuid),
          'context' => ['rule_uuid' => $rule->uuid],
        ]);
      }

      if ($rule->areaUuid !== NULL && $document->getArea($rule->areaUuid) === NULL) {
        $addError([
          'code' => 'missing_rule_area',
          'message' => sprintf('Rule "%s" references unknown area UUID "%s".', $rule->uuid, $rule->areaUuid),
          'context' => ['rule_uuid' => $rule->uuid],
        ]);
      }

      $orgError = $this->targetValidator->validateTargetOrganisation($rule, $scope->rootJurisdictionId, NULL);
      if ($orgError !== NULL) {
        $addError([
          'code' => $orgError,
          'message' => sprintf('Rule "%s" references invalid target organisation (%s).', $rule->uuid, $orgError),
          'context' => ['rule_uuid' => $rule->uuid],
        ]);
      }

      $catErrors = $this->targetValidator->validateCategoryTerms($rule->categoryTids, $scope->rootJurisdictionId);
      foreach ($catErrors as $tid => $catCode) {
        $addError([
          'code' => $catCode,
          'message' => sprintf('Rule "%s" references invalid category term %d (%s).', $rule->uuid, $tid, $catCode),
          'context' => ['rule_uuid' => $rule->uuid, 'tid' => $tid],
        ]);
      }

      if ($rule->isFallback()) {
        if ($orgError === NULL && $catErrors === []) {
          if ($rule->isCategorySpecific()) {
            foreach ($rule->categoryTids as $tid) {
              $validFallbackCategories[$tid][$rule->uuid] = $rule->targetOrgGid;
            }
          }
          else {
            $hasValidGeneralFallback = TRUE;
          }
        }
      }
      else {
        $areaRules[] = $rule;
        if ($rule->isCategorySpecific()) {
          foreach ($rule->categoryTids as $tid) {
            $routedCategories[$tid] = TRUE;
          }
        }
        else {
          $hasGeneralAreaRule = TRUE;
        }
      }
    }

    // Check ambiguous fallback definitions.
    $generalFallbackOrgs = [];
    foreach ($document->rules as $rule) {
      if ($rule->isFallback() && !$rule->isCategorySpecific()) {
        $generalFallbackOrgs[$rule->targetOrgGid] = TRUE;
      }
    }
    if (count($generalFallbackOrgs) > 1) {
      $addError([
        'code' => 'conflicting_fallback_rules',
        'message' => 'Multiple general fallback rules point to different organisations.',
      ]);
    }
    foreach ($validFallbackCategories as $tid => $orgMap) {
      if (count(array_unique($orgMap)) > 1) {
        $addError([
          'code' => 'conflicting_fallback_rules',
          'message' => sprintf('Multiple fallback rules for category %d point to different organisations.', $tid),
          'context' => ['tid' => $tid],
        ]);
      }
    }

    // Enforce mandatory valid fallback ORG for every routed category.
    if ($hasGeneralAreaRule && !$hasValidGeneralFallback) {
      $addError([
        'code' => 'missing_fallback_org',
        'message' => 'General area rules require an explicit valid general fallback organisation.',
      ]);
    }
    foreach (array_keys($routedCategories) as $tid) {
      if (!isset($validFallbackCategories[$tid]) && !$hasValidGeneralFallback) {
        $addError([
          'code' => 'missing_fallback_org',
          'message' => sprintf('Category %d is routed by area rules and requires an explicit valid fallback organisation.', $tid),
          'context' => ['tid' => $tid],
        ]);
      }
    }

    // DE-9IM T******** interior conflict verification on canonical geometries
    // with memoized pair results and immediate abort on budget exhaustion.
    if ($includeGeometryAndConflicts && !$budgetExhausted && count($errors) < self::MAX_VALIDATION_ERRORS) {
      $pairOverlapCache = [];
      $ruleCount = count($areaRules);
      for ($i = 0; $i < $ruleCount && !$budgetExhausted && count($errors) < self::MAX_VALIDATION_ERRORS; $i++) {
        $ruleA = $areaRules[$i];
        $uuidA = $ruleA->areaUuid;
        if ($uuidA === NULL || !isset($canonicalGeometries[$uuidA])) {
          continue;
        }
        $areaA = $document->getArea($uuidA);
        if ($areaA === NULL) {
          continue;
        }

        for ($j = $i + 1; $j < $ruleCount && !$budgetExhausted && count($errors) < self::MAX_VALIDATION_ERRORS; $j++) {
          $ruleB = $areaRules[$j];
          if ($ruleA->effect !== $ruleB->effect || $ruleA->rank !== $ruleB->rank) {
            continue;
          }
          if ($ruleA->targetOrgGid === $ruleB->targetOrgGid) {
            continue;
          }
          if ($ruleA->isCategorySpecific() !== $ruleB->isCategorySpecific()) {
            continue;
          }
          if ($ruleA->isCategorySpecific() && array_intersect($ruleA->categoryTids, $ruleB->categoryTids) === []) {
            continue;
          }

          $uuidB = $ruleB->areaUuid;
          if ($uuidB === NULL || !isset($canonicalGeometries[$uuidB])) {
            continue;
          }
          $areaB = $document->getArea($uuidB);
          if ($areaB === NULL) {
            continue;
          }

          $pairKey = json_encode(
            strcmp($uuidA, $uuidB) <= 0 ? [$uuidA, $uuidB] : [$uuidB, $uuidA],
            JSON_THROW_ON_ERROR,
          );
          if (!array_key_exists($pairKey, $pairOverlapCache)) {
            try {
              $pairOverlapCache[$pairKey] = $uuidA === $uuidB
                ? TRUE
                : $this->topologyEngine->hasOverlappingInteriors(
                  $canonicalGeometries[$uuidA],
                  $canonicalGeometries[$uuidB],
                  $comparisons,
                );
            }
            catch (GeometryException $e) {
              if ($e->getErrorCode() === 'comparison_budget_exceeded') {
                $budgetExhausted = TRUE;
                $addError([
                  'code' => 'comparison_budget_exceeded',
                  'message' => $e->getMessage(),
                ]);
                break 2;
              }
              $addError([
                'code' => 'conflict_check_failed',
                'message' => $e->getMessage(),
              ]);
              continue;
            }
          }

          if ($pairOverlapCache[$pairKey]) {
            $addError([
              'code' => 'rule_interior_conflict',
              'message' => sprintf(
                'Areas "%s" and "%s" have overlapping interiors at the same rank (%d) with different target organisations.',
                $areaA->label,
                $areaB->label,
                $ruleA->rank,
              ),
              'context' => [
                'rule_a_uuid' => $ruleA->uuid,
                'rule_b_uuid' => $ruleB->uuid,
                'area_a_uuid' => $areaA->uuid,
                'area_b_uuid' => $areaB->uuid,
                'rank' => $ruleA->rank,
              ],
            ]);
          }
        }
      }
    }

    return [
      'errors' => $errors,
      'document' => new AreaSetDocument($canonicalAreas, $document->rules),
    ];
  }

  /**
   * Internal revision loader used strictly after caller authorization.
   */
  private function loadRevisionDocumentInternal(int $rootJurisdictionId, int $revisionId): AreaSetDocument {
    $revision = $this->getStorage()->loadRevision($revisionId);
    if (!$revision instanceof AreaSetInterface || $revision->getRootJurisdictionId() !== $rootJurisdictionId) {
      throw new \InvalidArgumentException(sprintf(
        'Area set revision %d was not found for root jurisdiction %d.',
        $revisionId,
        $rootJurisdictionId,
      ));
    }

    return AreaSetDocument::fromJson($revision->getPayloadJson());
  }

  /**
   * Inserts a new immutable revision row without modifying base table pointers.
   */
  private function insertImmutableRevision(
    AreaSetInterface $areaSet,
    string $state,
    ?int $baseRevisionId,
    string $payloadJson,
    string $payloadHash,
    AccountInterface $account,
    int $timestamp,
    string $logMessage,
  ): int {
    /** @var \Drupal\markaspot_areas\Entity\AreaSetInterface $rev */
    $rev = $this->getStorage()->loadUnchanged((int) $areaSet->id());
    $rev->setNewRevision(TRUE);
    $rev->isDefaultRevision(FALSE);
    $rev->set('revision_state', $state);
    $rev->set('base_revision_id', $baseRevisionId);
    $rev->set('payload_json', $payloadJson);
    $rev->set('payload_hash', $payloadHash);
    $rev->set('changed', $timestamp);
    $rev->setRevisionUserId((int) $account->id());
    $rev->setRevisionCreationTime($timestamp);
    $rev->setRevisionLogMessage($logMessage);
    $rev->save();

    return (int) $rev->getRevisionId();
  }

  /**
   * Executes an atomic SQL compare-and-swap on the base table pointers.
   *
   * Preserves historical revision_default flags on prior revisions.
   *
   * @param int $entityId
   *   AreaSet entity ID.
   * @param int|null $expectedActive
   *   Expected active_revision_id.
   * @param int|null $expectedDraft
   *   Expected draft_revision_id.
   * @param int|null $newActive
   *   New active_revision_id.
   * @param int|null $newDraft
   *   New draft_revision_id.
   * @param int $newDefaultRev
   *   New base-table revision_id.
   * @param array<string, mixed>|null $newDefaultRevisionFields
   *   Optional base-table fields to synchronize when the default revision
   *   advances (NULL keeps the current active default revision fields).
   */
  private function compareAndSwapPointers(
    int $entityId,
    ?int $expectedActive,
    ?int $expectedDraft,
    ?int $newActive,
    ?int $newDraft,
    int $newDefaultRev,
    ?array $newDefaultRevisionFields = NULL,
  ): void {
    $fields = [
      'active_revision_id' => $newActive,
      'draft_revision_id' => $newDraft,
      'revision_id' => $newDefaultRev,
    ];
    if ($newDefaultRevisionFields !== NULL) {
      $fields += $newDefaultRevisionFields;
    }

    $update = $this->database->update('markaspot_area_set')
      ->fields($fields)
      ->condition('id', $entityId);

    if ($expectedActive === NULL) {
      $update->isNull('active_revision_id');
    }
    else {
      $update->condition('active_revision_id', $expectedActive);
    }

    if ($expectedDraft === NULL) {
      $update->isNull('draft_revision_id');
    }
    else {
      $update->condition('draft_revision_id', $expectedDraft);
    }

    $affected = $update->execute();
    if ($affected !== 1) {
      throw new AreaConflictException('Concurrent modification detected while updating area set pointers.');
    }

    // Mark the newly promoted default revision without erasing historical
    // wasDefaultRevision() metadata on prior revisions.
    if ($newDefaultRevisionFields !== NULL) {
      $this->database->update('markaspot_area_set_revision')
        ->fields(['revision_default' => 1])
        ->condition('id', $entityId)
        ->condition('revision_id', $newDefaultRev)
        ->execute();
    }
  }

  /**
   * Enforces all structural limits prior to draft persistence.
   */
  private function assertDocumentStructuralLimits(AreaSetDocument $document): void {
    $errors = $this->collectStructuralLimitErrors($document);
    if ($errors !== []) {
      throw new AreaValidationException($errors[0]['message'], [$errors[0]]);
    }
  }

  /**
   * Checks whether an EntityStorageException wraps a DB unique-key conflict.
   */
  private function isUniqueConstraintException(EntityStorageException $e): bool {
    $current = $e->getPrevious();
    while ($current !== NULL) {
      if ($current instanceof IntegrityConstraintViolationException) {
        return TRUE;
      }
      if ($current instanceof \PDOException && (string) $current->getCode() === '23000') {
        return TRUE;
      }
      $current = $current->getPrevious();
    }
    return FALSE;
  }

  /**
   * Loads the AreaSet entity row inside a write transaction via base SQL ID.
   *
   * Callers MUST verify AreaAccessPolicy before invoking any write operation.
   */
  private function loadAreaSetForWrite(int $rootJurisdictionId): ?AreaSetInterface {
    $id = $this->database->select('markaspot_area_set', 's')
      ->fields('s', ['id'])
      ->condition('s.root_jurisdiction_id', $rootJurisdictionId)
      ->range(0, 1)
      ->execute()
      ?->fetchField();

    if ($id === FALSE || $id === NULL) {
      return NULL;
    }

    $entity = $this->getStorage()->loadUnchanged((int) $id);
    return $entity instanceof AreaSetInterface ? $entity : NULL;
  }

  /**
   * Returns the revisionable entity storage for markaspot_area_set.
   */
  private function getStorage(): RevisionableStorageInterface {
    $storage = $this->entityTypeManager->getStorage('markaspot_area_set');
    assert($storage instanceof RevisionableStorageInterface);
    return $storage;
  }

}
