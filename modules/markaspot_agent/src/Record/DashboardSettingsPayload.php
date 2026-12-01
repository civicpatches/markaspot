<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Record;

use Drupal\markaspot_agent\Enum\Affiliation;

/**
 * Builds the private settings document and write receipts.
 */
final class DashboardSettingsPayload {

  /**
   * Builds the settings JSON document.
   *
   * Shape: enabled, stopped, hasStarted, changedAt (ISO 8601 UTC),
   * affiliation, instruction {text, version, effectiveSince (ISO 8601 UTC)},
   * usage {day (local YYYY-MM-DD), tokens, limit}, decisionNotice. Version 0
   * and null text/time mean no saved instruction. Text is plain text.
   *
   * @param array{city: array<string, mixed>, instruction: array<string, mixed>, day: string, tokens: int} $records
   *   Current city, instruction and local day budget.
   *
   * @return array<string, mixed>
   *   The settings document.
   */
  public static function settings(array $records): array {
    $city = $records['city'];
    $instruction = $records['instruction'];
    return [
      'enabled' => (bool) ($city['enabled'] ?? FALSE),
      'stopped' => (bool) ($city['stopped'] ?? TRUE),
      'hasStarted' => isset($city['started_at']),
      'changedAt' => DashboardActivityPayload::time($city['stop_changed'] ?? NULL),
      'affiliation' => isset($city['started_at'])
        ? DashboardActivityPayload::affiliation($city['stop_uid'], Affiliation::CityAdministration->value)
        : NULL,
      'instruction' => [
        'text' => $instruction['instruction'] ?? NULL,
        'version' => (int) ($instruction['version'] ?? 0),
        'effectiveSince' => DashboardActivityPayload::time($instruction['created_at'] ?? NULL),
      ],
      'usage' => [
        'day' => $records['day'],
        'tokens' => $records['tokens'],
        'limit' => isset($city['day_limit']) ? (int) $city['day_limit'] : NULL,
      ],
      'decisionNotice' => 'Der Agent schlägt vor, ein Mensch entscheidet.',
    ];
  }

  /**
   * Start/stop success JSON: {stopped: boolean}.
   *
   * @return array{stopped: bool}
   *   The committed stop flag.
   */
  public static function stopped(bool $stopped): array {
    return ['stopped' => $stopped];
  }

  /**
   * Instruction success JSON: {version: integer}.
   *
   * @return array{version: int}
   *   The committed instruction version.
   */
  public static function version(int $version): array {
    return ['version' => $version];
  }

}
