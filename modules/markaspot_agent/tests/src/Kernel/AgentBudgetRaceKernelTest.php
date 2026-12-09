<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\DatabaseException;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\markaspot_agent\AgentBudget;
use Drupal\markaspot_agent\AgentOperatorSignals;
use Drupal\markaspot_agent\Enum\AttemptError;
use Drupal\markaspot_agent\Enum\CityState;
use Drupal\markaspot_agent\Exception\AgentRequestException;
use Drupal\markaspot_agent\Record\ModelIdentity;
use Drupal\Tests\markaspot_agent\Stub\AgentClock;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Exercises independent reservations, settlement and local day transitions.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentBudgetRaceKernelTest extends AgentRequestTestBase {

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->getDefinition('datetime.time')->setClass(AgentClock::class);
  }

  /**
   * Two connections see the same ceiling, independently of report rollback.
   */
  public function testIndependentReservationsAndOneLimitEventPerDay(): void {
    $city = (int) $this->city->id();
    $this->settings->setDayLimit($city, 2 * AgentBudget::REQUEST_LIMIT);
    $clock = $this->container->get('datetime.time');
    $this->config('system.date')->set('timezone.default', 'Europe/Berlin')->save();
    $this->settings->enterCombination($city, new ModelIdentity('openai', 'save-fixture-model', 'save-fixture.invalid'));
    $check = $this->waitingCheck();
    $clock->now = strtotime('2026-03-29T22:30:00Z');
    $this->operator->set('timezone', 'Pacific/Honolulu');
    $previousTimezone = date_default_timezone_get();
    date_default_timezone_set('Pacific/Honolulu');
    try {
      $budget = $this->container->get(AgentBudget::class);
      $independent = $this->container->get('markaspot_agent.budget_connection');
      $this->assertInstanceOf(Connection::class, $independent);
      $this->assertNotSame($this->database->getClientConnection(), $independent->getClientConnection());
      $contender = new AgentBudget($this->database, $clock, $this->container->get('config.factory'), $this->container->get(AgentOperatorSignals::class));

      if ($independent->driver() === 'mysql') {
        $independent->query('SET SESSION innodb_lock_wait_timeout = 1');
        $limitChange = $this->database->startTransaction();
        try {
          $this->settings->setDayLimit($city, AgentBudget::REQUEST_LIMIT);
          try {
            $budget->reserve($city);
            $this->fail('A contender must wait for the operator limit row.');
          }
          catch (DatabaseException $exception) {
            $this->assertMatchesRegularExpression('/Lock wait timeout/i', $exception->getMessage());
          }
        }
        finally {
          $limitChange->rollBack();
        }
      }

      $reportTransaction = $this->database->startTransaction();
      try {
        $first = $budget->reserve($city);
      }
      finally {
        $reportTransaction->rollBack();
      }
      $this->assertSame(['2026-03-30' => AgentBudget::REQUEST_LIMIT], $this->dayCharges());
      $second = $contender->reserve($city);
      $this->assertSame(['2026-03-30' => 2 * AgentBudget::REQUEST_LIMIT], $this->dayCharges());
      foreach ([$budget, $contender] as $writer) {
        $this->assertDailyLimit(static fn () => $writer->reserve($city), strtotime('2026-03-30T22:00:00Z'));
      }
      $this->assertDailyLimit(fn () => $this->send($check), strtotime('2026-03-30T22:00:00Z'));
      $this->assertSame([], $this->outgoing);
      $this->assertSame('deferred', $this->checks()[0]['state']);
      $this->assertSame(CityState::DailyLimit, $this->settings->cityState($city)['state']);
      $this->assertSame('Tagesgrenze erreicht, weiter am 31.03.2026', $this->settings->cityState($city)['word']);
      $this->assertCount(1, $this->requestEvents('daily_limit_reached'));

      $clock->now = strtotime('2026-03-30T22:05:00Z');
      $next = $budget->reserve($city);
      $budget->settle($first, 345);
      $contender->settle($first, 12);
      $contender->release($second);
      $this->assertSame(['2026-03-30' => 345, '2026-03-31' => AgentBudget::REQUEST_LIMIT], $this->dayCharges());
      $this->assertSame(CityState::Working, $this->settings->cityState($city)['state']);
      $this->assertSame(120, $this->send($check)['usage']['total_tokens']);
      $this->assertCount(1, $this->outgoing);
      $this->assertDailyLimit(static fn () => $budget->reserve($city), strtotime('2026-03-31T22:00:00Z'));
      $this->assertCount(2, $this->requestEvents('daily_limit_reached'));
      $budget->release($next);
    }
    finally {
      date_default_timezone_set($previousTimezone);
    }
  }

  /**
   * Unknown usage and a timeout keep the full charge outside shared usage.
   */
  public function testUnknownUsageAndTimeoutPreserveBudget(): void {
    $city = (int) $this->city->id();
    $this->settings->setDayLimit($city, 5 * AgentBudget::REQUEST_LIMIT);
    $this->settings->enterCombination($city, new ModelIdentity('openai', 'save-fixture-model', 'save-fixture.invalid'));
    $this->database->insert('markaspot_ai_token_usage')->fields([
      'provider' => 'openai',
      'model' => 'fixture',
      'operation' => 'chat',
      'input_tokens' => 100,
      'output_tokens' => 10,
      'created' => $this->container->get('datetime.time')->getCurrentTime(),
    ])->execute();
    $shared = $this->database->select('markaspot_ai_token_usage', 't')->fields('t')->execute()->fetchAll(FetchAs::Associative);
    $check = $this->waitingCheck();

    $this->usage = NULL;
    $this->assertNull($this->send($check)['usage']);
    $this->usage = ['prompt_tokens' => 18];
    $this->assertNull($this->send($check)['usage']['total_tokens']);
    $this->status = 0;
    try {
      $this->send($check);
      $this->fail('The synthetic timeout must be classified.');
    }
    catch (AgentRequestException $exception) {
      $this->assertSame(AttemptError::Timeout, $exception->error);
      $this->assertTrue($exception->sent);
    }
    $this->assertSame([3 * AgentBudget::REQUEST_LIMIT], array_values($this->dayCharges()));

    $this->status = 200;
    $this->usage = ['prompt_tokens' => 20, 'completion_tokens' => 3];
    $this->send($check);
    $this->assertSame([3 * AgentBudget::REQUEST_LIMIT + 23], array_values($this->dayCharges()));
    $this->assertCount(4, $this->outgoing);
    $this->assertSame($shared, $this->database->select('markaspot_ai_token_usage', 't')->fields('t')->execute()->fetchAll(FetchAs::Associative));
  }

  /**
   * Contradictory, zero and incomplete usage cannot refund a sent request.
   */
  public function testInconsistentUsageKeepsFullCharge(): void {
    $city = (int) $this->city->id();
    $this->settings->setDayLimit($city, 8 * AgentBudget::REQUEST_LIMIT);
    $this->settings->enterCombination($city, new ModelIdentity('openai', 'save-fixture-model', 'save-fixture.invalid'));
    $check = $this->waitingCheck();

    $invalid = [
      ['total_tokens' => 0, 'prompt_tokens' => 20, 'completion_tokens' => 3],
      ['total_tokens' => -1, 'prompt_tokens' => 20, 'completion_tokens' => 3],
      ['total_tokens' => 24, 'prompt_tokens' => 20, 'completion_tokens' => 3],
      ['total_tokens' => 3, 'prompt_tokens' => 0, 'completion_tokens' => 3],
      ['total_tokens' => 23, 'prompt_tokens' => 20],
      ['total_tokens' => 23, 'completion_tokens' => 3],
      ['total_tokens' => 23],
      ['prompt_tokens' => 20, 'completion_tokens' => -1],
    ];
    foreach ($invalid as $index => $usage) {
      $this->usage = $usage;
      $this->send($check);
      $this->assertSame([($index + 1) * AgentBudget::REQUEST_LIMIT], array_values($this->dayCharges()));
    }
    $this->assertCount(count($invalid), $this->outgoing);
  }

  /**
   * Neither limit changes nor re-enablement may undercut a reservation.
   */
  public function testLimitChangesRespectTheCurrentBalance(): void {
    $city = (int) $this->city->id();
    $budget = $this->container->get(AgentBudget::class);
    $charged = $budget->reserve($city);
    $budget->settle($charged, 100);
    $reserved = $budget->reserve($city);
    $this->assertRejectedLimit(fn () => $this->settings->setDayLimit($city, AgentBudget::REQUEST_LIMIT + 99));
    $this->assertTrue($this->settings->setDayLimit($city, AgentBudget::REQUEST_LIMIT + 100));
    $this->assertTrue($this->settings->disable($city));
    $this->assertRejectedLimit(fn () => $this->settings->enable($city, AgentBudget::REQUEST_LIMIT + 99));
    $this->assertSame(CityState::Disabled, $this->settings->cityState($city)['state']);
    $budget->release($reserved);
    $this->assertTrue($this->settings->enable($city, 100));
    $this->assertSame([100], array_values($this->dayCharges()));
  }

  /**
   * Raising day_limit clears the active latch without corrupting history.
   */
  public function testRaisingDayLimitClearsSameDayLatch(): void {
    $this->config('system.date')->set('timezone.default', 'Europe/Berlin')->save();
    $clock = $this->container->get('datetime.time');
    $clock->now = strtotime('2026-04-01T10:00:00Z');
    $tomorrow = strtotime('2026-04-01T22:00:00Z');

    $city = (int) $this->city->id();
    $budget = $this->container->get(AgentBudget::class);
    $this->settings->enterCombination($city, new ModelIdentity('openai', 'save-fixture-model', 'save-fixture.invalid'));
    $this->settings->setDayLimit($city, 2 * AgentBudget::REQUEST_LIMIT);

    // Exhaust the limit via two concurrent reservations, trip the latch, then
    // settle down to 1,000 tokens.
    $first = $budget->reserve($city);
    $second = $budget->reserve($city);
    $check = $this->waitingCheck();
    $this->assertDailyLimit(fn () => $this->send($check), $tomorrow);
    $this->assertSame('deferred', $this->checks()[0]['state']);
    $this->assertSame('daily_limit', $this->checks()[0]['defer_code']);
    $this->assertSame(CityState::DailyLimit, $this->settings->cityState($city)['state']);
    $this->assertCount(1, $this->requestEvents('daily_limit_reached'));

    $budget->settle($first, 1000);
    $budget->release($second);

    // Lowering the limit must NEVER clear an active daily-limit latch.
    $this->assertTrue($this->settings->setDayLimit($city, 1000 + AgentBudget::REQUEST_LIMIT));
    $this->assertSame(CityState::DailyLimit, $this->settings->cityState($city)['state']);
    $this->assertSame('deferred', $this->checks()[0]['state']);
    $this->assertDailyLimit(static fn () => $budget->reserve($city), $tomorrow);

    // Raising the limit above balance + ceiling clears limit_until and
    // releases daily_limit-deferred checks back to waiting.
    $this->assertTrue($this->settings->setDayLimit($city, 2 * AgentBudget::REQUEST_LIMIT + 1000));
    $this->assertSame(CityState::Working, $this->settings->cityState($city)['state']);
    $this->assertSame('waiting', $this->checks()[0]['state']);
    $this->assertNull($this->checks()[0]['defer_code']);
    $this->assertNull($this->checks()[0]['due_at']);

    // Re-exhausting the raised limit latches again without emitting a duplicate
    // daily_limit_reached event on the same day.
    $third = $budget->reserve($city);
    $fourth = $budget->reserve($city);
    $this->assertDailyLimit(static fn () => $budget->reserve($city), $tomorrow);
    $this->assertSame(CityState::DailyLimit, $this->settings->cityState($city)['state']);
    $this->assertCount(1, $this->requestEvents('daily_limit_reached'));
    $budget->release($third);
    $budget->release($fourth);
  }

  /**
   * Asserts the operator limit validation reports the balance conflict.
   */
  private function assertRejectedLimit(callable $change): void {
    try {
      $change();
      $this->fail('The limit would undercut the current balance.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('The day limit is below the current charged and reserved balance.', $exception->getMessage());
    }
  }

  /**
   * Checks the retry timestamp is local midnight and transport stays closed.
   */
  private function assertDailyLimit(callable $request, int $retryAt): void {
    try {
      $request();
      $this->fail('The full city budget must refuse another reservation.');
    }
    catch (AgentRequestException $exception) {
      $this->assertSame(AttemptError::DailyLimit, $exception->error);
      $this->assertSame($retryAt, $exception->retryAt);
      $this->assertFalse($exception->sent);
    }
  }

  /**
   * Reads each installation-local budget date and its current charge.
   */
  private function dayCharges(): array {
    $days = $this->database->select('markaspot_agent_budget_day', 'd')->fields('d', ['day', 'tokens'])
      ->orderBy('day')->execute()->fetchAllKeyed();
    return array_map('intval', $days);
  }

}
