<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_publisher\Unit;

use Drupal\markaspot_publisher\PublisherService;
use Drupal\markaspot_publisher\PublishSchedule;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests weekday normalization, DST cutoffs, and status ID normalization.
 */
#[CoversClass(PublishSchedule::class)]
#[CoversClass(PublisherService::class)]
#[Group('markaspot_publisher')]
final class PublishScheduleTest extends UnitTestCase {

  /**
   * Absent configuration keeps the backwards-compatible all-seven-days default.
   */
  public function testAbsentKeyDefaultsToAllWeekdays(): void {
    $this->assertSame([1, 2, 3, 4, 5, 6, 7], PublishSchedule::normalizeWeekdays(NULL, FALSE));
    $saturday = (new \DateTimeImmutable('2026-12-12 12:00:00', new \DateTimeZone('Europe/Berlin')))->getTimestamp();
    $this->assertTrue(PublishSchedule::isAllowed(NULL, $saturday, 'Europe/Berlin', FALSE));
  }

  /**
   * Explicit NULL, empty, or malformed values fail closed.
   */
  public function testExplicitNullEmptyAndMalformedValuesFailClosed(): void {
    $monday = (new \DateTimeImmutable('2026-12-14 10:00:00', new \DateTimeZone('Europe/Berlin')))->getTimestamp();
    $malformed = [
      NULL,
      [],
      '',
      'monday',
      0,
      FALSE,
      TRUE,
      [0 => TRUE],
      ['typo' => FALSE],
      [6 => FALSE, 'typo' => 6],
      [1 => 2, 2 => 3, 3 => 4, 4 => 5, 5 => TRUE, 6 => TRUE, 7 => TRUE, 0 => 1],
      [1, 2, 'bad'],
      [1 => FALSE, 2 => FALSE, 3 => FALSE, 4 => FALSE, 5 => FALSE, 6 => FALSE, 7 => FALSE],
      [
        0 => 0,
        8 => 8,
        -1 => -1,
        'x' => TRUE,
        'y' => FALSE,
        'z' => NULL,
        'f' => 1.5,
        's' => '1.5',
        'p' => '01',
        'a' => 'abc',
      ],
    ];
    foreach ($malformed as $raw) {
      $this->assertSame([], PublishSchedule::normalizeWeekdays($raw, TRUE));
      $this->assertFalse(PublishSchedule::isAllowed($raw, $monday, 'Europe/Berlin', TRUE));
    }
  }

  /**
   * Keyed boolean maps, checkbox maps, and integer lists normalize cleanly.
   */
  public function testNormalizationOfValidInputs(): void {
    $booleanMap = [
      1 => TRUE,
      2 => TRUE,
      3 => TRUE,
      4 => TRUE,
      5 => TRUE,
      6 => FALSE,
      7 => FALSE,
    ];
    $this->assertSame([1, 2, 3, 4, 5], PublishSchedule::normalizeWeekdays($booleanMap, TRUE));
    // Sparse disable map on an upgraded site defaults omitted days to enabled.
    $this->assertSame([1, 2, 3, 4, 5], PublishSchedule::normalizeWeekdays([6 => FALSE, 7 => FALSE], TRUE));
    $this->assertSame($booleanMap, PublishSchedule::toConfigMap([1, 2, 3, 4, 5]));
    $this->assertSame(
      [1 => FALSE, 2 => FALSE, 3 => FALSE, 4 => FALSE, 5 => FALSE, 6 => FALSE, 7 => FALSE],
      PublishSchedule::toConfigMap([]),
    );

    $checkboxes = [
      1 => '1',
      2 => '2',
      3 => '3',
      4 => '4',
      5 => '5',
      6 => 0,
      7 => '0',
    ];
    $this->assertSame([1, 2, 3, 4, 5], PublishSchedule::normalizeWeekdays($checkboxes, TRUE));
    $this->assertSame([1, 3, 5], PublishSchedule::normalizeWeekdays(['5', 1, ' 3 ', 1, '3'], TRUE));
  }

