<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Geometry;

/**
 * Converts allowlisted coordinate reference systems to WGS84 ([lng, lat]).
 *
 * Explicitly supports:
 * - RFC 7946 WGS84 (absent CRS, EPSG:4326, OGC CRS84)
 * - EPSG:25832 (ETRS89 / UTM zone 32N)
 * - EPSG:25833 (ETRS89 / UTM zone 33N)
 *
 * Inverse Transverse Mercator uses the 4th-order series expansion on the
 * GRS80 ellipsoid (matching PROJ etmerc to sub-millimeter precision before
 * ETRS89/WGS84 identification per EPSG:1149). No coordinate-range guessing is
 * performed for unknown or omitted UTM CRS declarations.
 */
final class CrsTransformer {

  /**
   * Canonical CRS identifiers.
   */
  public const CRS_WGS84 = 'EPSG:4326';
  public const CRS_UTM32N = 'EPSG:25832';
  public const CRS_UTM33N = 'EPSG:25833';

  /**
   * GRS80 semi-major axis in meters.
   */
  private const GRS80_A = 6378137.0;

  /**
   * GRS80 inverse flattening.
   */
  private const GRS80_INV_F = 298.257222101;

  /**
   * UTM scale factor at central meridian.
   */
  private const UTM_K0 = 0.9996;

  /**
   * UTM false easting in meters.
   */
  private const UTM_E0 = 500000.0;

  /**
   * Allowed UTM easting range in meters (guards swapped/corrupt values).
   */
  private const MIN_UTM_EASTING = 100000.0;
  private const MAX_UTM_EASTING = 900000.0;

  /**
   * Allowed UTM northern hemisphere northing range in meters.
   */
  private const MIN_UTM_NORTHING = 0.0;
  private const MAX_UTM_NORTHING = 10000000.0;

  /**
   * Allowlisted raw CRS strings mapped to canonical CRS constants.
   *
   * @var array<string, string>
   */
  private const ALLOWLIST = [
    'epsg:4326' => self::CRS_WGS84,
    'urn:ogc:def:crs:epsg::4326' => self::CRS_WGS84,
    'urn:ogc:def:crs:ogc:1.3:crs84' => self::CRS_WGS84,
    'urn:ogc:def:crs:ogc:2:84' => self::CRS_WGS84,
    'crs84' => self::CRS_WGS84,
    'ogc:crs84' => self::CRS_WGS84,
    'epsg:25832' => self::CRS_UTM32N,
    'urn:ogc:def:crs:epsg::25832' => self::CRS_UTM32N,
    'urn:ogc:def:crs:epsg:6.9:25832' => self::CRS_UTM32N,
    'epsg:25833' => self::CRS_UTM33N,
    'urn:ogc:def:crs:epsg::25833' => self::CRS_UTM33N,
    'urn:ogc:def:crs:epsg:6.9:25833' => self::CRS_UTM33N,
  ];

  /**
   * Precomputed GRS80 rectifying radius A.
   *
   * @var float
   */
  private float $rectifyingRadius;

  /**
   * Inverse transverse Mercator series coefficients beta1..beta4.
   *
   * @var array{1: float, 2: float, 3: float, 4: float}
   */
  private array $beta;

  /**
   * Conformal-to-geodetic coefficients delta1..delta4.
   *
   * @var array{1: float, 2: float, 3: float, 4: float}
   */
  private array $delta;

