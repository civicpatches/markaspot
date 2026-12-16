<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\group\Entity\GroupInterface;
use Drupal\markaspot_areas\Model\AreaResolutionResult;
use Drupal\markaspot_group\Service\JurisdictionHierarchyResolverInterface;
use Drupal\node\NodeInterface;

/**
 * Two-phase intake integration handler invoked from markaspot_group hooks.
 *
 * Phase 1 (presave): establishes strict applicability first so tenants without
 * an active area set remain completely untouched. When an active area
 * set governs a participating root, evaluates AreaResolver on the pinned active
 * revision before the first DB write, aborts with EntityStorageException on
 * error, and preserves authorized manual/facility ORGs across jurisdiction
 * derivation.
 *
 * Phase 2 (insert): re-verifies the pinned decision against final persisted
 * field_jurisdiction, supplies the target ORG to markaspot_group's single-save
 * pipeline, and records the immutable audit row only when final persisted
 * organisation state agrees with the decision.
 */
final class AreaIntakeHandler {

  /**
   * Constructs an AreaIntakeHandler.
   *
   * @param \Drupal\markaspot_areas\Service\AreaNodeContextBuilder $contextBuilder
   *   Node intake context builder.
   * @param \Drupal\markaspot_areas\Service\AreaSetManager $setManager
   *   Area set manager (for early applicability gating).
   * @param \Drupal\markaspot_areas\Service\AreaResolver $resolver
   *   Pure geographic area resolver.
   * @param \Drupal\markaspot_areas\Service\AreaDecisionRecorder $decisionRecorder
   *   Decision audit recorder.
   * @param \Drupal\markaspot_areas\Service\AreaTargetValidator $targetValidator
   *   Target and runtime ECA compatibility validator.
   * @param \Drupal\Core\Database\Connection $database
   *   Database connection for verifying persisted revision state.
   * @param \Drupal\Core\Session\AccountProxyInterface $currentUser
   *   Current user proxy.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   Entity type manager.
   * @param \Drupal\markaspot_group\Service\JurisdictionHierarchyResolverInterface $strictHierarchyResolver
   *   Strict closed-mode hierarchy resolver.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   Config factory.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $loggerFactory
   *   Logger channel factory.
   * @param object|null $splitRequestContext
   *   Optional SplitRequestContext service when markaspot_dashboard is enabled.
   */
  public function __construct(
    private readonly AreaNodeContextBuilder $contextBuilder,
    private readonly AreaSetManager $setManager,
    private readonly AreaResolver $resolver,
    private readonly AreaDecisionRecorder $decisionRecorder,
    private readonly AreaTargetValidator $targetValidator,
    private readonly Connection $database,
    private readonly AccountProxyInterface $currentUser,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly JurisdictionHierarchyResolverInterface $strictHierarchyResolver,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly LoggerChannelFactoryInterface $loggerFactory,
    private readonly ?object $splitRequestContext = NULL,
  ) {}

