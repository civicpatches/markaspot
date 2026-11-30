<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Database\Statement\FetchAs;
use Drupal\markaspot_agent\AgentSettings;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests retained instruction versions and binding when a check begins.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentInstructionVersionKernelTest extends AgentRecordTestBase {

  /**
   * Keeps exact Unicode plain text, account, time and version events.
   */
  public function testImmutableVersionsAndCharacterLimit(): void {
    $settings = $this->container->get(AgentSettings::class);
    $city = (int) $this->city->id();
    $settings->enable($city, 24000);
    $limit = str_repeat('ü', 2000);
    $literal = "  <Text>\n&Amp;  ";
    $this->assertSame(1, $settings->saveInstruction($city, $this->operator, $limit));
    try {
      $settings->saveInstruction($city, $this->operator, $limit . 'ü');
      $this->fail('An instruction of 2,001 characters must be refused.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('Work instructions must be plain text of at most 2,000 characters.', $exception->getMessage());
    }
    $this->assertSame(2, $settings->saveInstruction($city, $this->operator, $literal));
    $this->assertSame($limit, $settings->instruction($city, 'category', 1));
    $this->assertSame($literal, $settings->instruction($city, 'category', 2));
    $this->assertNull($settings->instruction($city, 'other', 2));

    $rows = $this->database->select('markaspot_agent_instruction', 'i')->fields('i')
      ->condition('gid', $city)->orderBy('version')->execute()->fetchAll(FetchAs::Associative);
    $events = array_values(array_filter($this->events(), static fn (array $row): bool => $row['kind'] === 'instruction_changed'));
    $this->assertCount(2, $events);
    $this->assertSame([NULL, '1'], array_column($events, 'value_before_name'));
    $this->assertSame(['1', '2'], array_column($events, 'value_after_name'));
    $this->assertSame(['person', 'person'], array_column($events, 'actor_kind'));
    $this->assertSame(array_column($rows, 'uid'), array_column($events, 'actor_id'));
    $this->assertSame(array_column($rows, 'created_at'), array_column($events, 'recorded_at'));
    $this->assertSame((int) $this->operator->id(), (int) $rows[1]['uid']);
  }

  /**
   * Changes while waiting bind at first attempt and survive later retries.
   */
  public function testBindsTheVersionCurrentWhenTheCheckBegins(): void {
    $settings = $this->container->get(AgentSettings::class);
    $city = (int) $this->city->id();
    $settings->enable($city, 24000);
    $settings->start($city, $this->operator);
    $this->assertSame(1, $settings->saveInstruction($city, $this->operator, 'First'));
    $waiting = $this->records->createCheck($this->input());
    $this->assertSame(2, $settings->saveInstruction($city, $this->operator, 'While waiting'));
    $attempt = $this->records->beginAttempt($waiting);
    $this->assertNotNull($attempt);
    $this->assertSame(2, (int) $this->stored('markaspot_agent_check', $waiting)['instruction_version']);
    $this->assertSame('While waiting', $settings->instruction($city, 'category', 2));
    $this->assertSame(3, $settings->saveInstruction($city, $this->operator, 'After the check began'));
    $this->assertTrue($this->records->finishAttempt($attempt, 0, 0, 0));
    $this->assertNotNull($this->records->beginAttempt($waiting));
    $this->assertSame(2, (int) $this->stored('markaspot_agent_check', $waiting)['instruction_version']);

    $next = $this->records->createCheck($this->input(report: 102));
    $this->assertNotNull($this->records->beginAttempt($next));
    $this->assertSame(3, (int) $this->stored('markaspot_agent_check', $next)['instruction_version']);
  }

}
