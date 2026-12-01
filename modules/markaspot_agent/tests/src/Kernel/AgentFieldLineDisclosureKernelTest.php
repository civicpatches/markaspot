<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\markaspot_agent\Enum\Affiliation;
use Drupal\markaspot_agent\Enum\ActorKind;
use Drupal\markaspot_agent\Enum\ProposalEnd;
use Drupal\markaspot_agent\Record\EventActor;
use Drupal\markaspot_agent\ReportProposalEligibility;
use Drupal\node\Entity\Node;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies field-line access, actor disclosure and monotonic expiry.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentFieldLineDisclosureKernelTest extends AgentDashboardTestBase {

  /**
   * Projects names only when the assignment field and shared area allow them.
   */
  public function testActorNameAndReasonAreReaderSpecific(): void {
    $report = $this->seedDashboardProposal();
    $source = ['id' => (int) $this->source->id(), 'name' => $this->source->getName()];
    $target = ['id' => (int) $this->target->id(), 'name' => $this->target->getName()];
    $this->assertDecisionState('reject', 'rejected');
    $actor = $this->moderatorA;
    $this->assertTrue($report->get('field_assignee')->access('view', $actor));
    $this->assertFalse($report->get('field_assignee')->access('view', $this->moderatorB));
    $result = $this->dashboard($report, $actor);
    $this->assertNull($result['card']);
    $line = $result['line'];
    $time = $this->proposalRow()['ended_at'];
    $this->assertSame([
      'source' => $source,
      'target' => $target,
      'end' => 'abgelehnt',
      'endedAt' => gmdate('Y-m-d\TH:i:s\Z', (int) $time),
      'who' => $actor->getDisplayName(),
      'reason' => self::REASON,
    ], $line);
    $limited = $line;
    $limited['who'] = 'Office A';
    unset($limited['reason']);
    $this->assertSame(['card' => NULL, 'line' => $limited], $this->dashboard($report, $this->moderatorB));

    $this->source->setName('Renamed source')->save();
    $this->target->setName('Renamed target')->save();
    $actor->setUsername('account@example.invalid')->save();
    $line['who'] = 'Office A';
    $this->assertSame($line, $this->dashboard($report, $actor)['line']);

    $this->withFixtureRequest(function () use ($actor): void {
      $this->officeA->removeMember($actor);
      $actor->delete();
    });
    $limited['who'] = 'ehemaliges Konto';
    $this->assertSame($limited, $this->dashboard($report, $this->moderatorB)['line']);
    $this->container->get('database')->update('markaspot_agent_proposal')
      ->fields(['end_actor_id' => NULL])->condition('id', $this->proposal)->execute();
    $this->assertSame($limited, $this->dashboard($report, $this->moderatorB)['line']);
  }

  /**
   * Requires a shared area even for a product account-label exception.
   */
  public function testSharedAreaIsRequiredEvenForEditorialReader(): void {
    $report = $this->seedDashboardProposal();
    $foreign = $this->dashboardAccount('Foreign editor', 'editorial_board');
    $this->joinArea($this->otherCity, $foreign, ['jur-editorial']);
    $reader = $this->dashboardAccount('Local editor', 'editorial_board');
    $this->joinArea($this->city, $reader, ['jur-editorial']);
    $this->assertTrue($report->get('field_assignee')->access('view', $reader));
    $this->assertTrue($foreign->access('view label', $reader));
    $this->assertTrue($this->records->decideProposal(
      $this->proposal,
      ProposalEnd::Rejected,
      new EventActor(ActorKind::Person, (int) $foreign->id(), Affiliation::Other),
      [],
    ));
    $this->assertSame('andere', $this->dashboard($report, $reader)['line']['who']);
  }

  /**
   * An unrelated save preserves the line. Value reversals cannot restore it.
   */
  public function testLineExpiresAfterCategoryOrTextChange(): void {
    $report = $this->seedDashboardProposal();
    $this->assertDecisionState('reject', 'rejected');
    $this->assertNotNull($this->dashboard($report, $this->moderatorB)['line']);
    $this->container->get('current_user')->setAccount($this->operator);
    $report->setTitle('Changed title')->save();
    $this->assertNotNull($this->dashboard($report, $this->moderatorB)['line']);
    foreach ([$this->target->id(), $this->source->id()] as $category) {
      $this->container->get('current_user')->setAccount($this->operator);
      $report = Node::load($report->id());
      $report->set('field_category', $category)->save();
      $this->assertSame(self::EMPTY_DOCUMENT, $this->dashboard($report, $this->moderatorB));
    }

    $report = $this->seedDashboardProposal();
    $this->assertDecisionState('reject', 'rejected');
    $this->assertNotNull($this->dashboard($report, $this->moderatorB)['line']);
    foreach (['Changed report text', 'Fictional report text'] as $body) {
      $this->container->get('current_user')->setAccount($this->operator);
      $report = Node::load($report->id());
      $report->set('body', ['value' => $body, 'format' => 'plain_text'])->save();
      $this->assertSame(self::EMPTY_DOCUMENT, $this->dashboard($report, $this->moderatorB));
      $this->assertNull($this->proposalRow()['reasoning']);
    }
  }

  /**
   * The staff alternative requires direct area membership and a staff role.
   */
  public function testStaffViewRequiresDirectAreaMembership(): void {
    $child = $this->dashboardArea('Report subarea', $this->city);
    $report = $this->report('Child report', $this->officeB, $child);
    $this->obsoleteProposal($this->propose($report));
    $staff = $this->dashboardAccount('Staff reader', 'moderator');
    $this->joinArea($this->city, $staff);
    $this->assertTrue($staff->hasPermission('access open311 advanced properties'));
    $this->assertTrue($report->access('view', $staff));
    $this->assertFalse(ReportProposalEligibility::canDecide($report, $staff));
    $this->assertSame(['error' => 'not_found'], $this->dashboard($report, $staff, 404));
    $this->joinArea($child, $staff);
    $this->assertSame('hinfällig', $this->dashboard($report, $staff)['line']['end']);

    $api = $this->dashboardAccount('API role fixture', 'api_editor');
    $this->joinArea($child, $api);
    $this->assertTrue($api->hasPermission('access open311 advanced properties'));
    $this->assertTrue($report->access('view', $api));
    $this->assertSame(['error' => 'not_found'], $this->dashboard($report, $api, 404));
  }

}
