<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Unit;

use Drupal\markaspot_agent\AgentOperatorSignals;
use Drupal\markaspot_agent\Enum\AttemptError;
use Drupal\markaspot_agent\Enum\EventKind;
use Drupal\markaspot_agent\Event\AgentInstallationSignal;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\AbstractLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Checks the exact templates and arguments of all operator signals.
 */
#[Group('markaspot_agent')]
final class AgentOperatorSignalsUnitTest extends UnitTestCase {

  /**
   * All seven signals render one line with only fixed codes and numbers.
   */
  public function testOperatorSignals(): void {
    $logger = new class extends AbstractLogger {

      /**
       * The rendered log lines.
       *
       * @var list<string>
       */
      public array $lines = [];

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        $this->lines[] = strtr((string) $message, $context);
      }

    };
    $signals = new AgentOperatorSignals($logger);
    $dispatcher = new EventDispatcher();
    $dispatcher->addSubscriber($signals);

    $signals->oldestWaiting(3600);
    $signals->hangingAttempt(7, 9);
    $signals->providerError(4, AttemptError::RateLimited);
    $signals->providerError(4, AttemptError::Unauthorized);
    $signals->providerError(4, AttemptError::Unexpected);
    $dispatcher->dispatch(new AgentInstallationSignal(4, EventKind::DisruptionStarted, AttemptError::Unauthorized));
    $dispatcher->dispatch(new AgentInstallationSignal(4, EventKind::DisruptionEnded, AttemptError::Unauthorized));
    $dispatcher->dispatch(new AgentInstallationSignal(4, EventKind::Paused, AttemptError::Paused));
    $signals->saveStepFailed(14, 12, 35);
    $signals->consecutiveBudgetDays(4, 20260330);

    $this->assertSame([
      'markaspot_agent.oldest_waiting_age seconds=3600',
      'markaspot_agent.hanging_attempt check=7 attempt=9',
      'markaspot_agent.provider_error city=4 code=http:429',
      'markaspot_agent.installation_disturbance city=4 code=http:401',
      'markaspot_agent.pause city=4 code=paused',
      'markaspot_agent.save_step_failed report=14 proposal=12 revision=35',
      'markaspot_agent.consecutive_budget_days city=4 day=20260330',
    ], $logger->lines);
  }

}
