<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\markaspot_agent\AgentCheckSave;
use Drupal\markaspot_agent\AgentSettings;
use Drupal\markaspot_agent\Enum\AttemptError;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Enum\ProposalEnd;
use Drupal\markaspot_agent\Enum\SystemPath;
use Drupal\markaspot_agent\Enum\ToolName;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\node\NodeInterface;
use Drupal\Tests\markaspot_agent\Stub\AgentClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies local calendar retention and report deletion through Drupal hooks.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentRetentionKernelTest extends AgentRecordTestBase {

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->getDefinition('datetime.time')->setClass(AgentClock::class);
  }

  /**
   * Expires the older day and preserves proposals, blocks and open checks.
   */
  #[DataProvider('cityStates')]
  public function testLocalDayRetention(string $state): void {
    $this->config('system.date')->set('timezone.default', 'Europe/Berlin')->save();
    $zone = new \DateTimeZone('Europe/Berlin');
    $clock = $this->container->get('datetime.time');
    $settings = $this->container->get(AgentSettings::class);
    $city = (int) $this->city->id();
    $this->assertTrue($settings->enable($city));
    if ($state === 'unreachable') {
      $this->assertTrue($settings->start($city, $this->operator));
      $this->database->update('markaspot_agent_install')->fields(['entered_at' => 1] + $this->model()->fields())
        ->condition('id', 1)->execute();
      $settings->recordProviderHealth($city, $this->model(), AttemptError::Connection, SystemPath::QueueWorker);
      $this->assertSame(AttemptError::Connection, $settings->requestInstallation()['disruption']);
    }
    elseif ($state === 'disabled') {
      $this->assertTrue($settings->disable($city));
    }

    $this->createReport(openProposal: FALSE);
    $nid = (int) $this->report->id();
    $revision = (int) $this->report->getRevisionId();
    foreach ([91 => '2025-12-31 23:59:59', 90 => '2026-01-01 00:00:00', 89 => '2026-01-02 00:00:00'] as $day => $date) {
      $clock->now = (new \DateTimeImmutable($date, $zone))->getTimestamp();
      $check = $this->records->createCheck($this->input(report: $day === 91 ? $nid : $day, text: 'Original text', revision: $revision));
      $attempt = $this->workLog($check);
      $this->assertTrue($this->records->finishAttempt($attempt, 1, 25, 30));
      $proposal = $this->openProposal($check, 'Retained reasoning.');
      $this->assertTrue($this->records->decideProposal($proposal, ProposalEnd::Rejected, $this->person(), [8], lineRevision: $revision));
      if ($day === 91) {
        $retainedProposal = $this->stored('markaspot_agent_proposal', $proposal);
        $open = $this->records->createCheck($this->input(report: 101));
        $attempt = $this->workLog($open);
        $this->assertTrue($this->records->finishAttempt($attempt, 8, 25, 30, AttemptError::NoResult));
        $this->assertFalse($this->records->hasRequestAllowance($open));
        $this->assertSame(Cause::NoResult, $this->records->pendingFailure($open));
      }
    }
    $clock->now = (new \DateTimeImmutable('2026-04-01 00:30:00', $zone))->getTimestamp();
    $this->container->get('module_handler')->invokeAllWith('cron', static function (callable $hook, string $module): void {
      if ($module === 'markaspot_agent') {
        $hook();
      }
    });

    $checks = $this->rows('markaspot_agent_check');
    $this->assertSame([101, 90, 89], array_map('intval', array_column($checks, 'nid')));
    $this->assertSame(1, (int) $checks[0]['pending_slot']);
    $this->assertFalse($this->records->hasRequestAllowance($open));
    $this->assertSame(Cause::NoResult, $this->records->pendingFailure($open));
    $remainingAttempts = $this->rows('markaspot_agent_attempt');
    $this->assertSame(array_map('intval', array_column(array_slice($checks, 1), 'id')), array_map('intval', array_column($remainingAttempts, 'check_id')));
    foreach (['tool_call', 'request'] as $table) {
      $this->assertSame(array_map('intval', array_column($remainingAttempts, 'id')), array_map('intval', array_column($this->rows('markaspot_agent_' . $table), 'attempt_id')));
    }
    $reportEvents = array_filter($this->events(), static fn (array $event): bool => $event['nid'] !== NULL);
    $this->assertSame([90, 90, 89, 89], array_values(array_map('intval', array_column($reportEvents, 'nid'))));
    $this->assertSame($retainedProposal, $this->stored('markaspot_agent_proposal', (int) $retainedProposal['id']));
    $this->assertTrue($this->container->get(ProposalStore::class)->isTargetBlocked($nid, (int) $this->target->id(), 'category'));
  }

  /**
   * Provides states that must never prevent retention.
   */
  public static function cityStates(): array {
    return [['disabled'], ['stopped'], ['unreachable']];
  }

  /**
   * Removes the complete report history and leaves unrelated records alone.
   */
  public function testDeleteReportErasesAllRecordsWithoutAnEvent(): void {
    $this->createReport(openProposal: FALSE);
    $nid = (int) $this->report->id();
    $other = $nid + 100;
    $publication = $this->container->get(AgentCheckSave::class);
    $publication->rememberPublication($nid, (int) $this->city->id());
    foreach ([$nid, $other] as $report) {
      $check = $this->records->createCheck($this->input(report: $report));
      $this->workLog($check);
      $proposal = $this->openProposal($check);
      $this->assertTrue($this->records->decideProposal($proposal, ProposalEnd::Rejected, $this->person(), [8]));
    }
    $allEvents = $this->events();
    $events = array_slice($allEvents, 2);
    $transaction = $this->database->startTransaction();
    try {
      $this->report->delete();
      $this->assertSame($events, $this->events());
      $this->assertNull($publication->publicationCity($nid));
    }
    finally {
      $transaction->rollBack();
    }
    $this->assertSame($allEvents, $this->events());
    $this->assertSame((int) $this->city->id(), $publication->publicationCity($nid));
    $report = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($nid);
    $this->assertInstanceOf(NodeInterface::class, $report);

    $report->delete();

    $this->assertNull($publication->publicationCity($nid));
    $this->assertSame($events, $this->events());
    foreach (['check', 'proposal', 'decision_block'] as $table) {
      $remaining = $this->database->select('markaspot_agent_' . $table, 'record')->fields('record', ['nid'])->execute()->fetchCol();
      $this->assertSame([$other], array_map('intval', $remaining), $table);
    }
    $remainingAttempt = $this->rows('markaspot_agent_attempt');
    $this->assertCount(1, $remainingAttempt);
    $this->assertSame($check, (int) $remainingAttempt[0]['check_id']);
    foreach (['tool_call', 'request'] as $table) {
      $this->assertSame([(int) $remainingAttempt[0]['id']], array_map('intval', array_column($this->rows('markaspot_agent_' . $table), 'attempt_id')));
    }
    $next = $this->records->createCheck($this->input(report: $other));
    $this->assertTrue($this->records->recordCheckResult($next, CheckState::Matches, [8]));
    $this->assertSame((int) $events[1]['id'] + 1, (int) $this->events()[2]['id']);
  }

  /**
   * Records an attempt and its child rows without contacting a provider.
   */
  private function workLog(int $check): int {
    $attempt = $this->records->beginAttempt($check);
    $this->assertNotNull($attempt);
    $this->records->recordRequestBound($attempt, 512);
    $this->records->recordToolCall($attempt, ToolName::ReadReport);
    return $attempt;
  }

}
