<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_fastmap\Unit;

use Drupal\markaspot_fastmap\Validation\WorkspaceBoundary;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests explicit boundary validation and 10 km fallback circle resolution.
 */
#[Group('markaspot_fastmap')]
final class WorkspaceBoundaryTest extends UnitTestCase {

  /**
   * Invalid explicit inputs fail with a recoverable validation exception.
   */
  #[DataProvider('invalidBoundaries')]
  public function testRejectsUnresolvedArea(mixed $boundary): void {
    $this->expectException(\InvalidArgumentException::class);
    WorkspaceBoundary::validate($boundary);
  }

  /**
   * Geocoding failures, point results and malformed/oversized geometries.
   */
  public static function invalidBoundaries(): array {
    return [
      [NULL], [[]], [['type' => 'Point', 'coordinates' => [12, 50]]],
      [['type' => 'Polygon', 'coordinates' => []]],
      [['type' => 'Polygon', 'coordinates' => [[[181, 50], [12, 50], [12, 51], [181, 50]]]]],
      [['type' => 'Polygon', 'coordinates' => [array_fill(0, 60000, [12.12345678, 50.12345678])]]],
    ];
  }

  /**
   * Explicit non-NULL malformed geometries still fail even with valid coords.
   */
  #[DataProvider('invalidExplicitBoundaries')]
  public function testResolveRejectsMalformedExplicitBoundaryEvenWithValidCoordinates(mixed $boundary): void {
    $this->expectException(\InvalidArgumentException::class);
    WorkspaceBoundary::resolve($boundary, 50.9, 6.9);
  }

  /**
   * Malformed non-NULL boundary values.
   */
  public static function invalidExplicitBoundaries(): array {
    return [
      [[]],
      [['type' => 'Point', 'coordinates' => [6.9, 50.9]]],
      [['type' => 'Polygon', 'coordinates' => []]],
      [['type' => 'Polygon', 'coordinates' => [[[181, 50], [12, 50], [12, 51], [181, 50]]]]],
    ];
  }

  /**
   * Missing boundary with missing, zero, or out-of-range coordinates fails.
   */
  #[DataProvider('invalidFallbackCoordinates')]
  public function testResolveRejectsMissingBoundaryWithoutValidCoordinates(?float $lat, ?float $lng): void {
    $this->expectException(\InvalidArgumentException::class);
    WorkspaceBoundary::resolve(NULL, $lat, $lng);
  }

  /**
   * Invalid fallback coordinate pairs.
   */
  public static function invalidFallbackCoordinates(): array {
    return [
      'both null' => [NULL, NULL],
      'null lat' => [NULL, 6.9],
      'null lng' => [50.9, NULL],
      'null island' => [0.0, 0.0],
      'lat above 90' => [90.1, 6.9],
      'lat below -90' => [-90.1, 6.9],
      'lng above 180' => [50.9, 180.1],
      'lng below -180' => [50.9, -180.1],
      'nan lat' => [NAN, 6.9],
      'inf lng' => [50.9, INF],
    ];
  }

  /**
   * Missing boundary with valid coordinates yields a 10 km fallback circle.
   */
  public function testResolveBuildsTenKmFallbackCircleWhenBoundaryIsNull(): void {
    $resolved = WorkspaceBoundary::resolve(NULL, 50.9, 6.9);
    $this->assertTrue($resolved['used_fallback']);
    $geometry = $resolved['geometry'];
    $this->assertSame('Polygon', $geometry['type']);
    $ring = $geometry['coordinates'][0];
    $this->assertCount(33, $ring);
    $this->assertSame($ring[0], $ring[32]);

    $lats = array_column($ring, 1);
    $lngs = array_column($ring, 0);
    // 10 km is ~0.09009 degrees latitude.
    $this->assertEqualsWithDelta(10.0 / 111.0, max($lats) - 50.9, 0.001);
    $this->assertEqualsWithDelta(10.0 / 111.0, 50.9 - min($lats), 0.001);
    $this->assertGreaterThan(6.9, max($lngs));
    $this->assertLessThan(6.9, min($lngs));
  }

  /**
   * Fallback circles near the antimeridian or poles clamp inside WGS84 bounds.
   */
  public function testResolveClampsFallbackCircleNearWorldEdges(): void {
    $resolved = WorkspaceBoundary::resolve(NULL, 89.95, 179.98);
    $this->assertTrue($resolved['used_fallback']);
    foreach ($resolved['geometry']['coordinates'][0] as [$lng, $lat]) {
      $this->assertGreaterThanOrEqual(-180.0, $lng);
      $this->assertLessThanOrEqual(180.0, $lng);
      $this->assertGreaterThanOrEqual(-90.0, $lat);
      $this->assertLessThanOrEqual(90.0, $lat);
    }
  }

  /**
   * Explicit valid boundary is preserved without triggering fallback.
   */
  public function testResolvePreservesExplicitBoundary(): void {
    $boundary = [
      'type' => 'Polygon',
      'coordinates' => [[[6.8, 50.8], [7.0, 50.8], [7.0, 51.0], [6.8, 50.8]]],
    ];
    $resolved = WorkspaceBoundary::resolve($boundary, 50.9, 6.9);
    $this->assertFalse($resolved['used_fallback']);
    $this->assertSame($boundary, $resolved['geometry']);
  }

  /**
   * Large city outlines above the old UI cap retain their exact shape.
   */
  public function testPreservesLargeMunicipalMultipolygonAndHoles(): void {
    $ring = [];
    for ($i = 0; $i < 6000; $i++) {
      $angle = 2 * M_PI * $i / 6000;
      $ring[] = [12.0 + cos($angle), 50.0 + sin($angle)];
    }
    $ring[] = $ring[0];
    $boundary = [
      'type' => 'MultiPolygon',
      'coordinates' => [[$ring, [[12.0, 50.0], [12.1, 50.0], [12.1, 50.1], [12.0, 50.0]]]],
    ];
    $this->assertGreaterThan(100000, strlen(json_encode($boundary)));
    $this->assertSame($boundary, WorkspaceBoundary::validate($boundary));
  }

}
