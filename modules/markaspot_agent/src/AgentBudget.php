<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Database;
use Drupal\markaspot_agent\Cache\UncachedReads;
use Drupal\markaspot_agent\Enum\ActorKind;
use Drupal\markaspot_agent\Enum\AttemptError;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\EventKind;
use Drupal\markaspot_agent\Enum\SystemPath;
use Drupal\markaspot_agent\Exception\AgentRequestException;
use Drupal\markaspot_agent\Record\EventActor;
use Drupal\markaspot_agent\Record\ValueSnapshot;

/**
 * Reserves and settles the agent's own city-day token budget.
 */
final class AgentBudget {

  public const DEFAULT_DAY_LIMIT = 500_000;

  // The canonical offline fixtures peaked at 36,229 bytes on 2026-11-30
  // across eight requests per check, including the fixed answer allowance.
  // Multiply the measured bound by 1.5 and round up to the next 1,000.
  public const REQUEST_LIMIT = 55_000;

  private const TARGET = 'markaspot_agent_budget';

  /**
   * Constructs the budget on an independent write connection.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly ConfigFactoryInterface $config,
    private readonly AgentOperatorSignals $signals,
    private readonly ?AgentCronTransaction $timing = NULL,
  ) {}

  /**
   * Opens a separate connection to the same database and table prefix.
   */
  public static function connect(Connection $database): Connection {
    $key = $database->getKey();
    $info = Database::getConnectionInfo($key);
    if (!isset($info[self::TARGET])) {
      Database::addConnectionInfo($key, self::TARGET, $info[$database->getTarget()] ?? $info['default']);
    }
    return Database::getConnection(self::TARGET, $key);
  }

  /**
   * Returns the installation timezone, independent of the current account.
   */
  public static function timezone(ConfigFactoryInterface $config): string {
    $config->reset('system.date');
    return $config->get('system.date')->get('timezone.default') ?: 'UTC';
  }

  /**
   * Converts a timestamp to the installation's budget day and time.
   */
  public static function localTime(ConfigFactoryInterface $config, int $now): \DateTimeImmutable {
    return (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone(self::timezone($config)));
  }

  /**
   * Commits one full reservation before a request can be sent.
   *
   * The city lock serializes reservations and changes to the operator limit.
   *
   * @throws \Drupal\markaspot_agent\Exception\AgentRequestException
   *   If the day's budget cannot admit another request.
   */
  public function reserve(int $city, SystemPath $path = SystemPath::QueueWorker): int {
    $streakDay = NULL;
    $result = $this->atomic(function () use ($city, $path, &$streakDay): int|AgentRequestException {
      $settings = $this->database->select('markaspot_agent_city', 'c')
        ->fields('c', ['enabled', 'stopped', 'day_limit', 'limit_until'])->condition('gid', $city)
        ->forUpdate()->execute()->fetchAssoc();
      if (empty($settings['enabled'])) {
        return new AgentRequestException(AttemptError::OperatorDisabled);
      }
      if ($settings['stopped']) {
        return new AgentRequestException(AttemptError::Stopped);
      }
      $now = $this->time->getCurrentTime();
      $local = UncachedReads::run(fn () => self::localTime($this->config, $now));
      $day = $local->format('Y-m-d');
      $tomorrow = $local->modify('tomorrow')->getTimestamp();
      $key = ['gid' => $city, 'day' => $day];
      $this->database->merge('markaspot_agent_budget_day')->keys($key)->execute();
      $latched = (int) ($settings['limit_until'] ?? 0) > $now;
      if (!$latched) {
        $updated = $this->database->update('markaspot_agent_budget_day')
          ->expression('tokens', 'tokens + :ceiling', [':ceiling' => self::REQUEST_LIMIT])
          ->condition('gid', $city)->condition('day', $day)
          ->condition('tokens', (int) $settings['day_limit'] - self::REQUEST_LIMIT, '<=')->execute();
        if ($updated === 1) {
          return (int) $this->database->insert('markaspot_agent_reservation')->fields($key + [
            'tokens' => self::REQUEST_LIMIT,
          ])->execute();
        }
        $this->database->update('markaspot_agent_city')->fields(['limit_until' => $tomorrow])
          ->condition('gid', $city)->execute();
      }

      if ($this->database->update('markaspot_agent_budget_day')->fields(['limit_reached' => 1])
        ->condition('gid', $city)->condition('day', $day)->condition('limit_reached', 0)->execute() === 1) {
        (new EventStore($this->database, $this->time))->append(
          EventKind::DailyLimitReached, new EventActor(ActorKind::System, path: $path),
          $city, ProposalStore::CATEGORY_CAPABILITY,
          before: new ValueSnapshot(0, 'aus'), after: new ValueSnapshot(1, 'an'),
          cause: Cause::DailyLimit, recordedAt: $now,
        );
        $previousDays = [$local->modify('-1 day')->format('Y-m-d'), $local->modify('-2 days')->format('Y-m-d')];
        $consecutive = $this->database->select('markaspot_agent_budget_day', 'b')
          ->condition('gid', $city)->condition('day', $previousDays, 'IN')->condition('limit_reached', 1)
          ->countQuery()->execute()->fetchField();
        if ((int) $consecutive === 2) {
          $streakDay = (int) $local->format('Ymd');
        }
      }
      return new AgentRequestException(AttemptError::DailyLimit, retryAt: $tomorrow);
    });
    if ($streakDay !== NULL) {
      $this->signals->consecutiveBudgetDays($city, $streakDay);
    }
    if ($result instanceof AgentRequestException) {
      throw $result;
    }
    return $result;
  }

  /**
   * Settles once on the original day, retaining the ceiling for unknown usage.
   */
  public function settle(int $reservation, ?int $usage): void {
    $this->atomic(function () use ($reservation, $usage): void {
      $row = $this->database->select('markaspot_agent_reservation', 'r')->fields('r')
        ->condition('id', $reservation)->forUpdate()->execute()->fetchAssoc();
      if ($row === FALSE) {
        return;
      }
      $ceiling = (int) $row['tokens'];
      if ($usage !== NULL && $usage >= 0 && $usage < $ceiling) {
        $refund = $ceiling - $usage;
        $updated = $this->database->update('markaspot_agent_budget_day')
          ->expression('tokens', 'tokens - :refund', [':refund' => $refund])
          ->condition('gid', $row['gid'])->condition('day', $row['day'])
          ->condition('tokens', $refund, '>=')->execute();
        if ($updated !== 1) {
          throw new \LogicException('The original agent budget day is unavailable.');
        }
      }
      $this->database->delete('markaspot_agent_reservation')->condition('id', $reservation)->execute();
    });
  }

  /**
   * Refunds a reservation when the request provably never reached transport.
   */
  public function release(int $reservation): void {
    $this->settle($reservation, 0);
  }

  /**
   * Commits a budget change independently of report work.
   *
   * @param callable(): T $change
   *   Budget writes that commit together.
   *
   * @return T
   *   The result of the operation.
   *
   * @template T
   */
  private function atomic(callable $change): mixed {
    if ($this->database->inTransaction() && !$this->timing?->contains($this->database)) {
      throw new \LogicException('The city budget requires an independent transaction.');
    }
    $transaction = $this->database->startTransaction();
    try {
      $result = $change();
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    $transaction->commitOrRelease();
    return $result;
  }

}
