<?php

declare(strict_types=1);

namespace Drupal\markaspot_fastmap\Validation;

use Drupal\markaspot_nuxt\Service\BoundaryGeoJsonValidator;

/**
 * Validates reporting areas and builds a fallback radius when needed.
 */
final class WorkspaceBoundary {

  public const MAX_BYTES = 512 * 1024;

  /**
   * Default fallback radius (in km) when geocoding yields coordinates only.
   */
  public const FALLBACK_RADIUS_KM = 10.0;

  /**
   * Resolves a submitted boundary or falls back to a circle around lat/lng.
   *
   * An explicit boundary payload is always validated strictly: malformed,
   * non-area, or oversized geometries still fail with an exception instead of
   * silently falling back. Only when no boundary was supplied (NULL) and valid
   * non-zero coordinates are available does a fallback circle get generated.
   *
   * @param mixed $boundary
   *   Submitted GeoJSON Polygon/MultiPolygon geometry, or NULL.
   * @param float|null $lat
   *   Center latitude for fallback circle generation.
   * @param float|null $lng
   *   Center longitude for fallback circle generation.
   * @param float $fallbackRadiusKm
   *   Fallback circle radius in kilometers.
   *
   * @return array{geometry: array, used_fallback: bool}
   *   Validated geometry and whether the fallback circle was generated.
   */
  public static function resolve(
    mixed $boundary,
    ?float $lat = NULL,
    ?float $lng = NULL,
    float $fallbackRadiusKm = self::FALLBACK_RADIUS_KM,
  ): array {
    if ($boundary !== NULL) {
      return [
        'geometry' => self::validate($boundary),
        'used_fallback' => FALSE,
      ];
    }

    if (
      $lat === NULL
      || $lng === NULL
      || !is_finite($lat)
      || !is_finite($lng)
      || $lat < -90.0
      || $lat > 90.0
      || $lng < -180.0
      || $lng > 180.0
      || ($lat === 0.0 && $lng === 0.0)
    ) {
      throw new WorkspaceBoundaryException('Choose and confirm a reporting area or valid location before creating the workspace.');
    }

    if (!is_finite($fallbackRadiusKm) || $fallbackRadiusKm <= 0.0) {
      throw new WorkspaceBoundaryException('Fallback reporting radius must be a positive finite number.');
    }

    return [
      'geometry' => self::validate(self::generateCircle($lat, $lng, $fallbackRadiusKm)),
      'used_fallback' => TRUE,
    ];
  }

  /**
   * Generates a circular GeoJSON Polygon around a coordinate pair.
   *
   * @param float $lat
   *   Center latitude.
   * @param float $lng
   *   Center longitude.
   * @param float $radiusKm
   *   Radius in kilometers.
   * @param int $points
   *   Number of vertices (default 32).
   *
   * @return array
   *   GeoJSON Polygon geometry.
   */
  public static function generateCircle(
    float $lat,
    float $lng,
    float $radiusKm = self::FALLBACK_RADIUS_KM,
    int $points = 32,
  ): array {
    $coords = [];
    $latOffset = $radiusKm / 111.0;
    $cosLat = cos(deg2rad($lat));
    $lngOffset = (abs($lat) < 89.9 && $cosLat > 1e-6)
      ? $radiusKm / (111.0 * $cosLat)
      : $latOffset;

    for ($i = 0; $i < $points; $i++) {
      $angle = 2 * M_PI * $i / $points;
      $pointLng = max(-180.0, min(180.0, round($lng + $lngOffset * cos($angle), 6)));
      $pointLat = max(-90.0, min(90.0, round($lat + $latOffset * sin($angle), 6)));
      $coords[] = [$pointLng, $pointLat];
    }
    // Close the ring.
    $coords[] = $coords[0];

    return [
      'type' => 'Polygon',
      'coordinates' => [$coords],
    ];
  }

  /**
   * Validates an explicit GeoJSON Polygon or MultiPolygon reporting area.
   */
  public static function validate(mixed $boundary): array {
    if (!is_array($boundary) || !in_array($boundary['type'] ?? NULL, ['Polygon', 'MultiPolygon'], TRUE)) {
      throw new WorkspaceBoundaryException('Choose and confirm a reporting area before creating the workspace. A city centre alone is not an area.');
    }
    $geometry = array_intersect_key($boundary, ['type' => TRUE, 'coordinates' => TRUE]);
    $encoded = json_encode($geometry);
    if ($encoded === FALSE || strlen($encoded) > self::MAX_BYTES) {
      throw new WorkspaceBoundaryException('The reporting area is too large. Simplify it and confirm the area again.');
    }
    $result = BoundaryGeoJsonValidator::validate($geometry);
    if (!$result['valid'] || $result['normalized'] === NULL) {
      throw new WorkspaceBoundaryException($result['error'] ?? 'Choose and confirm a reporting area before creating the workspace.');
    }
    return $result['normalized']['features'][0]['geometry'];
  }

}
