<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Geometry;

/**
 * Immutable normalized geometry on the 7-decimal WGS84 integer grid.
 *
 * All component polygons have canonical winding:
 * - Exterior ring (index 0): counter-clockwise (positive signed area).
 * - Hole rings (index >= 1): clockwise (negative signed area).
 *
 * Coordinates are stored as integer pairs [lng * 1e7, lat * 1e7].
 */
final class NormalizedGeometry {

  /**
   * Original GeoJSON geometry type ('Polygon' or 'MultiPolygon').
   *
   * @var string
   */
  public readonly string $type;

  /**
   * Normalized polygon list: polygon -> ring -> vertex -> [x, y].
   *
   * @var array<int, array<int, array<int, array{0: int, 1: int}>>>
   */
  public readonly array $polygons;

  /**
   * Overall bounding box [minX, minY, maxX, maxY] on the integer grid.
   *
   * @var array{0: int, 1: int, 2: int, 3: int}
   */
  public readonly array $bbox;

  /**
   * Per-polygon bounding boxes [minX, minY, maxX, maxY].
   *
   * @var array<int, array{0: int, 1: int, 2: int, 3: int}>
   */
  public readonly array $polygonBboxes;

  /**
   * Per-ring bounding boxes indexed by [polygonIndex][ringIndex].
   *
   * @var array<int, array<int, array{0: int, 1: int, 2: int, 3: int}>>
   */
  public readonly array $ringBboxes;

  /**
   * Total vertex count across all rings (including closing vertex per ring).
   *
   * @var int
   */
  public readonly int $pointCount;

  /**
   * Deterministic SHA-256 hash over canonical grid coordinates and type.
   *
   * @var string
   */
  public readonly string $hash;

  /**
   * Constructs a NormalizedGeometry.
   *
   * @param string $type
   *   Either 'Polygon' or 'MultiPolygon'.
   * @param array<int, array<int, array<int, array{0: int, 1: int}>>> $polygons
   *   Canonical integer-grid polygons.
   */
  public function __construct(string $type, array $polygons) {
    if ($type !== 'Polygon' && $type !== 'MultiPolygon') {
      throw new GeometryException('unsupported_geometry_type', sprintf('Unsupported normalized geometry type "%s".', $type));
    }
    if ($polygons === []) {
      throw new GeometryException('empty_geometry', 'Normalized geometry must contain at least one polygon.');
    }

    $this->type = $type;
    $this->polygons = array_values($polygons);

    $minX = PHP_INT_MAX;
    $minY = PHP_INT_MAX;
    $maxX = PHP_INT_MIN;
    $maxY = PHP_INT_MIN;
    $polyBboxes = [];
    $ringBboxes = [];
    $totalPoints = 0;

    foreach ($this->polygons as $pIdx => $rings) {
      if (!is_array($rings) || $rings === []) {
        throw new GeometryException('empty_polygon', 'Normalized polygon must contain at least one ring.');
      }
      $pMinX = PHP_INT_MAX;
      $pMinY = PHP_INT_MAX;
      $pMaxX = PHP_INT_MIN;
      $pMaxY = PHP_INT_MIN;
      $ringBboxes[$pIdx] = [];

      foreach ($rings as $rIdx => $ring) {
        if (count($ring) < 4) {
          throw new GeometryException('ring_too_short', 'Normalized ring must contain at least 4 grid vertices.');
        }
        $rMinX = PHP_INT_MAX;
        $rMinY = PHP_INT_MAX;
        $rMaxX = PHP_INT_MIN;
        $rMaxY = PHP_INT_MIN;

        foreach ($ring as [$x, $y]) {
          if ($x < GeoLimits::MIN_LNG_GRID || $x > GeoLimits::MAX_LNG_GRID
            || $y < GeoLimits::MIN_LAT_GRID || $y > GeoLimits::MAX_LAT_GRID) {
            throw new GeometryException(
              'coordinate_out_of_range',
              sprintf('Grid coordinate [%d, %d] is outside valid WGS84 bounds.', $x, $y),
            );
          }
          $totalPoints++;
          if ($x < $rMinX) {
            $rMinX = $x;
          }
          if ($x > $rMaxX) {
            $rMaxX = $x;
          }
          if ($y < $rMinY) {
            $rMinY = $y;
          }
          if ($y > $rMaxY) {
            $rMaxY = $y;
          }
        }

        $ringBboxes[$pIdx][$rIdx] = [$rMinX, $rMinY, $rMaxX, $rMaxY];
        if ($rMinX < $pMinX) {
          $pMinX = $rMinX;
        }
        if ($rMaxX > $pMaxX) {
          $pMaxX = $rMaxX;
        }
        if ($rMinY < $pMinY) {
          $pMinY = $rMinY;
        }
        if ($rMaxY > $pMaxY) {
          $pMaxY = $rMaxY;
        }
      }

      $polyBboxes[$pIdx] = [$pMinX, $pMinY, $pMaxX, $pMaxY];
      if ($pMinX < $minX) {
        $minX = $pMinX;
      }
      if ($pMaxX > $maxX) {
        $maxX = $pMaxX;
      }
      if ($pMinY < $minY) {
        $minY = $pMinY;
      }
      if ($pMaxY > $maxY) {
        $maxY = $pMaxY;
      }
    }

    $this->bbox = [$minX, $minY, $maxX, $maxY];
    $this->polygonBboxes = $polyBboxes;
    $this->ringBboxes = $ringBboxes;
    $this->pointCount = $totalPoints;
    $this->hash = hash('sha256', json_encode([
      'type' => $this->type,
      'grid_scale' => GeoLimits::GRID_SCALE,
      'polygons' => $this->polygons,
    ], JSON_THROW_ON_ERROR));
  }

