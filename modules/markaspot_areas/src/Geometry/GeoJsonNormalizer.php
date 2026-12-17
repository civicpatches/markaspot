<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Geometry;

/**
 * Parses, reprograms, normalizes, and validates raw GeoJSON payloads.
 *
 * Enforces byte, depth, feature, polygon, ring, point, and comparison limits.
 * Preserves deterministic identical mapping of shared source coordinates when
 * transforming EPSG:25832 / EPSG:25833 into the WGS84 7-decimal integer grid,
 * and flags differently segmented shared edges in UTM source coordinates.
 */
final class GeoJsonNormalizer {

  /**
   * Version identifier bound into signed import preview tokens.
   */
  public const NORMALIZER_VERSION = '1';

  /**
   * Tolerance in meters for detecting T-vertices on source UTM edges (1 mm).
   */
  private const SOURCE_EDGE_TOLERANCE_METERS = 0.001;

  /**
   * CRS transformer.
   *
   * @var \Drupal\markaspot_areas\Geometry\CrsTransformer
   */
  private CrsTransformer $crsTransformer;

  /**
   * Topology validator.
   *
   * @var \Drupal\markaspot_areas\Geometry\TopologyEngine
   */
  private TopologyEngine $topologyEngine;

  /**
   * Safety resource limits.
   *
   * @var \Drupal\markaspot_areas\Geometry\GeoLimits
   */
  private GeoLimits $limits;

  /**
   * Constructs a GeoJsonNormalizer.
   *
   * @param \Drupal\markaspot_areas\Geometry\CrsTransformer|null $crsTransformer
   *   Optional CRS transformer.
   * @param \Drupal\markaspot_areas\Geometry\TopologyEngine|null $topologyEngine
   *   Optional topology engine.
   * @param \Drupal\markaspot_areas\Geometry\GeoLimits|null $limits
   *   Optional limits.
   */
  public function __construct(
    ?CrsTransformer $crsTransformer = NULL,
    ?TopologyEngine $topologyEngine = NULL,
    ?GeoLimits $limits = NULL,
  ) {
    $this->limits = $limits ?? new GeoLimits();
    $this->crsTransformer = $crsTransformer ?? new CrsTransformer();
    $this->topologyEngine = $topologyEngine ?? new TopologyEngine($this->limits);
  }