  /**
   * Constructs a CrsTransformer and precomputes GRS80 series constants.
   */
  public function __construct() {
    $f = 1.0 / self::GRS80_INV_F;
    $n = $f / (2.0 - $f);
    $n2 = $n * $n;
    $n3 = $n2 * $n;
    $n4 = $n2 * $n2;
    $n6 = $n4 * $n2;

    $this->rectifyingRadius = (self::GRS80_A / (1.0 + $n))
      * (1.0 + ($n2 / 4.0) + ($n4 / 64.0) + ($n6 / 256.0));

    $this->beta = [
      1 => (0.5 * $n) - ((2.0 / 3.0) * $n2) + ((37.0 / 96.0) * $n3) - ((1.0 / 360.0) * $n4),
      2 => ((1.0 / 48.0) * $n2) + ((1.0 / 15.0) * $n3) - ((437.0 / 1440.0) * $n4),
      3 => ((17.0 / 480.0) * $n3) - ((37.0 / 840.0) * $n4),
      4 => (4397.0 / 161280.0) * $n4,
    ];

    $this->delta = [
      1 => (2.0 * $n) - ((2.0 / 3.0) * $n2) - (2.0 * $n3) + ((116.0 / 45.0) * $n4),
      2 => ((7.0 / 3.0) * $n2) - ((8.0 / 5.0) * $n3) - ((227.0 / 45.0) * $n4),
      3 => ((56.0 / 15.0) * $n3) - ((136.0 / 35.0) * $n4),
      4 => (4279.0 / 630.0) * $n4,
    ];
  }

  /**
   * Resolves the canonical CRS from a GeoJSON document array.
   *
   * @param array<string, mixed> $geoJson
   *   Decoded GeoJSON root object.
   *
   * @return string
   *   One of CRS_WGS84, CRS_UTM32N, or CRS_UTM33N.
   *
   * @throws \Drupal\markaspot_areas\Geometry\GeometryException
   *   When an unsupported or malformed CRS object is declared.
   */
  public function resolveCrs(array $geoJson): string {
    if (!array_key_exists('crs', $geoJson) || $geoJson['crs'] === NULL) {
      return self::CRS_WGS84;
    }

    $crs = $geoJson['crs'];
    if (!is_array($crs)) {
      throw new GeometryException('unsupported_crs', 'GeoJSON "crs" property must be an object.');
    }

    $type = $crs['type'] ?? '';
    $name = $crs['properties']['name'] ?? NULL;
    if ($type !== 'name' || !is_string($name) || trim($name) === '') {
      throw new GeometryException('unsupported_crs', 'GeoJSON "crs" must declare a named CRS via properties.name.');
    }

    $normalized = strtolower(trim($name));
    if (!isset(self::ALLOWLIST[$normalized])) {
      throw new GeometryException(
        'unsupported_crs',
        sprintf('Unsupported coordinate reference system "%s". Allowed: WGS84 (EPSG:4326), EPSG:25832, EPSG:25833.', $name)
      );
    }

    return self::ALLOWLIST[$normalized];
  }

  /**
   * Transforms a single coordinate pair from the given CRS to WGS84 degrees.
   *
   * @param float $x
   *   Longitude (WGS84) or Easting in meters (UTM).
   * @param float $y
   *   Latitude (WGS84) or Northing in meters (UTM).
   * @param string $crs
   *   Canonical CRS identifier from resolveCrs().
   * @param int|null $featureIndex
   *   Optional zero-based feature index for error attribution.
   *
   * @return array{0: float, 1: float}
   *   Normalized [longitude, latitude] in WGS84 degrees.
   *
   * @throws \Drupal\markaspot_areas\Geometry\GeometryException
   *   When coordinates are non-finite or out of valid bounds.
   */
  public function toWgs84(float $x, float $y, string $crs, ?int $featureIndex = NULL): array {
    if (!is_finite($x) || !is_finite($y)) {
      throw new GeometryException('invalid_coordinate', 'Coordinate values must be finite numbers.', $featureIndex);
    }

    if ($crs === self::CRS_WGS84) {
      if ($x < -180.0 || $x > 180.0 || $y < -90.0 || $y > 90.0) {
        throw new GeometryException(
          'coordinate_out_of_range',
          sprintf('WGS84 coordinate [%s, %s] is outside [-180..180, -90..90]. If the file uses UTM coordinates, declare EPSG:25832 or EPSG:25833 explicitly.', $x, $y),
          $featureIndex
        );
      }
      return [$x, $y];
    }

    if ($crs === self::CRS_UTM32N || $crs === self::CRS_UTM33N) {
      $zone = $crs === self::CRS_UTM32N ? 32 : 33;
      return $this->utmToWgs84($x, $y, $zone, $featureIndex);
    }

    throw new GeometryException('unsupported_crs', sprintf('Unsupported CRS "%s".', $crs), $featureIndex);
  }

