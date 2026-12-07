<?php

declare(strict_types=1);

namespace Drupal\markaspot_publisher;

use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Evaluates configured publication weekdays and cutoffs in the site time zone.
 */
final class PublishSchedule {

  /**
   * ISO-8601 weekdays (1 = Monday through 7 = Sunday).
   */
  public const ALL_WEEKDAYS = [1, 2, 3, 4, 5, 6, 7];

  /**
   * Normalizes configured weekdays to sorted ISO-8601 integers (1..7).
   *
   * Supports three strict shapes:
   * - Keyed boolean map ([1 => TRUE, ..., 6 => FALSE, 7 => FALSE], including
   *   sparse disable overrides such as [6 => FALSE, 7 => FALSE] on upgraded
   *   sites where omitted weekdays default to enabled).
   * - Form API checkboxes map ([1 => '1', ..., 6 => 0, 7 => 0]).
   * - Plain ISO-8601 weekday list ([1, 2, 3, 4, 5]).
   *
   * Absent configuration ($keyPresent = FALSE) keeps all seven days enabled.
   * Explicit NULL, empty arrays, mixed shapes (for example a list override
   * merged onto a stored boolean map), unknown keys, or invalid values fail
   * closed and return [].
   *
   * @param mixed $raw
   *   The raw publish_weekdays configuration value.
   * @param bool $keyPresent
   *   Whether publish_weekdays exists in configuration.
   *
   * @return int[]
   *   Sorted unique ISO-8601 weekday numbers (1 = Monday .. 7 = Sunday).
   */
  public static function normalizeWeekdays(mixed $raw, bool $keyPresent = TRUE): array {
    if (!$keyPresent) {
      return self::ALL_WEEKDAYS;
    }
    if (!is_array($raw) || $raw === []) {
      return [];
    }

    if (array_is_list($raw)) {
      $days = [];
      foreach ($raw as $value) {
        $day = self::parseWeekday($value);
        if ($day === NULL) {
          return [];
        }
        $days[$day] = $day;
      }
      ksort($days, SORT_NUMERIC);
      return array_values($days);
    }

    $hasBool = FALSE;
    $hasNonBool = FALSE;
    foreach ($raw as $value) {
      if (is_bool($value)) {
        $hasBool = TRUE;
      }
      else {
        $hasNonBool = TRUE;
      }
    }
    // Reject mixed shapes (such as a list override merged onto a boolean map).
    if ($hasBool && $hasNonBool) {
      return [];
    }

    if ($hasBool) {
      // Sparse boolean maps (e.g. [6 => FALSE, 7 => FALSE] on upgraded sites)
      // default omitted days to enabled; invalid keys fail closed.
      $days = array_combine(self::ALL_WEEKDAYS, self::ALL_WEEKDAYS);
      foreach ($raw as $key => $value) {
        $day = self::parseWeekday($key);
        if ($day === NULL) {
          return [];
        }
        if ($value === FALSE) {
          unset($days[$day]);
        }
      }
      ksort($days, SORT_NUMERIC);
      return array_values($days);
    }

    // Drupal Form API checkboxes map: keys 1..7 with value equal to key or 0.
    $days = [];
    foreach ($raw as $key => $value) {
      $day = self::parseWeekday($key);
      if ($day === NULL) {
        return [];
      }
      if ($value === 0 || $value === '0') {
        continue;
      }
      $valueDay = self::parseWeekday($value);
      if ($valueDay !== $day) {
        return [];
      }
      $days[$day] = $day;
    }

    ksort($days, SORT_NUMERIC);
    return array_values($days);
  }

  /**
   * Normalizes publish_weekdays from a loaded configuration object.
   *
   * Distinguishes an absent key (backwards-compatible default of all seven
   * days) from an explicit NULL or empty value (fails closed).
   *
   * @param \Drupal\Core\Config\Config $config
   *   The markaspot_publisher.settings configuration object.
   *
   * @return int[]
   *   Sorted unique ISO-8601 weekday numbers (1 = Monday .. 7 = Sunday).
   */
  public static function normalizeFromConfig(Config $config): array {
    $data = $config->get();
    if (!is_array($data) || !array_key_exists('publish_weekdays', $data)) {
      return self::ALL_WEEKDAYS;
    }
    return self::normalizeWeekdays($data['publish_weekdays'], TRUE);
  }

  /**
   * Converts a list of ISO-8601 weekday numbers into a keyed boolean map.
   *
   * A keyed map (1..7 => bool) merges predictably with Drupal's settings.php
   * config overrides, unlike a 0-indexed list where shorter overrides leave
   * trailing stored days enabled.
   *
   * @param int[] $days
   *   Allowed ISO-8601 weekday numbers.
   *
   * @return array<int, bool>
   *   Map of ISO-8601 weekdays 1..7 to enabled booleans.
   */
  public static function toConfigMap(array $days): array {
    $normalized = self::normalizeWeekdays($days, TRUE);
    $map = [];
    foreach (self::ALL_WEEKDAYS as $day) {
      $map[$day] = in_array($day, $normalized, TRUE);
    }
    return $map;
  }

