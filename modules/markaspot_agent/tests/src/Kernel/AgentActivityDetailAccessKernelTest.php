<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Component\Uuid\Php;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\group\Entity\GroupRole;
use Drupal\markaspot_agent\AgentDashboardAccess;
use Drupal\markaspot_agent\AgentRecords;
use Drupal\markaspot_agent\AgentSettings;
use Drupal\markaspot_agent\Enum\ToolName;
use Drupal\markaspot_agent\Enum\ToolRefusal;
use Drupal\node\Entity\Node;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Exercises dashboard route rights, retained check data and history access.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentActivityDetailAccessKernelTest extends AgentDashboardTestBase {

  /**
   * Actor whose label the fixture denies.
   */
  private ?int $deniedLabel = NULL;

  /**
   * Projects the stopping person according to account label access.
   */
  public function testStopActorDisclosure(): void {
    $city = (int) $this->city->id();
    $settings = $this->container->get(AgentSettings::class);
    $this->assertNull($this->dashboardRead('activity', $this->operator)['cityState']['stoppedBy']);

    $stopper = $this->dashboardAccount('Stopping administrator', 'tenant_admin');
    $this->joinArea($this->city, $stopper, ['jur-tenant_admin']);
    $this->assertTrue($settings->stop($city, $stopper));
    $activity = $this->dashboardRead('activity', $this->operator, ['kind' => 'stopped']);
    $this->assertSame('Stopping administrator', $activity['cityState']['stoppedBy']);
    $this->assertSame('Mandanten-Verwaltung', $activity['events'][0]['affiliation']);
    $this->assertStringNotContainsString('Stopping administrator', json_encode($activity['events'], JSON_THROW_ON_ERROR));

    $this->deniedLabel = (int) $stopper->id();
    $this->container->get('entity_type.manager')->getAccessControlHandler('user')->resetCache();
    $this->assertFalse($stopper->access('view label', $this->operator));
    $this->assertSame('Mandanten-Verwaltung', $this->dashboardRead('activity', $this->operator)['cityState']['stoppedBy']);

    $this->deniedLabel = NULL;
    $this->withFixtureRequest($stopper->set('name', 'stopper@example.invalid')->save(...));
    $this->container->get('entity_type.manager')->getAccessControlHandler('user')->resetCache();
    $this->assertTrue($stopper->access('view label', $this->operator));
    $this->assertSame('Mandanten-Verwaltung', $this->dashboardRead('activity', $this->operator)['cityState']['stoppedBy']);

    $this->withFixtureRequest($stopper->delete(...));
    $this->assertSame('ehemaliges Konto', $this->dashboardRead('activity', $this->operator)['cityState']['stoppedBy']);
    $this->database->update('markaspot_agent_city')->fields(['stop_uid' => $stopper->id()])
      ->condition('gid', $city)->execute();
    $this->assertSame('ehemaliges Konto', $this->dashboardRead('activity', $this->operator)['cityState']['stoppedBy']);

    $this->assertTrue($settings->startOrResume($city, $this->operator));
    $this->assertNull($this->dashboardRead('activity', $this->operator)['cityState']['stoppedBy']);

    $this->assertTrue($settings->disable($city));
    $this->assertTrue($settings->enable($city));
    $neverStarted = $this->dashboardRead('activity', $this->operator)['cityState'];
    $this->assertSame('noch nicht gestartet', $neverStarted['word']);
    $this->assertNull($neverStarted['stoppedBy']);
  }

  /**
   * Denies the fixture's account label through the product access check.
   */
  #[Hook('user_access')]
  public function denyLabel(UserInterface $account, string $operation): AccessResult {
    return AccessResult::forbiddenIf($operation === 'view label' && (int) $account->id() === $this->deniedLabel);
  }

  /**
   * Requires both the permission and city-wide affiliation for the two reads.
   */
  public function testActivityAndDetailRequireBothRights(): void {
    $report = $this->seedDashboardProposal();
    $detail = 'reports/' . $report->uuid() . '/activity';
    $role = Role::create([
      'id' => 'agent_work',
      'label' => 'Agent work',
      'permissions' => [AgentDashboardAccess::VIEW_WORK],
    ]);
    $role->save();
    $permissionOnly = $this->dashboardAccount('Permission only', $role->id());
    $affiliationOnly = $this->dashboardAccount('Affiliation only', 'editorial_board');
    $reader = $this->dashboardAccount('City reader', 'editorial_board', $role->id());
    foreach ([$affiliationOnly, $reader] as $editor) {
      $this->joinArea($this->city, $editor, ['jur-editorial']);
    }

    $this->withFixtureRequest($this->otherCity->delete(...));
    $child = $this->dashboardArea('Child administration', $this->city);
    $childAdmin = $this->dashboardAccount('Child administrator', $role->id());
    $this->joinArea($child, $childAdmin, ['jur-tenant_admin']);
    $childAdmin = User::load($childAdmin->id());
    $this->assertTrue($childAdmin->hasRole('tenant_admin'));
    $this->assertFalse($affiliationOnly->hasPermission(AgentDashboardAccess::VIEW_WORK));

    foreach (['activity', $detail] as $path) {
      foreach ([$permissionOnly, $affiliationOnly, $childAdmin, NULL] as $denied) {
        $this->assertSame(['error' => 'not_found'], $this->dashboardRead($path, $denied, status: 404));
      }
      $this->assertNotEmpty($this->dashboardRead($path, $reader));
    }
    Role::load('editorial_board')->set('permissions', [])->save();
    $readOnly = $this->dashboardAccount('Work reader without report edit', 'editorial_board', $role->id());
    $this->assertFalse(AgentDashboardAccess::canEditCategory($report, $readOnly));
    $activity = $this->dashboardRead('activity', $readOnly);
    $this->assertSame($report->uuid(), $activity['needsAttention'][0]['report']['uuid']);
    $this->assertSame($this->target->label(), $activity['needsAttention'][0]['targetName']);
    $foreign = $this->dashboardArea('Foreign city');
    $this->assertSame(['error' => 'not_found'], $this->dashboardRead($detail, $this->operator, status: 404, city: $foreign));
    $unchecked = $this->report('Unchecked report', root: $foreign);
    $empty = $this->dashboardRead('reports/' . $unchecked->uuid() . '/activity', $this->operator, city: $foreign);
    $this->assertNull($empty['state']);
    $this->assertSame([], $empty['checks']);
    $this->assertSame([], $empty['events']);
    $this->assertSame([], $empty['proposals']);
  }

  /**
   * Requires product view access even for a city-wide activity reader.
   */
  public function testUnpublishedReportsRequireProductViewAccess(): void {
    GroupRole::load('jur-editorial')->revokePermission('view unpublished group_node:service_request entity')->save();
    Role::create(['id' => 'agent_work', 'label' => 'Agent work', 'permissions' => [AgentDashboardAccess::VIEW_WORK]])->save();
    $reader = $this->dashboardAccount('City activity reader', 'agent_work');
    foreach ([$this->city, $this->otherCity] as $city) {
      $this->joinArea($city, $reader, ['jur-editorial']);
    }

    $unchecked = $this->report('Unchecked report', root: $this->otherCity);
    $this->withFixtureRequest($unchecked->setUnpublished()->save(...));
    $this->assertNull($this->records->latestCheckForSave((int) $unchecked->id(), 'category'));
    $this->assertFalse($unchecked->access('view', $reader));
    $this->dashboardRead('activity', $reader, city: $this->otherCity);
    $missing = $this->dashboardRead('reports/' . (new Php())->generate() . '/activity', $reader, status: 404, city: $this->otherCity);
    $this->assertSame($missing, $this->dashboardRead('reports/' . $unchecked->uuid() . '/activity', $reader, status: 404, city: $this->otherCity));

    $report = $this->seedDashboardProposal();
    $this->assertSame($report->uuid(), $this->dashboardRead('activity', $reader)['events'][0]['report']['uuid']);
    $this->withFixtureRequest($report->setUnpublished()->save(...));
    $this->assertFalse($report->access('view', $reader));
    $this->assertSame($missing, $this->dashboardRead('reports/' . $report->uuid() . '/activity', $reader, status: 404));
    $activity = $this->dashboardRead('activity', $reader, ['kind' => 'proposed']);
    $this->assertSame(['proposed'], array_column($activity['events'], 'kind'));
    $this->assertNull($activity['events'][0]['report']);
    $this->assertNull($activity['events'][0]['reportNumber']);
  }

  /**
   * Verifies revision denial, existence, replacement and deletion.
   */
  public function testRevisionFlagsAndNoSnapshotText(): void {
    $report = $this->seedDashboardProposal();
    $path = 'reports/' . $report->uuid() . '/activity';
    $revision = (int) $report->getRevisionId();
    Role::create(['id' => 'agent_work', 'label' => 'Agent work', 'permissions' => [AgentDashboardAccess::VIEW_WORK]])->save();
    $reader = $this->dashboardAccount('City reader without history', 'agent_work');
    $this->joinArea($this->city, $reader, ['jur-editorial']);

    $denied = $this->dashboardRead($path, $reader);
    $this->assertSame(['id' => $revision, 'exists' => TRUE, 'canOpen' => FALSE], $denied['checks'][0]['revision']);
    $allowed = $this->dashboardRead($path, $this->operator);
    $this->assertSame(['id' => $revision, 'exists' => TRUE, 'canOpen' => TRUE], $allowed['checks'][0]['revision']);
    $this->assertStringNotContainsString('Fictional report text', json_encode($allowed, JSON_THROW_ON_ERROR));

    // Simulate an in-place storage rewrite while preserving the original VID.
    $this->assertSame(1, $this->database->update('node_revision__body')->fields(['body_value' => 'Overwritten text'])
      ->condition('entity_id', $report->id())->condition('revision_id', $revision)->execute());
    $overwritten = $this->dashboardRead($path, $this->operator);
    $byRevision = array_values(array_filter($overwritten['checks'], static fn (array $check): bool => $check['revision']['id'] === $revision));
    $this->assertNotEmpty($byRevision);
    $this->assertSame(['id' => $revision, 'exists' => TRUE, 'canOpen' => FALSE], end($byRevision)['revision']);

    $report->setNewRevision(TRUE);
    $this->withFixtureRequest($report->setTitle('New revision')->save(...));
    $stored = Node::load($report->id());
    $this->assertNotSame($revision, (int) $stored->getRevisionId());
    $this->container->get('entity_type.manager')->getStorage('node')->deleteRevision($revision);
    $deleted = $this->dashboardRead($path, $this->operator);
    $byRevision = array_values(array_filter($deleted['checks'], static fn (array $check): bool => $check['revision']['id'] === $revision));
    $this->assertSame(['id' => $revision, 'exists' => FALSE, 'canOpen' => FALSE], end($byRevision)['revision']);
  }

  /**
   * Returns retained metrics and the end word for the most recent check.
   */
  public function testRetainedWorkAndProposalEnd(): void {
    $version = $this->container->get(AgentSettings::class)
      ->saveInstruction((int) $this->city->id(), $this->operator, 'Instructions for the fixture check');
    $report = $this->seedDashboardProposal();
    $id = (int) $this->proposalRow()['check_id'];
    $snapshot = $this->database->select('markaspot_agent_check', 'c')->fields('c', ['provider', 'model', 'host'])
      ->condition('id', $id)->execute()->fetchAssoc();
    $now = $this->container->get('datetime.time')->getCurrentTime();
    $attempt = (int) $this->database->insert('markaspot_agent_attempt')->fields([
      'check_id' => $id,
      'started_at' => $now - 1,
      'counted' => 1,
      'request_count' => 2,
      'usage' => 13,
      'duration_ms' => 189,
    ])->execute();
    $tools = ToolName::cases();
    $refusal = ToolRefusal::UnexpectedInput;
    $this->records->recordToolCall($attempt, $tools[0]);
    $this->records->recordToolCall($attempt, $tools[1], $refusal);
    $this->database->update('markaspot_agent_attempt')->fields(['ended_at' => $now])->condition('id', $attempt)->execute();
    $this->assertDecisionState('reject', 'rejected');
    $detail = $this->dashboardRead('reports/' . $report->uuid() . '/activity', $this->operator);
    $this->assertSame('abgelehnt', $detail['state']['word']);
    $this->assertSame('abgelehnt', $detail['proposals'][0]['end']);
    $this->assertSame('Office A', $detail['proposals'][0]['affiliation']);
    $this->assertSame($this->source->label(), $detail['proposals'][0]['source']['name']);
    $this->assertSame($this->target->label(), $detail['proposals'][0]['target']['name']);
    $this->assertSame('rejected', $detail['events'][0]['kind']);
    $this->assertSame('Office A', $detail['events'][0]['affiliation']);
    $check = $detail['checks'][0];
    $this->assertSame(self::REASON, $check['reason']);
    $this->assertSame('published', $check['trigger']['code']);
    $this->assertSame($snapshot, array_intersect_key($check, $snapshot));
    $this->assertSame($version, $check['instructionVersion']);
    $this->assertSame(2, $check['attempts'][0]['requestCount']);
    $this->assertSame(13, $check['attempts'][0]['usage']);
    $this->assertSame(189, $check['attempts'][0]['durationMs']);
    $this->assertSame([
      ['tool' => $tools[0]->value, 'valid' => TRUE, 'refusalCode' => NULL],
      ['tool' => $tools[1]->value, 'valid' => FALSE, 'refusalCode' => $refusal->value],
    ], $check['attempts'][0]['toolCalls']);
    $this->assertStringNotContainsString($this->moderatorA->getAccountName(), json_encode($detail, JSON_THROW_ON_ERROR));
  }

  /**
   * Applies cleanup eligibility in the detail response before cron runs.
   */
  public function testDetailRetentionBeforeCleanup(): void {
    $report = $this->seedDashboardProposal();
    $this->assertDecisionState('reject', 'rejected');
    $horizon = AgentRecords::retentionCutoff($this->container->get('config.factory'), $this->container->get('datetime.time')->getCurrentTime());
    $cutoff = $horizon->getTimestamp();
    $expired = $cutoff - 1;
    $finished = (int) $this->proposalRow()['check_id'];
    $this->database->update('markaspot_agent_check')->fields(['finished_at' => $expired])->condition('id', $finished)->execute();
    $this->database->update('markaspot_agent_event')->fields(['recorded_at' => $expired])->condition('nid', $report->id())->execute();
    $attempt = (int) $this->database->insert('markaspot_agent_attempt')->fields([
      'check_id' => $finished,
      'started_at' => $expired,
      'counted' => 1,
    ])->execute();
    $this->records->recordToolCall($attempt, ToolName::cases()[0]);
    $this->database->update('markaspot_agent_attempt')->fields(['ended_at' => $cutoff])->condition('id', $attempt)->execute();

    $path = 'reports/' . $report->uuid() . '/activity';
    $hidden = $this->dashboardRead($path, $this->operator);
    $this->assertSame([], $hidden['events']);
    $this->assertSame([], $hidden['checks']);
    $this->assertSame('abgelehnt', $hidden['proposals'][0]['end']);
    $this->assertSame('abgelehnt', $hidden['state']['word']);

    // A check still binds retained attempts, even if it ended before cutoff.
    $retained = [];
    foreach ([[$cutoff, $cutoff], [$expired, NULL]] as [$started, $ended]) {
      $id = (int) $this->database->insert('markaspot_agent_attempt')->fields([
        'check_id' => $finished,
        'started_at' => $started,
        'counted' => 1,
      ])->execute();
      $this->records->recordToolCall($id, ToolName::cases()[1]);
      $this->database->update('markaspot_agent_attempt')->fields(['ended_at' => $ended])->condition('id', $id)->execute();
      $retained[] = $id;
    }
    $detail = $this->dashboardRead($path, $this->operator);
    $this->assertSame([$finished], array_column($detail['checks'], 'id'));
    $this->assertSame($retained, array_column($detail['checks'][0]['attempts'], 'id'));
    foreach ($detail['checks'][0]['attempts'] as $visible) {
      $this->assertSame([ToolName::cases()[1]->value], array_column($visible['toolCalls'], 'tool'));
    }

    $pending = $this->report('Pending report', $this->officeA);
    $this->database->update('markaspot_agent_check')->fields(['created_at' => $expired])
      ->condition('nid', $pending->id())->execute();
    $pendingPath = 'reports/' . $pending->uuid() . '/activity';
    $pendingDetail = $this->dashboardRead($pendingPath, $this->operator);
    $this->assertSame('waiting', $pendingDetail['checks'][0]['state']['code']);
    $this->assertNotFalse($this->database->select('markaspot_agent_attempt', 'a')->fields('a', ['id'])
      ->condition('id', $attempt)->execute()->fetchField());

    $this->records->expireRecords($cutoff);
    $this->assertSame($detail, $this->dashboardRead($path, $this->operator));
    $this->assertSame($pendingDetail, $this->dashboardRead($pendingPath, $this->operator));
  }

}
