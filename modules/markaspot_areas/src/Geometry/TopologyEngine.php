<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Geometry;

/**
 * Pure-PHP exact integer-grid topology engine for polygons with holes.
 *
 * Implements:
 * - Sweep-line ring validation (closure, zero area, backtracking, self-touch,
 *   self-intersection) with hard comparison budget protection.
 * - Hole and MultiPolygon component validation.
 * - Four-state point classification (OUTSIDE, INSIDE, OUTER_BOUNDARY,
 *   HOLE_BOUNDARY) with zero floating-point division.
 * - Exact DE-9IM T******** interior-intersection detection between valid
 *   geometries (catches crossings, containment, identical polygons, chords,
 *   T-junctions, and same-direction shared edges while permitting shared
 *   boundaries and four-way vertices between adjacent partitions).
 */
final class TopologyEngine {

  /**
   * Resource limits including the segment-pair comparison budget.
   *
   * @var \Drupal\markaspot_areas\Geometry\GeoLimits
   */
  private GeoLimits $limits;

  /**
   * Constructs a TopologyEngine.
   *
   * @param \Drupal\markaspot_areas\Geometry\GeoLimits|null $limits
   *   Optional custom limits; defaults to GeoLimits defaults.
   */
  public function __construct(?GeoLimits $limits = NULL) {
    $this->limits = $limits ?? new GeoLimits();
  }

  /**
   * Validates and canonically orients a raw list of integer-grid polygons.
   *
   * Exterior rings are oriented counter-clockwise; hole rings clockwise.
   *
   * @param array<int, array<int, array<int, array{0: int, 1: int}>>> $rawPolygons
   *   List of polygons, each a list of closed rings (ring 0 = exterior).
   * @param int $comparisons
   *   Running segment comparison counter updated by reference.
   * @param int|null $featureIndex
   *   Optional feature index for error reporting.
   *
   * @return array<int, array<int, array<int, array{0: int, 1: int}>>>
   *   Validated, canonically oriented polygons.
   *
   * @throws \Drupal\markaspot_areas\Geometry\GeometryException
   *   When any ring, hole, or multi-polygon component fails topology checks.
   */
  public function validateAndOrientPolygons(array $rawPolygons, int &$comparisons = 0, ?int $featureIndex = NULL): array {
    if ($rawPolygons === []) {
      throw new GeometryException('empty_geometry', 'Geometry contains no polygons.', $featureIndex);
    }

    $orientedPolygons = [];
    foreach ($rawPolygons as $polyIdx => $rawRings) {
      if ($rawRings === []) {
        throw new GeometryException('empty_polygon', sprintf('Polygon %d contains no rings.', $polyIdx), $featureIndex);
      }

      // 1. Validate and orient exterior ring CCW.
      $outer = $this->validateSimpleRing($rawRings[0], $comparisons, $featureIndex);
      if (ExactIntMath::ringOrientationSign($outer) < 0) {
        $outer = array_reverse($outer);
      }

      // 2. Validate and orient holes CW, strictly inside exterior and disjoint.
      $holes = [];
      $holeBboxes = [];
      $outerBbox = $this->computeRingBbox($outer);
      $ringCount = count($rawRings);
      for ($r = 1; $r < $ringCount; $r++) {
        $hole = $this->validateSimpleRing($rawRings[$r], $comparisons, $featureIndex);
        if (ExactIntMath::ringOrientationSign($hole) > 0) {
          $hole = array_reverse($hole);
        }

        $hBbox = $this->computeRingBbox($hole);
        if ($hBbox[0] < $outerBbox[0] || $hBbox[2] > $outerBbox[2]
          || $hBbox[1] < $outerBbox[1] || $hBbox[3] > $outerBbox[3]) {
          throw new GeometryException('hole_outside_exterior', 'Polygon hole extends outside its exterior ring.', $featureIndex);
        }

        if ($this->ringsShareAnyIntersection($outer, $hole, $comparisons, $featureIndex)) {
          throw new GeometryException('hole_intersects_exterior', 'Polygon hole touches or crosses its exterior ring.', $featureIndex);
        }

        if ($this->classifyPointAgainstRing($hole[0][0], $hole[0][1], $outer, 1, $comparisons, $featureIndex) !== PointClassification::Inside) {
          throw new GeometryException('hole_outside_exterior', 'Polygon hole lies outside its exterior ring.', $featureIndex);
        }

        // Check pairwise disjointness with previous holes.
        foreach ($holes as $prevIdx => $prevHole) {
          $pBbox = $holeBboxes[$prevIdx];
          if ($this->bboxesOverlapInclusive($hBbox, $pBbox)) {
            if ($this->ringsShareAnyIntersection($hole, $prevHole, $comparisons, $featureIndex)) {
              throw new GeometryException('overlapping_holes', 'Polygon holes intersect or touch each other.', $featureIndex);
            }
            if ($this->classifyPointAgainstRing($hole[0][0], $hole[0][1], $prevHole, 1, $comparisons, $featureIndex) === PointClassification::Inside
              || $this->classifyPointAgainstRing($prevHole[0][0], $prevHole[0][1], $hole, 1, $comparisons, $featureIndex) === PointClassification::Inside) {
              throw new GeometryException('nested_holes', 'Polygon contains nested holes.', $featureIndex);
            }
          }
        }

        $holes[] = $hole;
        $holeBboxes[] = $hBbox;
      }

      $orientedPolygons[] = array_merge([$outer], $holes);
    }

    // 3. MultiPolygon component check: interiors must be pairwise disjoint.
    $polyCount = count($orientedPolygons);
    if ($polyCount > 1) {
      $polyBboxes = array_map(fn(array $rings): array => $this->computeRingBbox($rings[0]), $orientedPolygons);
      for ($i = 0; $i < $polyCount; $i++) {
        for ($j = $i + 1; $j < $polyCount; $j++) {
          if (!$this->bboxesOverlapInclusive($polyBboxes[$i], $polyBboxes[$j])) {
            continue;
          }
          if ($this->polygonsHaveOverlappingInteriors($orientedPolygons[$i], $orientedPolygons[$j], $comparisons, $featureIndex)) {
            throw new GeometryException(
              'multipolygon_component_overlap',
              sprintf('MultiPolygon components %d and %d have overlapping interiors.', $i, $j),
              $featureIndex
            );
          }
        }
      }
    }

    return $orientedPolygons;
  }

