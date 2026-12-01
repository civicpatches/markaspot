<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\markaspot_agent\AgentDashboardAccess;
use Drupal\markaspot_agent\AgentSettings;
use Drupal\markaspot_agent\Enum\ToolName;
use Drupal\markaspot_agent\Enum\ToolRefusal;
use Drupal\node\Entity\Node;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Exercises dashboard route rights, retained check data and history access.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentActivityDetailAccessKernelTest extends AgentDashboardTestBase {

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
    $attempt = (int) $this->database->insert('markaspot_agent_attempt')->fields([
      'check_id' => $id,
      'started_at' => 100,
      'counted' => 1,
      'request_count' => 2,
      'usage' => 13,
      'duration_ms' => 189,
    ])->execute();
    $tools = ToolName::cases();
    $refusal = ToolRefusal::UnexpectedInput;
    $this->records->recordToolCall($attempt, $tools[0]);
    $this->records->recordToolCall($attempt, $tools[1], $refusal);
    $this->database->update('markaspot_agent_attempt')->fields(['ended_at' => 101])->condition('id', $attempt)->execute();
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

}
