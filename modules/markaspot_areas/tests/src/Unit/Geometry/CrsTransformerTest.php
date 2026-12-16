<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_areas\Unit\Geometry;

use Drupal\markaspot_areas\Geometry\CrsTransformer;
use Drupal\markaspot_areas\Geometry\GeometryException;
use Drupal\Tests\UnitTestCase;

/**
 * Tests CRS allowlist enforcement and ETRS89/UTM -> WGS84 transformation.
 *
 * @group markaspot_areas
 * @coversDefaultClass \Drupal\markaspot_areas\Geometry\CrsTransformer
 */
class CrsTransformerTest extends UnitTestCase {

  /**
   * Transformer under test.
   *
   * @var \Drupal\markaspot_areas\Geometry\CrsTransformer
   */
  private CrsTransformer $transformer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->transformer = new CrsTransformer();
  }

  /**
   * Tests allowlisted CRS resolution.
   *
   * @covers ::resolveCrs
   */
  public function testResolveAllowedCrsValues(): void {
    $this->assertSame(CrsTransformer::CRS_WGS84, $this->transformer->resolveCrs(['type' => 'FeatureCollection']));
    $this->assertSame(CrsTransformer::CRS_WGS84, $this->transformer->resolveCrs([
      'crs' => ['type' => 'name', 'properties' => ['name' => 'urn:ogc:def:crs:OGC:1.3:CRS84']],
    ]));
    $this->assertSame(CrsTransformer::CRS_UTM32N, $this->transformer->resolveCrs([
      'crs' => ['type' => 'name', 'properties' => ['name' => 'urn:ogc:def:crs:EPSG::25832']],
    ]));
    $this->assertSame(CrsTransformer::CRS_UTM33N, $this->transformer->resolveCrs([
      'crs' => ['type' => 'name', 'properties' => ['name' => 'EPSG:25833']],
    ]));
  }

  /**
   * Tests that unknown or malformed CRS declarations are rejected.
   *
   * @covers ::resolveCrs
   */
  public function testRejectsUnsupportedCrs(): void {
    $this->expectException(GeometryException::class);
    try {
      $this->transformer->resolveCrs([
        'crs' => ['type' => 'name', 'properties' => ['name' => 'urn:ogc:def:crs:EPSG::3857']],
      ]);
    }
    catch (GeometryException $e) {
      $this->assertSame('unsupported_crs', $e->getErrorCode());
      throw $e;
    }
  }

  /**
   * Tests that WGS84 refuses UTM-like meter values instead of guessing a zone.
   *
   * @covers ::toWgs84
   */
  public function testWgs84DoesNotGuessUtmZone(): void {
    $this->expectException(GeometryException::class);
    try {
      $this->transformer->toWgs84(330584.4, 5689935.6, CrsTransformer::CRS_WGS84);
    }
    catch (GeometryException $e) {
      $this->assertSame('coordinate_out_of_range', $e->getErrorCode());
      throw $e;
    }
  }

  /**
   * Tests inverse UTM 32N/33N accuracy against independent GRS80 references.
   *
   * Accuracy target: <= 1 mm (~9e-9 degrees latitude / ~1.4e-8 degrees
   * longitude) numerical discrepancy before grid quantization.
   *
   * @dataProvider utmReferenceProvider
   * @covers ::toWgs84
   */
  public function testUtmToWgs84MatchesReferenceWithinOneMillimeter(
    string $crs,
    float $easting,
    float $northing,
    float $expectedLng,
    float $expectedLat,
  ): void {
    [$lng, $lat] = $this->transformer->toWgs84($easting, $northing, $crs);

    // 1 mm on Earth is ~9.0e-9 deg latitude and ~1.4e-8 deg longitude at 50N.
    $latDiffMeters = abs($lat - $expectedLat) * 111320.0;
    $lngDiffMeters = abs($lng - $expectedLng) * 111320.0 * cos(deg2rad($expectedLat));

    $this->assertLessThan(0.001, $latDiffMeters, sprintf('Latitude error %.6f m exceeds 1 mm.', $latDiffMeters));
    $this->assertLessThan(0.001, $lngDiffMeters, sprintf('Longitude error %.6f m exceeds 1 mm.', $lngDiffMeters));
  }

  /**
   * Independent GRS80 UTM 32N and 33N reference coordinates (including edges).
   *
   * @return array<string, array{0: string, 1: float, 2: float, 3: float, 4: float}>
   *   Test cases.
   */
  public static function utmReferenceProvider(): array {
    return [
      'zone 32N central meridian' => [
        CrsTransformer::CRS_UTM32N,
        500000.000000,
        5538630.702744,
        9.0,
        50.0,
      ],
      'zone 32N west edge 6E' => [
        CrsTransformer::CRS_UTM32N,
        291054.347070,
        5691908.508115,
        6.0,
        51.34,
      ],
      'zone 32N mid-west' => [
        CrsTransformer::CRS_UTM32N,
        330584.409095,
        5689935.621177,
        6.5678901,
        51.3354321,
      ],
      'zone 32N east edge 12E' => [
        CrsTransformer::CRS_UTM32N,
        723190.557267,
        5335669.583218,
        12.0,
        48.1351,
      ],
      'zone 32N north' => [
        CrsTransformer::CRS_UTM32N,
        403574.199280,
        6073567.496681,
        7.5,
        54.8,
      ],
      'zone 33N central meridian' => [
        CrsTransformer::CRS_UTM33N,
        500000.000000,
        5816652.006336,
        15.0,
        52.5,
      ],
      'zone 33N west edge 12E' => [
        CrsTransformer::CRS_UTM33N,
        296467.305841,
        5823106.839106,
        12.0,
        52.52,
      ],
      'zone 33N mid' => [
        CrsTransformer::CRS_UTM33N,
        391776.158022,
        5820073.117823,
        13.404954,
        52.520008,
      ],
      'zone 33N east edge 18E' => [
        CrsTransformer::CRS_UTM33N,
        694966.848492,
        6026613.217457,
        18.0,
        54.35,
      ],
    ];
  }

  /**
   * Tests that out-of-range UTM coordinates (e.g. swapped axes) are rejected.
   *
   * @covers ::toWgs84
   */
  public function testRejectsSwappedUtmCoordinates(): void {
    $this->expectException(GeometryException::class);
    try {
      $this->transformer->toWgs84(5689935.6, 330584.4, CrsTransformer::CRS_UTM32N);
    }
    catch (GeometryException $e) {
      $this->assertSame('coordinate_out_of_range', $e->getErrorCode());
      throw $e;
    }
  }

  /**
   * Tests 7-decimal grid quantization.
   *
   * @covers ::quantizeToGrid
   */
  public function testQuantizeToGrid(): void {
    $this->assertSame([65678901, 513354321], $this->transformer->quantizeToGrid(6.56789014, 51.33543206));
    $this->assertSame([-1800000000, -900000000], $this->transformer->quantizeToGrid(-180.0, -90.0));
  }

}