  /**
   * Classifies a grid point [px, py] against a NormalizedGeometry.
   *
   * @param int $px
   *   Point longitude on the integer grid.
   * @param int $py
   *   Point latitude on the integer grid.
   * @param \Drupal\markaspot_areas\Geometry\NormalizedGeometry $geometry
   *   The normalized area geometry.
   *
   * @return \Drupal\markaspot_areas\Geometry\PointClassification
   *   One of OUTSIDE, INSIDE, OUTER_BOUNDARY, HOLE_BOUNDARY.
   */
  public function classifyPoint(int $px, int $py, NormalizedGeometry $geometry): PointClassification {
    $bbox = $geometry->bbox;
    if ($px < $bbox[0] || $px > $bbox[2] || $py < $bbox[1] || $py > $bbox[3]) {
      return PointClassification::Outside;
    }

    $hitOuterBoundary = FALSE;
    $hitHoleBoundary = FALSE;

    foreach ($geometry->polygons as $pIdx => $rings) {
      $pBbox = $geometry->polygonBboxes[$pIdx];
      if ($px < $pBbox[0] || $px > $pBbox[2] || $py < $pBbox[1] || $py > $pBbox[3]) {
        continue;
      }

      $res = $this->classifyPointInPolygon($px, $py, $rings, 1, $geometry->ringBboxes[$pIdx]);
      if ($res === PointClassification::Inside) {
        return PointClassification::Inside;
      }
      if ($res === PointClassification::OuterBoundary) {
        $hitOuterBoundary = TRUE;
      }
      elseif ($res === PointClassification::HoleBoundary) {
        $hitHoleBoundary = TRUE;
      }
    }

    if ($hitOuterBoundary) {
      return PointClassification::OuterBoundary;
    }
    if ($hitHoleBoundary) {
      return PointClassification::HoleBoundary;
    }
    return PointClassification::Outside;
  }

  /**
   * Tests DE-9IM T******** (non-empty open interior intersection) of two areas.
   *
   * Returns TRUE if and only if Int(A) intersect Int(B) is non-empty.
   * Adjacent polygons sharing boundary edges or vertices (including four-way
   * junctions) return FALSE.
   *
   * @param \Drupal\markaspot_areas\Geometry\NormalizedGeometry $a
   *   First validated geometry.
   * @param \Drupal\markaspot_areas\Geometry\NormalizedGeometry $b
   *   Second validated geometry.
   * @param int $comparisons
   *   Running comparison budget counter updated by reference.
   *
   * @return bool
   *   TRUE when the open interiors intersect.
   */
  public function hasOverlappingInteriors(NormalizedGeometry $a, NormalizedGeometry $b, int &$comparisons = 0): bool {
    if (!$this->bboxesOverlapStrictly($a->bbox, $b->bbox)) {
      return FALSE;
    }

    foreach ($a->polygons as $i => $polyA) {
      $bboxA = $a->polygonBboxes[$i];
      foreach ($b->polygons as $j => $polyB) {
        $bboxB = $b->polygonBboxes[$j];
        if (!$this->bboxesOverlapStrictly($bboxA, $bboxB)) {
          continue;
        }
        if ($this->polygonsHaveOverlappingInteriors($polyA, $polyB, $comparisons, NULL)) {
          return TRUE;
        }
      }
    }

    return FALSE;
  }

