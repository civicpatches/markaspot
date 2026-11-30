<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Database\Statement\FetchAs;
use Drupal\markaspot_agent\Enum\ActorKind;
use Drupal\markaspot_agent\Enum\Affiliation;
use Drupal\markaspot_agent\Enum\CheckTrigger;
use Drupal\markaspot_agent\Record\CheckInput;
use Drupal\markaspot_agent\Record\EventActor;
use Drupal\markaspot_agent\Record\ValueSnapshot;

/**
 * Installs the records and provides fictional input snapshots.
 */
abstract class AgentRecordTestBase extends AgentReportTestBase {

  /**
   * Builds a check input with fixed fictional metadata.
   *
   * @param int $report
   *   The report ID.
   * @param string $capability
   *   The capability code.
   * @param string $text
   *   The report text to fingerprint.
   * @param int $revision
   *   The report revision ID.
   * @param int|null $category
   *   The category ID, or NULL to use the fixture source.
   * @param list<int> $offices
   *   The report offices in field order.
   * @param int|null $city
   *   The root, or NULL to use the fixture city.
   */
  protected function input(
    int $report = 101,
    string $capability = 'category',
    string $text = 'Baseline text',
    int $revision = 123,
    ?int $category = NULL,
    array $offices = [8, 9],
    ?int $city = NULL,
  ): CheckInput {
    return new CheckInput(
      $report, $city ?? (int) $this->city->id(), $capability, CheckTrigger::Published,
      $category ?? (int) $this->source->id(), 75, $revision, hash('sha256', $text),
      'prompt.3', 17, hash('sha256', 'Catalog snapshot'), $this->model(), $offices,
    );
  }

  /**
   * Captures a fictional human affiliation.
   */
  protected function person(int $id = 11): EventActor {
    return new EventActor(ActorKind::Person, $id, Affiliation::Office, new ValueSnapshot(8, 'Fixture office'));
  }

  /**
   * Opens a proposal from a check through the records API.
   */
  protected function openProposal(int $check, ?string $reasoning = NULL): int {
    $proposal = $this->records->openProposal(
      $check, new ValueSnapshot((int) $this->source->id(), 'Paving at capture'),
      new ValueSnapshot((int) $this->target->id(), 'Trees at capture'), [8, 9], $reasoning,
    );
    $this->assertNotNull($proposal);
    return $proposal;
  }

  /**
   * Reads a test table in primary key order.
   *
   * @return list<array<string, mixed>>
   *   The rows in ID order.
   */
  protected function rows(string $table): array {
    return $this->database->select($table, 'record')->fields('record')->orderBy('id')->execute()->fetchAll(FetchAs::Associative);
  }

  /**
   * Fetches one stored record.
   *
   * @return array<string, mixed>
   *   The stored data.
   */
  protected function stored(string $table, int $id): array {
    $row = $this->database->select($table, 'record')->fields('record')->condition('id', $id)->execute()->fetchAssoc();
    $this->assertIsArray($row);
    return $row;
  }

}