  /**
   * Phase 1: validates and pins geographic area resolution before first write.
   *
   * @param \Drupal\node\NodeInterface $node
   *   New service_request node in hook_node_presave().
   * @param int[] $rawOrgIdsBeforeFilter
   *   Organisation IDs present on $node before presave filtering ran.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   *   When area routing returns OUTCOME_ERROR (fail closed before DB write).
   */
  public function onNodePresave(NodeInterface $node, array $rawOrgIdsBeforeFilter): void {
    if (!$this->isEligibleIntakeNode($node)) {
      return;
    }

    // Early applicability gate: if no participating candidate root has an
    // active area set, skip boundary evaluation and all area-specific checks
    // so unrelated tenants retain unchanged legacy intake behavior.
    $candidateRoots = $this->contextBuilder->collectCandidateRoots($node);
    if (!$this->setManager->hasAnyActiveAreaSetForRoots($candidateRoots)) {
      return;
    }

    // Pre-verify a single unambiguous root AND genuine explicit coordinates
    // BEFORE running any sub-jurisdiction boundary query so neither
    // contradictory scope nor synthetic map-center defaults can establish
    // geographic child-jurisdiction scope or authorization in Phase 1 or 2.
    $submittedScope = $this->contextBuilder->resolveSubmittedSingleRoot($node);
    // If the report explicitly belongs to a single root WITHOUT an active area
    // set (e.g. via a multi-root shared category), exit immediately so inactive
    // tenants keep 100% untouched legacy presave, restoration, and boundary
    // behavior.
    if (!$submittedScope['conflict']
      && $submittedScope['root_id'] !== NULL
      && !$this->setManager->hasAnyActiveAreaSetForRoots([$submittedScope['root_id']])) {
      return;
    }

    $hasExplicitCoords = $this->contextBuilder->hasExplicitCoordinates($node);
    $subJurInfo = (!$submittedScope['conflict']
      && $submittedScope['root_id'] !== NULL
      && $hasExplicitCoords
      && function_exists('_markaspot_group_resolve_sub_jurisdictions'))
      ? _markaspot_group_resolve_sub_jurisdictions($node, $submittedScope['root_id'])
      : [
        'root_id' => $submittedScope['root_id'],
        'matched_ids' => [],
        'deepest_id' => FALSE,
        'ambiguous_leaves' => FALSE,
      ];

    $context = $this->contextBuilder->build(
      $node,
      $this->currentUser->getAccount(),
      $subJurInfo,
      $rawOrgIdsBeforeFilter,
    );

    if (!$context->scopeConflict
      && $context->rootJurisdictionId !== NULL
      && !$this->setManager->hasAnyActiveAreaSetForRoots([$context->rootJurisdictionId])) {
      return;
    }

    $decision = $this->resolver->resolve($context);
    if ($decision->isError()) {
      throw new EntityStorageException(
        $decision->errorMessage ?? sprintf('Geographic area routing failed (%s).', $decision->reasonCode)
      );
    }

    // Fail closed before the first DB write if a conflicting legacy ECA
    // organisation-sync workflow was enabled after publication so it can never
    // send synchronous emails or overwrite recipients during Phase 2.
    if ($decision->hasAssignedOrganisation() && $this->targetValidator->hasConflictingLegacyAssignmentEca()) {
      throw new EntityStorageException(
        'Conflicting legacy ECA organisation assignment workflow is enabled while geographic area routing is active.'
      );
    }

    // Preserve the COMPLETE validated manual or exclusive facility ORG set
    // whenever presave filtering removed all OR part of it before jurisdiction
    // derivation or sub-jurisdiction boundary assignment. Phase 2 insert still
    // verifies all recipients against the final derived field_jurisdiction.
    if (($decision->reasonCode === 'preserved_manual_org' || $decision->reasonCode === 'preserved_facility_org')
      && $rawOrgIdsBeforeFilter !== []
      && $node->hasField('field_organisation')) {
      $currentOrgIds = array_values(array_unique(array_filter(
        array_map('intval', array_column($node->get('field_organisation')->getValue(), 'target_id')),
        static fn(int $id): bool => $id > 0,
      )));
      $expectedOrgIds = array_values(array_unique(array_filter(
        array_map('intval', $rawOrgIdsBeforeFilter),
        static fn(int $id): bool => $id > 0,
      )));
      if ($currentOrgIds !== $expectedOrgIds) {
        $node->set(
          'field_organisation',
          array_map(static fn(int $id): array => ['target_id' => $id], $expectedOrgIds)
        );
      }
    }

    // Only suppress insert-time synthetic boundary assignment for an authorized
    // preserved manual assignment on an active-area root (where every retained
    // jurisdiction has already been verified against AreaAccessPolicy).
    // Unrouted categories and inactive tenants keep untouched base behavior.
    if (!$hasExplicitCoords
      && $decision->reasonCode === 'preserved_manual_org'
      && $context->rootJurisdictionId !== NULL
      && $this->setManager->hasAnyActiveAreaSetForRoots([$context->rootJurisdictionId])) {
      $node->_markaspot_areas_skip_synthetic_sub_jur = TRUE;
    }
    $node->_markaspot_areas_pending_decision = $decision;
  }