  /**
   * Validates a single closed grid ring for simplicity and non-zero area.
   *
   * @param array<int, array{0: int, 1: int}> $ring
   *   Closed ring (first and last vertex identical).
   * @param int $comparisons
   *   Running segment comparison counter.
   * @param int|null $featureIndex
   *   Optional feature index.
   *
   * @return array<int, array{0: int, 1: int}>
   *   Deduplicated closed ring.
   */
  private function validateSimpleRing(array $ring, int &$comparisons, ?int $featureIndex): array {
    $rawCount = count($ring);
    if ($rawCount < 4) {
      throw new GeometryException('ring_too_short', 'Linear ring must have at least 4 positions.', $featureIndex);
    }

    if ($ring[0][0] !== $ring[$rawCount - 1][0] || $ring[0][1] !== $ring[$rawCount - 1][1]) {
      throw new GeometryException('unclosed_ring', 'Linear ring first and last position must be identical.', $featureIndex);
    }

    // Remove consecutive duplicate grid points caused by rounding.
    $clean = [$ring[0]];
    for ($i = 1; $i < $rawCount; $i++) {
      $prev = $clean[count($clean) - 1];
      if ($ring[$i][0] !== $prev[0] || $ring[$i][1] !== $prev[1]) {
        $clean[] = $ring[$i];
      }
    }

    // Ensure closing point remains explicit.
    if (count($clean) < 4 || $clean[0][0] !== $clean[count($clean) - 1][0] || $clean[0][1] !== $clean[count($clean) - 1][1]) {
      throw new GeometryException('collapsed_ring', 'Linear ring collapsed to fewer than 3 distinct vertices on the precision grid.', $featureIndex);
    }

    $edgeCount = count($clean) - 1;

    // Detect repeated vertices (figure-8 / self-touching vertex).
    $seen = [];
    for ($i = 0; $i < $edgeCount; $i++) {
      $key = $clean[$i][0] . ':' . $clean[$i][1];
      if (isset($seen[$key])) {
        throw new GeometryException('self_touching_ring', 'Linear ring repeats a vertex (self-touching ring).', $featureIndex);
      }
      $seen[$key] = TRUE;
    }

    // Detect 180-degree backtracking on adjacent edges.
    for ($i = 0; $i < $edgeCount; $i++) {
      $prevIdx = ($i === 0) ? $edgeCount - 1 : $i - 1;
      $a = $clean[$prevIdx];
      $b = $clean[$i];
      $c = $clean[$i + 1];
      if (ExactIntMath::orient2d($a[0], $a[1], $b[0], $b[1], $c[0], $c[1]) === 0
        && ExactIntMath::dotSign($b[0] - $a[0], $b[1] - $a[1], $c[0] - $b[0], $c[1] - $b[1]) < 0) {
        throw new GeometryException('backtracking_ring', 'Linear ring contains a backtracking (folded) edge.', $featureIndex);
      }
    }

    // Sweep-line check for non-adjacent edge intersections (before zero-area
    // check so symmetric bowties report self_intersecting_ring accurately).
    $edges = $this->buildSortedEdges($clean);
    $active = [];
    foreach ($edges as $edge) {
      $nextActive = [];
      foreach ($active as $other) {
        if ($other['maxX'] < $edge['minX']) {
          continue;
        }
        $nextActive[] = $other;
        $this->chargeComparison($comparisons, $featureIndex);

        if ($edge['maxY'] < $other['minY'] || $other['maxY'] < $edge['minY']) {
          continue;
        }

        $diff = abs($edge['idx'] - $other['idx']);
        if ($diff === 1 || $diff === $edgeCount - 1) {
          continue;
        }

        if (ExactIntMath::segmentsIntersect(
          $edge['ax'],
          $edge['ay'],
          $edge['bx'],
          $edge['by'],
          $other['ax'],
          $other['ay'],
          $other['bx'],
          $other['by']
        )) {
          throw new GeometryException('self_intersecting_ring', 'Linear ring intersects itself.', $featureIndex);
        }
      }
      $nextActive[] = $edge;
      $active = $nextActive;
    }

    // Reject zero-area rings.
    if (ExactIntMath::ringOrientationSign($clean) === 0) {
      throw new GeometryException('zero_area_ring', 'Linear ring has zero area on the precision grid.', $featureIndex);
    }

    return $clean;
  }

  /**
   * Checks whether any edge of ringA intersects any edge of ringB (inclusive).
   *
   * @param array<int, array{0: int, 1: int}> $ringA
   *   First closed ring.
   * @param array<int, array{0: int, 1: int}> $ringB
   *   Second closed ring.
   * @param int $comparisons
   *   Running comparison budget counter.
   * @param int|null $featureIndex
   *   Optional feature index.
   *
   * @return bool
   *   TRUE if any pair of edges shares at least one point.
   */
  private function ringsShareAnyIntersection(array $ringA, array $ringB, int &$comparisons, ?int $featureIndex): bool {
    $edgesA = $this->buildSortedEdges($ringA);
    $edgesB = $this->buildSortedEdges($ringB);
    $activeA = [];
    $activeB = [];
    $i = 0;
    $j = 0;
    $countA = count($edgesA);
    $countB = count($edgesB);

    while ($i < $countA || $j < $countB) {
      $takeA = ($j >= $countB) || ($i < $countA && $edgesA[$i]['minX'] <= $edgesB[$j]['minX']);
      if ($takeA) {
        $eA = $edgesA[$i++];
        $nextActiveB = [];
        foreach ($activeB as $eB) {
          if ($eB['maxX'] < $eA['minX']) {
            continue;
          }
          $nextActiveB[] = $eB;
          $this->chargeComparison($comparisons, $featureIndex);
          if ($eA['maxY'] < $eB['minY'] || $eB['maxY'] < $eA['minY']) {
            continue;
          }
          if (ExactIntMath::segmentsIntersect(
            $eA['ax'],
            $eA['ay'],
            $eA['bx'],
            $eA['by'],
            $eB['ax'],
            $eB['ay'],
            $eB['bx'],
            $eB['by']
          )) {
            return TRUE;
          }
        }
        $activeB = $nextActiveB;
        $activeA[] = $eA;
      }
      else {
        $eB = $edgesB[$j++];
        $nextActiveA = [];
        foreach ($activeA as $eA) {
          if ($eA['maxX'] < $eB['minX']) {
            continue;
          }
          $nextActiveA[] = $eA;
          $this->chargeComparison($comparisons, $featureIndex);
          if ($eA['maxY'] < $eB['minY'] || $eB['maxY'] < $eA['minY']) {
            continue;
          }
          if (ExactIntMath::segmentsIntersect(
            $eA['ax'],
            $eA['ay'],
            $eA['bx'],
            $eA['by'],
            $eB['ax'],
            $eB['ay'],
            $eB['bx'],
            $eB['by']
          )) {
            return TRUE;
          }
        }
        $activeA = $nextActiveA;
        $activeB[] = $eB;
      }
    }

    return FALSE;
  }

