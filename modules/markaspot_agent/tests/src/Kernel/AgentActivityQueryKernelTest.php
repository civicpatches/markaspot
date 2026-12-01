<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\markaspot_agent\AgentRecords;
use Drupal\markaspot_agent\Enum\CheckState;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Exercises city activity, retention and server-side filtering.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentActivityQueryKernelTest extends AgentDashboardTestBase {

  /**
   * Finds matches beyond page one and counts kinds across filtered pages.
   */
  public function testServerSideSearchAndFacets(): void {
    $first = $this->seedDashboardProposal();
    $firstId = $this->proposal;
    $second = $this->report('Second report', $this->officeB);
    $this->propose($second);
    $page = $this->dashboardRead('activity', $this->operator, ['limit' => '1']);
    $this->assertSame([$second->uuid()], array_column(array_column($page['events'], 'report'), 'uuid'));
    $this->assertNotNull($page['nextCursor']);
    $this->assertContains($first->uuid(), array_column(array_column($page['needsAttention'], 'report'), 'uuid'));
    $next = $this->dashboardRead('activity', $this->operator, ['limit' => '1', 'cursor' => $page['nextCursor']]);
    $this->assertSame($first->uuid(), $next['events'][0]['report']['uuid']);

    $number = (string) $first->get('request_id')->value;
    $byNumber = $this->dashboardRead('activity', $this->operator, ['q' => substr($number, 0, -2), 'limit' => '1']);
    $this->assertSame($first->uuid(), $byNumber['events'][0]['report']['uuid']);
    $this->assertSame($number, $byNumber['events'][0]['reportNumber']);
    $this->assertSame($firstId, $byNumber['events'][0]['proposalId']);

    $this->assertDecisionState('reject', 'rejected');
    $oldLabel = (string) $this->target->label();
    $this->withFixtureRequest($this->target->setName('Renamed category')->save(...));
    $filters = [
      'kind' => 'rejected',
      'office' => (string) $this->officeA->id(),
      'report' => $first->uuid(),
      'q' => substr($oldLabel, 0, -1),
      'limit' => '1',
    ];
    $facet = $this->dashboardRead('activity', $this->operator, $filters);
    $this->assertSame(['rejected'], array_column($facet['events'], 'kind'));
    $counts = array_column($facet['kindCounts'], 'count', 'kind');
    $this->assertSame(1, $counts['rejected']);
    $this->assertSame(1, $counts['proposed']);
    $this->assertSame(0, $counts['started']);
    unset($filters['report'], $filters['kind']);
    $byOffice = $this->dashboardRead('activity', $this->operator, $filters);
    $this->assertSame(1, array_column($byOffice['kindCounts'], 'count', 'kind')['proposed']);
    $byOffice = $this->dashboardRead('activity', $this->operator, $filters + ['cursor' => $byOffice['nextCursor']]);
    $this->assertSame('proposed', $byOffice['events'][0]['kind']);
    $this->assertSame(1, array_column($byOffice['kindCounts'], 'count', 'kind')['rejected']);

    $reportOnly = $this->dashboardRead('activity', $this->operator, ['report' => $second->uuid()]);
    $this->assertSame([$second->uuid()], array_column(array_column($reportOnly['events'], 'report'), 'uuid'));
    $this->assertSame([], $this->dashboardRead('activity', $this->operator, ['q' => 'Fictional report text'])['events']);

    $matched = $this->report('Report without a proposal', $this->officeA);
    $check = $this->records->latestCheckForSave((int) $matched->id(), 'category');
    $this->assertNotNull($check);
    $this->assertTrue($this->records->recordCheckResult($check['id'], CheckState::Matches, [(int) $this->officeA->id()]));
    $sourceName = (string) $this->source->label();
    $this->withFixtureRequest($this->source->setName('Renamed source')->save(...));
    $captured = $this->dashboardRead('activity', $this->operator, [
      'q' => $sourceName,
      'report' => $matched->uuid(),
    ]);
    $this->assertSame('matches', $captured['events'][0]['kind']);
    $this->assertSame($sourceName, $captured['events'][0]['seenCategory']['name']);
    $this->assertSame('passt', $this->dashboardRead('reports/' . $matched->uuid() . '/activity', $this->operator)['state']['word']);
  }

  /**
   * Keeps old-city events without links and expires reasons at a text edit.
   */
  public function testReasonExpiryAndMove(): void {
    $report = $this->seedDashboardProposal();
    $this->assertCount(1, $this->dashboardRead('activity', $this->operator, ['q' => 'concerns a tree'])['events']);
    $this->withFixtureRequest($report->set('body', ['value' => 'Replaced report text', 'format' => 'plain_text'])->save(...));
    $this->assertSame([], $this->dashboardRead('activity', $this->operator, ['q' => 'concerns a tree'])['events']);

    $this->propose($report);
    $number = $report->get('request_id')->value;
    $this->withFixtureRequest($report->set('field_jurisdiction', $this->otherCity->id())->set('field_organisation', NULL)->save(...));
    $old = $this->dashboardRead('activity', $this->operator, ['kind' => 'obsolete']);
    $moves = array_values(array_filter($old['events'], static fn (array $event): bool => $event['cause']['code'] === 'different_city'));
    $this->assertCount(1, $moves);
    $this->assertSame($number, $moves[0]['reportNumber']);
    $this->assertNull($moves[0]['report']);
    $this->assertNull($moves[0]['savingRevisionId']);
    $this->assertNull($moves[0]['seenRevisionId']);
    $this->assertSame([], $old['needsAttention']);
    $current = $this->dashboardRead('activity', $this->operator, city: $this->otherCity);
    $this->assertSame([], $current['events']);
  }

  /**
   * Returns an empty city, the retention horizon and the oldest wait.
   */
  public function testEmptyCityRetentionAndWaiting(): void {
    $empty = $this->dashboardRead('activity', $this->operator, city: $this->otherCity);
    $this->assertSame('nicht freigeschaltet', $empty['cityState']['word']);
    $this->assertSame([], $empty['events']);
    $this->assertSame([], $empty['needsAttention']);
    $this->assertSame(['count' => 0, 'oldestSince' => NULL], $empty['waiting']);
    $this->assertNull($empty['nextCursor']);
    $this->assertSame(0, array_sum(array_column($empty['kindCounts'], 'count')));
    $horizon = AgentRecords::retentionCutoff($this->container->get('config.factory'), $this->container->get('datetime.time')->getCurrentTime());
    $this->assertSame($horizon->format('Y-m-d'), $empty['retentionHorizon']);

    $report = $this->seedDashboardProposal();
    $this->database->update('markaspot_agent_event')->fields(['recorded_at' => $horizon->getTimestamp() - 1])
      ->condition('nid', $report->id())->execute();
    $this->database->update('markaspot_agent_check')->fields(['finished_at' => $horizon->getTimestamp() - 1])
      ->condition('nid', $report->id())->execute();
    $old = $this->dashboardRead('activity', $this->operator, ['from' => '2000-01-01', 'kind' => 'proposed']);
    $this->assertSame([], $old['events']);
    $this->assertSame(0, array_column($old['kindCounts'], 'count', 'kind')['proposed']);
    $this->records->expireRecords($horizon->getTimestamp());
    $this->assertFalse($this->database->select('markaspot_agent_event', 'e')->fields('e', ['id'])
      ->condition('nid', $report->id())->execute()->fetchField());
    $this->assertFalse($this->database->select('markaspot_agent_check', 'c')->fields('c', ['id'])
      ->condition('nid', $report->id())->execute()->fetchField());
    $this->assertDecisionState('reject', 'rejected');
    $byNumber = $this->dashboardRead('activity', $this->operator, ['q' => $report->get('request_id')->value]);
    $this->assertSame(['rejected'], array_column($byNumber['events'], 'kind'));

    $second = $this->report('Queued report', $this->officeA);
    $third = $this->report('Working report', $this->officeA);
    $oldest = $horizon->modify('+1 day')->getTimestamp();
    foreach ([$second->id() => CheckState::Deferred, $third->id() => CheckState::Working] as $id => $state) {
      $updated = $this->database->update('markaspot_agent_check')->fields([
        'state' => $state->value,
        'created_at' => $oldest,
      ])->condition('nid', $id)->condition('pending_slot', 1)->execute();
      $this->assertSame(1, $updated);
    }
    $activity = $this->dashboardRead('activity', $this->operator);
    $this->assertSame(['count' => 1, 'oldestSince' => gmdate('Y-m-d\TH:i:s\Z', $oldest)], $activity['waiting']);
    $this->assertSame(['error' => 'invalid_filter'], $this->dashboardRead('activity', $this->operator, ['from' => '2026-02-30'], 400));
  }

}