  /**
   * Weekday evaluation honors the site time zone across midnight and DST.
   */
  public function testTimezoneBoundariesAndDst(): void {
    $weekdaysOnly = PublishSchedule::toConfigMap([1, 2, 3, 4, 5]);

    // Friday 23:30 UTC is already Saturday 00:30 in Europe/Berlin (CET).
    $fridayLateUtc = (new \DateTimeImmutable('2026-12-11 23:30:00', new \DateTimeZone('UTC')))->getTimestamp();
    $this->assertSame(5, PublishSchedule::weekdayForTimestamp($fridayLateUtc, 'UTC'));
    $this->assertSame(6, PublishSchedule::weekdayForTimestamp($fridayLateUtc, 'Europe/Berlin'));
    $this->assertTrue(PublishSchedule::isAllowed($weekdaysOnly, $fridayLateUtc, 'UTC'));
    $this->assertFalse(PublishSchedule::isAllowed($weekdaysOnly, $fridayLateUtc, 'Europe/Berlin'));

    // Sunday 23:30 UTC is already Monday 00:30 in Europe/Berlin (CET).
    $sundayLateUtc = (new \DateTimeImmutable('2026-12-13 23:30:00', new \DateTimeZone('UTC')))->getTimestamp();
    $this->assertSame(7, PublishSchedule::weekdayForTimestamp($sundayLateUtc, 'UTC'));
    $this->assertSame(1, PublishSchedule::weekdayForTimestamp($sundayLateUtc, 'Europe/Berlin'));
    $this->assertFalse(PublishSchedule::isAllowed($weekdaysOnly, $sundayLateUtc, 'UTC'));
    $this->assertTrue(PublishSchedule::isAllowed($weekdaysOnly, $sundayLateUtc, 'Europe/Berlin'));

    // Summer DST: Sunday 22:30 UTC is already Monday 00:30 in Berlin (CEST).
    $summerSundayLateUtc = (new \DateTimeImmutable('2026-07-05 22:30:00', new \DateTimeZone('UTC')))->getTimestamp();
    $this->assertSame(7, PublishSchedule::weekdayForTimestamp($summerSundayLateUtc, 'UTC'));
    $this->assertSame(1, PublishSchedule::weekdayForTimestamp($summerSundayLateUtc, 'Europe/Berlin'));
    $this->assertTrue(PublishSchedule::isAllowed($weekdaysOnly, $summerSundayLateUtc, 'Europe/Berlin'));
  }

  /**
   * Calendar-day cutoffs stay on the same wall-clock hour across DST changes.
   */
  public function testCalendarDayCutoffsAcrossSpringAndAutumnDst(): void {
    $berlin = new \DateTimeZone('Europe/Berlin');

    // Autumn 2026: clocks fall back on 2026-10-25 (25-hour day).
    $autumnNoon = (new \DateTimeImmutable('2026-10-25 12:00:00', $berlin))->getTimestamp();
    [$createdCutoff, $changedCutoff] = PublishSchedule::cutoffTimestamps($autumnNoon, 1, 6, 'Europe/Berlin');
    $expectedCreated = (new \DateTimeImmutable('2026-10-24 12:00:00', $berlin))->getTimestamp();
    $expectedChanged = (new \DateTimeImmutable('2026-10-24 18:00:00', $berlin))->getTimestamp();
    $this->assertSame($expectedCreated, $createdCutoff);
    $this->assertSame($expectedChanged, $changedCutoff);

    // Spring 2026: clocks spring forward on 2026-03-29 (23-hour day).
    $springNoon = (new \DateTimeImmutable('2026-03-29 12:00:00', $berlin))->getTimestamp();
    [$springCreated, $springChanged] = PublishSchedule::cutoffTimestamps($springNoon, 1, 6, 'Europe/Berlin');
    $expectedSpringCreated = (new \DateTimeImmutable('2026-03-28 12:00:00', $berlin))->getTimestamp();
    $expectedSpringChanged = (new \DateTimeImmutable('2026-03-28 18:00:00', $berlin))->getTimestamp();
    $this->assertSame($expectedSpringCreated, $springCreated);
    $this->assertSame($expectedSpringChanged, $springChanged);
  }

  /**
   * Invalid, empty, or NULL timezone values fall back strictly to UTC.
   */
  public function testTimezoneFallbacks(): void {
    $previous = date_default_timezone_get();
    date_default_timezone_set('America/New_York');
    try {
      $this->assertSame('UTC', PublishSchedule::resolveTimezone('Not/A_Real_Zone')->getName());
      $this->assertSame('UTC', PublishSchedule::resolveTimezone('')->getName());
      $this->assertSame('UTC', PublishSchedule::resolveTimezone(NULL)->getName());
      $sundayLateUtc = (new \DateTimeImmutable('2026-12-13 23:30:00', new \DateTimeZone('UTC')))->getTimestamp();
      $this->assertSame(7, PublishSchedule::weekdayForTimestamp($sundayLateUtc, 'Not/A_Real_Zone'));
      $this->assertSame(7, PublishSchedule::weekdayForTimestamp($sundayLateUtc, NULL));
    }
    finally {
      date_default_timezone_set($previous);
    }
  }

  /**
   * Status ID normalization supports both associative maps and plain lists.
   */
  public function testNormalizeStatusIds(): void {
    $this->assertSame(['5', '30'], PublisherService::normalizeStatusIds([5 => '5', 30 => '30', 6 => 0]));
    $this->assertSame(['42', '99'], PublisherService::normalizeStatusIds([42, 99]));
    $this->assertSame([], PublisherService::normalizeStatusIds([0, '', FALSE, TRUE, 'abc', -3]));
    $this->assertSame([], PublisherService::normalizeStatusIds(NULL));
  }

}
