<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Session\AccountInterface;
use Drupal\markaspot_agent\AgentAttemptRunner;
use Drupal\markaspot_agent\AgentOperatorSignals;
use Drupal\markaspot_agent\AgentBudget;
use Drupal\markaspot_agent\AgentRecords;
use Drupal\markaspot_agent\AgentTools;
use Drupal\markaspot_agent\Enum\AttemptError;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Event\AgentInstallationSignal;
use Drupal\markaspot_agent\Hook\AgentAttemptHooks;
use Drupal\markaspot_agent\Loop\AgentLoopRegistry;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\Record\ModelIdentity;
use Drupal\markaspot_agent\Session\AgentSessionInterface;
use Drupal\markaspot_agent\Session\AgentSessionRunner;
use Drupal\Tests\markaspot_agent\Stub\AgentClock;
use Drupal\Tests\markaspot_agent\Stub\ScriptedAgentTransport as Transport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Exercises the public work list, claim, allowances and recovery together.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentAttemptLifecycleKernelTest extends AgentSessionTestBase {

  /**
   * The fixture's controllable clock.
   */
  private AgentClock $clock;

  /**
   * The production scheduler and worker entry point.
   */
  private AgentAttemptRunner $attempts;

  /**
   * Runs when final send validation reads the anonymous body.
   */
  private ?\Closure $validateSend = NULL;

  /**
   * Counts attempts to construct the unavailable runner.
   */
  private static int $runnerFactoryCalls = 0;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    if ($this->name() === 'testCronSurvivesRunnerConstructionError') {
      $container->getDefinition(AgentAttemptRunner::class)
        ->setFactory([self::class, 'unavailableRunner'])->setArguments([]);
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->clock = $this->container->get('datetime.time');
    $this->clock->now = 1_795_003_200;
    $this->clock->microTime = (float) $this->clock->now;
    if ($this->name() !== 'testCronSurvivesRunnerConstructionError') {
      $this->attempts = $this->container->get(AgentAttemptRunner::class);
    }
    $this->assertTrue($this->settings->setDayLimit((int) $this->city->id(), AgentBudget::DEFAULT_DAY_LIMIT));
  }

  /**
   * Wakes the same check during dispatch, then loses the original worker.
   */
  public function testCrashAfterDispatchKeepsAllowanceAndFencesLateResult(): void {
    $check = $this->waitingCheck();
    $this->script($this->resultChoice(), $this->resultChoice());
    $this->validateSend = fn () => $this->advance(10);
    $this->beforeResponse = function (): void {
      $this->assertFalse($this->database->inTransaction());
      \Fiber::suspend('dispatched');
    };
    $oldWorker = new \Fiber(fn () => $this->attempts->wake($check));
    $phase = $oldWorker->start();
    // Drupal can suspend a Fiber while warming the theme registry.
    while ($oldWorker->isSuspended() && $phase !== 'dispatched') {
      $phase = $oldWorker->resume();
    }
    $this->assertSame('dispatched', $phase);
    $claim = $this->agentRows('attempt')[0];
    $this->assertSame(1, (int) $claim['counted']);
    $this->assertSame(1, (int) $claim['request_count']);
    $this->assertSame(30_000, (int) $claim['request_ms']);
    $this->attempts->wake($check);
    $this->assertNull($this->records->beginAttempt($check));
    $this->assertCount(1, $this->agentRows('attempt'));

    $this->advance(AgentRecords::ATTEMPT_LEASE);
    $this->attempts->schedule();
    $aborted = $this->agentRows('attempt')[0];
    $this->assertSame('aborted', $aborted['error_code']);
    $this->assertSame(1, (int) $aborted['counted']);
    $this->assertSame(1, (int) $aborted['request_count']);
    $this->assertSame(30_000, (int) $aborted['request_ms']);
    $this->assertNull($aborted['usage']);
    $next = $this->records->beginAttempt($check);
    $this->assertNotNull($next);

    $oldWorker->resume();
    $this->assertTrue($oldWorker->isTerminated());
    $this->assertSame($aborted, $this->agentRows('attempt')[0]);
    $this->assertNull($this->checks()[0]['result']);
    $this->assertSame([], $this->agentRows('tool_call'));
    $this->assertSame([], $this->requestEvents('matches'));

    $this->beforeResponse = NULL;
    $this->container->get(AgentSessionRunner::class)->run($check, ProposalStore::CATEGORY_CAPABILITY, static fn (): int => $next);
    $this->assertSame('matches', $this->checks()[0]['result']);
    $this->assertCount(1, $this->requestEvents('matches'));
    $this->assertCount(2, $this->outgoing);
  }

  /**
   * Recovery during Stage 1 preparation prevents the old worker sending.
   */
  public function testRecoveryDuringRequestPreparationPreventsDispatch(): void {
    $check = $this->waitingCheck();
    $this->script($this->resultChoice());
    $this->beforeResolution = function () use ($check): void {
      $this->beforeResolution = NULL;
      $this->advance(AgentRecords::ATTEMPT_LEASE);
      $this->attempts->schedule();
      $this->assertSame('aborted', $this->agentRows('attempt')[0]['error_code']);
      $this->assertNotNull($this->records->beginAttempt($check));
    };

    $this->attempts->wake($check);
    $this->assertCount(1, $this->calls);
    $this->assertSame([], $this->outgoing);
    $this->assertNull($this->checks()[0]['result']);
    $this->assertCount(2, $this->agentRows('attempt'));
  }

  /**
   * Stage 1 preparation reduces the time available to the HTTP handler.
   */
  public function testRequestPreparationReducesRemainingTransportTimeout(): void {
    $check = $this->waitingCheck();
    $this->script($this->resultChoice());
    $this->validateSend = fn () => $this->advance(39);
    $this->beforeResolution = fn () => $this->advance(2.5);

    $this->attempts->wake($check);
    $this->assertSame([18.5], array_column($this->outgoing, 'timeout'));
    $this->assertSame([18.5], array_column($this->outgoing, 'connect_timeout'));
    $this->assertSame('matches', $this->checks()[0]['result']);
  }

  /**
   * Both abandoned claims count even if they died before transport.
   */
  public function testTwoCrashesBeforeSendingEndAborted(): void {
    $check = $this->waitingCheck();
    for ($i = 0; $i < 2; $i++) {
      $attempt = $this->records->beginAttempt($check);
      $this->assertNotNull($attempt);
      $this->advance(AgentRecords::ATTEMPT_LEASE);
      $this->assertSame([$attempt => $check], $this->records->expiredAttempts());
      $this->attempts->schedule();
      $this->assertSame([], $this->records->expiredAttempts());
    }
    $this->assertSame(['aborted', 'aborted'], array_column($this->agentRows('attempt'), 'error_code'));
    $this->assertSame([1, 1], array_map('intval', array_column($this->agentRows('attempt'), 'counted')));
    $this->assertSame([], $this->outgoing);
    $this->assertSame('aborted', $this->checks()[0]['reason']);
    $this->assertCount(1, $this->requestEvents('failed'));
  }

  /**
   * Retries a timeout exactly once, 15 minutes after it is recorded.
   */
  public function testTimeoutAndSecondTransientFailureStayFailed(): void {
    $check = $this->waitingCheck();
    $this->status = 0;
    $this->attempts->wake($check);
    $first = $this->agentRows('attempt')[0];
    $this->assertSame('timeout', $first['error_code']);
    $this->assertSame(20_000, (int) $first['request_ms']);
    $this->assertSame(1, (int) $first['request_count']);
    $deferred = $this->checks()[0];
    $this->assertSame('deferred', $deferred['state']);
    $this->assertSame('retry', $deferred['defer_code']);
    $this->assertSame($this->clock->now + 900, (int) $deferred['due_at']);
    $this->advance(899);
    $this->assertNull($this->records->beginAttempt($check));
    $this->attempts->wake($check);
    $this->assertCount(1, $this->outgoing);

    $this->advance(1);
    $this->status = 429;
    $this->attempts->wake($check);
    $failed = $this->checks()[0];
    $this->assertSame('failed', $failed['result']);
    $this->assertSame('provider_unavailable', $failed['reason']);
    $this->assertSame('fehlgeschlagen: Anbieter antwortet nicht', CheckState::from($failed['result'])->label() . ': ' . Cause::from($failed['reason'])->label());
    $this->assertSame(['timeout', 'http:429'], array_column($this->agentRows('attempt'), 'error_code'));
    $this->assertCount(1, $this->requestEvents('failed'));

    $this->advance(900);
    $this->status = 200;
    $this->assertTrue($this->container->get('cron')->run());
    $this->attempts->wake($check);
    $this->assertSame($failed, $this->checks()[0]);
    $this->assertCount(2, $this->outgoing);
    $this->assertCount(1, $this->requestEvents('failed'));
  }

  /**
   * Missing and rejected access wait, and one successful probe resumes work.
   */
  #[DataProvider('accessFailures')]
  public function testAccessWaitsAndSuccessfulProbeClearsDisruption(int $status, string $code, int $consumed): void {
    $check = $this->waitingCheck();
    $this->status = $status ?: 200;
    $this->hasFixtureAccess = $status !== 0;
    $this->attempts->wake($check);
    $wait = $this->checks()[0];
    $this->assertSame('waiting', $wait['state']);
    $this->assertSame(0, (int) $wait['attempts']);
    $first = $this->agentRows('attempt')[0];
    $this->assertSame($code, $first['error_code']);
    $this->assertSame($consumed, (int) $first['request_count']);
    $this->assertSame(0, (int) $first['counted']);
    $this->assertCount($consumed, $this->outgoing);
    $this->assertCount(1, $this->requestEvents('disruption_started'));

    $this->attempts->wake($check);
    $this->attempts->wake($check);
    $this->assertCount(2, $this->agentRows('attempt'));
    $this->assertSame(0, (int) $this->checks()[0]['attempts']);

    $this->advance(60);
    $this->hasFixtureAccess = TRUE;
    $this->status = 200;
    $this->script($this->resultChoice());
    $this->assertTrue($this->container->get('cron')->run());
    $this->assertSame('matches', $this->checks()[0]['result']);
    $this->assertSame(1, (int) $this->checks()[0]['attempts']);
    $this->assertSame([$code, $code, NULL], array_column($this->agentRows('attempt'), 'error_code'));
    $this->assertCount(2 * $consumed + 1, $this->outgoing);
    $this->assertCount(1, $this->requestEvents('disruption_ended'));
  }

  /**
   * Supplies the configured access failures and their request counts.
   */
  public static function accessFailures(): iterable {
    yield 'missing' => [0, 'key_missing', 0];
    yield 'rejected 401' => [401, 'http:401', 1];
    yield 'rejected 403' => [403, 'http:403', 1];
  }

  /**
   * An exhausted report can wake installation health without a report send.
   */
  public function testExhaustedCheckCanRecoverInstallation(): void {
    $check = $this->waitingCheck();
    $this->status = 401;
    for ($i = 0; $i < 8; $i++) {
      $this->attempts->wake($check);
      $this->advance(60);
    }
    $this->assertCount(8, $this->outgoing);
    $this->assertSame(8, array_sum(array_column($this->agentRows('attempt'), 'request_count')));
    $this->assertSame(0, (int) $this->checks()[0]['attempts']);
    $this->assertNull($this->checks()[0]['result']);
    $this->assertCount(1, $this->requestEvents('disruption_started'));

    $this->status = 200;
    $this->attempts->wake($check);
    $this->assertCount(9, $this->outgoing);
    $probe = json_decode($this->outgoing[8]['body'], TRUE, flags: JSON_THROW_ON_ERROR);
    $this->assertSame([['role' => 'user', 'content' => 'This is a connectivity check. Reply OK.']], $probe['messages']);
    $this->assertSame(['health_check'], array_column(array_column($probe['tools'], 'function'), 'name'));
    $this->assertCount(8, $this->agentRows('attempt'));
    $this->assertCount(1, $this->requestEvents('disruption_ended'));
    $this->assertSame('failed', $this->checks()[0]['result']);
    $this->assertSame('no_result', $this->checks()[0]['reason']);
    $this->assertSame('kein Ergebnis', Cause::from($this->checks()[0]['reason'])->label());
  }

  /**
   * Measures the interval from dispatch even if Stage 1 preparation is slow.
   */
  public function testProbeIntervalStartsAtDispatch(): void {
    $check = $this->waitingCheck();
    $this->status = 401;
    $this->attempts->wake($check);
    $this->beforeResolution = function (): void {
      $this->beforeResolution = NULL;
      $this->advance(12);
    };
    $this->attempts->wake($check);
    $this->assertCount(2, $this->outgoing);

    $this->advance(48);
    $this->attempts->wake($check);
    $this->assertCount(2, $this->outgoing);
    $this->assertCount(2, $this->agentRows('attempt'));
    $this->advance(12);
    $this->attempts->wake($check);
    $this->assertCount(3, $this->outgoing);
  }

  /**
   * Missing transfer stats and sovereign refusals signal a disturbance.
   */
  #[DataProvider('policyDisturbances')]
  public function testPolicyDisturbanceWaits(AttemptError $error, bool $sent): void {
    $check = $this->waitingCheck();
    $this->omitStats = $sent;
    $this->blockTarget = !$sent;
    $signals = [];
    $this->container->get('event_dispatcher')->addListener(AgentInstallationSignal::class, static function (AgentInstallationSignal $signal) use (&$signals): void {
      $signals[] = $signal->error;
    });
    $this->attempts->wake($check);
    $this->assertSame([$error], $signals);
    $this->assertSame($error, $this->settings->requestInstallation()['disruption']);
    $this->assertSame('waiting', $this->checks()[0]['state']);
    $this->assertSame(0, (int) $this->checks()[0]['attempts']);
    $this->assertNull($this->checks()[0]['result']);
    $this->assertCount((int) $sent, $this->outgoing);
    $this->assertCount((int) $sent, $this->agentRows('attempt'));
    $this->assertCount(1, $this->requestEvents('disruption_started'));
    $this->assertSame([], $this->requestEvents('failed'));
  }

  /**
   * Supplies a transport disturbance and a preflight policy block.
   */
  public static function policyDisturbances(): iterable {
    yield 'no stats' => [AttemptError::NoStats, TRUE];
    yield 'sovereign preflight' => [AttemptError::SovereignBlocked, FALSE];
  }

  /**
   * The day limit releases the attempt and keeps the request already sent.
   */
  public function testDailyLimitWaitsUntilInstallationMidnight(): void {
    $city = (int) $this->city->id();
    $this->config('system.date')->set('timezone.default', 'Europe/Berlin')->save();
    $this->assertTrue($this->settings->setDayLimit($city, AgentBudget::REQUEST_LIMIT));
    $check = $this->waitingCheck();
    $this->usage = NULL;
    $this->script(Transport::choice(Transport::call('read_report')));
    $this->attempts->wake($check);
    $tomorrow = (new \DateTimeImmutable('2026-11-19T00:00:00+01:00'))->getTimestamp();
    $deferred = $this->checks()[0];
    $this->assertSame('daily_limit', $deferred['defer_code']);
    $this->assertSame($tomorrow, (int) $deferred['due_at']);
    $this->assertSame(0, (int) $deferred['attempts']);
    $this->assertSame(1, (int) $this->agentRows('attempt')[0]['request_count']);
    $this->assertCount(1, $this->requestEvents('daily_limit_reached'));

    $this->advance($tomorrow - $this->clock->now - 1);
    $this->attempts->wake($check);
    $this->assertCount(1, $this->outgoing);
    $this->advance(1);
    $this->script($this->resultChoice());
    $this->attempts->wake($check);
    $this->assertSame('matches', $this->checks()[0]['result']);
    $this->assertCount(2, $this->outgoing);
  }

  /**
   * The eighth request ends the allowance even when the first try used three.
   */
  public function testEightRequestsAcrossRetries(): void {
    $check = $this->waitingCheck();
    $this->script(...array_fill(0, 8, Transport::choice(Transport::call('read_report'))));
    $this->beforeResponse = function (): void {
      $this->status = count($this->outgoing) === 3 ? 429 : 200;
    };
    $this->attempts->wake($check);
    $this->advance(900);
    $this->attempts->wake($check);
    $this->assertCount(8, $this->outgoing);
    $this->assertSame([3, 5], array_map('intval', array_column($this->agentRows('attempt'), 'request_count')));
    $this->assertSame('no_result', $this->checks()[0]['reason']);
  }

  /**
   * Earlier elapsed time reduces the timeout granted on the final request.
   */
  public function testSixtySecondsAcrossRetries(): void {
    $check = $this->waitingCheck();
    $this->script(...array_fill(0, 4, Transport::choice(Transport::call('read_report'))));
    $this->beforeResponse = function (): void {
      $index = count($this->outgoing) - 1;
      $this->advance([19.5, 20, 20, 0.5][$index]);
      $this->status = $index === 0 ? 429 : 200;
    };
    $this->attempts->wake($check);
    $this->advance(900);
    $this->attempts->wake($check);
    $this->assertSame([20.0, 20.0, 20.0, 0.5], array_column($this->outgoing, 'timeout'));
    $this->assertSame([20.0, 20.0, 20.0, 0.5], array_column($this->outgoing, 'connect_timeout'));
    $this->assertSame([19_500, 40_500], array_map('intval', array_column($this->agentRows('attempt'), 'request_ms')));
    $this->assertSame('no_result', $this->checks()[0]['reason']);
  }

  /**
   * A settled send still retains validation time before attempt finalization.
   */
  public function testSettlementRetainsFinalValidationTime(): void {
    $check = $this->waitingCheck();
    $this->validateSend = fn () => $this->advance(10);
    $this->beforeResponse = fn () => $this->advance(1);
    $this->script($this->resultChoice());
    $settled = NULL;
    $this->loop()->beforeTool = function () use (&$settled): void {
      $settled = (int) $this->agentRows('attempt')[0]['request_ms'];
    };
    $this->attempts->wake($check);
    $this->assertSame(11_000, $settled);
    $this->assertSame('matches', $this->checks()[0]['result']);
  }

  /**
   * Progress renews ownership even when late validation exhausts the deadline.
   */
  public function testProgressKeepsItsLeaseUntilFinalization(): void {
    $check = $this->waitingCheck();
    $this->script($this->resultChoice());
    $this->validateSend = fn () => $this->advance(50);
    $this->beforeResponse = fn () => $this->advance(9);
    $unexpired = NULL;
    $this->loop()->script = function (AgentSessionInterface $session) use (&$unexpired): void {
      $calls = $session->ask();
      $this->assertNotNull($calls);
      // Age the lease clock independently of the work clock to exercise
      // recovery after the first lease, during a legal 59-second attempt.
      $this->clock->now += 62;
      $this->attempts->schedule();
      $unexpired = $this->agentRows('attempt')[0]['ended_at'] === NULL;
      $session->call($calls[0]);
    };
    $this->attempts->wake($check);
    $this->assertTrue($unexpired);
    $this->assertSame('matches', $this->checks()[0]['result']);
    $this->assertSame(59_000, (int) $this->agentRows('attempt')[0]['request_ms']);
    $this->assertNull($this->agentRows('attempt')[0]['error_code']);
  }

  /**
   * A new target pauses existing work until the operator registers it.
   */
  public function testPausedAndCityAiOffWaitWithoutClaiming(): void {
    $check = $this->waitingCheck();
    $this->config('markaspot_ai.settings')->set('providers.openai.chat_model', 'fixture-replacement')->save();
    $this->attempts->wake($check);
    $this->assertCount(1, $this->requestEvents('paused'));
    $this->assertSame('waiting', $this->checks()[0]['state']);
    $this->assertSame([], $this->agentRows('attempt'));
    $this->assertSame([], $this->outgoing);

    $city = (int) $this->city->id();
    $this->settings->enterCombination($city, new ModelIdentity('openai', 'fixture-replacement', 'save-fixture.invalid'));
    $this->setCityAi(FALSE);
    $this->attempts->wake($check);
    $this->assertSame([], $this->agentRows('attempt'));
    $this->assertSame([], $this->outgoing);

    $this->setCityAi(TRUE);
    $this->script($this->resultChoice());
    $this->assertTrue($this->container->get('cron')->run());
    $this->assertSame('matches', $this->checks()[0]['result']);
    $this->assertSame('fixture-replacement', $this->checks()[0]['model']);
    $this->assertSame('fixture.1', $this->checks()[0]['prompt_version']);
    $this->assertCount(1, $this->outgoing);
  }

  /**
   * Cron rediscovers a due check after its entire wake-up queue is lost.
   */
  public function testCronFindsLostWakeUp(): void {
    $this->waitingCheck();
    $this->attempts->schedule();
    $queue = $this->container->get('queue')->get(AgentAttemptRunner::QUEUE);
    $this->assertSame(1, (int) $queue->numberOfItems());
    $queue->deleteQueue();
    $this->assertSame(0, (int) $queue->numberOfItems());
    $this->script($this->resultChoice());
    $this->assertTrue($this->container->get('cron')->run());
    $this->assertSame('matches', $this->checks()[0]['result']);
    $this->assertCount(1, $this->agentRows('attempt'));
    $this->assertCount(1, $this->outgoing);
  }

  /**
   * A scheduling error stays within the hook and the next cron can retry.
   */
  public function testCronSurvivesSchedulingError(): void {
    $check = $this->waitingCheck();
    $queues = $this->createMock(QueueFactory::class);
    $queues->expects($this->once())->method('get')->with(AgentAttemptRunner::QUEUE)->willThrowException(new \Error('Fixture queue unavailable.'));
    $runner = new AgentAttemptRunner(
      $this->records, $this->settings, $this->gate, $this->container->get(AgentTools::class),
      $this->container->get(AgentLoopRegistry::class), $this->container->get(AgentSessionRunner::class), $queues,
      $this->container->get(AgentOperatorSignals::class),
    );
    $hook = new AgentAttemptHooks(static fn (): AgentAttemptRunner => $runner);
    $hook->cron();
    $this->assertSame((int) $this->city->id(), $this->records->dueCity($check));
    $this->script($this->resultChoice());
    $this->assertTrue($this->container->get('cron')->run());
    $this->assertSame('matches', $this->checks()[0]['result']);
  }

  /**
   * The cron hook and the queue worker both handle runner factory errors.
   */
  public function testCronSurvivesRunnerConstructionError(): void {
    $check = $this->waitingCheck();
    $queue = $this->container->get('queue')->get(AgentAttemptRunner::QUEUE);
    $queue->createItem($check);
    $this->assertSame(1, (int) $queue->numberOfItems());

    $this->assertTrue($this->container->get('cron')->run());
    $this->assertSame(2, self::$runnerFactoryCalls);
    $this->assertSame(0, (int) $queue->numberOfItems());
    $this->assertSame((int) $this->city->id(), $this->records->dueCity($check));
    $this->assertSame([], $this->agentRows('attempt'));
    $this->assertSame([], $this->outgoing);
  }

  /**
   * Simulates an unavailable dependency while constructing the runner.
   */
  public static function unavailableRunner(): never {
    self::$runnerFactoryCalls++;
    throw new \RuntimeException('Fixture runner unavailable.');
  }

  /**
   * Advances the fixture clock during final validation, outside report work.
   */
  #[Hook('entity_field_access')]
  public function finalBodyRead(string $operation, FieldDefinitionInterface $definition, AccountInterface $account): AccessResult {
    if ($this->validateSend !== NULL && $operation === 'view' && $definition->getName() === 'body'
      && $account->isAnonymous() && !$this->database->inTransaction()) {
      $callback = $this->validateSend;
      $this->validateSend = NULL;
      $callback();
    }
    return AccessResult::neutral();
  }

  /**
   * Moves the attempt clock and its elapsed-time counterpart together.
   */
  private function advance(int|float $seconds): void {
    $this->clock->microTime += $seconds;
    $this->clock->now = (int) $this->clock->microTime;
  }

  /**
   * Supplies the fixture's successful terminal answer.
   */
  private function resultChoice(): array {
    return Transport::choice(Transport::call('record_result', '{"outcome":"passt","reason":"Ein Ast passt zur Kategorie."}'));
  }

}
