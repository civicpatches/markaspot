<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Geometry;

/**
 * Overflow-safe exact integer geometry primitives for the 7-decimal grid.
 *
 * On 64-bit PHP, coordinates in [-1.8e9, 1.8e9] can produce deltas up to 3.6e9,
 * whose cross-product difference (dx1 * dy2 - dy1 * dx2) can reach ~1.3e19 and
 * silently cast to float (> PHP_INT_MAX = 9.223e18). This helper stays in fast
 * native int64 arithmetic when operands are provably safe (|d| <= 2.1e9) and
 * switches to exact 128-bit split-limb integer arithmetic otherwise.
 */
final class ExactIntMath {

  /**
   * Safe operand bound where |a * b - c * d| <= 2*(2.1e9)^2 = 8.82e18 < INT64.
   */
  private const SAFE_DELTA_BOUND = 2100000000;

  /**
   * Limb base 2^30 (1,073,741,824) so limb*limb <= 2^60 < PHP_INT_MAX.
   */
  private const LIMB_BASE = 1073741824;

  /**
   * Returns the exact sign (-1, 0, or 1) of cross product (b - a) x (c - a).
   *
   * Positive means counter-clockwise (c is strictly to the left of a -> b).
   * Zero means collinear.
   * Negative means clockwise (c is strictly to the right of a -> b).
   *
   * @param int $ax
   *   Point A x-coordinate.
   * @param int $ay
   *   Point A y-coordinate.
   * @param int $bx
   *   Point B x-coordinate.
   * @param int $by
   *   Point B y-coordinate.
   * @param int $cx
   *   Point C x-coordinate.
   * @param int $cy
   *   Point C y-coordinate.
   *
   * @return int
   *   -1, 0, or 1.
   */
  public static function orient2d(int $ax, int $ay, int $bx, int $by, int $cx, int $cy): int {
    return self::crossSign($bx - $ax, $by - $ay, $cx - $ax, $cy - $ay);
  }

  /**
   * Returns the exact sign (-1, 0, or 1) of (ux * vy - uy * vx).
   *
   * @param int $ux
   *   Vector U x.
   * @param int $uy
   *   Vector U y.
   * @param int $vx
   *   Vector V x.
   * @param int $vy
   *   Vector V y.
   *
   * @return int
   *   -1, 0, or 1.
   */
  public static function crossSign(int $ux, int $uy, int $vx, int $vy): int {
    if (abs($ux) <= self::SAFE_DELTA_BOUND
      && abs($uy) <= self::SAFE_DELTA_BOUND
      && abs($vx) <= self::SAFE_DELTA_BOUND
      && abs($vy) <= self::SAFE_DELTA_BOUND) {
      return ($ux * $vy) <=> ($uy * $vx);
    }

    return self::compareSignedProducts($ux, $vy, $uy, $vx);
  }

  /**
   * Returns the exact sign (-1, 0, or 1) of dot product (ux * vx + uy * vy).
   *
   * @param int $ux
   *   Vector U x.
   * @param int $uy
   *   Vector U y.
   * @param int $vx
   *   Vector V x.
   * @param int $vy
   *   Vector V y.
   *
   * @return int
   *   -1, 0, or 1.
   */
  public static function dotSign(int $ux, int $uy, int $vx, int $vy): int {
    if (abs($ux) <= self::SAFE_DELTA_BOUND
      && abs($uy) <= self::SAFE_DELTA_BOUND
      && abs($vx) <= self::SAFE_DELTA_BOUND
      && abs($vy) <= self::SAFE_DELTA_BOUND) {
      return ($ux * $vx) <=> -($uy * $vy);
    }

    return self::compareSignedProducts($ux, $vx, -$uy, $vy);
  }

