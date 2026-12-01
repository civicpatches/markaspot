<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\node\Entity\Node;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Exercises the report route directly and checks the public representations.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentDirectRouteAccessKernelTest extends AgentDashboardTestBase {

  /**
   * Denies absent cookies and cross-city or unauthorized report requests.
   */
  public function testDirectRouteRequiresCookieAndThreeMatchingCities(): void {
    $report = $this->seedDashboardProposal();
    $this->assertSame(['error' => 'forbidden'], $this->dashboard($report, NULL, 403));
    $citizen = $this->dashboardAccount('Citizen');
    $this->assertTrue($report->access('view', $citizen));
    $this->assertSame(['error' => 'not_found'], $this->dashboard($report, $citizen, 404));
    $editor = $this->dashboardAccount('Foreign city editor', 'editorial_board');
    $this->joinArea($this->otherCity, $editor, ['jur-editorial']);
    $this->assertSame(['error' => 'not_found'], $this->dashboard($report, $editor, 404));
    $this->assertSame(['error' => 'not_found'], $this->dashboard($report, $this->moderatorA, 404, $this->otherCity));

    $unmatched = $this->report('Proposal belongs to a different city', $this->officeA);
    $this->propose($unmatched, $this->otherCity);
    $this->assertProposalCity($unmatched, $this->otherCity);
    $this->assertSame(['error' => 'not_found'], $this->dashboard($unmatched, $this->moderatorA, 404));
    $this->assertSame(['error' => 'not_found'], $this->dashboard($unmatched, $this->moderatorA, 404, $this->otherCity));

    $this->assertDecisionState('reject', 'rejected');
    $this->assertNotNull($this->dashboard($report, $this->moderatorB)['line']);
    $this->container->get('current_user')->setAccount($this->operator);
    $report->setUnpublished()->save();
    $stored = Node::load($report->id());
    $this->assertFalse($stored->access('view', $this->moderatorB));
    $this->assertSame(['error' => 'not_found'], $this->dashboard($stored, $this->moderatorB, 404));
  }

  /**
   * An undisclosed open proposal has the same response as no proposal.
   */
  public function testLineOnlyReaderCannotDetectOpenProposal(): void {
    $report = $this->report('Report visible to both offices', $this->officeA);
    $withoutProposal = $this->dashboard($report, $this->moderatorB);
    $this->assertSame(self::EMPTY_DOCUMENT, $withoutProposal);
    $this->propose($report);
    $this->assertNotNull($this->dashboard($report, $this->moderatorA)['card']);
    $this->assertSame($withoutProposal, $this->dashboard($report, $this->moderatorB));
  }

  /**
   * Replaces the old line while another proposal is open.
   */
  public function testNewProposalDisplacesThePreviousFieldLine(): void {
    $report = $this->seedDashboardProposal();
    $this->obsoleteProposal($this->proposal);
    $this->assertSame('hinfällig', $this->dashboard($report, $this->moderatorB)['line']['end']);
    $this->proposal = $this->propose($report);
    $this->assertSame(self::EMPTY_DOCUMENT, $this->dashboard($report, $this->moderatorB));
    $this->assertSame($this->proposal, $this->dashboard($report, $this->moderatorA)['card']['proposalId']);
    $this->assertDecisionState('reject', 'rejected');
    $this->assertSame('abgelehnt', $this->dashboard($report, $this->moderatorB)['line']['end']);
  }

  /**
   * Open and ended proposals leave JSON:API and GeoReport output unchanged.
   */
  public function testReportRepresentationsDoNotContainProposalData(): void {
    $this->report = $this->report('Public report', $this->officeA);
    $individual = self::COLLECTION . '/' . $this->report->uuid();
    $georeport = '/georeport/v2/requests/' . $this->report->get('request_id')->value . '.json';
    $before = $this->reportRepresentations($individual, $georeport);
    $this->assertSame($this->report->uuid(), $before[0]['data']['id']);
    $this->assertSame('paving', $before[1][0]['service_code']);
    $this->proposal = $this->propose($this->report);
    $this->assertNotNull($this->dashboard($this->report, $this->moderatorA)['card']);
    $this->assertSame($before, $this->reportRepresentations($individual, $georeport));
    $this->assertDecisionState('reject', 'rejected');
    $this->assertNotNull($this->dashboard($this->report, $this->moderatorA)['line']);
    $this->assertSame($before, $this->reportRepresentations($individual, $georeport));
  }

  /**
   * Reads both public representations with empty response cache bins.
   *
   * @return array{array, array}
   *   JSON:API and GeoReport documents.
   */
  private function reportRepresentations(string $individual, string $georeport): array {
    foreach (['cache.dynamic_page_cache', 'cache.page'] as $bin) {
      $this->container->get($bin)->deleteAll();
    }
    [$jsonResponse, $json] = $this->get($individual);
    $this->assertSame(200, $jsonResponse->getStatusCode(), (string) $jsonResponse->getContent());
    [$geoResponse, $geo] = $this->get($georeport, ['_format' => 'json']);
    $this->assertSame(200, $geoResponse->getStatusCode(), (string) $geoResponse->getContent());
    return [$json, $geo];
  }

}
