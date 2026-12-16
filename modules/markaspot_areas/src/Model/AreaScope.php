<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Model;

/**
 * Identifies the root jurisdiction owning an area set.
 */
final class AreaScope {

  /**
   * Constructs an AreaScope.
   *
   * @param int $rootJurisdictionId
   *   Positive group ID of the root jurisdiction.
   */
  public function __construct(
    public readonly int $rootJurisdictionId,
  ) {
    if ($rootJurisdictionId <= 0) {
      throw new \InvalidArgumentException('Root jurisdiction ID must be a positive integer.');
    }
  }

}