  /**
   * Returns the exact orientation sign of a closed ring (-1 CW, 0 zero, 1 CCW).
   *
   * Shifts coordinates relative to the first vertex and accumulates exact
   * multi-limb sums so large multi-thousand-vertex global rings never overflow.
   *
   * @param array<int, array{0: int, 1: int}> $ring
   *   Closed ring where first and last coordinate pairs are identical.
   *
   * @return int
   *   1 for CCW (positive area), -1 for CW (negative area), 0 for zero area.
   */
  public static function ringOrientationSign(array $ring): int {
    $count = count($ring);
    if ($count < 4) {
      return 0;
    }

    $ox = $ring[0][0];
    $oy = $ring[0][1];

    // Accumulate signed 2*Area in signed base-2^30 limbs (l0 + l1*B + l2*B^2).
    $acc0 = 0;
    $acc1 = 0;
    $acc2 = 0;

    $edgeCount = $count - 1;
    for ($i = 0; $i < $edgeCount; $i++) {
      $x1 = $ring[$i][0] - $ox;
      $y1 = $ring[$i][1] - $oy;
      $x2 = $ring[$i + 1][0] - $ox;
      $y2 = $ring[$i + 1][1] - $oy;

      [$p0, $p1, $p2] = self::mulSignedExact($x1, $y2);
      [$q0, $q1, $q2] = self::mulSignedExact($x2, $y1);

      $acc0 += $p0 - $q0;
      $acc1 += $p1 - $q1;
      $acc2 += $p2 - $q2;

      // Normalize carries every iteration to keep limbs small.
      $carry0 = intdiv($acc0, self::LIMB_BASE);
      $acc0 -= $carry0 * self::LIMB_BASE;
      $acc1 += $carry0;

      $carry1 = intdiv($acc1, self::LIMB_BASE);
      $acc1 -= $carry1 * self::LIMB_BASE;
      $acc2 += $carry1;
    }

    return self::signOfThreeLimbs($acc0, $acc1, $acc2);
  }

  /**
   * Checks whether point P lies on closed segment AB (inclusive of endpoints).
   *
   * @param int $ax
   *   Segment start x.
   * @param int $ay
   *   Segment start y.
   * @param int $bx
   *   Segment end x.
   * @param int $by
   *   Segment end y.
   * @param int $px
   *   Test point x.
   * @param int $py
   *   Test point y.
   *
   * @return bool
   *   TRUE if P is on segment AB.
   */
  public static function pointOnSegment(int $ax, int $ay, int $bx, int $by, int $px, int $py): bool {
    if ($px < min($ax, $bx) || $px > max($ax, $bx) || $py < min($ay, $by) || $py > max($ay, $by)) {
      return FALSE;
    }
    return self::orient2d($ax, $ay, $bx, $by, $px, $py) === 0;
  }

  /**
   * Checks whether point P lies strictly between A and B on segment AB.
   *
   * @param int $ax
   *   Segment start x.
   * @param int $ay
   *   Segment start y.
   * @param int $bx
   *   Segment end x.
   * @param int $by
   *   Segment end y.
   * @param int $px
   *   Test point x.
   * @param int $py
   *   Test point y.
   *
   * @return bool
   *   TRUE if P lies strictly in the interior of segment AB.
   */
  public static function pointStrictlyOnSegment(int $ax, int $ay, int $bx, int $by, int $px, int $py): bool {
    if (($px === $ax && $py === $ay) || ($px === $bx && $py === $by)) {
      return FALSE;
    }
    return self::pointOnSegment($ax, $ay, $bx, $by, $px, $py);
  }

