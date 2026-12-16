<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Model;

/**
 * Typed, deterministic result returned by AreaResolver::resolve().
 */
final class AreaResolutionResult {

  /**
   * Resolution outcome constants.
   */
  public const OUTCOME_NOT_APPLICABLE = 'not_applicable';
  public const OUTCOME_ASSIGNED = 'assigned';
  public const OUTCOME_FALLBACK = 'fallback';
  public const OUTCOME_ERROR = 'error';

  /**
   * Constructs an AreaResolutionResult.
   *
   * @param string $outcome
   *   One of OUTCOME_NOT_APPLICABLE, OUTCOME_ASSIGNED, OUTCOME_FALLBACK,
   *   or OUTCOME_ERROR.
   * @param int|null $rootJurisdictionId
   *   Root jurisdiction ID evaluated.
   * @param int|null $orgGid
   *   Resolved organisation group ID (non-null for assigned and fallback).
   * @param int|null $areaSetRevisionId
   *   Evaluated markaspot_area_set revision ID.
   * @param string[] $matchedRuleUuids
   *   UUIDs of rules matched at the winning tier (sorted deterministically).
   * @param string|null $winningRuleUuid
   *   UUID of the single rule whose target was chosen, if any.
   * @param string $reasonCode
   *   Machine-readable explanation code.
   * @param string|null $errorMessage
   *   Optional human-readable error message when outcome === OUTCOME_ERROR.
   */
  public function __construct(
    public readonly string $outcome,
    public readonly ?int $rootJurisdictionId,
    public readonly ?int $orgGid,
    public readonly ?int $areaSetRevisionId,
    public readonly array $matchedRuleUuids,
    public readonly ?string $winningRuleUuid,
    public readonly string $reasonCode,
    public readonly ?string $errorMessage = NULL,
  ) {}

  /**
   * Whether the resolver produced a concrete organisation to assign.
   *
   * @return bool
   *   TRUE for assigned or fallback with a positive orgGid.
   */
  public function hasAssignedOrganisation(): bool {
    return ($this->outcome === self::OUTCOME_ASSIGNED || $this->outcome === self::OUTCOME_FALLBACK)
      && $this->orgGid !== NULL
      && $this->orgGid > 0;
  }

  /**
   * Whether the resolver encountered a blocking error condition.
   *
   * @return bool
   *   TRUE when outcome === OUTCOME_ERROR.
   */
  public function isError(): bool {
    return $this->outcome === self::OUTCOME_ERROR;
  }

}
