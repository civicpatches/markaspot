<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_areas\Unit\Geometry;

use Drupal\markaspot_areas\Geometry\CrsTransformer;
use Drupal\markaspot_areas\Geometry\GeoJsonNormalizer;
use Drupal\markaspot_areas\Geometry\GeoLimits;
use Drupal\markaspot_areas\Geometry\GeometryException;
use Drupal\markaspot_areas\Geometry\NormalizedGeometry;
use Drupal\markaspot_areas\Geometry\PointClassification;
use Drupal\markaspot_areas\Geometry\TopologyEngine;
use Drupal\Tests\UnitTestCase;

/**
 * Tests GeoJSON parsing, CRS normalization, nesting hints, and DoS limits.
 *
 * @group markaspot_areas
 * @coversDefaultClass \Drupal\markaspot_areas\Geometry\GeoJsonNormalizer
 */
class GeoJsonNormalizerTest extends UnitTestCase {

  /**
   * Tests normalizing a 4-quadrant EPSG:25832 partition with shared edges.
   *
   * Identical source UTM vertices must map deterministically so the resulting
   * WGS84 grid geometries share bit-identical edges and have zero interior
   * overlap.
   *
   * @covers ::normalizeFeatureCollection
   */
  public function testUtm25832FourQuadrantPartitionNormalizesCleanly(): void {
    $geoJson = json_encode([
      'type' => 'FeatureCollection',
      'crs' => [
        'type' => 'name',
        'properties' => ['name' => 'urn:ogc:def:crs:EPSG::25832'],
      ],
      'features' => [
        [
          'type' => 'Feature',
          'properties' => ['zone_id' => 1, 'name' => 'NW'],
          'geometry' => [
            'type' => 'MultiPolygon',
            'coordinates' => [
              [
                [
                  [325000.0, 5690000.0],
                  [330000.0, 5690000.0],
                  [330000.0, 5695000.0],
                  [325000.0, 5695000.0],
                  [325000.0, 5690000.0],
                ],
              ],
            ],
          ],
        ],
        [
          'type' => 'Feature',
          'properties' => ['zone_id' => 2, 'name' => 'NE'],
          'geometry' => [
            'type' => 'MultiPolygon',
            'coordinates' => [
              [
                [
                  [330000.0, 5690000.0],
                  [335000.0, 5690000.0],
                  [335000.0, 5695000.0],
                  [330000.0, 5695000.0],
                  [330000.0, 5690000.0],
                ],
              ],
            ],
          ],
        ],
        [
          'type' => 'Feature',
          'properties' => ['zone_id' => 3, 'name' => 'SW'],
          'geometry' => [
            'type' => 'MultiPolygon',
            'coordinates' => [
              [
                [
                  [325000.0, 5685000.0],
                  [330000.0, 5685000.0],
                  [330000.0, 5690000.0],
                  [325000.0, 5690000.0],
                  [325000.0, 5685000.0],
                ],
              ],
            ],
          ],
        ],
        [
          'type' => 'Feature',
          'properties' => ['zone_id' => 4, 'name' => 'SE'],
          'geometry' => [
            'type' => 'MultiPolygon',
            'coordinates' => [
              [
                [
                  [330000.0, 5685000.0],
                  [335000.0, 5685000.0],
                  [335000.0, 5690000.0],
                  [330000.0, 5690000.0],
                  [330000.0, 5685000.0],
                ],
              ],
            ],
          ],
        ],
      ],
    ], JSON_THROW_ON_ERROR);

    $normalizer = new GeoJsonNormalizer();
    $result = $normalizer->normalizeFeatureCollection($geoJson);

    $this->assertSame(CrsTransformer::CRS_UTM32N, $result['crs']);
    $this->assertSame([], $result['errors']);
    $this->assertSame([], $result['warnings']);
    $this->assertCount(4, $result['features']);

    $topology = new TopologyEngine();
    for ($i = 0; $i < 4; $i++) {
      for ($j = $i + 1; $j < 4; $j++) {
        $this->assertFalse(
          $topology->hasOverlappingInteriors($result['features'][$i]['geometry'], $result['features'][$j]['geometry']),
          sprintf('Quadrants %d and %d must not overlap after UTM->WGS84 normalization.', $i, $j)
        );
      }
    }

    // Center 4-way point transformed via the same transformer must hit
    // OUTER_BOUNDARY of all 4 quadrants.
    $crs = new CrsTransformer();
    [$cLng, $cLat] = $crs->toWgs84(330000.0, 5690000.0, CrsTransformer::CRS_UTM32N);
    [$cx, $cy] = $crs->quantizeToGrid($cLng, $cLat);
    foreach ($result['features'] as $f) {
      $this->assertSame(PointClassification::OuterBoundary, $topology->classifyPoint($cx, $cy, $f['geometry']));
    }

    // Round-trip storage array preserves identical hash.
    $stored = $result['features'][0]['geometry']->toStorageArray();
    $restored = NormalizedGeometry::fromStorageArray($stored);
    $this->assertSame($result['features'][0]['geometry']->hash, $restored->hash);
  }

