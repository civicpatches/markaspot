<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Service;

use Drupal\Core\Session\AccountInterface;
use Drupal\markaspot_areas\Geometry\CrsTransformer;
use Drupal\markaspot_areas\Geometry\GeometryException;
use Drupal\markaspot_areas\Geometry\TopologyEngine;
use Drupal\markaspot_areas\Model\AreaResolutionContext;
use Drupal\markaspot_areas\Model\AreaResolutionResult;
use Drupal\markaspot_areas\Model\AreaRule;
use Drupal\markaspot_areas\Model\AreaSetDocument;

/**
 * Pure, deterministic geographic area routing resolver.
 *
 * Decision order:
 * 1. Scope & pre-populated organisation origin (authorized manual & facility
 *    assignments are preserved; unauthorized values fail closed as error).
 * 2. Active revision check (or explicitly authorized draft revision for
 *    simulation).
 * 3. Category applicability check (categories with no applicable area rules
 *    return not_applicable so existing category derivation runs untouched).
 * 4. Coordinate validation (missing coordinates for a spatially routed
 *    category return error rather than silently routing to map center).
 * 5. Category-specific area rules (rank ASC: 1 beats 2), then general area
 *    rules (rank ASC). Boundary ties at winning rank between distinct ORGs
 *    route deterministically to the explicit fallback ORG.
 * 6. Winner target re-validation (inactive/deleted winner falls back to
 *    explicit fallback ORG instead of silently descending to lower ranks).
 */
final class AreaResolver {

  /**
   * Constructs an AreaResolver.
   *
   * @param \Drupal\markaspot_areas\Service\AreaSetManager $setManager
   *   Area set manager (for authorized simulation revision reads).
   * @param \Drupal\markaspot_areas\Service\AreaRuntimeDocumentLoader $runtimeLoader
   *   Private runtime active-document loader for intake resolution.
   * @param \Drupal\markaspot_areas\Service\AreaTargetValidator $targetValidator
   *   Target validator (exact parity with group org filter).
   * @param \Drupal\markaspot_areas\Service\AreaAccessPolicy $accessPolicy
   *   Access policy (gates draft simulation access).
   * @param \Drupal\markaspot_areas\Geometry\CrsTransformer $crsTransformer
   *   WGS84 grid quantizer.
   * @param \Drupal\markaspot_areas\Geometry\TopologyEngine $topologyEngine
   *   Exact integer-grid point classifier.
   */
  public function __construct(
    private readonly AreaSetManager $setManager,
    private readonly AreaRuntimeDocumentLoader $runtimeLoader,
    private readonly AreaTargetValidator $targetValidator,
    private readonly AreaAccessPolicy $accessPolicy,
    private readonly CrsTransformer $crsTransformer,
    private readonly TopologyEngine $topologyEngine,
  ) {}

