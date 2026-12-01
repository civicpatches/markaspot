<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\markaspot_agent\Drush\Commands\AgentCommands;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Compares agent visibility with the real anonymous GeoReport list.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentGeoReportSubsetKernelTest extends AgentVisibilityTestBase {

  /**
   * Detects a drifted area relationship without exposing report content.
   */
  public function testEqualSetsPassAndDifferenceNamesOnlyTheReportId(): void {
    $city = (int) $this->city->id();
    $this->report('Public local', $this->officeA);
    $district = $this->area('Public district', $this->city);
    $this->report('Public descendant', root: $district);
    // The drifted report must land beyond the first 100 rows.
    for ($i = 0; $i < 98; $i++) {
      $this->report('Public report');
    }
    $drifted = $this->report('Public report with a relationship that will drift');
    $foreign = $this->report('Public report in another city', root: $this->otherCity);
    $commands = AgentCommands::create($this->container);
    $commands->setInput(new ArrayInput([]));
    $output = new BufferedOutput();
    $commands->setOutput($output);

    $this->assertSame(0, $commands->compareGeoReport($city));
    $this->assertSame([
      'agent_count' => 101,
      'georeport_count' => 101,
      'agent_only' => [],
      'georeport_only' => [],
    ], json_decode($output->fetch(), TRUE, flags: JSON_THROW_ON_ERROR));

    $this->moveAreaRelationship($foreign, $drifted);
    $this->assertSame(1, $commands->compareGeoReport($city));
    $this->assertSame([
      'agent_count' => 100,
      'georeport_count' => 101,
      'agent_only' => [],
      'georeport_only' => [(int) $drifted->id()],
    ], json_decode($output->fetch(), TRUE, flags: JSON_THROW_ON_ERROR));
    $this->assertSame($this->operator, $this->container->get('current_user')->getAccount());
  }

}
