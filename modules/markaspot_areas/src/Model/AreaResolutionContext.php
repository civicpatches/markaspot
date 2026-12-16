<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Model;

/**
 * Pure input context for AreaResolver::resolve().
 *
 * Separates root tenant ownership, effective jurisdiction (per field strategy),
 * geographic sub-jurisdiction, explicit coordinate presence, and origin of any
 * pre-populated field_organisation values.
 */
final class AreaResolutionContext {

  /**
   * Pre-populated organisation origin constants.
   */
  public const ORG_ORIGIN_EMPTY = 'empty';
  public const ORG_ORIGIN_MANUAL_AUTHORIZED = 'manual_authorized';
  public const ORG_ORIGIN_FACILITY = 'facility';
  public const ORG_ORIGIN_UNAUTHORIZED = 'unauthorized';

  /**
   * Constructs an AreaResolutionContext.
   *
   * @param int|null $rootJurisdictionId
   *   Verified root jurisdiction group ID owning the area set.
   * @param int|null $effectiveJurisdictionId
   *   Effective jurisdiction ID according to jurisdiction_field_strategy.
   * @param int|null $geoSubJurisdictionId
   *   Deepest matched geographic sub-jurisdiction ID, or NULL if none.
   * @param bool $ambiguousSubJurisdictions
   *   TRUE when multiple sibling leaf sub-jurisdictions matched simultaneously.
   * @param int|null $categoryTid
   *   Submitted service_category term ID.
   * @param float|null $lng
   *   Submitted WGS84 longitude (NULL when absent).
   * @param float|null $lat
   *   Submitted WGS84 latitude (NULL when absent).
   * @param bool $hasExplicitCoordinates
   *   TRUE only when coordinates represent a real submitted location (not a
   *   synthesized map-center fallback or zeroed placeholder).
   * @param int[] $existingOrgGids
   *   Organisation group IDs already present on the incoming node.
   * @param string $orgOrigin
   *   Origin classification of $existingOrgGids (one of ORG_ORIGIN_*).
   * @param bool $scopeConflict
   *   TRUE when submitted jurisdiction/tenant scope is contradictory.
   */
  public function __construct(
    public readonly ?int $rootJurisdictionId,
    public readonly ?int $effectiveJurisdictionId,
    public readonly ?int $geoSubJurisdictionId,
    public readonly bool $ambiguousSubJurisdictions,
    public readonly ?int $categoryTid,
    public readonly ?float $lng,
    public readonly ?float $lat,
    public readonly bool $hasExplicitCoordinates,
    public readonly array $existingOrgGids = [],
    public readonly string $orgOrigin = self::ORG_ORIGIN_EMPTY,
    public readonly bool $scopeConflict = FALSE,
  ) {}

}