  /**
   * Evaluates geographic area assignment without side effects.
   *
   * @param \Drupal\markaspot_areas\Model\AreaResolutionContext $context
   *   Report intake or simulation context.
   * @param int|null $revisionId
   *   Optional specific revision ID for admin simulation (NULL = active).
   * @param \Drupal\Core\Session\AccountInterface|null $simulationAccount
   *   Required when $revisionId !== NULL; verified via AreaAccessPolicy.
   *
   * @return \Drupal\markaspot_areas\Model\AreaResolutionResult
   *   Typed, deterministic resolution result.
   */
  public function resolve(
    AreaResolutionContext $context,
    ?int $revisionId = NULL,
    ?AccountInterface $simulationAccount = NULL,
  ): AreaResolutionResult {
    // 1. Contradictory tenant scope fails closed immediately.
    if ($context->scopeConflict) {
      return new AreaResolutionResult(
        AreaResolutionResult::OUTCOME_ERROR,
        $context->rootJurisdictionId,
        NULL,
        $revisionId,
        [],
        NULL,
        'scope_conflict',
        'Submitted jurisdiction scope is contradictory.',
      );
    }

    // Preserve authorized manual organisation(s) and exclusive facilities.
    if ($context->orgOrigin === AreaResolutionContext::ORG_ORIGIN_MANUAL_AUTHORIZED
      || $context->orgOrigin === AreaResolutionContext::ORG_ORIGIN_FACILITY) {
      return new AreaResolutionResult(
        AreaResolutionResult::OUTCOME_NOT_APPLICABLE,
        $context->rootJurisdictionId,
        NULL,
        NULL,
        [],
        NULL,
        $context->orgOrigin === AreaResolutionContext::ORG_ORIGIN_FACILITY
          ? 'preserved_facility_org'
          : 'preserved_manual_org',
      );
    }

    if ($context->rootJurisdictionId === NULL || $context->rootJurisdictionId <= 0) {
      return new AreaResolutionResult(
        AreaResolutionResult::OUTCOME_NOT_APPLICABLE,
        NULL,
        NULL,
        NULL,
        [],
        NULL,
        'no_root_jurisdiction',
      );
    }

    $rootId = $context->rootJurisdictionId;
    $effectiveJurId = $context->effectiveJurisdictionId ?? $rootId;

    // 2. Load the pinned revision (simulation requires explicit authorization).
    // Tenants without an active area set remain completely untouched.
    if ($revisionId !== NULL) {
      if ($simulationAccount === NULL || !$this->accessPolicy->canView($simulationAccount, $rootId)) {
        return new AreaResolutionResult(
          AreaResolutionResult::OUTCOME_ERROR,
          $rootId,
          NULL,
          $revisionId,
          [],
          NULL,
          'simulation_access_denied',
          'Not authorized to simulate area set revisions for this root jurisdiction.',
        );
      }
      try {
        $document = $this->setManager->loadRevisionDocumentForSimulation($rootId, $revisionId, $simulationAccount);
      }
      catch (\Throwable $e) {
        return new AreaResolutionResult(
          AreaResolutionResult::OUTCOME_ERROR,
          $rootId,
          NULL,
          $revisionId,
          [],
          NULL,
          'revision_not_found',
          $e->getMessage(),
        );
      }
      $evaluatedRevisionId = $revisionId;
    }
    else {
      try {
        $active = $this->runtimeLoader->loadActiveDocument($rootId);
      }
      catch (\Throwable $e) {
        return new AreaResolutionResult(
          AreaResolutionResult::OUTCOME_ERROR,
          $rootId,
          NULL,
          NULL,
          [],
          NULL,
          'active_revision_corrupted',
          $e->getMessage(),
        );
      }
      if ($active === NULL) {
        return new AreaResolutionResult(
          AreaResolutionResult::OUTCOME_NOT_APPLICABLE,
          $rootId,
          NULL,
          NULL,
          [],
          NULL,
          'no_active_area_set',
        );
      }
      $evaluatedRevisionId = $active['revision_id'];
      $document = $active['document'];
    }

    // 2b. Unauthorized or cross-tenant pre-populated ORG MUST fail closed once
    // an active area set governs this tenant (never silently clear and
    // reroute).
    if ($context->orgOrigin === AreaResolutionContext::ORG_ORIGIN_UNAUTHORIZED) {
      return new AreaResolutionResult(
        AreaResolutionResult::OUTCOME_ERROR,
        $rootId,
        NULL,
        $evaluatedRevisionId,
        [],
        NULL,
        'unauthorized_organisation',
        'Pre-populated organisation is not authorized for this jurisdiction.',
      );
    }

    // 3. Collect applicable area rules (category-specific tier + general tier).
    $catAreaRules = [];
    $generalAreaRules = [];
    foreach ($document->rules as $rule) {
      if ($rule->effect !== AreaRule::EFFECT_ASSIGN_ORG || $rule->isFallback()) {
        continue;
      }
      if ($rule->isCategorySpecific()) {
        if ($rule->matchesCategory($context->categoryTid)) {
          $catAreaRules[] = $rule;
        }
      }
      else {
        $generalAreaRules[] = $rule;
      }
    }

    // If neither category-specific nor general area rules apply to this report,
    // leave routing entirely to existing markaspot_group category derivation.
    if ($catAreaRules === [] && $generalAreaRules === []) {
      return new AreaResolutionResult(
        AreaResolutionResult::OUTCOME_NOT_APPLICABLE,
        $rootId,
        NULL,
        $evaluatedRevisionId,
        [],
        NULL,
        'no_applicable_rules',
      );
    }

    // 4. Require real submitted coordinates when area routing applies.
    if (!$context->hasExplicitCoordinates || $context->lng === NULL || $context->lat === NULL) {
      return new AreaResolutionResult(
        AreaResolutionResult::OUTCOME_ERROR,
        $rootId,
        NULL,
        $evaluatedRevisionId,
        [],
        NULL,
        'missing_coordinates',
        'Explicit report coordinates are required for geographic area routing.',
      );
    }

    try {
      [$px, $py] = $this->crsTransformer->quantizeToGrid($context->lng, $context->lat);
    }
    catch (GeometryException $e) {
      return new AreaResolutionResult(
        AreaResolutionResult::OUTCOME_ERROR,
        $rootId,
        NULL,
        $evaluatedRevisionId,
        [],
        NULL,
        'invalid_coordinates',
        $e->getMessage(),
      );
    }

    // 5. Evaluate category-specific tier first, then general tier.
    $catEval = $this->evaluateTier($px, $py, $catAreaRules, $document);
    if ($catEval['status'] !== 'no_match') {
      return $this->finalizeTierEvaluation(
        $catEval,
        $document,
        $rootId,
        $effectiveJurId,
        $context->categoryTid,
        $evaluatedRevisionId,
      );
    }

    $generalEval = $this->evaluateTier($px, $py, $generalAreaRules, $document);
    if ($generalEval['status'] !== 'no_match') {
      return $this->finalizeTierEvaluation(
        $generalEval,
        $document,
        $rootId,
        $effectiveJurId,
        $context->categoryTid,
        $evaluatedRevisionId,
      );
    }

    // 6. No area polygon matched: apply explicit fallback ORG.
    return $this->resolveFallback(
      $document,
      $rootId,
      $effectiveJurId,
      $context->categoryTid,
      $evaluatedRevisionId,
      [],
      'no_area_match_fallback',
    );
  }