  /**
   * Decides DE-9IM T******** for two valid canonically-oriented polygons.
   *
   * Both polygons must have CCW exterior rings and CW hole rings, so every
   * directed edge keeps the polygon's open interior strictly on its left.
   *
   * @param array<int, array<int, array{0: int, 1: int}>> $polyA
   *   First polygon (rings).
   * @param array<int, array<int, array{0: int, 1: int}>> $polyB
   *   Second polygon (rings).
   * @param int $comparisons
   *   Running comparison counter.
   * @param int|null $featureIndex
   *   Optional feature index.
   *
   * @return bool
   *   TRUE iff Int(polyA) intersect Int(polyB) is non-empty.
   */
  private function polygonsHaveOverlappingInteriors(array $polyA, array $polyB, int &$comparisons, ?int $featureIndex): bool {
    $edgesA = $this->buildPolygonSortedEdges($polyA);
    $edgesB = $this->buildPolygonSortedEdges($polyB);

    // Split points, covered opposite-direction collinear intervals, and shared
    // boundary touch vertices collected per polygon during the edge sweep.
    $splitsA = [];
    $splitsB = [];
    $coveredA = [];
    $coveredB = [];
    $touchesA = [];
    $touchesB = [];

    $activeA = [];
    $activeB = [];
    $i = 0;
    $j = 0;
    $countA = count($edgesA);
    $countB = count($edgesB);

    while ($i < $countA || $j < $countB) {
      $takeA = ($j >= $countB) || ($i < $countA && $edgesA[$i]['minX'] <= $edgesB[$j]['minX']);
      if ($takeA) {
        $eA = $edgesA[$i++];
        $nextActiveB = [];
        foreach ($activeB as $eB) {
          if ($eB['maxX'] < $eA['minX']) {
            continue;
          }
          $nextActiveB[] = $eB;
          $this->chargeComparison($comparisons, $featureIndex);
          if ($eA['maxY'] < $eB['minY'] || $eB['maxY'] < $eA['minY']) {
            continue;
          }
          if ($this->processEdgePairForOverlap($eA, $eB, $splitsA, $splitsB, $coveredA, $coveredB, $touchesA, $touchesB)) {
            return TRUE;
          }
        }
        $activeB = $nextActiveB;
        $activeA[] = $eA;
      }
      else {
        $eB = $edgesB[$j++];
        $nextActiveA = [];
        foreach ($activeA as $eA) {
          if ($eA['maxX'] < $eB['minX']) {
            continue;
          }
          $nextActiveA[] = $eA;
          $this->chargeComparison($comparisons, $featureIndex);
          if ($eA['maxY'] < $eB['minY'] || $eB['maxY'] < $eA['minY']) {
            continue;
          }
          if ($this->processEdgePairForOverlap($eA, $eB, $splitsA, $splitsB, $coveredA, $coveredB, $touchesA, $touchesB)) {
            return TRUE;
          }
        }
        $activeA = $nextActiveA;
        $activeB[] = $eB;
      }
    }

    // 4. Test one representative midpoint per maximal open chain of A \ dB.
    $ringBboxesB = array_map(fn(array $r): array => $this->computeRingBbox($r), $polyB);
    if ($this->anyEdgePenetratesPolygonInterior($polyA, $splitsA, $coveredA, $touchesA, $polyB, $ringBboxesB, $comparisons, $featureIndex)) {
      return TRUE;
    }

    // 5. Symmetrically test one representative midpoint per chain of B \ dA.
    $ringBboxesA = array_map(fn(array $r): array => $this->computeRingBbox($r), $polyA);
    if ($this->anyEdgePenetratesPolygonInterior($polyB, $splitsB, $coveredB, $touchesB, $polyA, $ringBboxesA, $comparisons, $featureIndex)) {
      return TRUE;
    }

    return FALSE;
  }

