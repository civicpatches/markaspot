<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Record;

use Drupal\Component\Uuid\Uuid;
use Drupal\markaspot_agent\Enum\EventKind;
use Symfony\Component\HttpFoundation\Request;

/**
 * Parses the activity query in the installation's calendar.
 */
final readonly class ActivityFilter {

  /**
   * Constructs the normalized filters and exclusive sequence cursor.
   */
  private function __construct(
    public int $from,
    public int $until,
    public ?EventKind $kind,
    public ?int $office,
    public ?string $report,
    public string $search,
    public ?int $cursor,
    public int $limit,
    public bool $eventsOnly,
  ) {}

  /**
   * Reads and validates the activity query parameters.
   *
   * Accepts from/to (inclusive YYYY-MM-DD), kind, office, report (UUID), q,
   * cursor, limit (1 to 100) and eventsOnly (1). Dates are clamped to the
   * latest 90 local dates and the retention horizon.
   */
  public static function fromRequest(Request $request, \DateTimeImmutable $horizon, \DateTimeImmutable $today): self {
    $query = $request->query->all();
    foreach (['from', 'to', 'kind', 'office', 'report', 'q', 'cursor', 'limit', 'eventsOnly'] as $name) {
      if (isset($query[$name]) && !is_string($query[$name])) {
        throw new \InvalidArgumentException('Invalid activity filter.');
      }
    }
    $kind = isset($query['kind']) ? EventKind::tryFrom($query['kind']) : NULL;
    $report = $query['report'] ?? NULL;
    $search = trim($query['q'] ?? '');
    $eventsOnly = $query['eventsOnly'] ?? NULL;
    $from = isset($query['from']) ? self::date($query['from'], $today) : $horizon;
    $to = isset($query['to']) ? self::date($query['to'], $today) : $today;
    if ((isset($query['kind']) && $kind === NULL)
      || ($eventsOnly !== NULL && $eventsOnly !== '1')
      || ($report !== NULL && !Uuid::isValid($report))
      || !mb_check_encoding($search, 'UTF-8') || mb_strlen($search, 'UTF-8') > 255
      || (isset($query['from'], $query['to']) && $from > $to)) {
      throw new \InvalidArgumentException('Invalid activity filter.');
    }
    return new self(
      max($from, $horizon, $today->modify('-89 days'))->getTimestamp(),
      min($today, $to)->modify('+1 day')->getTimestamp(),
      $kind,
      self::positiveInteger($query['office'] ?? NULL),
      $report,
      $search,
      self::positiveInteger($query['cursor'] ?? NULL),
      self::positiveInteger($query['limit'] ?? NULL, 100) ?? 50,
      $eventsOnly === '1',
    );
  }

  /**
   * Parses a calendar day without allowing automatic date rollover.
   */
  private static function date(string $value, \DateTimeImmutable $today): \DateTimeImmutable {
    if (!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value)) {
      throw new \InvalidArgumentException('Invalid activity date.');
    }
    $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $today->getTimezone());
    if ($day === FALSE || $day->format('Y-m-d') !== $value) {
      throw new \InvalidArgumentException('Invalid activity date.');
    }
    return $day;
  }

  /**
   * Validates a sequence, office ID or page size.
   */
  private static function positiveInteger(?string $value, int $max = PHP_INT_MAX): ?int {
    if ($value === NULL) {
      return NULL;
    }
    $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);
    if ($number === FALSE) {
      throw new \InvalidArgumentException('Invalid numeric activity filter.');
    }
    return $number;
  }

}
