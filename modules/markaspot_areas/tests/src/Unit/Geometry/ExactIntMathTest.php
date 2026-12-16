<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_areas\Unit\Geometry;

use Drupal\markaspot_areas\Geometry\ExactIntMath;
use Drupal\Tests\UnitTestCase;

/**
 * Tests overflow-safe exact integer geometry primitives.
 *
 * @group markaspot_areas
 * @coversDefaultClass \Drupal\markaspot_areas\Geometry\ExactIntMath
 */
class ExactIntMathTest extends UnitTestCase {

  /**
   * Tests cross product across global spans where naive int64 overflows.
   *
   * @covers ::orient2d
   * @covers ::crossSign
   */
  public function testOrient2dDoesNotOverflowAcrossGlobalSpan(): void {
    // Delta x = 3.6e9, delta y = 1.8e9 => product = 6.48e18, diff = 1.296e19
    // exceeds PHP_INT_MAX (9.223e18). Naive int64 math loses precision.
    $ax = -1800000000;
    $ay = -900000000;
    $bx = 1800000000;
    $by = 900000000;

    // Exact diagonal midpoint is strictly collinear.
    $this->assertSame(0, ExactIntMath::orient2d($ax, $ay, $bx, $by, 0, 0));
    // Shifting by a single grid unit (1e-7 deg) must still resolve exact sign.
    $this->assertSame(1, ExactIntMath::orient2d($ax, $ay, $bx, $by, 0, 1));
    $this->assertSame(-1, ExactIntMath::orient2d($ax, $ay, $bx, $by, 0, -1));
    $this->assertSame(-1, ExactIntMath::orient2d($ax, $ay, $bx, $by, 1, 0));
    $this->assertSame(1, ExactIntMath::orient2d($ax, $ay, $bx, $by, -1, 0));
  }

  /**
   * Tests exact orientation sign of a global-scale rectangle without overflow.
   *
   * @covers ::ringOrientationSign
   */
  public function testGlobalRingOrientationDoesNotOverflow(): void {
    $ccwGlobal = [
      [-1800000000, -900000000],
      [1800000000, -900000000],
      [1800000000, 900000000],
      [-1800000000, 900000000],
      [-1800000000, -900000000],
    ];
    $this->assertSame(1, ExactIntMath::ringOrientationSign($ccwGlobal));
    $this->assertSame(-1, ExactIntMath::ringOrientationSign(array_reverse($ccwGlobal)));
  }

  /**
   * Tests dot product sign across huge vectors.
   *
   * @covers ::dotSign
   */
  public function testDotSignLargeVectors(): void {
    $this->assertSame(1, ExactIntMath::dotSign(3600000000, 1800000000, 3600000000, 1800000000));
    $this->assertSame(-1, ExactIntMath::dotSign(3600000000, 1800000000, -3600000000, -1800000000));
    $this->assertSame(0, ExactIntMath::dotSign(3600000000, 1800000000, -1800000000, 3600000000));
  }

  /**
   * Tests segment crossing, collinear overlap, and point-on-segment checks.
   *
   * @covers ::segmentsCrossProperly
   * @covers ::segmentsIntersect
   * @covers ::segmentsOverlapCollinearly
   * @covers ::pointOnSegment
   * @covers ::pointStrictlyOnSegment
   */
  public function testSegmentPredicates(): void {
    $this->assertTrue(ExactIntMath::segmentsCrossProperly(0, 0, 10, 10, 0, 10, 10, 0));
    // Touching at endpoint is NOT a proper crossing, but IS an intersection.
    $this->assertFalse(ExactIntMath::segmentsCrossProperly(0, 0, 10, 0, 10, 0, 10, 10));
    $this->assertTrue(ExactIntMath::segmentsIntersect(0, 0, 10, 0, 10, 0, 10, 10));
    // Collinear positive-length overlap vs endpoint touch.
    $this->assertTrue(ExactIntMath::segmentsOverlapCollinearly(0, 0, 10, 0, 5, 0, 15, 0));
    $this->assertFalse(ExactIntMath::segmentsOverlapCollinearly(0, 0, 10, 0, 10, 0, 20, 0));
    // Point on segment vs strictly on segment.
    $this->assertTrue(ExactIntMath::pointOnSegment(0, 0, 10, 10, 0, 0));
    $this->assertFalse(ExactIntMath::pointStrictlyOnSegment(0, 0, 10, 10, 0, 0));
    $this->assertTrue(ExactIntMath::pointStrictlyOnSegment(0, 0, 10, 10, 5, 5));
  }

}
