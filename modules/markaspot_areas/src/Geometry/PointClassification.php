<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Geometry;

/**
 * Classifies a point relative to a normalized polygon or multi-polygon.
 */
enum PointClassification: string {

  case Outside = 'outside';
  case Inside = 'inside';
  case OuterBoundary = 'outer_boundary';
  case HoleBoundary = 'hole_boundary';

  /**
   * Whether this classification counts as matching the area.
   *
   * Exterior boundaries are included; holes and hole boundaries are excluded.
   *
   * @return bool
   *   TRUE when the point matches the area.
   */
  public function matchesArea(): bool {
    return $this === self::Inside || $this === self::OuterBoundary;
  }

}