  /**
   * Tests clear error code for 3-level MultiPolygon nesting mistakes.
   *
   * @covers ::normalizeFeatureCollection
   */
  public function testDetectsMalformedThreeLevelMultiPolygon(): void {
    $geoJson = json_encode([
      'type' => 'FeatureCollection',
      'features' => [
        [
          'type' => 'Feature',
          'properties' => ['id' => 'broken'],
          'geometry' => [
            'type' => 'MultiPolygon',
            // Only 3 levels (Polygon coordinates) instead of 4.
            'coordinates' => [
              [[6.5, 51.3], [6.6, 51.3], [6.6, 51.4], [6.5, 51.4], [6.5, 51.3]],
            ],
          ],
        ],
      ],
    ], JSON_THROW_ON_ERROR);

    $normalizer = new GeoJsonNormalizer();
    $result = $normalizer->normalizeFeatureCollection($geoJson);

    $this->assertCount(0, $result['features']);
    $this->assertCount(1, $result['errors']);
    $this->assertSame('malformed_multipolygon_nesting', $result['errors'][0]['code']);
    $this->assertSame(0, $result['errors'][0]['feature_index']);
  }

  /**
   * Tests warning when two UTM features segment a shared boundary differently.
   *
   * @covers ::normalizeFeatureCollection
   */
  public function testWarnsOnDifferentlySegmentedSharedUtmEdge(): void {
    $geoJson = json_encode([
      'type' => 'FeatureCollection',
      'crs' => [
        'type' => 'name',
        'properties' => ['name' => 'EPSG:25832'],
      ],
      'features' => [
        [
          'type' => 'Feature',
          'properties' => ['id' => 'left'],
          'geometry' => [
            'type' => 'Polygon',
            // Single straight right edge from y=5685000 to y=5695000.
            'coordinates' => [
              [
                [325000.0, 5685000.0],
                [330000.0, 5685000.0],
                [330000.0, 5695000.0],
                [325000.0, 5695000.0],
                [325000.0, 5685000.0],
              ],
            ],
          ],
        ],
        [
          'type' => 'Feature',
          'properties' => ['id' => 'right'],
          'geometry' => [
            'type' => 'Polygon',
            // Subdivided left edge with extra midpoint [330000, 5690000].
            'coordinates' => [
              [
                [330000.0, 5685000.0],
                [335000.0, 5685000.0],
                [335000.0, 5695000.0],
                [330000.0, 5695000.0],
                [330000.0, 5690000.0],
                [330000.0, 5685000.0],
              ],
            ],
          ],
        ],
      ],
    ], JSON_THROW_ON_ERROR);

    $normalizer = new GeoJsonNormalizer();
    $result = $normalizer->normalizeFeatureCollection($geoJson);

    $this->assertSame([], $result['errors']);
    $this->assertCount(1, $result['warnings']);
    $this->assertSame('shared_edge_segmentation_mismatch', $result['warnings'][0]['code']);
    $this->assertSame([0, 1], $result['warnings'][0]['feature_indices']);
  }

  /**
   * Tests payload byte limit and feature count limit enforcement.
   *
   * @covers ::normalizeFeatureCollection
   */
  public function testEnforcesByteAndFeatureLimits(): void {
    $tinyLimits = new GeoLimits(maxBytes: 32, maxFeatures: 1);
    $normalizer = new GeoJsonNormalizer(limits: $tinyLimits);

    try {
      $normalizer->normalizeFeatureCollection(str_repeat(' ', 64));
      $this->fail('Expected payload_too_large exception.');
    }
    catch (GeometryException $e) {
      $this->assertSame('payload_too_large', $e->getErrorCode());
    }

    $normalizer2 = new GeoJsonNormalizer(limits: new GeoLimits(maxFeatures: 1));
    $twoFeatures = json_encode([
      'type' => 'FeatureCollection',
      'features' => [
        [
          'type' => 'Feature',
          'properties' => [],
          'geometry' => [
            'type' => 'Polygon',
            'coordinates' => [[[0, 0], [1, 0], [1, 1], [0, 1], [0, 0]]],
          ],
        ],
        [
          'type' => 'Feature',
          'properties' => [],
          'geometry' => [
            'type' => 'Polygon',
            'coordinates' => [[[2, 0], [3, 0], [3, 1], [2, 1], [2, 0]]],
          ],
        ],
      ],
    ], JSON_THROW_ON_ERROR);

    try {
      $normalizer2->normalizeFeatureCollection($twoFeatures);
      $this->fail('Expected too_many_features exception.');
    }
    catch (GeometryException $e) {
      $this->assertSame('too_many_features', $e->getErrorCode());
    }
  }