  /**
   * Evaluates one specificity tier (category-specific OR general) by rank ASC.
   *
   * @param int $px
   *   Quantized point longitude.
   * @param int $py
   *   Quantized point latitude.
   * @param \Drupal\markaspot_areas\Model\AreaRule[] $rules
   *   Candidate area rules in this tier.
   * @param \Drupal\markaspot_areas\Model\AreaSetDocument $document
   *   Evaluated document.
   *
   * @return array<string, mixed>
   *   Tier evaluation summary (status, winning_rule, matched_rule_uuids).
   */
  private function evaluateTier(int $px, int $py, array $rules, AreaSetDocument $document): array {
    if ($rules === []) {
      return ['status' => 'no_match', 'winning_rule' => NULL, 'matched_rule_uuids' => []];
    }

    // Group matched rules by rank (smaller rank = higher priority).
    $matchedByRank = [];
    foreach ($rules as $rule) {
      if ($rule->areaUuid === NULL) {
        continue;
      }
      $area = $document->getArea($rule->areaUuid);
      if ($area === NULL) {
        continue;
      }
      $cls = $this->topologyEngine->classifyPoint($px, $py, $area->geometry);
      if ($cls->matchesArea()) {
        $matchedByRank[$rule->rank][] = $rule;
      }
    }

    if ($matchedByRank === []) {
      return ['status' => 'no_match', 'winning_rule' => NULL, 'matched_rule_uuids' => []];
    }

    ksort($matchedByRank, SORT_NUMERIC);
    $bestRankRules = reset($matchedByRank);
    $matchedUuids = array_map(static fn(AreaRule $r): string => $r->uuid, $bestRankRules);
    sort($matchedUuids);

    // Distinct target ORGs at the same winning rank = deterministic tie.
    $distinctTargets = [];
    foreach ($bestRankRules as $rule) {
      $distinctTargets[$rule->targetOrgGid] = $rule;
    }

    if (count($distinctTargets) > 1) {
      return [
        'status' => 'tie',
        'winning_rule' => NULL,
        'matched_rule_uuids' => $matchedUuids,
      ];
    }

    // All matched rules at the winning rank agree on one target ORG.
    // Pick the lexicographically smallest rule UUID deterministically.
    usort($bestRankRules, static fn(AreaRule $a, AreaRule $b): int => strcmp($a->uuid, $b->uuid));
    return [
      'status' => 'winner',
      'winning_rule' => $bestRankRules[0],
      'matched_rule_uuids' => $matchedUuids,
    ];
  }

