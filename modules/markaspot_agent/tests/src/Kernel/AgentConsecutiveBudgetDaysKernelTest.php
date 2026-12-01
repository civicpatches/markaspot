<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\markaspot_agent\AgentBudget;
use Drupal\markaspot_agent\AgentOperatorSignals;
use Drupal\markaspot_agent\Enum\AttemptError;
use Drupal\markaspot_agent\Exception\AgentRequestException;
use Drupal\Tests\markaspot_agent\Stub\AgentClock;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Exercises the budget signal through the real reservation service.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentConsecutiveBudgetDaysKernelTest extends AgentRequestTestBase {

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->getDefinition('datetime.time')->setClass(AgentClock::class);
  }

  /**
   * Only consecutive reached dates in the installation timezone qualify.
   */
  public function testGapAndLocalMidnight(): void {
    $this->enableModules(['dblog']);
    $this->installSchema('dblog', ['watchdog']);
    $this->config('system.date')->set('timezone.default', 'Europe/Berlin')->save();
    $clock = $this->container->get('datetime.time');
    $budget = $this->container->get(AgentBudget::class);
    $city = (int) $this->city->id();
    $this->settings->setDayLimit($city, AgentBudget::REQUEST_LIMIT);

    // March 28 had usage, but only March 27 and 29 reached the limit.
    $clock->now = strtotime('2026-03-27T12:00:00Z');
    $budget->reserve($city);
    $this->assertBudgetBlocked($budget, $city);
    $clock->now = strtotime('2026-03-28T12:00:00Z');
    $budget->reserve($city);
    $clock->now = strtotime('2026-03-29T21:59:59Z');
    $budget->reserve($city);
    $this->assertBudgetBlocked($budget, $city);

    // The local date rolls over while UTC is still on March 29.
    $clock->now = strtotime('2026-03-29T22:00:00Z');
    $budget->reserve($city);
    $this->assertBudgetBlocked($budget, $city);
    $this->assertSame([], $this->signalDates());

    $clock->now = strtotime('2026-03-30T22:00:00Z');
    $budget->reserve($city);
    $this->assertSame([], $this->signalDates());
    $this->assertBudgetBlocked($budget, $city);
    $this->assertBudgetBlocked($budget, $city);
    $this->assertSame([['@city' => $city, '@day' => 20260331]], $this->signalDates());
  }

  /**
   * Confirms that another reservation is refused for the day.
   */
  private function assertBudgetBlocked(AgentBudget $budget, int $city): void {
    try {
      $budget->reserve($city);
      $this->fail('The budget must refuse another reservation.');
    }
    catch (AgentRequestException $exception) {
      $this->assertSame(AttemptError::DailyLimit, $exception->error);
    }
  }

  /**
   * Reads the exact substitutions of the consecutive-budget log entries.
   *
   * @return list<array<string, int>>
   *   The numeric city and date values from each signal.
   */
  private function signalDates(): array {
    $variables = $this->database->select('watchdog', 'log')->fields('log', ['variables'])
      ->condition('type', 'markaspot_agent')
      ->condition('message', AgentOperatorSignals::CONSECUTIVE_BUDGET_DAYS . ' city=@city day=@day')
      ->orderBy('wid')->execute()->fetchCol();
    return array_map(static fn (string $value): array => unserialize($value, ['allowed_classes' => FALSE]), $variables);
  }

}
