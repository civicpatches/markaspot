<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\group\Entity\Group as CityGroup;
use Drupal\markaspot_agent\AgentSettings;
use Drupal\markaspot_agent\Drush\Commands\AgentCommands;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\CheckState;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Tests that operator disablement is an atomic and city-scoped transition.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentOperatorDisableKernelTest extends AgentRecordTestBase {

  /**
   * A city stop preserves work. Operator disablement closes it with events.
   */
  public function testStopPreservesWorkAndDisableClosesOnlyThisCity(): void {
    $settings = $this->container->get(AgentSettings::class);
    $city = (int) $this->city->id();
    $settings->enable($city, 50000);
    $settings->start($city, $this->operator);
    $openedCheck = $this->records->createCheck($this->input());
    $proposal = $this->openProposal($openedCheck);
    $waiting = $this->records->createCheck($this->input(report: 102));
    $working = $this->records->createCheck($this->input(report: 103));
    $this->assertNotNull($this->records->beginAttempt($working));
    $deferred = $this->records->createCheck($this->input(report: 104));
    $this->assertTrue($this->records->setCheckProgress($deferred, CheckState::Deferred, 2000000000, Cause::Retry));
    $other = CityGroup::create(['type' => 'jur', 'label' => 'Other city', 'uid' => 1, 'status' => TRUE]);
    $other->save();
    $foreign = $this->records->createCheck($this->input(report: 105, city: (int) $other->id()));
    $foreignProposal = $this->openProposal($this->records->createCheck($this->input(report: 106, city: (int) $other->id())));

    $this->assertTrue($settings->stop($city, $this->operator));
    $this->assertSame(1, (int) $this->stored('markaspot_agent_proposal', $proposal)['open_slot']);
    foreach ([$waiting, $working, $deferred] as $check) {
      $this->assertSame(1, (int) $this->stored('markaspot_agent_check', $check)['pending_slot']);
    }
    $this->assertFalse($settings->participates($city));

    $output = new BufferedOutput();
    $commands = $this->commands($output);
    $this->assertSame(0, $commands->disable($city));
    $this->assertStringContainsString('City disabled and open work closed.', $output->fetch());
    $ended = $this->stored('markaspot_agent_proposal', $proposal);
    $this->assertSame('withdrawn', $ended['end_kind']);
    $this->assertSame(Cause::OperatorDisabled->value, $ended['end_cause']);
    $this->assertSame('vom Betreiber abgeschaltet', Cause::from($ended['end_cause'])->label());
    $this->assertSame('operator', $ended['end_actor']);
    $this->assertNull($ended['open_slot']);
    foreach ([$waiting, $working, $deferred] as $check) {
      $finished = $this->stored('markaspot_agent_check', $check);
      $this->assertNull($finished['pending_slot']);
      $this->assertNull($finished['due_at']);
      $this->assertNotNull($finished['finished_at']);
      $this->assertSame(Cause::OperatorDisabled->value, $finished['superseded_cause']);
      $this->assertNull($this->records->beginAttempt($check));
    }
    $this->assertNull($this->stored('markaspot_agent_check', $openedCheck)['superseded_at']);
    $this->assertSame(1, (int) $this->stored('markaspot_agent_proposal', $foreignProposal)['open_slot']);
    $this->assertSame(1, (int) $this->stored('markaspot_agent_check', $foreign)['pending_slot']);

    $events = array_slice($this->events(), -5);
    $this->assertSame(['superseded', 'superseded', 'superseded', 'withdrawn', 'disabled'], array_column($events, 'kind'));
    $this->assertSame(array_fill(0, 5, 'operator'), array_column($events, 'actor_kind'));
    $this->assertSame(array_fill(0, 5, NULL), array_column($events, 'actor_id'));
    $this->assertSame([
      [NULL, 'operator_disabled'],
      [NULL, 'operator_disabled'],
      [NULL, 'operator_disabled'],
      [NULL, 'operator_disabled'],
      [NULL, NULL],
    ], array_map(static fn (array $row): array => [$row['system_path'], $row['cause']], $events));
    $this->assertSame(0, $commands->disable($city));
    $this->assertStringContainsString('City already disabled.', $output->fetch());
    $this->assertSame($events, array_slice($this->events(), -5));

    $this->assertTrue($settings->enable((int) $other->id(), 50000));
  }

  /**
   * A failed withdrawal rolls back the city, checks, proposals and events.
   */
  public function testDisableRollsBackEveryWriteOnFailure(): void {
    $settings = $this->container->get(AgentSettings::class);
    $city = (int) $this->city->id();
    $settings->enable($city, 50000);
    $proposal = $this->openProposal($this->records->createCheck($this->input()));
    $pending = $this->records->createCheck($this->input(report: 102));
    // A corrupt proposal cannot supply the required 9.1 model snapshot.
    $this->database->update('markaspot_agent_proposal')->fields(['model' => 'invalid model'])
      ->condition('id', $proposal)->execute();
    $before = $this->events();
    $output = new BufferedOutput();
    $this->assertSame(1, $this->commands($output)->disable($city));
    $this->assertStringNotContainsString('invalid model', $output->fetch());
    $this->assertSame(1, (int) $this->database->select('markaspot_agent_city', 'city')
      ->fields('city', ['enabled'])->condition('gid', $city)->execute()->fetchField());
    $this->assertSame(1, (int) $this->stored('markaspot_agent_check', $pending)['pending_slot']);
    $this->assertSame(1, (int) $this->stored('markaspot_agent_proposal', $proposal)['open_slot']);
    $this->assertSame($before, $this->events());
  }

  /**
   * Creates the operator command object with local in-memory output.
   */
  private function commands(BufferedOutput $output): AgentCommands {
    $commands = AgentCommands::create($this->container);
    $commands->setInput(new ArrayInput([]));
    $commands->setOutput($output);
    return $commands;
  }

}