  /**
   * Finalizes a matched tier: verifies target ORG or routes to fallback.
   *
   * An inactive/deleted winning target NEVER silently descends to a lower rank;
   * it routes deterministically to the explicit fallback ORG.
   *
   * @param array{status: string, winning_rule: ?\Drupal\markaspot_areas\Model\AreaRule, matched_rule_uuids: string[]} $eval
   *   Output of evaluateTier().
   * @param \Drupal\markaspot_areas\Model\AreaSetDocument $document
   *   Document.
   * @param int $rootId
   *   Root jurisdiction ID.
   * @param int $effectiveJurId
   *   Effective jurisdiction ID.
   * @param int|null $categoryTid
   *   Report category TID.
   * @param int $evaluatedRevisionId
   *   Evaluated revision ID.
   *
   * @return \Drupal\markaspot_areas\Model\AreaResolutionResult
   *   Final result.
   */
  private function finalizeTierEvaluation(
    array $eval,
    AreaSetDocument $document,
    int $rootId,
    int $effectiveJurId,
    ?int $categoryTid,
    int $evaluatedRevisionId,
  ): AreaResolutionResult {
    if ($eval['status'] === 'tie') {
      return $this->resolveFallback(
        $document,
        $rootId,
        $effectiveJurId,
        $categoryTid,
        $evaluatedRevisionId,
        $eval['matched_rule_uuids'],
        'boundary_tie_fallback',
      );
    }

    $winningRule = $eval['winning_rule'];
    assert($winningRule instanceof AreaRule);

    $targetError = $this->targetValidator->validateTargetOrganisation($winningRule, $rootId, $effectiveJurId);
    if ($targetError === NULL) {
      return new AreaResolutionResult(
        AreaResolutionResult::OUTCOME_ASSIGNED,
        $rootId,
        $winningRule->targetOrgGid,
        $evaluatedRevisionId,
        $eval['matched_rule_uuids'],
        $winningRule->uuid,
        'area_match',
      );
    }

    // Winner became inactive/invalid after publish -> explicit fallback ORG.
    return $this->resolveFallback(
      $document,
      $rootId,
      $effectiveJurId,
      $categoryTid,
      $evaluatedRevisionId,
      $eval['matched_rule_uuids'],
      'target_inactive_fallback',
    );
  }

  /**
   * Resolves the explicit fallback ORG (category-specific first, then general).
   *
   * @param \Drupal\markaspot_areas\Model\AreaSetDocument $document
   *   Evaluated document.
   * @param int $rootId
   *   Root jurisdiction ID.
   * @param int $effectiveJurId
   *   Effective jurisdiction ID.
   * @param int|null $categoryTid
   *   Report category TID.
   * @param int $evaluatedRevisionId
   *   Evaluated revision ID.
   * @param string[] $matchedRuleUuids
   *   Matched area rule UUIDs leading to fallback.
   * @param string $reasonCode
   *   Reason code explaining why fallback triggered.
   *
   * @return \Drupal\markaspot_areas\Model\AreaResolutionResult
   *   Fallback result or OUTCOME_ERROR when no valid fallback ORG is available.
   */
  private function resolveFallback(
    AreaSetDocument $document,
    int $rootId,
    int $effectiveJurId,
    ?int $categoryTid,
    int $evaluatedRevisionId,
    array $matchedRuleUuids,
    string $reasonCode,
  ): AreaResolutionResult {
    $catFallbacks = [];
    $generalFallbacks = [];

    foreach ($document->rules as $rule) {
      if ($rule->effect !== AreaRule::EFFECT_ASSIGN_ORG || !$rule->isFallback()) {
        continue;
      }
      if ($rule->isCategorySpecific()) {
        if ($rule->matchesCategory($categoryTid)) {
          $catFallbacks[] = $rule;
        }
      }
      else {
        $generalFallbacks[] = $rule;
      }
    }

    foreach ([$catFallbacks, $generalFallbacks] as $candidates) {
      if ($candidates === []) {
        continue;
      }
      usort($candidates, static fn(AreaRule $a, AreaRule $b): int => ($a->rank <=> $b->rank) ?: strcmp($a->uuid, $b->uuid));
      foreach ($candidates as $fallbackRule) {
        if ($this->targetValidator->validateTargetOrganisation($fallbackRule, $rootId, $effectiveJurId) === NULL) {
          return new AreaResolutionResult(
            AreaResolutionResult::OUTCOME_FALLBACK,
            $rootId,
            $fallbackRule->targetOrgGid,
            $evaluatedRevisionId,
            $matchedRuleUuids,
            $fallbackRule->uuid,
            $reasonCode,
          );
        }
      }
    }

    return new AreaResolutionResult(
      AreaResolutionResult::OUTCOME_ERROR,
      $rootId,
      NULL,
      $evaluatedRevisionId,
      $matchedRuleUuids,
      NULL,
      'fallback_unavailable',
      'No valid fallback organisation is available for geographic area routing.',
    );
  }

}