  /**
   * Converts a WGS84 [lng, lat] pair to the 7-decimal integer grid.
   *
   * @param float $lng
   *   Longitude in degrees.
   * @param float $lat
   *   Latitude in degrees.
   * @param int|null $featureIndex
   *   Optional feature index for error reporting.
   *
   * @return array{0: int, 1: int}
   *   Grid coordinates [x, y] scaled by GeoLimits::GRID_SCALE.
   */
  public function quantizeToGrid(float $lng, float $lat, ?int $featureIndex = NULL): array {
    if (!is_finite($lng) || !is_finite($lat) || $lng < -180.0 || $lng > 180.0 || $lat < -90.0 || $lat > 90.0) {
      throw new GeometryException('coordinate_out_of_range', 'WGS84 coordinate is out of range.', $featureIndex);
    }

    $gx = (int) round($lng * GeoLimits::GRID_SCALE);
    $gy = (int) round($lat * GeoLimits::GRID_SCALE);

    if ($gx < GeoLimits::MIN_LNG_GRID || $gx > GeoLimits::MAX_LNG_GRID
      || $gy < GeoLimits::MIN_LAT_GRID || $gy > GeoLimits::MAX_LAT_GRID) {
      throw new GeometryException('coordinate_out_of_range', 'Quantized grid coordinate exceeds WGS84 bounds.', $featureIndex);
    }

    return [$gx, $gy];
  }

  /**
   * Inverse Transverse Mercator (ETRS89/UTM zone 32N or 33N) to WGS84 degrees.
   *
   * @param float $easting
   *   UTM Easting in meters.
   * @param float $northing
   *   UTM Northing in meters.
   * @param int $zone
   *   UTM zone number (32 or 33).
   * @param int|null $featureIndex
   *   Optional feature index for error attribution.
   *
   * @return array{0: float, 1: float}
   *   [longitude, latitude] in degrees.
   */
  private function utmToWgs84(float $easting, float $northing, int $zone, ?int $featureIndex = NULL): array {
    if ($easting < self::MIN_UTM_EASTING || $easting > self::MAX_UTM_EASTING
      || $northing < self::MIN_UTM_NORTHING || $northing > self::MAX_UTM_NORTHING) {
      throw new GeometryException(
        'coordinate_out_of_range',
        sprintf('UTM zone %dN coordinate [%s, %s] is outside expected bounds ([100000..900000], [0..10000000]).', $zone, $easting, $northing),
        $featureIndex
      );
    }

    $scaleA = self::UTM_K0 * $this->rectifyingRadius;
    $xi = $northing / $scaleA;
    $eta = ($easting - self::UTM_E0) / $scaleA;

    $xiPrime = $xi;
    $etaPrime = $eta;
    for ($j = 1; $j <= 4; $j++) {
      $twoJ = 2.0 * $j;
      $xiPrime -= $this->beta[$j] * sin($twoJ * $xi) * cosh($twoJ * $eta);
      $etaPrime -= $this->beta[$j] * cos($twoJ * $xi) * sinh($twoJ * $eta);
    }

    $sinXiPrime = sin($xiPrime);
    $coshEtaPrime = cosh($etaPrime);
    $ratio = max(-1.0, min(1.0, $sinXiPrime / $coshEtaPrime));
    $chi = asin($ratio);

    $latRad = $chi;
    for ($j = 1; $j <= 4; $j++) {
      $latRad += $this->delta[$j] * sin(2.0 * $j * $chi);
    }

    $centralMeridianRad = deg2rad((float) (($zone * 6) - 183));
    $lngRad = $centralMeridianRad + atan2(sinh($etaPrime), cos($xiPrime));

    $lng = rad2deg($lngRad);
    $lat = rad2deg($latRad);

    if (!is_finite($lng) || !is_finite($lat) || $lng < -180.0 || $lng > 180.0 || $lat < -90.0 || $lat > 90.0) {
      throw new GeometryException('coordinate_out_of_range', 'Transformed UTM coordinate exceeded WGS84 bounds.', $featureIndex);
    }

    return [$lng, $lat];
  }

}