  /**
   * Serializes to a compact, canonical storage array (integer grid).
   *
   * @return array<string, mixed>
   *   Storage array for area set revision payloads.
   */
  public function toStorageArray(): array {
    return [
      'type' => $this->type,
      'grid_scale' => GeoLimits::GRID_SCALE,
      'polygons' => $this->polygons,
      'bbox' => $this->bbox,
      'hash' => $this->hash,
    ];
  }

  /**
   * Reconstructs a NormalizedGeometry from a stored revision payload array.
   *
   * @param array<string, mixed> $data
   *   Stored geometry array produced by toStorageArray().
   *
   * @return self
   *   The reconstructed geometry.
   */
  public static function fromStorageArray(array $data): self {
    $type = $data['type'] ?? '';
    $scale = $data['grid_scale'] ?? NULL;
    $polygons = $data['polygons'] ?? NULL;
    if (!is_string($type) || $scale !== GeoLimits::GRID_SCALE || !is_array($polygons)) {
      throw new GeometryException('invalid_stored_geometry', 'Stored normalized geometry payload is malformed.');
    }

    $validated = [];
    foreach ($polygons as $poly) {
      if (!is_array($poly) || $poly === []) {
        throw new GeometryException('invalid_stored_geometry', 'Stored polygon must be a non-empty ring array.');
      }
      $rings = [];
      foreach ($poly as $ring) {
        if (!is_array($ring) || count($ring) < 4) {
          throw new GeometryException('invalid_stored_geometry', 'Stored ring must have at least 4 grid vertices.');
        }
        $coords = [];
        foreach ($ring as $pair) {
          if (!is_array($pair) || count($pair) !== 2 || !is_int($pair[0]) || !is_int($pair[1])) {
            throw new GeometryException('invalid_stored_geometry', 'Stored grid coordinate must be an integer pair.');
          }
          $coords[] = [$pair[0], $pair[1]];
        }
        $rings[] = $coords;
      }
      $validated[] = $rings;
    }

    return new self($type, $validated);
  }

  /**
   * Exports this geometry as standard RFC 7946 WGS84 GeoJSON geometry array.
   *
   * @return array<string, mixed>
   *   GeoJSON Polygon or MultiPolygon object.
   */
  public function toWgs84GeoJson(): array {
    $scale = (float) GeoLimits::GRID_SCALE;
    $floatPolys = [];
    foreach ($this->polygons as $rings) {
      $floatRings = [];
      foreach ($rings as $ring) {
        $floatRing = [];
        foreach ($ring as [$x, $y]) {
          $floatRing[] = [round($x / $scale, 7), round($y / $scale, 7)];
        }
        $floatRings[] = $floatRing;
      }
      $floatPolys[] = $floatRings;
    }

    if ($this->type === 'Polygon' && count($floatPolys) === 1) {
      return [
        'type' => 'Polygon',
        'coordinates' => $floatPolys[0],
      ];
    }

    return [
      'type' => 'MultiPolygon',
      'coordinates' => $floatPolys,
    ];
  }

  /**
   * Returns the WGS84 bounding box [minLng, minLat, maxLng, maxLat].
   *
   * @return array{0: float, 1: float, 2: float, 3: float}
   *   Bounding box in WGS84 degrees.
   */
  public function getWgs84Bbox(): array {
    $scale = (float) GeoLimits::GRID_SCALE;
    return [
      round($this->bbox[0] / $scale, 7),
      round($this->bbox[1] / $scale, 7),
      round($this->bbox[2] / $scale, 7),
      round($this->bbox[3] / $scale, 7),
    ];
  }

}