  /**
   * Checks whether two segments AB and CD cross properly (interior crossing).
   *
   * Touching at endpoints or collinear overlaps return FALSE.
   *
   * @param int $ax
   *   Segment 1 start x.
   * @param int $ay
   *   Segment 1 start y.
   * @param int $bx
   *   Segment 1 end x.
   * @param int $by
   *   Segment 1 end y.
   * @param int $cx
   *   Segment 2 start x.
   * @param int $cy
   *   Segment 2 start y.
   * @param int $dx
   *   Segment 2 end x.
   * @param int $dy
   *   Segment 2 end y.
   *
   * @return bool
   *   TRUE if AB and CD cross strictly in both interiors.
   */
  public static function segmentsCrossProperly(
    int $ax,
    int $ay,
    int $bx,
    int $by,
    int $cx,
    int $cy,
    int $dx,
    int $dy,
  ): bool {
    if (max($ax, $bx) < min($cx, $dx) || max($cx, $dx) < min($ax, $bx)
      || max($ay, $by) < min($cy, $dy) || max($cy, $dy) < min($ay, $by)) {
      return FALSE;
    }

    $o1 = self::orient2d($ax, $ay, $bx, $by, $cx, $cy);
    $o2 = self::orient2d($ax, $ay, $bx, $by, $dx, $dy);
    if ($o1 === 0 || $o2 === 0 || $o1 === $o2) {
      return FALSE;
    }

    $o3 = self::orient2d($cx, $cy, $dx, $dy, $ax, $ay);
    $o4 = self::orient2d($cx, $cy, $dx, $dy, $bx, $by);
    return $o3 !== 0 && $o4 !== 0 && $o3 !== $o4;
  }

  /**
   * Checks whether closed segments AB and CD share any point (inclusive).
   *
   * @param int $ax
   *   Segment 1 start x.
   * @param int $ay
   *   Segment 1 start y.
   * @param int $bx
   *   Segment 1 end x.
   * @param int $by
   *   Segment 1 end y.
   * @param int $cx
   *   Segment 2 start x.
   * @param int $cy
   *   Segment 2 start y.
   * @param int $dx
   *   Segment 2 end x.
   * @param int $dy
   *   Segment 2 end y.
   *
   * @return bool
   *   TRUE if AB and CD intersect at one or more points.
   */
  public static function segmentsIntersect(
    int $ax,
    int $ay,
    int $bx,
    int $by,
    int $cx,
    int $cy,
    int $dx,
    int $dy,
  ): bool {
    if (max($ax, $bx) < min($cx, $dx) || max($cx, $dx) < min($ax, $bx)
      || max($ay, $by) < min($cy, $dy) || max($cy, $dy) < min($ay, $by)) {
      return FALSE;
    }

    $o1 = self::orient2d($ax, $ay, $bx, $by, $cx, $cy);
    $o2 = self::orient2d($ax, $ay, $bx, $by, $dx, $dy);
    $o3 = self::orient2d($cx, $cy, $dx, $dy, $ax, $ay);
    $o4 = self::orient2d($cx, $cy, $dx, $dy, $bx, $by);

    if ($o1 !== $o2 && $o3 !== $o4) {
      return TRUE;
    }

    return ($o1 === 0 && self::pointOnSegment($ax, $ay, $bx, $by, $cx, $cy))
      || ($o2 === 0 && self::pointOnSegment($ax, $ay, $bx, $by, $dx, $dy))
      || ($o3 === 0 && self::pointOnSegment($cx, $cy, $dx, $dy, $ax, $ay))
      || ($o4 === 0 && self::pointOnSegment($cx, $cy, $dx, $dy, $bx, $by));
  }

  /**
   * Checks whether collinear segments AB and CD overlap on positive length.
   *
   * @param int $ax
   *   Segment 1 start x.
   * @param int $ay
   *   Segment 1 start y.
   * @param int $bx
   *   Segment 1 end x.
   * @param int $by
   *   Segment 1 end y.
   * @param int $cx
   *   Segment 2 start x.
   * @param int $cy
   *   Segment 2 start y.
   * @param int $dx
   *   Segment 2 end x.
   * @param int $dy
   *   Segment 2 end y.
   *
   * @return bool
   *   TRUE when AB and CD are collinear and overlap on a non-zero segment.
   */
  public static function segmentsOverlapCollinearly(
    int $ax,
    int $ay,
    int $bx,
    int $by,
    int $cx,
    int $cy,
    int $dx,
    int $dy,
  ): bool {
    if (self::orient2d($ax, $ay, $bx, $by, $cx, $cy) !== 0
      || self::orient2d($ax, $ay, $bx, $by, $dx, $dy) !== 0) {
      return FALSE;
    }

    // Project onto the axis with non-zero span.
    if ($ax !== $bx) {
      $overlapStart = max(min($ax, $bx), min($cx, $dx));
      $overlapEnd = min(max($ax, $bx), max($cx, $dx));
      return $overlapEnd > $overlapStart;
    }

    $overlapStart = max(min($ay, $by), min($cy, $dy));
    $overlapEnd = min(max($ay, $by), max($cy, $dy));
    return $overlapEnd > $overlapStart;
  }

