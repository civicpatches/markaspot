<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\markaspot_agent\AgentSettings;
use Drupal\markaspot_agent\Enum\CheckTrigger;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\Record\CheckInput;
use Drupal\markaspot_agent\Record\ValueSnapshot;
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

    // Unauthorized moderator in office B cannot reject or undo.
    [$deniedResponse] = $this->postDecision('reject', $this->moderatorB);
    $this->assertSame(404, $deniedResponse->getStatusCode());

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
