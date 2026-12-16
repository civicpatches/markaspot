<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Geometry;

/**
 * Defines precision grid and resource limits for server-side geometry checks.
 */
final class GeoLimits {

  /**
   * Fixed-point integer grid scale (7 decimal places in WGS84 degrees).
   *
   * Corresponds to roughly 11 mm north-south and 7 mm east-west in mid-Europe.
   */
  public const GRID_SCALE = 10000000;

  /**
   * Minimum and maximum grid coordinates for WGS84 longitude and latitude.
   */
  public const MIN_LNG_GRID = -1800000000;
  public const MAX_LNG_GRID = 1800000000;
  public const MIN_LAT_GRID = -900000000;
  public const MAX_LAT_GRID = 900000000;

  /**
   * Default maximum raw GeoJSON import payload size in bytes (2 MiB).
   */
  public const MAX_BYTES = 2097152;

  /**
   * Maximum JSON decoding depth to guard against deeply nested payloads.
   */
  public const MAX_JSON_DEPTH = 32;

  /**
   * Default maximum number of features in a single area set.
   */
  public const MAX_FEATURES = 100;

  /**
   * Default maximum number of component polygons in a single MultiPolygon.
   */
  public const MAX_POLYGONS_PER_FEATURE = 50;

  /**
   * Default maximum number of rings (1 exterior + holes) in a single polygon.
   */
  public const MAX_RINGS_PER_POLYGON = 20;

  /**
   * Default maximum coordinate pairs in a single feature.
   */
  public const MAX_POINTS_PER_FEATURE = 10000;

  /**
   * Default maximum total coordinate pairs across an entire area set.
   */
  public const MAX_TOTAL_POINTS = 50000;

  /**
   * Default maximum number of rules in an area set.
   */
  public const MAX_RULES = 500;

  /**
   * Hard segment-pair comparison budget per topology validation pass.
   */
  public const MAX_SEGMENT_COMPARISONS = 500000;

  /**
   * Constructs a GeoLimits instance.
   *
   * @param int $maxBytes
   *   Maximum raw payload bytes.
   * @param int $maxFeatures
   *   Maximum features per area set.
   * @param int $maxPolygonsPerFeature
   *   Maximum polygons per feature.
   * @param int $maxRingsPerPolygon
   *   Maximum rings per polygon.
   * @param int $maxPointsPerFeature
   *   Maximum points per feature.
   * @param int $maxTotalPoints
   *   Maximum total points per area set.
   * @param int $maxRules
   *   Maximum rules per area set.
   * @param int $maxSegmentComparisons
   *   Maximum segment-pair comparisons per validation pass.
   */
  public function __construct(
    public readonly int $maxBytes = self::MAX_BYTES,
    public readonly int $maxFeatures = self::MAX_FEATURES,
    public readonly int $maxPolygonsPerFeature = self::MAX_POLYGONS_PER_FEATURE,
    public readonly int $maxRingsPerPolygon = self::MAX_RINGS_PER_POLYGON,
    public readonly int $maxPointsPerFeature = self::MAX_POINTS_PER_FEATURE,
    public readonly int $maxTotalPoints = self::MAX_TOTAL_POINTS,
    public readonly int $maxRules = self::MAX_RULES,
    public readonly int $maxSegmentComparisons = self::MAX_SEGMENT_COMPARISONS,
  ) {}

}