  /**
   * Evaluates one candidate edge pair during the DE-9IM T******** sweep.
   *
   * @param array<string, int> $eA
   *   Edge from polygon A.
   * @param array<string, int> $eB
   *   Edge from polygon B.
   * @param array<int, array<int, array{0: int, 1: int}>> $splitsA
   *   Interior split points collected on polygon A edges.
   * @param array<int, array<int, array{0: int, 1: int}>> $splitsB
   *   Interior split points collected on polygon B edges.
   * @param array<int, array<int, array{0: int, 1: int}>> $coveredA
   *   Covered 1D axis intervals on polygon A edges (opposite collinear).
   * @param array<int, array<int, array{0: int, 1: int}>> $coveredB
   *   Covered 1D axis intervals on polygon B edges (opposite collinear).
   * @param array<string, true> $touchesA
   *   Grid vertices "x:y" where polygon A touches polygon B's boundary.
   * @param array<string, true> $touchesB
   *   Grid vertices "x:y" where polygon B touches polygon A's boundary.
   *
   * @return bool
   *   TRUE immediately if the edge pair proves non-empty interior intersection.
   */
  private function processEdgePairForOverlap(
    array $eA,
    array $eB,
    array &$splitsA,
    array &$splitsB,
    array &$coveredA,
    array &$coveredB,
    array &$touchesA,
    array &$touchesB,
  ): bool {

    // 1. Proper interior crossing immediately guarantees interior overlap.
    if (ExactIntMath::segmentsCrossProperly(
      $eA['ax'],
      $eA['ay'],
      $eA['bx'],
      $eA['by'],
      $eB['ax'],
      $eB['ay'],
      $eB['bx'],
      $eB['by']
    )) {
      return TRUE;
    }

    // 2. Collinear overlap on positive length: same direction means both
    // interiors lie on the same (left) side => guaranteed interior overlap.
    if (ExactIntMath::segmentsOverlapCollinearly(
      $eA['ax'],
      $eA['ay'],
      $eA['bx'],
      $eA['by'],
      $eB['ax'],
      $eB['ay'],
      $eB['bx'],
      $eB['by']
    )) {
      $dot = ExactIntMath::dotSign(
        $eA['bx'] - $eA['ax'],
        $eA['by'] - $eA['ay'],
        $eB['bx'] - $eB['ax'],
        $eB['by'] - $eB['ay']
      );
      if ($dot >= 0) {
        return TRUE;
      }

      if ($eA['bx'] !== $eA['ax']) {
        $ovLo = max($eA['minX'], $eB['minX']);
        $ovHi = min($eA['maxX'], $eB['maxX']);
      }
      else {
        $ovLo = max($eA['minY'], $eB['minY']);
        $ovHi = min($eA['maxY'], $eB['maxY']);
      }
      $coveredA[$eA['id']][] = [$ovLo, $ovHi];
      $coveredB[$eB['id']][] = [$ovLo, $ovHi];
    }

    // 3. T-junction touches and collinear interior overlap endpoints.
    if (ExactIntMath::pointStrictlyOnSegment($eA['ax'], $eA['ay'], $eA['bx'], $eA['by'], $eB['ax'], $eB['ay'])) {
      $splitsA[$eA['id']][] = [$eB['ax'], $eB['ay']];
      $key = $eB['ax'] . ':' . $eB['ay'];
      $touchesA[$key] = TRUE;
      $touchesB[$key] = TRUE;
    }
    if (ExactIntMath::pointStrictlyOnSegment($eA['ax'], $eA['ay'], $eA['bx'], $eA['by'], $eB['bx'], $eB['by'])) {
      $splitsA[$eA['id']][] = [$eB['bx'], $eB['by']];
      $key = $eB['bx'] . ':' . $eB['by'];
      $touchesA[$key] = TRUE;
      $touchesB[$key] = TRUE;
    }
    if (ExactIntMath::pointStrictlyOnSegment($eB['ax'], $eB['ay'], $eB['bx'], $eB['by'], $eA['ax'], $eA['ay'])) {
      $splitsB[$eB['id']][] = [$eA['ax'], $eA['ay']];
      $key = $eA['ax'] . ':' . $eA['ay'];
      $touchesA[$key] = TRUE;
      $touchesB[$key] = TRUE;
    }
    if (ExactIntMath::pointStrictlyOnSegment($eB['ax'], $eB['ay'], $eB['bx'], $eB['by'], $eA['bx'], $eA['by'])) {
      $splitsB[$eB['id']][] = [$eA['bx'], $eA['by']];
      $key = $eA['bx'] . ':' . $eA['by'];
      $touchesA[$key] = TRUE;
      $touchesB[$key] = TRUE;
    }

    // 4. Shared endpoint touches (covers point touches and overlap endpoints).
    if (($eA['ax'] === $eB['ax'] && $eA['ay'] === $eB['ay'])
      || ($eA['ax'] === $eB['bx'] && $eA['ay'] === $eB['by'])) {
      $key = $eA['ax'] . ':' . $eA['ay'];
      $touchesA[$key] = TRUE;
      $touchesB[$key] = TRUE;
    }
    if (($eA['bx'] === $eB['ax'] && $eA['by'] === $eB['ay'])
      || ($eA['bx'] === $eB['bx'] && $eA['by'] === $eB['by'])) {
      $key = $eA['bx'] . ':' . $eA['by'];
      $touchesA[$key] = TRUE;
      $touchesB[$key] = TRUE;
    }

    return FALSE;
  }