  /**
   * Parses a raw GeoJSON FeatureCollection into normalized features & warnings.
   *
   * Unknown feature properties are returned only for explicit caller-controlled
   * key/label extraction and must never be persisted blindly.
   *
   * @param string $rawGeoJson
   *   Raw JSON string.
   *
   * @return array<string, mixed>
   *   Structured result with keys: crs, features, warnings, errors.
   *
   * @throws \Drupal\markaspot_areas\Geometry\GeometryException
   *   On document-level violations (payload too large, invalid JSON, bad CRS,
   *   too many features, or missing FeatureCollection).
   */
  public function normalizeFeatureCollection(string $rawGeoJson): array {
    if (strlen($rawGeoJson) > $this->limits->maxBytes) {
      throw new GeometryException(
        'payload_too_large',
        sprintf('GeoJSON payload exceeds maximum size of %d bytes.', $this->limits->maxBytes)
      );
    }

    try {
      $decoded = json_decode($rawGeoJson, TRUE, GeoLimits::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $e) {
      throw new GeometryException('invalid_json', 'GeoJSON could not be parsed: ' . $e->getMessage(), NULL, $e);
    }

    if (!is_array($decoded) || ($decoded['type'] ?? NULL) !== 'FeatureCollection' || !isset($decoded['features']) || !is_array($decoded['features'])) {
      throw new GeometryException('invalid_geojson_root', 'GeoJSON document must be a FeatureCollection with a "features" array.');
    }

    $crs = $this->crsTransformer->resolveCrs($decoded);
    $rawFeatures = array_values($decoded['features']);

    if ($rawFeatures === []) {
      throw new GeometryException('empty_feature_collection', 'GeoJSON FeatureCollection contains no features.');
    }

    if (count($rawFeatures) > $this->limits->maxFeatures) {
      throw new GeometryException(
        'too_many_features',
        sprintf('GeoJSON contains %d features; maximum allowed is %d.', count($rawFeatures), $this->limits->maxFeatures)
      );
    }

    // Deterministic coordinate cache across all features in the same import so
    // identical source vertices map to bit-identical grid coordinates.
    $coordCache = [];
    $totalPoints = 0;
    $comparisons = 0;
    $normalizedFeatures = [];
    $sourceFeatureRings = [];
    $errors = [];
    $warnings = [];

    foreach ($rawFeatures as $idx => $feature) {
      try {
        if (!is_array($feature) || ($feature['type'] ?? NULL) !== 'Feature') {
          throw new GeometryException('invalid_feature', sprintf('Item %d is not a valid GeoJSON Feature.', $idx), $idx);
        }

        // Reject feature-level CRS differing from document CRS.
        if (array_key_exists('crs', $feature) && $feature['crs'] !== NULL) {
          $featureCrs = $this->crsTransformer->resolveCrs($feature);
          if ($featureCrs !== $crs) {
            throw new GeometryException('conflicting_crs', sprintf('Feature %d declares CRS "%s" which conflicts with document CRS "%s".', $idx, $featureCrs, $crs), $idx);
          }
        }

        $geometry = $feature['geometry'] ?? NULL;
        if (!is_array($geometry)) {
          throw new GeometryException('missing_geometry', sprintf('Feature %d has no geometry object.', $idx), $idx);
        }

        $properties = (isset($feature['properties']) && is_array($feature['properties'])) ? $feature['properties'] : [];

        [$normGeometry, $featurePoints, $sourceRings] = $this->normalizeGeometryObject(
          $geometry,
          $crs,
          $coordCache,
          $comparisons,
          $idx
        );

        $totalPoints += $featurePoints;
        if ($totalPoints > $this->limits->maxTotalPoints) {
          throw new GeometryException(
            'too_many_total_points',
            sprintf('GeoJSON exceeds the total limit of %d coordinate pairs.', $this->limits->maxTotalPoints),
            $idx
          );
        }

        $normalizedFeatures[] = [
          'index' => $idx,
          'properties' => $properties,
          'geometry' => $normGeometry,
        ];
        if ($crs !== CrsTransformer::CRS_WGS84) {
          $sourceFeatureRings[$idx] = $sourceRings;
        }
      }
      catch (GeometryException $e) {
        if ($e->getErrorCode() === 'comparison_budget_exceeded') {
          throw $e;
        }
        $errors[] = [
          'code' => $e->getErrorCode(),
          'message' => $e->getMessage(),
          'feature_index' => $e->getFeatureIndex() ?? $idx,
        ];
      }
    }

    // For UTM imports, detect differently segmented shared edges in source CRS
    // where non-linear projection can create millimeter gaps or overlaps.
    if ($crs !== CrsTransformer::CRS_WGS84 && count($sourceFeatureRings) > 1) {
      $warnings = array_merge($warnings, $this->detectSourceEdgeSegmentationMismatches($sourceFeatureRings, $comparisons));
    }

    return [
      'crs' => $crs,
      'features' => $normalizedFeatures,
      'warnings' => $warnings,
      'errors' => $errors,
    ];
  }

  /**
   * Normalizes a single decoded Polygon or MultiPolygon geometry object.
   *
   * @param array<string, mixed> $geometry
   *   Decoded GeoJSON geometry object.
   * @param string $crs
   *   Canonical CRS identifier.
   * @param array<string, array{0: int, 1: int}> $coordCache
   *   Per-import coordinate cache keyed by exact serialized source floats.
   * @param int $comparisons
   *   Running comparison budget counter.
   * @param int|null $featureIndex
   *   Optional feature index.
   *
   * @return array{0: \Drupal\markaspot_areas\Geometry\NormalizedGeometry, 1: int, 2: array<int, array<int, array{0: float, 1: float}>>}
   *   Tuple of [NormalizedGeometry, pointCount, sourceOuterRings].
   */
  public function normalizeGeometryObject(
    array $geometry,
    string $crs,
    array &$coordCache = [],
    int &$comparisons = 0,
    ?int $featureIndex = NULL,
  ): array {
    // Reject contradictory geometry-level CRS declarations.
    if (array_key_exists('crs', $geometry) && $geometry['crs'] !== NULL) {
      $geomCrs = $this->crsTransformer->resolveCrs($geometry);
      if ($geomCrs !== $crs) {
        throw new GeometryException(
          'conflicting_crs',
          sprintf('Geometry declares CRS "%s" which conflicts with document CRS "%s".', $geomCrs, $crs),
          $featureIndex,
        );
      }
    }

    $type = $geometry['type'] ?? '';
    $coords = $geometry['coordinates'] ?? NULL;
    if (!is_string($type) || !is_array($coords)) {
      throw new GeometryException('invalid_geometry', 'Geometry must declare string "type" and array "coordinates".', $featureIndex);
    }

    if ($type === 'Polygon') {
      $rawPolygons = [$coords];
    }
    elseif ($type === 'MultiPolygon') {
      $this->assertValidMultiPolygonNesting($coords, $featureIndex);
      $rawPolygons = $coords;
    }
    else {
      throw new GeometryException(
        'unsupported_geometry_type',
        sprintf('Unsupported geometry type "%s". Only Polygon and MultiPolygon are supported.', $type),
        $featureIndex
      );
    }

    if (count($rawPolygons) > $this->limits->maxPolygonsPerFeature) {
      throw new GeometryException(
        'too_many_polygons',
        sprintf('Feature contains %d component polygons; maximum allowed is %d.', count($rawPolygons), $this->limits->maxPolygonsPerFeature),
        $featureIndex
      );
    }

    $gridPolygons = [];
    $sourceRings = [];
    $featurePoints = 0;

    foreach ($rawPolygons as $pIdx => $polyCoords) {
      if (!is_array($polyCoords) || $polyCoords === []) {
        throw new GeometryException('invalid_polygon', sprintf('Polygon %d must be a non-empty array of linear rings.', $pIdx), $featureIndex);
      }
      if (count($polyCoords) > $this->limits->maxRingsPerPolygon) {
        throw new GeometryException(
          'too_many_rings',
          sprintf('Polygon %d contains %d rings; maximum allowed is %d.', $pIdx, count($polyCoords), $this->limits->maxRingsPerPolygon),
          $featureIndex
        );
      }

      $gridRings = [];
      foreach ($polyCoords as $rIdx => $ringCoords) {
        if (!is_array($ringCoords) || count($ringCoords) < 4) {
          throw new GeometryException('ring_too_short', sprintf('Ring %d of polygon %d must have at least 4 coordinate positions.', $rIdx, $pIdx), $featureIndex);
        }

        $gridRing = [];
        $srcRing = [];
        foreach ($ringCoords as $pos) {
          $featurePoints++;
          if ($featurePoints > $this->limits->maxPointsPerFeature) {
            throw new GeometryException(
              'too_many_feature_points',
              sprintf('Feature exceeds the limit of %d coordinate positions.', $this->limits->maxPointsPerFeature),
              $featureIndex
            );
          }

          [$sx, $sy] = $this->extractNumericPair($pos, $featureIndex);
          $gridRing[] = $this->convertCoordinateCached($sx, $sy, $crs, $coordCache, $featureIndex);
          if ($crs !== CrsTransformer::CRS_WGS84) {
            $srcRing[] = [$sx, $sy];
          }
        }

        $gridRings[] = $gridRing;
        if ($crs !== CrsTransformer::CRS_WGS84) {
          $sourceRings[] = $srcRing;
        }
      }
      $gridPolygons[] = $gridRings;
    }

    $orientedPolygons = $this->topologyEngine->validateAndOrientPolygons($gridPolygons, $comparisons, $featureIndex);
    $normalized = new NormalizedGeometry($type, $orientedPolygons);

    return [$normalized, $featurePoints, $sourceRings];
  }

  /**
   * Detects the common 3-level nesting error in MultiPolygon files.
   *
   * Some legacy municipal exports label a single Polygon (3 nesting levels:
   * rings -> positions -> [x, y]) as type "MultiPolygon" (which requires 4
   * nesting levels). Detecting this explicitly provides a clear fix hint.
   *
   * @param array<int, mixed> $coords
   *   MultiPolygon coordinates array.
   * @param int|null $featureIndex
   *   Optional feature index.
   */
  private function assertValidMultiPolygonNesting(array $coords, ?int $featureIndex): void {
    if ($coords === []) {
      throw new GeometryException('empty_geometry', 'MultiPolygon coordinates cannot be empty.', $featureIndex);
    }

    $firstPoly = $coords[0] ?? NULL;
    if (is_array($firstPoly) && isset($firstPoly[0]) && is_array($firstPoly[0])) {
      $candidate = $firstPoly[0];
      // If $coords[0][0] is directly a numeric coordinate pair [x, y], then
      // the array has Polygon nesting (3 levels) instead of MultiPolygon (4).
      if (isset($candidate[0], $candidate[1]) && (is_int($candidate[0]) || is_float($candidate[0])) && (is_int($candidate[1]) || is_float($candidate[1]))) {
        throw new GeometryException(
          'malformed_multipolygon_nesting',
          'Geometry is declared as MultiPolygon but has Polygon coordinate nesting (3 levels instead of 4). Export as Polygon or wrap coordinates in an additional polygon array.',
          $featureIndex
        );
      }
    }
  }

  /**
   * Validates and extracts a numeric [x, y] coordinate pair.
   *
   * @param mixed $pos
   *   Raw position value from GeoJSON.
   * @param int|null $featureIndex
   *   Optional feature index.
   *
   * @return array{0: float, 1: float}
   *   Numeric [x, y] pair (optional altitude Z ignored per RFC 7946).
   */
  private function extractNumericPair(mixed $pos, ?int $featureIndex): array {
    if (!is_array($pos) || count($pos) < 2) {
      throw new GeometryException('invalid_coordinate', 'GeoJSON position must be an array of at least 2 numbers.', $featureIndex);
    }
    $x = $pos[0] ?? NULL;
    $y = $pos[1] ?? NULL;
    if ((!is_int($x) && !is_float($x)) || (!is_int($y) && !is_float($y))) {
      throw new GeometryException('invalid_coordinate', 'GeoJSON coordinate values must be numeric.', $featureIndex);
    }
    $fx = (float) $x;
    $fy = (float) $y;
    if (!is_finite($fx) || !is_finite($fy)) {
      throw new GeometryException('invalid_coordinate', 'GeoJSON coordinate values must be finite.', $featureIndex);
    }
    return [$fx, $fy];
  }

  /**
   * Transforms and quantizes a coordinate pair with deterministic caching.
   *
   * @param float $sx
   *   Source x.
   * @param float $sy
   *   Source y.
   * @param string $crs
   *   Canonical CRS.
   * @param array<string, array{0: int, 1: int}> $coordCache
   *   Cache keyed by exact IEEE-754 float representation.
   * @param int|null $featureIndex
   *   Optional feature index.
   *
   * @return array{0: int, 1: int}
   *   Quantized WGS84 grid pair [x, y].
   */
  private function convertCoordinateCached(
    float $sx,
    float $sy,
    string $crs,
    array &$coordCache,
    ?int $featureIndex,
  ): array {
    $key = sprintf('%.17g|%.17g', $sx, $sy);
    if (isset($coordCache[$key])) {
      return $coordCache[$key];
    }

    [$lng, $lat] = $this->crsTransformer->toWgs84($sx, $sy, $crs, $featureIndex);
    $grid = $this->crsTransformer->quantizeToGrid($lng, $lat, $featureIndex);
    $coordCache[$key] = $grid;
    return $grid;
  }

  /**
   * Detects T-vertices on source UTM edges between features.
   *
   * When two adjacent features share a straight UTM edge but one feature has
   * extra intermediate vertices along that edge, non-linear UTM->WGS84
   * projection can bow the longer segment relative to the subdivided edge.
   *
   * @param array<int, array<int, array<int, array{0: float, 1: float}>>> $sourceFeatureRings
   *   Source UTM exterior rings keyed by feature index.
   * @param int $comparisons
   *   Running comparison budget counter.
   *
   * @return array<int, array{code: string, message: string, feature_indices: int[]}>
   *   Warning list for differently segmented shared edges.
   */
  private function detectSourceEdgeSegmentationMismatches(array $sourceFeatureRings, int &$comparisons): array {
    $warnings = [];
    $featureIndices = array_keys($sourceFeatureRings);
    $bboxes = [];

    foreach ($sourceFeatureRings as $fIdx => $rings) {
      $minX = INF;
      $minY = INF;
      $maxX = -INF;
      $maxY = -INF;
      foreach ($rings as $ring) {
        foreach ($ring as [$x, $y]) {
          if ($x < $minX) {
            $minX = $x;
          }
          if ($x > $maxX) {
            $maxX = $x;
          }
          if ($y < $minY) {
            $minY = $y;
          }
          if ($y > $maxY) {
            $maxY = $y;
          }
        }
      }
      $bboxes[$fIdx] = [$minX, $minY, $maxX, $maxY];
    }

    $tol = self::SOURCE_EDGE_TOLERANCE_METERS;
    $tolSq = $tol * $tol;
    $fCount = count($featureIndices);

    for ($i = 0; $i < $fCount; $i++) {
      $idxA = $featureIndices[$i];
      $bA = $bboxes[$idxA];
      for ($j = $i + 1; $j < $fCount; $j++) {
        $idxB = $featureIndices[$j];
        $bB = $bboxes[$idxB];
        if ($bA[0] > $bB[2] + $tol || $bB[0] > $bA[2] + $tol
          || $bA[1] > $bB[3] + $tol || $bB[1] > $bA[3] + $tol) {
          continue;
        }

        if ($this->hasSourceJunctionVertex($sourceFeatureRings[$idxA], $sourceFeatureRings[$idxB], $tol, $tolSq, $comparisons)
          || $this->hasSourceJunctionVertex($sourceFeatureRings[$idxB], $sourceFeatureRings[$idxA], $tol, $tolSq, $comparisons)) {
          $warnings[] = [
            'code' => 'shared_edge_segmentation_mismatch',
            'message' => sprintf(
              'Features %d and %d share a boundary with different vertex segmentation in source UTM coordinates; verify boundary alignment after WGS84 projection.',
              $idxA,
              $idxB
            ),
            'feature_indices' => [$idxA, $idxB],
          ];
        }
      }
    }

    return $warnings;
  }

  /**
   * Checks if any vertex of ringsB lies strictly inside an edge of ringsA.
   *
   * @param array<int, array<int, array{0: float, 1: float}>> $ringsA
   *   Source UTM rings supplying edges.
   * @param array<int, array<int, array{0: float, 1: float}>> $ringsB
   *   Source UTM rings supplying candidate vertices.
   * @param float $tol
   *   Distance tolerance in meters.
   * @param float $tolSq
   *   Squared distance tolerance.
   * @param int $comparisons
   *   Comparison counter (stops early if budget approaches limit).
   *
   * @return bool
   *   TRUE when a strict interior T-vertex is found.
   */
  private function hasSourceJunctionVertex(array $ringsA, array $ringsB, float $tol, float $tolSq, int &$comparisons): bool {
    // Collect unique vertices from ringsB sorted by X for quick range lookup.
    $vertsB = [];
    $seen = [];
    foreach ($ringsB as $ring) {
      $limit = count($ring) - 1;
      for ($k = 0; $k < $limit; $k++) {
        $key = sprintf('%.6f|%.6f', $ring[$k][0], $ring[$k][1]);
        if (!isset($seen[$key])) {
          $seen[$key] = TRUE;
          $vertsB[] = $ring[$k];
        }
      }
    }
    usort($vertsB, static fn(array $p, array $q): int => $p[0] <=> $q[0]);
    $vCount = count($vertsB);
    if ($vCount === 0) {
      return FALSE;
    }

    foreach ($ringsA as $ring) {
      $edgeCount = count($ring) - 1;
      for ($e = 0; $e < $edgeCount; $e++) {
        [$ax, $ay] = $ring[$e];
        [$bx, $by] = $ring[$e + 1];
        $minX = min($ax, $bx) - $tol;
        $maxX = max($ax, $bx) + $tol;
        $minY = min($ay, $by) - $tol;
        $maxY = max($ay, $by) + $tol;

        // Binary search first vertex with x >= minX.
        $lo = 0;
        $hi = $vCount;
        while ($lo < $hi) {
          $mid = intdiv($lo + $hi, 2);
          if ($vertsB[$mid][0] < $minX) {
            $lo = $mid + 1;
          }
          else {
            $hi = $mid;
          }
        }

        $dx = $bx - $ax;
        $dy = $by - $ay;
        $lenSq = ($dx * $dx) + ($dy * $dy);
        if ($lenSq <= $tolSq) {
          continue;
        }

        for ($k = $lo; $k < $vCount; $k++) {
          [$px, $py] = $vertsB[$k];
          if ($px > $maxX) {
            break;
          }

          $comparisons++;
          if ($comparisons > $this->limits->maxSegmentComparisons) {
            throw new GeometryException(
              'comparison_budget_exceeded',
              sprintf('Geometry validation exceeded the maximum budget of %d comparisons.', $this->limits->maxSegmentComparisons)
            );
          }

          if ($py < $minY || $py > $maxY) {
            continue;
          }

          // Skip exact endpoints (within tolerance of A or B).
          $dASq = (($px - $ax) * ($px - $ax)) + (($py - $ay) * ($py - $ay));
          $dBSq = (($px - $bx) * ($px - $bx)) + (($py - $by) * ($py - $by));
          if ($dASq <= $tolSq || $dBSq <= $tolSq) {
            continue;
          }

          // Project P onto AB and check perpendicular distance <= tol.
          $t = ((($px - $ax) * $dx) + (($py - $ay) * $dy)) / $lenSq;
          if ($t <= 0.0 || $t >= 1.0) {
            continue;
          }
          $projX = $ax + ($t * $dx);
          $projY = $ay + ($t * $dy);
          $perpSq = (($px - $projX) * ($px - $projX)) + (($py - $projY) * ($py - $projY));
          if ($perpSq <= $tolSq) {
            return TRUE;
          }
        }
      }
    }

    return FALSE;
  }

}
