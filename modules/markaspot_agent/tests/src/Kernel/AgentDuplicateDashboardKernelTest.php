<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\markaspot_agent\AgentSettings;
use Drupal\markaspot_agent\Controller\AgentDashboardController;
use Drupal\markaspot_agent\Enum\CheckTrigger;
use Drupal\markaspot_agent\Loop\AgentLoopInterface;
use Drupal\markaspot_agent\Loop\AgentLoopRegistry;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\Record\CheckInput;
use Drupal\markaspot_agent\Record\ValueSnapshot;
use Drupal\markaspot_agent\ReportProposalEligibility;
use Drupal\markaspot_agent\Session\AgentSessionInterface;
use Drupal\node\NodeInterface;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies duplicate HTTP projections, access boundaries and decisions.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentDuplicateDashboardKernelTest extends AgentDashboardTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->field('node', 'service_request', 'field_status_notes', 'string_long');
  }

  /**
   * Projects duplicate proposals in activity and report endpoints.
   */
  public function testDuplicateDashboardProjectionAndRejectUndo(): void {
    $this->container->get(AgentSettings::class)->enable((int) $this->city->id(), 10000);
    $original = $this->report('Original streetlight report.', $this->officeA);
    $original->set('request_id', '400-2026');
    $original->save();
    $this->report = $this->report('Duplicate streetlight report.', $this->officeA);
    $this->report->set('request_id', '401-2026');
    $this->report->save();

    $proposalId = $this->openDuplicateProposal($this->report, $original, 12, 'Gleiche Laterne an derselben Kreuzung.');
    $this->proposal = $proposalId;

    // Grant activity view right to a city administration account.
    $role = Role::load('tenant_admin');
    $role->grantPermission('view agent work')->save();
    $admin = $this->dashboardAccount('city_admin', 'tenant_admin');
    $this->joinArea($this->city, $admin, ['jur-tenant_admin']);

    $activity = $this->dashboardRead('activity', $admin);
    $this->assertCount(1, $activity['needsAttention']);
    $item = $activity['needsAttention'][0];
    $this->assertSame(ProposalStore::DUPLICATE_CAPABILITY, $item['capability']);
    $this->assertSame($this->report->uuid(), $item['report']['uuid']);
    $this->assertSame($original->uuid(), $item['targetReport']['uuid']);
    $this->assertSame('400-2026', $item['targetReport']['number']);
    $this->assertSame(12, $item['distanceMeters']);
    $this->assertSame('Gleiche Laterne an derselben Kreuzung.', $item['reason']);

    // Per-report proposal endpoint returns duplicateCard alongside card/line.
    $doc = $this->dashboard($this->report, $this->moderatorA);
    $this->assertNull($doc['card']);
    $this->assertNull($doc['line']);
    $this->assertSame($proposalId, $doc['duplicateCard']['proposalId']);
    $this->assertSame((int) $original->id(), $doc['duplicateCard']['target']['nid']);
    $this->assertSame('400-2026', $doc['duplicateCard']['target']['number']);
    $this->assertSame(12, $doc['duplicateCard']['distanceMeters']);

    // Unauthorized moderator in office B cannot reject, undo or probe confirm.
    [$deniedResponse] = $this->postDecision('reject', $this->moderatorB);
    $this->assertSame(404, $deniedResponse->getStatusCode());
    // Invalid JSON fails uniformly with 400 before proposal lookup.
    [$badJsonResponse] = $this->postDecision('confirm', $this->moderatorB, content: '{');
    $this->assertSame(400, $badJsonResponse->getStatusCode());
    // Wrong keep_nid/close_nid must return uniform 404, never a 409 oracle.
    [$oracleResponse, $oracleJson] = $this->postDecision('confirm', $this->moderatorB, content: '{"keep_nid":0,"close_nid":0}');
    $this->assertSame(404, $oracleResponse->getStatusCode());
    $this->assertSame(['error' => 'not_found'], $oracleJson);
    // Even with the node review lock held, unauthorized callers get 404.
    $lock = $this->container->get('lock');
    $closeNid = max((int) $this->report->id(), (int) $original->id());
    $lockName = 'markaspot_duplicate_review_node:' . $closeNid;
    $this->assertTrue($lock->acquire($lockName, 300.0));
    try {
      [$lockedUnauthorized] = $this->postDecision('confirm', $this->moderatorB);
      $this->assertSame(404, $lockedUnauthorized->getStatusCode());
    }
    finally {
      $lock->release($lockName);
    }

    // Restricted contractors (org-contractor) cannot access duplicate cards,
    // eligibility lists, reject/undo, or confirm.
    $this->assertSame(['error' => 'not_found'], $this->dashboard($this->report, $this->contractor, 404));
    $this->assertSame([], $this->container->get(ReportProposalEligibility::class)
      ->eligibleProposals((int) $this->city->id(), ProposalStore::DUPLICATE_CAPABILITY, $this->contractor));
    [$contractorReject] = $this->postDecision('reject', $this->contractor);
    $this->assertSame(404, $contractorReject->getStatusCode());
    [$contractorConfirm] = $this->postDecision('confirm', $this->contractor);
    $this->assertSame(404, $contractorConfirm->getStatusCode());

    // Authorized moderator in office A can reject and undo over HTTP.
    [$rejectResponse, $rejectJson] = $this->postDecision('reject', $this->moderatorA);
    $this->assertSame(200, $rejectResponse->getStatusCode());
    $this->assertSame(['proposal' => $proposalId, 'state' => 'rejected'], $rejectJson);
    $afterReject = $this->dashboard($this->report, $this->moderatorA);
    $this->assertArrayNotHasKey('duplicateCard', $afterReject);
    $this->assertSame('abgelehnt', $afterReject['duplicateLine']['end']);

    [$undoResponse, $undoJson] = $this->postDecision('undo', $this->moderatorA);
    $this->assertSame(200, $undoResponse->getStatusCode());
    $this->assertSame(['proposal' => $proposalId, 'state' => 'open'], $undoJson);
    $afterUndo = $this->dashboard($this->report, $this->moderatorA);
    $this->assertSame($proposalId, $afterUndo['duplicateCard']['proposalId']);

    // Confirm without duplicateCloser in minimal kernel returns 409
    // unavailable, and enforces CSRF / cookie access (403 for anonymous).
    [$anonConfirm] = $this->postDecision('confirm', NULL);
    $this->assertSame(403, $anonConfirm->getStatusCode());
    [$confirmResponse, $confirmJson] = $this->postDecision('confirm', $this->moderatorA);
    $this->assertSame(409, $confirmResponse->getStatusCode());
    $this->assertSame(['reason' => 'unavailable'], $confirmJson);

    // When a target report becomes inaccessible (unpublished and reassigned to
    // another office), ended duplicate lines, detail proposals, and activity
    // events redact target identity and target-derived reasoning.
    [$rejectAgain] = $this->postDecision('reject', $this->moderatorA);
    $this->assertSame(200, $rejectAgain->getStatusCode());
    $original->set('field_organisation', $this->officeB->id())->setUnpublished()->save();
    $reloadedOriginal = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($original->id());
    $this->assertFalse($reloadedOriginal->access('view', $this->moderatorA));

    $redactedLine = $this->dashboard($this->report, $this->moderatorA);
    $this->assertSame(['nid' => NULL, 'number' => NULL], $redactedLine['duplicateLine']['target']);
    $this->assertArrayNotHasKey('reason', $redactedLine['duplicateLine']);

    // Moving the target report out of this city redacts duplicate target
    // identity and target-derived reasoning in city activity and report detail.
    $otherCity = $this->dashboardArea('Other city');
    $reloadedOriginal->set('field_jurisdiction', $otherCity->id())->save();

    $activityAfterMove = $this->dashboardRead('activity', $admin);
    $duplicateEvents = array_values(array_filter(
      $activityAfterMove['events'],
      static fn (array $event): bool => $event['capability'] === ProposalStore::DUPLICATE_CAPABILITY,
    ));
    $this->assertNotEmpty($duplicateEvents);
    foreach ($duplicateEvents as $event) {
      $this->assertNull($event['after']);
    }

    $detail = $this->dashboardRead('reports/' . $this->report->uuid() . '/activity', $admin);
    $this->assertCount(1, $detail['proposals']);
    $this->assertNull($detail['proposals'][0]['target']);
    $this->assertNull($detail['proposals'][0]['reason']);
    foreach ($detail['events'] as $event) {
      if ($event['capability'] === ProposalStore::DUPLICATE_CAPABILITY) {
        $this->assertNull($event['after']);
      }
    }
  }

  /**
   * Activity reports handlesDuplicates=true only when duplicate loop is active.
   */
  public function testActivitySignalsHandlesDuplicatesOnlyWithDuplicateLoop(): void {
    $this->container->get(AgentSettings::class)->enable((int) $this->city->id(), 10000);
    $role = Role::load('tenant_admin');
    $role->grantPermission('view agent work')->save();
    $admin = $this->dashboardAccount('city_admin_dup_flag', 'tenant_admin');
    $this->joinArea($this->city, $admin, ['jur-tenant_admin']);

    // Without a duplicate loop, handlesDuplicates is omitted.
    $withoutLoop = $this->dashboardRead('activity', $admin, ['limit' => '1', 'eventsOnly' => '1']);
    $this->assertArrayNotHasKey('handlesDuplicates', $withoutLoop);

    // Register a duplicate loop and rebuild the controller with that registry.
    $loop = new class implements AgentLoopInterface {

      /**
       * {@inheritdoc}
       */
      public function capability(): string {
        return ProposalStore::DUPLICATE_CAPABILITY;
      }

      /**
       * {@inheritdoc}
       */
      public function promptVersion(): string {
        return '2';
      }

      /**
       * {@inheritdoc}
       */
      public function run(AgentSessionInterface $session): void {}

    };
    $this->container->set(AgentLoopRegistry::class, new AgentLoopRegistry([$loop]));
    $this->container->set(AgentDashboardController::class, NULL);

    $eventsOnly = $this->dashboardRead('activity', $admin, ['limit' => '1', 'eventsOnly' => '1']);
    $this->assertTrue($eventsOnly['handlesDuplicates'] ?? FALSE);
    $full = $this->dashboardRead('activity', $admin);
    $this->assertTrue($full['handlesDuplicates'] ?? FALSE);

    // After disabling the city, retained activity remains readable but must no
    // longer signal handlesDuplicates so legacy duplicate UI resumes.
    $this->assertTrue($this->container->get(AgentSettings::class)->disable((int) $this->city->id()));
    $afterDisableEvents = $this->dashboardRead('activity', $admin, ['limit' => '1', 'eventsOnly' => '1']);
    $this->assertArrayNotHasKey('handlesDuplicates', $afterDisableEvents);
    $afterDisableFull = $this->dashboardRead('activity', $admin);
    $this->assertArrayNotHasKey('handlesDuplicates', $afterDisableFull);
  }

  /**
   * Opens a duplicate proposal through the record store.
   */
  private function openDuplicateProposal(NodeInterface $report, NodeInterface $target, int $distance, string $reason): int {
    $check = $this->records->createCheck(new CheckInput(
      (int) $report->id(),
      (int) $this->city->id(),
      ProposalStore::DUPLICATE_CAPABILITY,
      CheckTrigger::Published,
      (int) $this->source->id(),
      NULL,
      (int) $report->getRevisionId(),
      hash('sha256', (string) $report->get('body')->value),
      '1',
      0,
      hash('sha256', 'duplicate:1'),
      $this->model(),
      [],
      reportNumber: (string) $report->get('request_id')->value,
    ));
    $proposal = $this->records->openProposal(
      $check,
      NULL,
      new ValueSnapshot((int) $target->id(), (string) $target->get('request_id')->value),
      [],
      $reason,
      $distance,
    );
    $this->assertNotNull($proposal);
    return $proposal;
  }

}
