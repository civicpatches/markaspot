<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_areas\Unit\Geometry;

use Drupal\markaspot_areas\Geometry\GeoLimits;
use Drupal\markaspot_areas\Geometry\GeometryException;
use Drupal\markaspot_areas\Geometry\NormalizedGeometry;
use Drupal\markaspot_areas\Geometry\PointClassification;
use Drupal\markaspot_areas\Geometry\TopologyEngine;
use Drupal\Tests\UnitTestCase;

/**
 * Tests point classification, ring/hole validation, and DE-9IM T******** tests.
 *
 * @group markaspot_areas
 * @coversDefaultClass \Drupal\markaspot_areas\Geometry\TopologyEngine
 */
class TopologyEngineTest extends UnitTestCase {

  /**
   * Engine under test.
   *
   * @var \Drupal\markaspot_areas\Geometry\TopologyEngine
   */
  private TopologyEngine $engine;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->engine = new TopologyEngine();
  }

  /**
   * Helper building a validated NormalizedGeometry from grid polygon rings.
   *
   * @param array<int, array<int, array<int, array{0: int, 1: int}>>> $polygons
   *   Raw integer-grid polygons.
   * @param string $type
   *   'Polygon' or 'MultiPolygon'.
   *
   * @return \Drupal\markaspot_areas\Geometry\NormalizedGeometry
   *   Validated geometry.
   */
  private function buildGeometry(array $polygons, string $type = 'Polygon'): NormalizedGeometry {
    $comparisons = 0;
    $oriented = $this->engine->validateAndOrientPolygons($polygons, $comparisons);
    return new NormalizedGeometry($type, $oriented);
  }

  /**
   * Tests all four PointClassification outcomes including island-in-hole.
   *
   * @covers ::classifyPoint
   */
  public function testFourStatePointClassificationAndIslandInHole(): void {
    $squareWithHole = $this->buildGeometry([
      [
        [[0, 0], [100, 0], [100, 100], [0, 100], [0, 0]],
        [[30, 30], [70, 30], [70, 70], [30, 70], [30, 30]],
      ],
    ]);

    $this->assertSame(PointClassification::Inside, $this->engine->classifyPoint(10, 10, $squareWithHole));
    $this->assertSame(PointClassification::OuterBoundary, $this->engine->classifyPoint(0, 50, $squareWithHole));
    $this->assertSame(PointClassification::OuterBoundary, $this->engine->classifyPoint(100, 100, $squareWithHole));
    $this->assertSame(PointClassification::HoleBoundary, $this->engine->classifyPoint(30, 50, $squareWithHole));
    $this->assertSame(PointClassification::HoleBoundary, $this->engine->classifyPoint(70, 70, $squareWithHole));
    $this->assertSame(PointClassification::Outside, $this->engine->classifyPoint(50, 50, $squareWithHole));
    $this->assertSame(PointClassification::Outside, $this->engine->classifyPoint(150, 50, $squareWithHole));

    // Contract: exterior boundary matches area; hole & hole boundary do not.
    $this->assertTrue(PointClassification::Inside->matchesArea());
    $this->assertTrue(PointClassification::OuterBoundary->matchesArea());
    $this->assertFalse(PointClassification::HoleBoundary->matchesArea());
    $this->assertFalse(PointClassification::Outside->matchesArea());

    // Island polygon sitting cleanly inside the hole of polygon 0.
    $withIsland = $this->buildGeometry([
      [
        [[0, 0], [100, 0], [100, 100], [0, 100], [0, 0]],
        [[20, 20], [80, 20], [80, 80], [20, 80], [20, 20]],
      ],
      [
        [[40, 40], [60, 40], [60, 60], [40, 60], [40, 40]],
      ],
    ], 'MultiPolygon');

    $this->assertSame(PointClassification::Inside, $this->engine->classifyPoint(50, 50, $withIsland));
    $this->assertSame(PointClassification::OuterBoundary, $this->engine->classifyPoint(40, 50, $withIsland));
    $this->assertSame(PointClassification::Outside, $this->engine->classifyPoint(30, 50, $withIsland));
    $this->assertSame(PointClassification::HoleBoundary, $this->engine->classifyPoint(20, 50, $withIsland));
  }

  /**
   * Tests a 4-quadrant partition sharing edges and a 4-way center vertex.
   *
   * Adjacent quadrants must NOT report interior overlap, and the 4-way center
   * point must classify as OUTER_BOUNDARY on all four quadrants.
   *
   * @covers ::hasOverlappingInteriors
   * @covers ::classifyPoint
   */
  public function testFourQuadrantPartitionHasNoInteriorOverlap(): void {
    $nw = $this->buildGeometry([[[[0, 50], [50, 50], [50, 100], [0, 100], [0, 50]]]]);
    $ne = $this->buildGeometry([[[[50, 50], [100, 50], [100, 100], [50, 100], [50, 50]]]]);
    $sw = $this->buildGeometry([[[[0, 0], [50, 0], [50, 50], [0, 50], [0, 0]]]]);
    $se = $this->buildGeometry([[[[50, 0], [100, 0], [100, 50], [50, 50], [50, 0]]]]);
    $all = [$nw, $ne, $sw, $se];

    for ($i = 0; $i < 4; $i++) {
      for ($j = $i + 1; $j < 4; $j++) {
        $this->assertFalse($this->engine->hasOverlappingInteriors($all[$i], $all[$j]));
      }
      // 4-way center point [50, 50] is on every quadrant's outer boundary.
      $this->assertSame(PointClassification::OuterBoundary, $this->engine->classifyPoint(50, 50, $all[$i]));
    }

    // Shared edge midpoint [50, 75] touches NW and NE only.
    $this->assertSame(PointClassification::OuterBoundary, $this->engine->classifyPoint(50, 75, $nw));
    $this->assertSame(PointClassification::OuterBoundary, $this->engine->classifyPoint(50, 75, $ne));
    $this->assertSame(PointClassification::Outside, $this->engine->classifyPoint(50, 75, $sw));
    $this->assertSame(PointClassification::Outside, $this->engine->classifyPoint(50, 75, $se));
  }

  /**
   * Tests DE-9IM T******** interior overlap detection on every tricky case.
   *
   * @covers ::hasOverlappingInteriors
   */
  public function testInteriorOverlapDetectionMandatoryCases(): void {
    $outer = $this->buildGeometry([[[[0, 0], [100, 0], [100, 100], [0, 100], [0, 0]]]]);
    $identical = $this->buildGeometry([[[[0, 0], [0, 100], [100, 100], [100, 0], [0, 0]]]]);
    $contained = $this->buildGeometry([[[[20, 20], [80, 20], [80, 80], [20, 80], [20, 20]]]]);
    // Inscribed triangle: all vertices on outer boundary, diagonal cuts inside.
    $inscribedTriangle = $this->buildGeometry([[[[0, 0], [100, 0], [100, 100], [0, 0]]]]);
    // T-junction chord cutting across interior between edge midpoints.
    $diamond = $this->buildGeometry([[[[50, 0], [100, 50], [50, 100], [0, 50], [50, 0]]]]);
    // Partial crossing overlap.
    $shifted = $this->buildGeometry([[[[50, 50], [150, 50], [150, 150], [50, 150], [50, 50]]]]);
    // Polygon fitting cleanly inside a hole of outerWithHole: NO overlap!
    $outerWithHole = $this->buildGeometry([
      [
        [[0, 0], [100, 0], [100, 100], [0, 100], [0, 0]],
        [[20, 20], [80, 20], [80, 80], [20, 80], [20, 20]],
      ],
    ]);
    $fitsInHole = $this->buildGeometry([[[[20, 20], [80, 20], [80, 80], [20, 80], [20, 20]]]]);

    // Same-side collinear shared edge with no crossing edges (nested half).
    $leftHalf = $this->buildGeometry([[[[0, 0], [50, 0], [50, 100], [0, 100], [0, 0]]]]);

    $this->assertTrue($this->engine->hasOverlappingInteriors($outer, $identical), 'Identical polygons must conflict.');
    $this->assertTrue($this->engine->hasOverlappingInteriors($outer, $contained), 'Full containment must conflict.');
    $this->assertTrue($this->engine->hasOverlappingInteriors($contained, $outer), 'Reverse containment must conflict.');
    $this->assertTrue($this->engine->hasOverlappingInteriors($outer, $inscribedTriangle), 'Inscribed chord polygon must conflict.');
    $this->assertTrue($this->engine->hasOverlappingInteriors($outer, $diamond), 'T-junction inscribed diamond must conflict.');
    $this->assertTrue($this->engine->hasOverlappingInteriors($outer, $shifted), 'Crossing overlap must conflict.');
    $this->assertTrue($this->engine->hasOverlappingInteriors($outer, $leftHalf), 'Same-side shared edge overlap must conflict.');

    // Filling a hole shares only hole boundary (opposite winding) -> disjoint.
    $this->assertFalse($this->engine->hasOverlappingInteriors($outerWithHole, $fitsInHole), 'Polygon filling a hole has disjoint interior.');
  }

  /**
   * Tests T-junction where one edge midpoint lands on a vertex of polygon B.
   *
   * @covers ::hasOverlappingInteriors
   */
  public function testSubSegmentMidpointCatchesPenetrationPastJunction(): void {
    // Polygon A [0,0]-[100,0]-[100,100]-[0,100] has an inward notch at [50,50]
    // vs polygon B having an edge from [0,50] to [100,50] whose exact midpoint
    // is [50,50] (on boundary of A), while [0,50]->[50,50] cuts through Int(A).
    $polyA = $this->buildGeometry([
      [[[0, 0], [100, 0], [100, 100], [50, 50], [0, 100], [0, 0]]],
    ]);
    $polyB = $this->buildGeometry([
      [[[0, 50], [100, 50], [100, 100], [0, 100], [0, 50]]],
    ]);

    $this->assertTrue($this->engine->hasOverlappingInteriors($polyA, $polyB));
  }

  /**
   * Tests rejection of invalid ring topologies.
   *
   * @dataProvider invalidRingProvider
   * @covers ::validateAndOrientPolygons
   */
  public function testRejectsInvalidRings(array $polygons, string $expectedCode): void {
    $this->expectException(GeometryException::class);
    try {
      $comparisons = 0;
      $this->engine->validateAndOrientPolygons($polygons, $comparisons);
    }
    catch (GeometryException $e) {
      $this->assertSame($expectedCode, $e->getErrorCode());
      throw $e;
    }
  }

  /**
   * Invalid topology cases rejected by the geometry validator.
   *
   * @return array<string, array{0: array<int, mixed>, 1: string}>
   *   Test cases.
   */
  public static function invalidRingProvider(): array {
    return [
      'unclosed ring' => [
        [[[[0, 0], [10, 0], [10, 10], [0, 10]]]],
        'unclosed_ring',
      ],
      'collapsed ring after grid dedup' => [
        [[[[0, 0], [0, 0], [10, 0], [0, 0]]]],
        'collapsed_ring',
      ],
      'zero area collinear ring' => [
        [[[[0, 0], [10, 0], [20, 0], [0, 0]]]],
        'backtracking_ring',
      ],
      'figure-8 self-touching vertex' => [
        [[[[0, 0], [10, 0], [5, 5], [10, 10], [0, 10], [5, 5], [0, 0]]]],
        'self_touching_ring',
      ],
      'bowtie self-intersecting ring' => [
        [[[[0, 0], [10, 10], [10, 0], [0, 10], [0, 0]]]],
        'self_intersecting_ring',
      ],
      'hole outside exterior' => [
        [[
          [[0, 0], [10, 0], [10, 10], [0, 10], [0, 0]],
          [[20, 20], [30, 20], [30, 30], [20, 30], [20, 20]],
        ]],
        'hole_outside_exterior',
      ],
      'hole touching exterior boundary' => [
        [[
          [[0, 0], [100, 0], [100, 100], [0, 100], [0, 0]],
          [[0, 20], [40, 20], [40, 60], [0, 60], [0, 20]],
        ]],
        'hole_intersects_exterior',
      ],
      'overlapping holes' => [
        [[
          [[0, 0], [100, 0], [100, 100], [0, 100], [0, 0]],
          [[10, 10], [50, 10], [50, 50], [10, 50], [10, 10]],
          [[40, 40], [80, 40], [80, 80], [40, 80], [40, 40]],
        ]],
        'overlapping_holes',
      ],
      'nested holes' => [
        [[
          [[0, 0], [100, 0], [100, 100], [0, 100], [0, 0]],
          [[10, 10], [90, 10], [90, 90], [10, 90], [10, 10]],
          [[30, 30], [70, 30], [70, 70], [30, 70], [30, 30]],
        ]],
        'nested_holes',
      ],
      'multipolygon overlapping components' => [
        [
          [[[0, 0], [50, 0], [50, 50], [0, 50], [0, 0]]],
          [[[25, 25], [75, 25], [75, 75], [25, 75], [25, 25]]],
        ],
        'multipolygon_component_overlap',
      ],
    ];
  }

  /**
   * Tests that the hard comparison budget stops adversarial polygons safely.
   *
   * @covers ::validateAndOrientPolygons
   */
  public function testComparisonBudgetPreventsDos(): void {
    $tightEngine = new TopologyEngine(new GeoLimits(maxSegmentComparisons: 5));

    // Build a valid simple nested-diagonal polygon where multiple parallel
    // diagonal edges share overlapping X and Y bounding boxes simultaneously,
    // forcing > 5 active segment-pair comparisons without self-intersection.
    $ring = [
      [0, 0],
      [100, 100],
      [90, 100],
      [0, 10],
      [0, 20],
      [80, 100],
      [70, 100],
      [0, 30],
      [0, 40],
      [60, 100],
      [50, 100],
      [0, 50],
      [0, 100],
      [-10, 100],
      [-10, 0],
      [0, 0],
    ];

    $this->expectException(GeometryException::class);
    try {
      $comparisons = 0;
      $tightEngine->validateAndOrientPolygons([[$ring]], $comparisons);
    }
    catch (GeometryException $e) {
      $this->assertSame('comparison_budget_exceeded', $e->getErrorCode());
      throw $e;
    }
  }

  /**
   * Tests that DE-9IM interior checks charge and enforce budget limits.
   *
   * @covers ::hasOverlappingInteriors
   */
  public function testOverlapCheckChargesComparisonBudget(): void {
    $outerWithHole = $this->buildGeometry([
      [
        [[0, 0], [100, 0], [100, 100], [0, 100], [0, 0]],
        [[20, 20], [80, 20], [80, 80], [20, 80], [20, 20]],
      ],
    ]);
    $fitsInHole = $this->buildGeometry([
      [[[20, 20], [80, 20], [80, 80], [20, 80], [20, 20]]],
    ]);

    $tightEngine = new TopologyEngine(new GeoLimits(maxSegmentComparisons: 1));
    $comparisons = 0;

    $this->expectException(GeometryException::class);
    try {
      $tightEngine->hasOverlappingInteriors($outerWithHole, $fitsInHole, $comparisons);
    }
    catch (GeometryException $e) {
      $this->assertSame('comparison_budget_exceeded', $e->getErrorCode());
      $this->assertGreaterThan(1, $comparisons);
      throw $e;
    }
  }

  /**
   * Tests that NormalizedGeometry rejects out-of-range grid coordinates.
   *
   * @covers \Drupal\markaspot_areas\Geometry\NormalizedGeometry::__construct
   */
  public function testNormalizedGeometryRejectsOutOfBoundsGridCoords(): void {
    $this->expectException(GeometryException::class);
    try {
      new NormalizedGeometry('Polygon', [[
        [[1800000001, 0], [1800000002, 0], [1800000002, 10], [1800000001, 0]],
      ]]);
    }
    catch (GeometryException $e) {
      $this->assertSame('coordinate_out_of_range', $e->getErrorCode());
      throw $e;
    }
  }

}
