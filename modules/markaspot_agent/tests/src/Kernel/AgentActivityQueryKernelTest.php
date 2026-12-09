<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\markaspot_agent\AgentRecords;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\ProposalValidityInterface;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Exercises city activity, retention and server-side filtering.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentActivityQueryKernelTest extends AgentDashboardTestBase {

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register(ActivityProposalValiditySpy::class)
      ->setDecoratedService(ProposalValidityInterface::class)
      ->setArguments([new Reference(ActivityProposalValiditySpy::class . '.inner')])
      ->setPublic(TRUE);
  }

  /**
   * Projects retained proposal data and the report's current offices.
   */
  public function testAttentionQueueFields(): void {
    $report = $this->seedDashboardProposal();
    $opened = 1782907200;
    $this->database->update('markaspot_agent_proposal')->fields(['created_at' => $opened])
      ->condition('id', $this->proposal)->execute();
    $this->withFixtureRequest($this->officeA->set('label', 'Current office name')->save(...));
    $withoutReason = $this->report('Report without offices');
    $this->propose($withoutReason);

    $activity = $this->dashboardRead('activity', $this->operator);
    $this->assertCount(2, $activity['needsAttention']);
    $items = array_combine(array_column(array_column($activity['needsAttention'], 'report'), 'uuid'), $activity['needsAttention']);
    $item = $items[$report->uuid()];
    $this->assertSame(self::REASON, $item['reason']);
    $this->assertSame([['id' => (int) $this->officeA->id(), 'name' => 'Current office name']], $item['offices']);
    $this->assertSame([['id' => (int) $this->officeA->id(), 'name' => 'Current office name']], $item['targetOffices']);
    $this->assertSame(gmdate('Y-m-d\TH:i:s\Z', $opened), $item['proposedAt']);
    $this->assertNull($items[$withoutReason->uuid()]['reason']);
    $this->assertSame([], $items[$withoutReason->uuid()]['offices']);
    $this->assertSame([['id' => (int) $this->officeA->id(), 'name' => 'Current office name']], $items[$withoutReason->uuid()]['targetOffices']);
  }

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
   * Runs fresh proposal validation on the first load only.
   */
  public function testEventsOnlySkipsOpenProposalValidation(): void {
    $first = $this->seedDashboardProposal();
    $second = $this->report('Second report', $this->officeB);
    $this->propose($second);
    $validity = $this->container->get(ActivityProposalValiditySpy::class);
    $validity->calls = 0;
    $initial = $this->dashboardRead('activity', $this->operator, ['limit' => '1']);
    $this->assertSame(2, $validity->calls);
    $this->assertCount(2, $initial['needsAttention']);
    $this->assertNotNull($initial['nextCursor']);

    $validity->calls = 0;
    $filters = ['limit' => '1', 'eventsOnly' => '1'];
    $next = $this->dashboardRead('activity', $this->operator, $filters + ['cursor' => $initial['nextCursor']]);
    $search = $this->dashboardRead('activity', $this->operator, $filters + ['q' => $second->get('request_id')->value]);
    $this->assertSame(0, $validity->calls);
    $this->assertSame($first->uuid(), $next['events'][0]['report']['uuid']);
    $this->assertSame($second->uuid(), $search['events'][0]['report']['uuid']);
    foreach ([$next, $search] as $page) {
      $this->assertSame(['events', 'kindCounts', 'nextCursor', 'retentionHorizon'], array_keys($page));
    }
  }

  /**
   * Matches a third category only in the event that recorded the decision.
   */
  public function testSearchUsesDecisionCategorySnapshot(): void {
    $report = $this->seedDashboardProposal();
    $this->withCookieAccount(fn () => $report->set('field_category', $this->third->id())->save());
    $name = $this->third->label();
    $this->withFixtureRequest($this->third->setName('Renamed third category')->save(...));
    $page = $this->dashboardRead('activity', $this->operator, ['q' => $name, 'eventsOnly' => '1']);
    $this->assertSame(['set_manually'], array_column($page['events'], 'kind'));
    $this->assertSame($name, $page['events'][0]['after']['name']);
    $counts = array_column($page['kindCounts'], 'count', 'kind');
    $this->assertSame(0, $counts['proposed']);
    $this->assertSame(1, $counts['set_manually']);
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
    $this->withFixtureRequest($report->set('field_jurisdiction', $this->otherCity->id())->set('field_organisation', NULL)->save(...));
    $old = $this->dashboardRead('activity', $this->operator);
    $moves = array_values(array_filter($old['events'], static fn (array $event): bool => $event['kind'] === 'obsolete'
      && $event['cause']['code'] === 'different_city'));
    $this->assertCount(1, $moves);
    $this->assertNotNull($moves[0]['at']);
    $this->assertSame(['id' => (int) $this->city->id(), 'name' => $this->city->label()], $moves[0]['before']);
    $this->assertNull($moves[0]['after']);
    $this->assertSame([(int) $this->officeA->id()], $moves[0]['officesBefore']);
    $this->assertNull($moves[0]['officesAfter']);
    foreach ($old['events'] as $event) {
      $this->assertNull($event['reportNumber']);
      $this->assertNull($event['report']);
      $this->assertNull($event['savingRevisionId']);
      $this->assertNull($event['seenRevisionId']);
    }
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

  /**
   * Includes the first and last of 90 local dates and excludes both neighbors.
   */
  public function testPeriodIncludesAtMostNinetyLocalDates(): void {
    $this->config('system.date')->set('timezone.default', 'Europe/Berlin')->save();
    $this->seedDashboardProposal();
    $horizon = AgentRecords::retentionCutoff($this->container->get('config.factory'), $this->container->get('datetime.time')->getCurrentTime());
    $first = $horizon->modify('+1 day');
    $tomorrow = $horizon->modify('+91 days');
    $outsideBefore = $first->getTimestamp() - 1;
    $insideLast = $tomorrow->getTimestamp() - 1;
    $event = $this->database->select('markaspot_agent_event', 'e')->fields('e')
      ->condition('proposal_id', $this->proposal)->condition('kind', 'proposed')->execute()->fetchAssoc();
    $this->database->update('markaspot_agent_event')->fields(['recorded_at' => $outsideBefore])
      ->condition('id', $event['id'])->execute();
    unset($event['id']);
    foreach ([$first->getTimestamp(), $insideLast, $tomorrow->getTimestamp()] as $at) {
      $this->database->insert('markaspot_agent_event')->fields(['recorded_at' => $at] + $event)->execute();
    }
    $page = $this->dashboardRead('activity', $this->operator, [
      'from' => $horizon->format('Y-m-d'),
      'to' => $tomorrow->format('Y-m-d'),
      'kind' => 'proposed',
      'eventsOnly' => '1',
    ]);
    $this->assertSame([
      gmdate('Y-m-d\TH:i:s\Z', $insideLast),
      gmdate('Y-m-d\TH:i:s\Z', $first->getTimestamp()),
    ], array_column($page['events'], 'at'));
  }

  /**
   * Projects today's completed check counts and the latest check timestamp.
   */
  public function testProgressSummaryCountsTodayAndLastCheck(): void {
    $proposed = $this->seedDashboardProposal();
    $matched = $this->report('Matched report today', $this->officeA);
    $matchedCheck = $this->records->latestCheckForSave((int) $matched->id(), 'category');
    $this->assertNotNull($matchedCheck);
    $this->assertTrue($this->records->recordCheckResult($matchedCheck['id'], CheckState::Matches, [(int) $this->officeA->id()]));

    $waiting = $this->report('Still waiting report', $this->officeA);
    $this->assertNotNull($this->records->latestCheckForSave((int) $waiting->id(), 'category'));

    $activity = $this->dashboardRead('activity', $this->operator);
    $this->assertSame(1, $activity['waiting']['count']);
    $this->assertSame(2, $activity['progress']['checkedToday']);
    $this->assertSame(1, $activity['progress']['proposedToday']);
    $this->assertSame(1, $activity['progress']['matchedToday']);
    $this->assertNotNull($activity['progress']['lastCheckedAt']);

    // Moving the proposal's check to yesterday removes it from today's counts
    // while keeping lastCheckedAt from today's remaining check.
    $yesterday = $this->container->get('datetime.time')->getCurrentTime() - 86400;
    $this->database->update('markaspot_agent_check')
      ->fields(['finished_at' => $yesterday])
      ->condition('nid', (int) $proposed->id())
      ->execute();
    $after = $this->dashboardRead('activity', $this->operator);
    $this->assertSame(1, $after['progress']['checkedToday']);
    $this->assertSame(0, $after['progress']['proposedToday']);
    $this->assertSame(1, $after['progress']['matchedToday']);
    $this->assertNotNull($after['progress']['lastCheckedAt']);
  }

}

/**
 * Counts calls while forwarding the real proposal validation.
 */
final class ActivityProposalValiditySpy implements ProposalValidityInterface {

  /**
   * Constructs the spy.
   */
  public function __construct(private readonly ProposalValidityInterface $validity, public int $calls = 0) {}

  /**
   * {@inheritdoc}
   */
  public function invalidCause(NodeInterface $report, int $city, array $proposal, ?Cause $visibility, bool $undo = FALSE): ?Cause {
    $this->calls++;
    return $this->validity->invalidCause($report, $city, $proposal, $visibility, $undo);
  }

}