  /**
   * Compares (a * b) against (c * d) using exact multi-limb integer math.
   *
   * @param int $a
   *   First factor of left product.
   * @param int $b
   *   Second factor of left product.
   * @param int $c
   *   First factor of right product.
   * @param int $d
   *   Second factor of right product.
   *
   * @return int
   *   -1 if a*b < c*d, 0 if equal, 1 if a*b > c*d.
   */
  private static function compareSignedProducts(int $a, int $b, int $c, int $d): int {
    [$p0, $p1, $p2] = self::mulSignedExact($a, $b);
    [$q0, $q1, $q2] = self::mulSignedExact($c, $d);

    $d0 = $p0 - $q0;
    $d1 = $p1 - $q1;
    $d2 = $p2 - $q2;

    return self::signOfThreeLimbs($d0, $d1, $d2);
  }

  /**
   * Multiplies two signed 64-bit integers into three base-2^30 signed limbs.
   *
   * Operands must satisfy |x| < 2^60 (grid deltas are at most 3.6e9 < 2^32).
   *
   * @param int $a
   *   First operand.
   * @param int $b
   *   Second operand.
   *
   * @return array{0: int, 1: int, 2: int}
   *   Signed base-2^30 limbs [l0, l1, l2].
   */
  private static function mulSignedExact(int $a, int $b): array {
    if ($a === 0 || $b === 0) {
      return [0, 0, 0];
    }

    $sign = (($a < 0) !== ($b < 0)) ? -1 : 1;
    $ua = abs($a);
    $ub = abs($b);

    $a0 = $ua % self::LIMB_BASE;
    $a1 = intdiv($ua, self::LIMB_BASE);
    $b0 = $ub % self::LIMB_BASE;
    $b1 = intdiv($ub, self::LIMB_BASE);

    $p0 = $a0 * $b0;
    $c0 = intdiv($p0, self::LIMB_BASE);
    $r0 = $p0 - ($c0 * self::LIMB_BASE);

    $mid = ($a0 * $b1) + ($a1 * $b0) + $c0;
    $c1 = intdiv($mid, self::LIMB_BASE);
    $r1 = $mid - ($c1 * self::LIMB_BASE);

    $r2 = ($a1 * $b1) + $c1;

    return [$sign * $r0, $sign * $r1, $sign * $r2];
  }

  /**
   * Determines the exact sign (-1, 0, 1) of l0 + l1*B + l2*B^2.
   *
   * @param int $l0
   *   Lowest limb.
   * @param int $l1
   *   Middle limb.
   * @param int $l2
   *   Highest limb.
   *
   * @return int
   *   -1, 0, or 1.
   */
  private static function signOfThreeLimbs(int $l0, int $l1, int $l2): int {
    // Normalize into canonical non-negative remainders mod B using pure intdiv.
    $c0 = intdiv($l0, self::LIMB_BASE);
    $r0 = $l0 - ($c0 * self::LIMB_BASE);
    if ($r0 < 0) {
      $r0 += self::LIMB_BASE;
      $c0--;
    }
    $l1 += $c0;

    $c1 = intdiv($l1, self::LIMB_BASE);
    $r1 = $l1 - ($c1 * self::LIMB_BASE);
    if ($r1 < 0) {
      $r1 += self::LIMB_BASE;
      $c1--;
    }
    $r2 = $l2 + $c1;

    if ($r2 !== 0) {
      return $r2 > 0 ? 1 : -1;
    }
    if ($r1 !== 0) {
      return $r1 > 0 ? 1 : -1;
    }
    if ($r0 !== 0) {
      return $r0 > 0 ? 1 : -1;
    }
    return 0;
  }

}
