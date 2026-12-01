<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\markaspot_agent\Enum\AttemptError;
use Drupal\markaspot_agent\Enum\EventKind;
use Drupal\markaspot_agent\Event\AgentInstallationSignal;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Emits operator signals with fixed codes and numeric context.
 */
final class AgentOperatorSignals implements EventSubscriberInterface {

  public const OLDEST_WAITING_AGE = 'markaspot_agent.oldest_waiting_age';
  public const HANGING_ATTEMPT = 'markaspot_agent.hanging_attempt';
  public const PROVIDER_ERROR = 'markaspot_agent.provider_error';
  public const INSTALLATION_DISTURBANCE = 'markaspot_agent.installation_disturbance';
  public const PAUSE = 'markaspot_agent.pause';
  public const SAVE_STEP_FAILED = 'markaspot_agent.save_step_failed';
  public const CONSECUTIVE_BUDGET_DAYS = 'markaspot_agent.consecutive_budget_days';

  /**
   * Constructs the signal logger.
   */
  public function __construct(private readonly LoggerInterface $logger) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [AgentInstallationSignal::class => 'installationChanged'];
  }

  /**
   * Reports the oldest waiting age in seconds.
   */
  public function oldestWaiting(int $seconds): void {
    $this->log(LogLevel::INFO, self::OLDEST_WAITING_AGE . ' seconds=@seconds', ['@seconds' => $seconds]);
  }

  /**
   * Reports an attempt found with an expired lease.
   */
  public function hangingAttempt(int $check, int $attempt): void {
    $this->log(LogLevel::WARNING, self::HANGING_ATTEMPT . ' check=@check attempt=@attempt', [
      '@check' => $check,
      '@attempt' => $attempt,
    ]);
  }

  /**
   * Reports only transient provider failures using their classified codes.
   */
  public function providerError(int $city, AttemptError $error): void {
    if ($error->isTransient()) {
      $this->log(LogLevel::WARNING, self::PROVIDER_ERROR . ' city=@city code=@code', [
        '@city' => $city,
        '@code' => $error->value,
      ]);
    }
  }

  /**
   * Reports committed pause and disturbance transitions.
   */
  public function installationChanged(AgentInstallationSignal $signal): void {
    $keyword = match ($signal->kind) {
      EventKind::Paused => self::PAUSE,
      EventKind::DisruptionStarted => self::INSTALLATION_DISTURBANCE,
      default => NULL,
    };
    if ($keyword !== NULL) {
      $this->log(LogLevel::WARNING, $keyword . ' city=@city code=@code', [
        '@city' => $signal->city,
        '@code' => $signal->error->value,
      ]);
    }
  }

  /**
   * Reports a failed step from the report save hook.
   */
  public function saveStepFailed(int $report, int $proposal, int $revision): void {
    $this->log(LogLevel::WARNING, self::SAVE_STEP_FAILED . ' report=@report proposal=@proposal revision=@revision', [
      '@report' => $report,
      '@proposal' => $proposal,
      '@revision' => $revision,
    ]);
  }

  /**
   * Reports a city reaching the budget for a third or later consecutive day.
   */
  public function consecutiveBudgetDays(int $city, int $day): void {
    $this->log(LogLevel::WARNING, self::CONSECUTIVE_BUDGET_DAYS . ' city=@city day=@day', [
      '@city' => $city,
      '@day' => $day,
    ]);
  }

  /**
   * Keeps logging failures from interrupting saves or background work.
   *
   * @param string $level
   *   The log level.
   * @param string $message
   *   The fixed message template.
   * @param array<string, int|string> $context
   *   Numeric measurements and fixed codes.
   */
  private function log(string $level, string $message, array $context): void {
    try {
      $this->logger->log($level, $message, $context);
    }
    catch (\Throwable) {
      // Operator logging is best effort.
    }
  }

}