  /**
   * Tests whether any maximal open chain of source \ d(target) lies in target.
   *
   * After the edge sweep confirms zero proper crossings and zero same-direction
   * collinear overlaps, each ring of sourcePoly splits into maximal connected
   * open chains separated by covered collinear sub-segments and boundary-touch
   * vertices, merging a chain that wraps across ring[0]. Each open chain is
   * strictly disjoint from d(target), so it lies either wholly in Int(target)
   * or wholly in Ext(target). If any point of a chain lies on or outside
   * target's outer bounding box, the whole chain lies in Ext(target) with zero
   * point-in-polygon checks; otherwise its lexicographically smallest exact
   * scale=2 midpoint represents the chain, and all chain representatives are
   * classified in canonical lexicographic order for full rotation determinism.
   *
   * @param array<int, array<int, array{0: int, 1: int}>> $sourcePoly
   *   Source polygon rings (same order as buildPolygonSortedEdges).
   * @param array<int, array<int, array{0: int, 1: int}>> $splits
   *   Interior split points keyed by edge ID.
   * @param array<int, array<int, array{0: int, 1: int}>> $covered
   *   Covered 1D axis intervals keyed by edge ID.
   * @param array<string, true> $touches
   *   Grid vertices "x:y" touching targetPoly's boundary.
   * @param array<int, array<int, array{0: int, 1: int}>> $targetPoly
   *   Target polygon rings.
   * @param array<int, array{0: int, 1: int, 2: int, 3: int}> $targetRingBboxes
   *   Precomputed bounding boxes for target polygon rings.
   * @param int $comparisons
   *   Running comparison budget counter.
   * @param int|null $featureIndex
   *   Optional feature index.
   *
   * @return bool
   *   TRUE when any open chain lies strictly inside targetPoly.
   */
  private function anyEdgePenetratesPolygonInterior(
    array $sourcePoly,
    array $splits,
    array $covered,
    array $touches,
    array $targetPoly,
    array $targetRingBboxes,
    int &$comparisons,
    ?int $featureIndex,
  ): bool {
    $outerBbox = $targetRingBboxes[0];
    $minX2 = $outerBbox[0] * 2;
    $minY2 = $outerBbox[1] * 2;
    $maxX2 = $outerBbox[2] * 2;
    $maxY2 = $outerBbox[3] * 2;
    $edgeId = 0;
    $candidates = [];

    foreach ($sourcePoly as $ring) {
      $chainMid = NULL;
      $chainOutside = FALSE;
      $seenBreak = FALSE;
      $firstChainMid = NULL;
      $firstChainOutside = FALSE;
      $edgeCount = count($ring) - 1;

      for ($i = 0; $i < $edgeCount; $i++, $edgeId++) {
        $ax = $ring[$i][0];
        $ay = $ring[$i][1];
        $bx = $ring[$i + 1][0];
        $by = $ring[$i + 1][1];

        $points = [[$ax, $ay], [$bx, $by]];
        if (!empty($splits[$edgeId])) {
          foreach ($splits[$edgeId] as $sp) {
            $points[] = $sp;
          }
          $dx = $bx - $ax;
          $dy = $by - $ay;
          usort($points, static function (array $p, array $q) use ($dx, $dy): int {
            if ($dx !== 0) {
              return $dx > 0 ? ($p[0] <=> $q[0]) : ($q[0] <=> $p[0]);
            }
            return $dy > 0 ? ($p[1] <=> $q[1]) : ($q[1] <=> $p[1]);
          });
        }

        $intervals = $covered[$edgeId] ?? [];
        if (count($intervals) > 1) {
          usort($intervals, static fn(array $a, array $b): int => ($a[0] <=> $b[0]) ?: ($a[1] <=> $b[1]));
          $merged = [$intervals[0]];
          for ($m = 1, $mCount = count($intervals); $m < $mCount; $m++) {
            $lastIdx = count($merged) - 1;
            if ($intervals[$m][0] <= $merged[$lastIdx][1]) {
              if ($intervals[$m][1] > $merged[$lastIdx][1]) {
                $merged[$lastIdx][1] = $intervals[$m][1];
              }
            }
            else {
              $merged[] = $intervals[$m];
            }
          }
          $intervals = $merged;
        }
        $axisIdx = ($bx !== $ax) ? 0 : 1;

        $pCount = count($points);
        for ($k = 0; $k < $pCount - 1; $k++) {
          $p = $points[$k];
          $q = $points[$k + 1];
          if ($p[0] === $q[0] && $p[1] === $q[1]) {
            continue;
          }

          $segLo = min($p[$axisIdx], $q[$axisIdx]);
          $segHi = max($p[$axisIdx], $q[$axisIdx]);
          if ($intervals !== [] && $this->isIntervalCovered($intervals, $segLo, $segHi)) {
            if (!$seenBreak) {
              $firstChainMid = $chainMid;
              $firstChainOutside = $chainOutside;
              $seenBreak = TRUE;
            }
            elseif ($chainMid !== NULL && !$chainOutside) {
              $candidates[] = $chainMid;
            }
            $chainMid = NULL;
            $chainOutside = FALSE;
            continue;
          }

          if (isset($touches[$p[0] . ':' . $p[1]])) {
            if (!$seenBreak) {
              $firstChainMid = $chainMid;
              $firstChainOutside = $chainOutside;
              $seenBreak = TRUE;
            }
            elseif ($chainMid !== NULL && !$chainOutside) {
              $candidates[] = $chainMid;
            }
            $chainMid = NULL;
            $chainOutside = FALSE;
          }

          if (!$chainOutside) {
            $mx2 = $p[0] + $q[0];
            $my2 = $p[1] + $q[1];
            if ($mx2 <= $minX2 || $mx2 >= $maxX2 || $my2 <= $minY2 || $my2 >= $maxY2) {
              $chainOutside = TRUE;
              $chainMid = NULL;
            }
            else {
              $chainMid = $this->pickMinMidpoint($chainMid, [$mx2, $my2]);
            }
          }
        }
      }

      $finalOutside = $firstChainOutside || $chainOutside;
      $finalMid = $firstChainMid;
      if ($chainMid !== NULL) {
        $finalMid = $this->pickMinMidpoint($finalMid, $chainMid);
      }
      if ($finalMid !== NULL && !$finalOutside) {
        $candidates[] = $finalMid;
      }
    }

    if (count($candidates) > 1) {
      usort($candidates, static fn(array $a, array $b): int => ($a[0] <=> $b[0]) ?: ($a[1] <=> $b[1]));
    }
    foreach ($candidates as $mid) {
      if ($this->classifyPointInPolygon($mid[0], $mid[1], $targetPoly, 2, $targetRingBboxes, $comparisons, $featureIndex) === PointClassification::Inside) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Returns the lexicographically smaller 2x-scaled midpoint.
   *
   * @param array{0: int, 1: int}|null $current
   *   Existing representative midpoint, or NULL if none recorded yet.
   * @param array{0: int, 1: int} $candidate
   *   Candidate representative midpoint.
   *
   * @return array{0: int, 1: int}
   *   The lexicographically smaller midpoint.
   */
  private function pickMinMidpoint(?array $current, array $candidate): array {
    if ($current === NULL
      || $candidate[0] < $current[0]
      || ($candidate[0] === $current[0] && $candidate[1] < $current[1])) {
      return $candidate;
    }
    return $current;
  }

  /**
   * Checks whether [lo, hi] is contained in any merged sorted interval [a, b].
   *
   * @param array<int, array{0: int, 1: int}> $intervals
   *   Disjoint intervals sorted ascending by start coordinate.
   * @param int $lo
   *   Sub-segment lower axis coordinate.
   * @param int $hi
   *   Sub-segment upper axis coordinate.
   *
   * @return bool
   *   TRUE if some interval covers [lo, hi].
   */
  private function isIntervalCovered(array $intervals, int $lo, int $hi): bool {
    $left = 0;
    $right = count($intervals) - 1;
    $candidate = -1;
    while ($left <= $right) {
      $mid = intdiv($left + $right, 2);
      if ($intervals[$mid][0] <= $lo) {
        $candidate = $mid;
        $left = $mid + 1;
      }
      else {
        $right = $mid - 1;
      }
    }
    return $candidate >= 0 && $intervals[$candidate][1] >= $hi;
  }

  /**
   * Classifies a point (scaled by $scale) against a single polygon with holes.
   *
   * @param int $px
   *   Scaled point x.
   * @param int $py
   *   Scaled point y.
   * @param array<int, array<int, array{0: int, 1: int}>> $rings
   *   Polygon rings (0 = exterior, 1..n = holes).
   * @param int $scale
   *   Coordinate scale multiplier (1 for normal points, 2 for exact midpoints).
   * @param array<int, array{0: int, 1: int, 2: int, 3: int}> $ringBboxes
   *   Unscaled ring bounding boxes.
   * @param int|null $comparisons
   *   Optional validation comparison budget counter (NULL during runtime).
   * @param int|null $featureIndex
   *   Optional feature index.
   *
   * @return \Drupal\markaspot_areas\Geometry\PointClassification
   *   Classification against this polygon.
   */
  private function classifyPointInPolygon(
    int $px,
    int $py,
    array $rings,
    int $scale,
    array $ringBboxes,
    ?int &$comparisons = NULL,
    ?int $featureIndex = NULL,
  ): PointClassification {
    $outerRes = $this->classifyPointAgainstRing($px, $py, $rings[0], $scale, $comparisons, $featureIndex);
    if ($outerRes === PointClassification::Outside) {
      return PointClassification::Outside;
    }
    if ($outerRes === PointClassification::OuterBoundary) {
      return PointClassification::OuterBoundary;
    }

    // Strictly inside exterior: test holes.
    $ringCount = count($rings);
    for ($r = 1; $r < $ringCount; $r++) {
      $hb = $ringBboxes[$r];
      if ($px < $hb[0] * $scale || $px > $hb[2] * $scale
        || $py < $hb[1] * $scale || $py > $hb[3] * $scale) {
        continue;
      }
      $holeRes = $this->classifyPointAgainstRing($px, $py, $rings[$r], $scale, $comparisons, $featureIndex);
      if ($holeRes === PointClassification::OuterBoundary) {
        return PointClassification::HoleBoundary;
      }
      if ($holeRes === PointClassification::Inside) {
        return PointClassification::Outside;
      }
    }

    return PointClassification::Inside;
  }

  /**
   * Exact integer ray-casting + boundary check against a single closed ring.
   *
   * Zero floating-point division: uses exact orient2d signs for +X ray hits.
   *
   * @param int $px
   *   Scaled point x.
   * @param int $py
   *   Scaled point y.
   * @param array<int, array{0: int, 1: int}> $ring
   *   Closed ring (unscaled).
   * @param int $scale
   *   Scale factor (1 or 2).
   * @param int|null $comparisons
   *   Optional validation comparison budget counter (NULL during runtime).
   * @param int|null $featureIndex
   *   Optional feature index.
   *
   * @return \Drupal\markaspot_areas\Geometry\PointClassification
   *   Inside, OuterBoundary (on ring), or Outside.
   */
  private function classifyPointAgainstRing(
    int $px,
    int $py,
    array $ring,
    int $scale,
    ?int &$comparisons = NULL,
    ?int $featureIndex = NULL,
  ): PointClassification {
    $inside = FALSE;
    $edgeCount = count($ring) - 1;

    for ($i = 0; $i < $edgeCount; $i++) {
      if ($comparisons !== NULL) {
        $this->chargeComparison($comparisons, $featureIndex);
      }
      $ax = $ring[$i][0] * $scale;
      $ay = $ring[$i][1] * $scale;
      $bx = $ring[$i + 1][0] * $scale;
      $by = $ring[$i + 1][1] * $scale;

      if (ExactIntMath::pointOnSegment($ax, $ay, $bx, $by, $px, $py)) {
        return PointClassification::OuterBoundary;
      }

      // Half-open horizontal ray to +X from (px, py).
      if ($ay <= $py && $by > $py) {
        if (ExactIntMath::orient2d($ax, $ay, $bx, $by, $px, $py) > 0) {
          $inside = !$inside;
        }
      }
      elseif ($by <= $py && $ay > $py) {
        if (ExactIntMath::orient2d($ax, $ay, $bx, $by, $px, $py) < 0) {
          $inside = !$inside;
        }
      }
    }

    return $inside ? PointClassification::Inside : PointClassification::Outside;
  }

  /**
   * Builds sweep-line edge descriptors sorted by minX for a single ring.
   *
   * @param array<int, array{0: int, 1: int}> $ring
   *   Closed ring.
   *
   * @return array<int, array<string, int>>
   *   Sorted edge records.
   */
  private function buildSortedEdges(array $ring): array {
    $edges = [];
    $edgeCount = count($ring) - 1;
    for ($i = 0; $i < $edgeCount; $i++) {
      $ax = $ring[$i][0];
      $ay = $ring[$i][1];
      $bx = $ring[$i + 1][0];
      $by = $ring[$i + 1][1];
      $edges[] = [
        'idx' => $i,
        'ax' => $ax,
        'ay' => $ay,
        'bx' => $bx,
        'by' => $by,
        'minX' => min($ax, $bx),
        'maxX' => max($ax, $bx),
        'minY' => min($ay, $by),
        'maxY' => max($ay, $by),
      ];
    }

    usort($edges, static fn(array $a, array $b): int => ($a['minX'] <=> $b['minX'])
      ?: ($a['maxX'] <=> $b['maxX'])
      ?: ($a['minY'] <=> $b['minY'])
      ?: ($a['maxY'] <=> $b['maxY'])
      ?: ($a['ax'] <=> $b['ax'])
      ?: ($a['ay'] <=> $b['ay'])
      ?: ($a['bx'] <=> $b['bx'])
      ?: ($a['by'] <=> $b['by']));
    return $edges;
  }

  /**
   * Builds sweep-line edge descriptors for all rings of a polygon.
   *
   * @param array<int, array<int, array{0: int, 1: int}>> $poly
   *   Polygon rings.
   *
   * @return array<int, array<string, int>>
   *   Sorted edge records with unique integer IDs.
   */
  private function buildPolygonSortedEdges(array $poly): array {
    $edges = [];
    $id = 0;
    foreach ($poly as $ring) {
      $edgeCount = count($ring) - 1;
      for ($i = 0; $i < $edgeCount; $i++) {
        $ax = $ring[$i][0];
        $ay = $ring[$i][1];
        $bx = $ring[$i + 1][0];
        $by = $ring[$i + 1][1];
        $edges[] = [
          'id' => $id++,
          'ax' => $ax,
          'ay' => $ay,
          'bx' => $bx,
          'by' => $by,
          'minX' => min($ax, $bx),
          'maxX' => max($ax, $bx),
          'minY' => min($ay, $by),
          'maxY' => max($ay, $by),
        ];
      }
    }

    usort($edges, static fn(array $a, array $b): int => ($a['minX'] <=> $b['minX'])
      ?: ($a['maxX'] <=> $b['maxX'])
      ?: ($a['minY'] <=> $b['minY'])
      ?: ($a['maxY'] <=> $b['maxY'])
      ?: ($a['ax'] <=> $b['ax'])
      ?: ($a['ay'] <=> $b['ay'])
      ?: ($a['bx'] <=> $b['bx'])
      ?: ($a['by'] <=> $b['by']));
    return $edges;
  }

  /**
   * Computes [minX, minY, maxX, maxY] for a single closed ring.
   *
   * @param array<int, array{0: int, 1: int}> $ring
   *   Closed ring.
   *
   * @return array{0: int, 1: int, 2: int, 3: int}
   *   Ring bounding box.
   */
  private function computeRingBbox(array $ring): array {
    $minX = PHP_INT_MAX;
    $minY = PHP_INT_MAX;
    $maxX = PHP_INT_MIN;
    $maxY = PHP_INT_MIN;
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
    return [$minX, $minY, $maxX, $maxY];
  }

  /**
   * Tests whether two bounding boxes overlap inclusively (edges may touch).
   *
   * @param array{0: int, 1: int, 2: int, 3: int} $a
   *   First bbox.
   * @param array{0: int, 1: int, 2: int, 3: int} $b
   *   Second bbox.
   *
   * @return bool
   *   TRUE if boxes overlap or touch.
   */
  private function bboxesOverlapInclusive(array $a, array $b): bool {
    return $a[0] <= $b[2] && $b[0] <= $a[2] && $a[1] <= $b[3] && $b[1] <= $a[3];
  }

  /**
   * Tests whether two bounding boxes overlap strictly (open interiors overlap).
   *
   * @param array{0: int, 1: int, 2: int, 3: int} $a
   *   First bbox.
   * @param array{0: int, 1: int, 2: int, 3: int} $b
   *   Second bbox.
   *
   * @return bool
   *   TRUE if open boxes overlap.
   */
  private function bboxesOverlapStrictly(array $a, array $b): bool {
    return $a[0] < $b[2] && $b[0] < $a[2] && $a[1] < $b[3] && $b[1] < $a[3];
  }

  /**
   * Increments the comparison budget and throws when exceeded.
   *
   * @param int $comparisons
   *   Running comparison counter.
   * @param int|null $featureIndex
   *   Optional feature index.
   *
   * @throws \Drupal\markaspot_areas\Geometry\GeometryException
   *   When the hard comparison budget is exceeded.
   */
  private function chargeComparison(int &$comparisons, ?int $featureIndex): void {
    $comparisons++;
    if ($comparisons > $this->limits->maxSegmentComparisons) {
      throw new GeometryException(
        'comparison_budget_exceeded',
        sprintf('Geometry validation exceeded the safety budget of %d segment comparisons.', $this->limits->maxSegmentComparisons),
        $featureIndex
      );
    }
  }

}