  /**
   * Resolves a valid DateTimeZone, falling back strictly to UTC.
   *
   * Avoids date_default_timezone_get() because Drupal's TimeZoneResolver can
   * set the process timezone to an authenticated user's personal preference.
   *
   * @param string|null $timezoneName
   *   Configured timezone identifier (for example from system.date).
   *
   * @return \DateTimeZone
   *   A valid timezone object.
   */
  public static function resolveTimezone(?string $timezoneName = NULL): \DateTimeZone {
    $candidate = is_string($timezoneName) ? trim($timezoneName) : '';
    if ($candidate === '') {
      return new \DateTimeZone('UTC');
    }
    try {
      return new \DateTimeZone($candidate);
    }
    catch (\Exception) {
      return new \DateTimeZone('UTC');
    }
  }

  /**
   * Returns the ISO-8601 weekday (1..7) for a UNIX timestamp in a time zone.
   */
  public static function weekdayForTimestamp(int $timestamp, ?string $timezoneName = NULL): int {
    $timezone = self::resolveTimezone($timezoneName);
    return (int) (new \DateTimeImmutable('@' . $timestamp))
      ->setTimezone($timezone)
      ->format('N');
  }

  /**
   * Checks whether automatic publication is allowed for raw config data.
   *
   * @param mixed $rawWeekdays
   *   The raw publish_weekdays configuration value.
   * @param int $timestamp
   *   UNIX timestamp to evaluate.
   * @param string|null $timezoneName
   *   Site timezone identifier.
   * @param bool $keyPresent
   *   Whether publish_weekdays exists in configuration.
   *
   * @return bool
   *   TRUE if publication is allowed on that weekday, FALSE otherwise.
   */
  public static function isAllowed(
    mixed $rawWeekdays,
    int $timestamp,
    ?string $timezoneName = NULL,
    bool $keyPresent = TRUE,
  ): bool {
    $allowed = self::normalizeWeekdays($rawWeekdays, $keyPresent);
    if ($allowed === []) {
      return FALSE;
    }
    return in_array(self::weekdayForTimestamp($timestamp, $timezoneName), $allowed, TRUE);
  }

  /**
   * Checks whether automatic publication is allowed for site configuration.
   */
  public static function isAllowedForConfig(ConfigFactoryInterface $configFactory, int $timestamp): bool {
    $config = $configFactory->get('markaspot_publisher.settings');
    $allowed = self::normalizeFromConfig($config);
    if ($allowed === []) {
      return FALSE;
    }
    $timezone = $configFactory->get('system.date')->get('timezone.default');
    return in_array(
      self::weekdayForTimestamp($timestamp, is_string($timezone) ? $timezone : NULL),
      $allowed,
      TRUE,
    );
  }

  /**
   * Computes calendar-day created and changed cutoffs in the site time zone.
   *
   * Uses DateTimeImmutable calendar-day subtraction so DST transitions keep
   * the same wall-clock cutoff hour rather than shifting by one hour.
   *
   * @param int $now
   *   Current UNIX timestamp.
   * @param int $days
   *   Publication delay in calendar days (>= 1).
   * @param int $thresholdHours
   *   Manual-unpublish detection threshold in hours (>= 1).
   * @param string|null $timezoneName
   *   Site timezone identifier.
   *
   * @return array{0: int, 1: int}
   *   Tuple of [createdCutoff, changedCutoff] UNIX timestamps.
   */
  public static function cutoffTimestamps(
    int $now,
    int $days,
    int $thresholdHours,
    ?string $timezoneName = NULL,
  ): array {
    $timezone = self::resolveTimezone($timezoneName);
    $createdCutoff = (new \DateTimeImmutable('@' . $now))
      ->setTimezone($timezone)
      ->modify('-' . $days . ' days')
      ->getTimestamp();
    $changedCutoff = (new \DateTimeImmutable('@' . $createdCutoff))
      ->setTimezone($timezone)
      ->modify('+' . $thresholdHours . ' hours')
      ->getTimestamp();
    return [$createdCutoff, $changedCutoff];
  }

  /**
   * Parses a strict ISO-8601 weekday number (1..7) from an int or string.
   */
  private static function parseWeekday(mixed $value): ?int {
    if (is_int($value)) {
      return ($value >= 1 && $value <= 7) ? $value : NULL;
    }
    if (is_string($value)) {
      $trimmed = trim($value);
      if (preg_match('/^[1-7]$/', $trimmed) === 1) {
        return (int) $trimmed;
      }
    }
    return NULL;
  }

}