  /**
   * Tests rejection of conflicting geometry-level CRS declarations.
   *
   * @covers ::normalizeFeatureCollection
   */
  public function testRejectsConflictingGeometryLevelCrs(): void {
    $geoJson = json_encode([
      'type' => 'FeatureCollection',
      'features' => [
        [
          'type' => 'Feature',
          'properties' => ['id' => 'mixed'],
          'geometry' => [
            'type' => 'Polygon',
            'crs' => [
              'type' => 'name',
              'properties' => ['name' => 'EPSG:25832'],
            ],
            'coordinates' => [[[6.5, 51.3], [6.6, 51.3], [6.6, 51.4], [6.5, 51.4], [6.5, 51.3]]],
          ],
        ],
      ],
    ], JSON_THROW_ON_ERROR);

    $normalizer = new GeoJsonNormalizer();
    $result = $normalizer->normalizeFeatureCollection($geoJson);
    $this->assertCount(0, $result['features']);
    $this->assertCount(1, $result['errors']);
    $this->assertSame('conflicting_crs', $result['errors'][0]['code']);
  }

  /**
   * Tests UTM shared-edge segmentation warning on interior hole rings.
   *
   * @covers ::normalizeFeatureCollection
   */
  public function testWarnsOnDifferentlySegmentedSharedUtmHoleEdge(): void {
    $geoJson = json_encode([
      'type' => 'FeatureCollection',
      'crs' => [
        'type' => 'name',
        'properties' => ['name' => 'EPSG:25832'],
      ],
      'features' => [
        [
          'type' => 'Feature',
          'properties' => ['id' => 'outer_with_hole'],
          'geometry' => [
            'type' => 'Polygon',
            'coordinates' => [
              [
                [320000.0, 5680000.0],
                [340000.0, 5680000.0],
                [340000.0, 5700000.0],
                [320000.0, 5700000.0],
                [320000.0, 5680000.0],
              ],
              // Hole with unsegmented left edge from y=5685000 to y=5695000.
              [
                [325000.0, 5685000.0],
                [335000.0, 5685000.0],
                [335000.0, 5695000.0],
                [325000.0, 5695000.0],
                [325000.0, 5685000.0],
              ],
            ],
          ],
        ],
        [
          'type' => 'Feature',
          'properties' => ['id' => 'inner_patch'],
          'geometry' => [
            'type' => 'Polygon',
            // Fits in the hole, but subdivides the left edge with a midpoint.
            'coordinates' => [
              [
                [325000.0, 5685000.0],
                [335000.0, 5685000.0],
                [335000.0, 5695000.0],
                [325000.0, 5695000.0],
                [325000.0, 5690000.0],
                [325000.0, 5685000.0],
              ],
            ],
          ],
        ],
      ],
    ], JSON_THROW_ON_ERROR);

    $normalizer = new GeoJsonNormalizer();
    $result = $normalizer->normalizeFeatureCollection($geoJson);
    $this->assertSame([], $result['errors']);
    $this->assertCount(1, $result['warnings']);
    $this->assertSame('shared_edge_segmentation_mismatch', $result['warnings'][0]['code']);
    $this->assertSame([0, 1], $result['warnings'][0]['feature_indices']);
  }

  /**
   * Tests comparison budget enforcement during UTM shared-edge scanning.
   *
   * @covers ::normalizeFeatureCollection
   */
  public function testUtmSegmentationScanEnforcesComparisonBudget(): void {
    $geoJson = json_encode([
      'type' => 'FeatureCollection',
      'crs' => [
        'type' => 'name',
        'properties' => ['name' => 'EPSG:25832'],
      ],
      'features' => [
        [
          'type' => 'Feature',
          'properties' => ['id' => 'left'],
          'geometry' => [
            'type' => 'Polygon',
            'coordinates' => [
              [
                [325000.0, 5685000.0],
                [330000.0, 5685000.0],
                [330000.0, 5695000.0],
                [325000.0, 5695000.0],
                [325000.0, 5685000.0],
              ],
            ],
          ],
        ],
        [
          'type' => 'Feature',
          'properties' => ['id' => 'right'],
          'geometry' => [
            'type' => 'Polygon',
            'coordinates' => [
              [
                [330000.0, 5685000.0],
                [335000.0, 5685000.0],
                [335000.0, 5695000.0],
                [330000.0, 5695000.0],
                [330000.0, 5690000.0],
                [330000.0, 5685000.0],
              ],
            ],
          ],
        ],
      ],
    ], JSON_THROW_ON_ERROR);

    $tightLimits = new GeoLimits(maxSegmentComparisons: 3);
    $normalizer = new GeoJsonNormalizer(
      topologyEngine: new TopologyEngine($tightLimits),
      limits: $tightLimits,
    );

    $this->expectException(GeometryException::class);
    try {
      $normalizer->normalizeFeatureCollection($geoJson);
    }
    catch (GeometryException $e) {
      $this->assertSame('comparison_budget_exceeded', $e->getErrorCode());
      throw $e;
    }
  }

}
