<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Database\Database;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\markaspot_agent\Drush\Commands\AgentCommands;
use Drupal\markaspot_agent\Record\ModelIdentity;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Proves the timing command processes real work without persisting it.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentCronTimingKernelTest extends AgentSaveTriggerTestBase {

  /**
   * Runs the three scripted requests and rolls back every agent and node row.
   */
  public function testCronTimingRollsBackAllRows(): void {
    $city = (int) $this->city->id();
    $this->createOffice('Fixture office', $this->target);
    $this->startCity();
    $this->settings->enterCombination($city, new ModelIdentity('openai', 'save-fixture-model', 'save-fixture.invalid'));
    $report = $this->newReport(['changed' => 1000]);
    $report->save();
    $this->assertSame('waiting', $this->checks($report)[0]['state']);

    $before = $this->snapshot();
    $commands = AgentCommands::create($this->container);
    $commands->setInput(new ArrayInput([]));
    $output = new BufferedOutput();
    $commands->setOutput($output);
    $this->assertSame(1, $commands->timeCron($city));
    $this->assertSame('', $output->fetch());
    $this->assertSame($before, $this->snapshot());

    $key = $this->database->getKey();
    Database::startLog('agent_cron_timing', $key);
    $exit = $commands->timeCron($city, ['scrubbed-copy' => TRUE]);
    $queries = Database::getLog('agent_cron_timing', $key);
    $this->assertSame(0, $exit);
    $result = json_decode($output->fetch(), TRUE, flags: JSON_THROW_ON_ERROR);
    $this->assertSame([
      'reports_considered' => 1,
      'checks_processed' => 1,
      'duration_ms' => $result['duration_ms'],
    ], $result);
    $this->assertIsInt($result['duration_ms']);
    $this->assertGreaterThan(0, $result['duration_ms']);

    $sql = array_column($queries, 'query');
    $this->assertCount(3, preg_grep('/^INSERT INTO .*markaspot_agent_request\b/', $sql));
    $this->assertCount(3, preg_grep('/^INSERT INTO .*markaspot_agent_tool_call\b/', $sql));
    $this->assertCount(3, preg_grep('/^INSERT INTO .*markaspot_agent_reservation\b/', $sql));
    $this->assertFalse($this->database->inTransaction());
    $this->assertSame($before, $this->snapshot());
  }

  /**
   * Captures all agent tables and all node data and revision tables.
   */
  private function snapshot(): array {
    $tables = $this->database->schema()->findTables('node%');
    $tables = array_unique([...array_keys(markaspot_agent_schema()), ...array_keys($tables)]);
    $snapshot = [];
    foreach ($tables as $table) {
      $rows = $this->database->select($table, 't')->fields('t')->execute()->fetchAll(FetchAs::Associative);
      sort($rows);
      $snapshot[$table] = $rows;
    }
    return $snapshot;
  }

}