  /**
   * Phase 2: verifies the pinned decision against the final jurisdiction.
   *
   * @param \Drupal\node\NodeInterface $node
   *   Newly inserted service_request node in hook_node_insert().
   * @param mixed $pinnedDecision
   *   Decision pinned during Phase 1 presave.
   *
   * @return \Drupal\markaspot_areas\Model\AreaResolutionResult|null
   *   Verified decision result, or NULL if no area decision applies.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   *   If final jurisdiction or target organisation drifted after presave.
   */
  public function verifyPinnedDecisionOnInsert(NodeInterface $node, mixed $pinnedDecision): ?AreaResolutionResult {
    if (!$pinnedDecision instanceof AreaResolutionResult) {
      return NULL;
    }

    if (!$pinnedDecision->hasAssignedOrganisation() || $pinnedDecision->orgGid === NULL) {
      return $pinnedDecision;
    }

    $expectedRootId = $pinnedDecision->rootJurisdictionId;
    if ($expectedRootId === NULL) {
      throw new EntityStorageException('Pinned area decision is missing root jurisdiction.');
    }

    // Verify the final field_jurisdiction still belongs to the exact root
    // whose active area set produced the pinned decision.
    $finalJurId = NULL;
    if ($node->hasField('field_jurisdiction') && !$node->get('field_jurisdiction')->isEmpty()) {
      $finalJurId = (int) $node->get('field_jurisdiction')->target_id;
    }
    if ($finalJurId !== NULL) {
      $finalRootId = $this->strictHierarchyResolver->getRootJurisdictionId($finalJurId);
      if ($finalRootId !== $expectedRootId) {
        throw new EntityStorageException(sprintf(
          'Geographic area decision root (%d) disagrees with persisted jurisdiction root (%s).',
          $expectedRootId,
          $finalRootId === NULL ? 'none' : (string) $finalRootId,
        ));
      }
    }

    // Re-verify target ORG exists, is published, and matches jurisdiction.
    $orgGroup = $this->entityTypeManager->getStorage('group')->load($pinnedDecision->orgGid);
    $orgType = (string) ($this->configFactory->get('markaspot_group.settings')->get('org_group_type') ?: 'org');
    if (!$orgGroup instanceof GroupInterface
      || $orgGroup->bundle() !== $orgType
      || !$orgGroup->isPublished()
      || !$orgGroup->hasField('field_jurisdiction')
      || $orgGroup->get('field_jurisdiction')->isEmpty()) {
      throw new EntityStorageException(sprintf(
        'Geographic area target organisation %d is no longer available.',
        $pinnedDecision->orgGid,
      ));
    }

    $orgJurId = (int) $orgGroup->get('field_jurisdiction')->target_id;
    $effectiveJurId = $finalJurId ?? $expectedRootId;
    if ($orgJurId !== $effectiveJurId && $orgJurId !== $expectedRootId) {
      throw new EntityStorageException(sprintf(
        'Geographic area target organisation %d does not match jurisdiction %d.',
        $pinnedDecision->orgGid,
        $effectiveJurId,
      ));
    }

    return $pinnedDecision;
  }

  /**
   * Records the pinned decision idempotently against the final node revision.
   *
   * Verifies that an assigned/fallback winner actually matches the persisted
   * field_organisation before writing the audit record.
   *
   * @param \Drupal\node\NodeInterface $node
   *   Persisted service_request node after step 6 scope save.
   * @param \Drupal\markaspot_areas\Model\AreaResolutionResult $decision
   *   Final applied decision.
   * @param bool $areaApplied
   *   Whether markaspot_areas applied its winner to field_organisation.
   */
  public function recordDecisionOnInsert(NodeInterface $node, AreaResolutionResult $decision, bool $areaApplied): void {
    unset($node->_markaspot_areas_pending_decision);

    $nid = (int) $node->id();
    $vid = (int) $node->getRevisionId();
    if ($nid <= 0 || $vid <= 0) {
      return;
    }

    if ($decision->hasAssignedOrganisation()) {
      if (!$areaApplied) {
        return;
      }
      // Verify the actual persisted revision rows in storage rather than
      // trusting mutable in-memory field values; abort on divergence so a
      // committed area assignment can never exist without its mandatory audit.
      $persistedOrgIds = [];
      if ($this->database->schema()->tableExists('node__field_organisation')) {
        $persistedOrgIds = array_values(array_unique(array_filter(
          array_map('intval', $this->database->select('node__field_organisation', 'o')
            ->fields('o', ['field_organisation_target_id'])
            ->condition('o.entity_id', $nid)
            ->condition('o.revision_id', $vid)
            ->condition('o.deleted', 0)
            ->orderBy('o.delta', 'ASC')
            ->execute()
            ->fetchCol()),
          static fn(int $id): bool => $id > 0,
        )));
      }
      if ($persistedOrgIds !== [(int) $decision->orgGid]) {
        $this->loggerFactory->get('markaspot_areas')->warning(
          'Aborted area decision for node @nid rev @vid: persisted field_organisation [@actual] diverged from winning organisation @expected.',
          [
            '@nid' => $nid,
            '@vid' => $vid,
            '@actual' => implode(',', $persistedOrgIds),
            '@expected' => (int) $decision->orgGid,
          ]
        );
        throw new EntityStorageException(sprintf(
          'Persisted organisation state for service request %d revision %d diverged from geographic area decision (%d).',
          $nid,
          $vid,
          (int) $decision->orgGid,
        ));
      }
    }

    $this->decisionRecorder->recordDecision($nid, $vid, $decision);
  }

  /**
   * Checks whether $node represents a real new citizen/staff report intake.
   *
   * Excludes updates, migrations/config syncs, request-ID renumbering, and
   * dashboard report splits.
   */
  private function isEligibleIntakeNode(NodeInterface $node): bool {
    if (!$node->isNew() || $node->bundle() !== 'service_request') {
      return FALSE;
    }

    if ($node->isSyncing() || !empty($node->_markaspot_request_id_renumbering)) {
      return FALSE;
    }

    if ($this->splitRequestContext !== NULL
      && method_exists($this->splitRequestContext, 'isSavingChild')
      && $this->splitRequestContext->isSavingChild($node)) {
      return FALSE;
    }

    return TRUE;
  }

}
