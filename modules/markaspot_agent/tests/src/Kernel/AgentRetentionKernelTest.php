<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\markaspot_agent\AgentCheckSave;
use Drupal\markaspot_agent\AgentRecords;
use Drupal\markaspot_agent\AgentSettings;
use Drupal\markaspot_agent\Enum\AttemptError;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Enum\EventKind;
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
    $reports = [];
    $revisions = [];
    foreach ([91, 90, 89, 'open'] as $fixture) {
      $this->createReport(['request_id' => '2026-' . $fixture], openProposal: FALSE);
      $reports[$fixture] = (int) $this->report->id();
      $revisions[$fixture] = (int) $this->report->getRevisionId();
    }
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

    foreach ([91 => '2025-12-31 23:59:59', 90 => '2026-01-01 00:00:00', 89 => '2026-01-02 00:00:00'] as $day => $date) {
      $clock->now = (new \DateTimeImmutable($date, $zone))->getTimestamp();
      $check = $this->records->createCheck($this->input(report: $reports[$day], text: 'Original text', revision: $revisions[$day]));
      $attempt = $this->workLog($check);
      $this->assertTrue($this->records->finishAttempt($attempt, 1, 25, 30));
      $proposal = $this->openProposal($check, 'Retained reasoning.');
      $this->assertTrue($this->records->decideProposal($proposal, ProposalEnd::Rejected, $this->person(), [8], lineRevision: $revisions[$day]));
      if ($day === 91) {
        $retainedProposal = $this->stored('markaspot_agent_proposal', $proposal);
        $open = $this->records->createCheck($this->input(report: $reports['open']));
        $attempt = $this->workLog($open);
        $this->assertTrue($this->records->finishAttempt($attempt, 8, 25, 30, AttemptError::NoResult));
        $this->assertFalse($this->records->hasRequestAllowance($open));
        $this->assertSame(Cause::NoResult, $this->records->pendingFailure($open));
      }
    }
    $clock->now = (new \DateTimeImmutable('2026-04-01 00:30:00', $zone))->getTimestamp();
    $this->runAgentCron();

    $checks = $this->rows('markaspot_agent_check');
    $this->assertSame([$reports['open'], $reports[90], $reports[89]], array_map('intval', array_column($checks, 'nid')));
    $this->assertSame(1, (int) $checks[0]['pending_slot']);
    $this->assertFalse($this->records->hasRequestAllowance($open));
    $this->assertSame(Cause::NoResult, $this->records->pendingFailure($open));
    $remainingAttempts = $this->rows('markaspot_agent_attempt');
    $this->assertSame(array_map('intval', array_column(array_slice($checks, 1), 'id')), array_map('intval', array_column($remainingAttempts, 'check_id')));
    foreach (['tool_call', 'request'] as $table) {
      $this->assertSame(array_map('intval', array_column($remainingAttempts, 'id')), array_map('intval', array_column($this->rows('markaspot_agent_' . $table), 'attempt_id')));
    }
    $reportEvents = array_filter($this->events(), static fn (array $event): bool => $event['nid'] !== NULL);
    $this->assertSame([$reports[90], $reports[90], $reports[89], $reports[89]], array_values(array_map('intval', array_column($reportEvents, 'nid'))));
    $this->assertSame($retainedProposal, $this->stored('markaspot_agent_proposal', (int) $retainedProposal['id']));
    $this->assertTrue($this->container->get(ProposalStore::class)->isTargetBlocked($reports[91], (int) $this->target->id(), 'category'));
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
   * A cleanup failure leaves the delete committed and cron removes the residue.
   */
  public function testFailedDeleteCleanupRetriesWithoutAnEvent(): void {
    $this->config('markaspot_ai.settings')->set('default_provider', 'azure')
      ->set('providers.azure.chat_model', 'fixture-model')->set('providers.azure.api_url', 'https://model.invalid')
      ->set('providers.azure.api_version', '2025-01-01')->save();
    $this->enableModules(['dblog']);
    $this->installSchema('dblog', ['watchdog']);
    $this->records = $this->container->get(AgentRecords::class);
    $city = (int) $this->city->id();
    $clock = $this->container->get('datetime.time');
    $clock->now = $clock->getCurrentTime();
    $this->field('group', 'jur', 'field_nuxt_config', 'string_long');
    $this->city = $this->container->get('entity_type.manager')->getStorage('group')->loadUnchanged($city);
    $this->city->set('field_nuxt_config', '{"features":{"aiProcessing":true}}')->save();
    $this->createReport(openProposal: FALSE);
    $nid = (int) $this->report->id();
    $settings = $this->container->get(AgentSettings::class);
    $this->assertTrue($settings->enable($city));
    $this->assertTrue($settings->start($city, $this->operator));
    $settings->enterCombination($city, $this->model());
    $this->assertTrue($settings->mayWork($city));
    $cityEvents = $this->events();

    $publication = $this->container->get(AgentCheckSave::class);
    $publication->rememberPublication($nid, $city);
    $publication->rememberPublication($nid + 100, $city);
    $check = $this->records->createCheck($this->input(report: $nid));
    $attempt = $this->workLog($check);
    $this->assertTrue($this->records->finishAttempt($attempt, 1, NULL, NULL));
    $proposal = $this->openProposal($check);
    $this->assertTrue($this->records->decideProposal($proposal, ProposalEnd::Rejected, $this->person(), [8]));
    $pending = $this->records->createCheck($this->input(report: $nid));
    $first = $this->workLog($pending);
    $this->assertTrue($this->records->finishAttempt($first, 1, NULL, NULL, AttemptError::Aborted));
    $second = $this->workLog($pending);
    $events = $this->events();
    $schema = $this->database->schema();
    $schema->renameTable('markaspot_agent_event', 'fixture_agent_event');
    try {
      $this->report->delete();
    }
    finally {
      $schema->renameTable('fixture_agent_event', 'markaspot_agent_event');
    }

    $this->assertNull($this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($nid));
    $this->assertSame($city, $publication->publicationCity($nid));
    $this->assertSame($events, $this->events());
    $this->assertSame($nid, (int) $this->stored('markaspot_agent_check', $check)['nid']);
    $this->assertSame($check, (int) $this->stored('markaspot_agent_attempt', $attempt)['check_id']);
    $this->assertSame($nid, (int) $this->stored('markaspot_agent_proposal', $proposal)['nid']);
    $this->assertSame(['markaspot_agent.report_cleanup_failed'], $this->database->select('watchdog', 'w')
      ->fields('w', ['message'])->condition('type', 'markaspot_agent')->execute()->fetchCol());

    $clock->now += AgentRecords::ATTEMPT_LEASE;
    $this->assertSame([$second => $pending], $this->records->expiredAttempts());
    $this->runAgentCron();

    $this->assertNull($publication->publicationCity($nid));
    $this->assertNull($publication->publicationCity($nid + 100));
    foreach (['check', 'proposal', 'decision_block', 'attempt', 'request', 'tool_call'] as $table) {
      $this->assertSame(0, (int) $this->database->select('markaspot_agent_' . $table)->countQuery()->execute()->fetchField(), $table);
    }
    $this->assertSame($cityEvents, $this->events());
    $next = $this->records->createCheck($this->input(report: $nid + 100));
    $this->assertTrue($this->records->recordCheckResult($next, CheckState::Matches, [8]));
    $this->assertSame((int) end($events)['id'] + 1, (int) $this->events()[count($cityEvents)]['id']);
  }

  /**
   * Caps each retention batch and transfers all attempt usage over two runs.
   */
  public function testRetentionBacklogDrainsOverTwoRuns(): void {
    $clock = $this->container->get('datetime.time');
    $clock->now = 1;
    $this->createReport(openProposal: FALSE);
    $nid = (int) $this->report->id();
    $input = $this->input(report: $nid);
    $ended = $this->records->createCheck($input);
    $this->assertTrue($this->records->recordCheckResult($ended, CheckState::Matches, [8]));
    $template = $this->stored('markaspot_agent_check', $ended);
    unset($template['id']);
    $open = $this->records->createCheck($input);
    $checks = $this->database->insert('markaspot_agent_check')->fields(array_keys($template));
    $attempts = $this->database->insert('markaspot_agent_attempt')
      ->fields(['check_id', 'started_at', 'ended_at', 'counted', 'request_count', 'request_ms']);
    $events = $this->database->insert('markaspot_agent_event')->fields(['nid', 'recorded_at', 'kind']);
    for ($i = 0; $i < 1000; $i++) {
      $checks->values(array_values($template));
      $attempts->values([$open, 1, 2, 1, 1, 4]);
      $events->values([$nid, 1, EventKind::Matches->value]);
    }
    $checks->execute();
    $attempts->values([$open, 1, 2, 1, 1, 4])->execute();
    $events->execute();
    $clock->now = 100 * 86400;

    foreach ([1000 => 1, 1001 => 0] as $expired => $remaining) {
      $this->runAgentCron();

      $this->assertCount($remaining, $this->events());
      $this->assertCount($remaining, $this->rows('markaspot_agent_attempt'));
      $this->assertCount($remaining + 1, $this->rows('markaspot_agent_check'));
      $pending = $this->stored('markaspot_agent_check', $open);
      $this->assertSame(1, (int) $pending['pending_slot']);
      $this->assertSame($expired, (int) $pending['expired_request_count']);
      $this->assertSame($expired * 4, (int) $pending['expired_request_ms']);
    }
  }

  /**
   * Runs the agent's real cron hooks in their registered order.
   */
  private function runAgentCron(): void {
    $this->container->get('module_handler')->invokeAllWith('cron', static function (callable $hook, string $module): void {
      if ($module === 'markaspot_agent') {
        $hook();
      }
    });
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
