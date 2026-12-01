<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\markaspot_agent\AgentDashboardAccess;
use Drupal\node\Entity\Node;
use Drupal\services_api_key_auth\Entity\ApiKey;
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
  public function testDirectRouteRequiresCookieAndCurrentCity(): void {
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
    $this->assertSame(self::EMPTY_DOCUMENT, $this->dashboard($unmatched, $this->moderatorA));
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
   * Rejects real Basic and API key authentication, including mixed requests.
   */
  public function testDirectRouteRejectsAlternativeAuthentication(): void {
    $report = $this->seedDashboardProposal();
    $this->assertNotNull($this->dashboard($report, $this->moderatorA)['card']);
    $password = bin2hex(random_bytes(20));
    $this->moderatorA->setPassword($password)->save();
    $key = bin2hex(random_bytes(20));
    ApiKey::create([
      'id' => 'dashboard-fixture',
      'label' => 'Dashboard fixture',
      'key' => $key,
      'user_uuid' => $this->moderatorA->uuid(),
    ])->save();
    foreach ([
      ['PHP_AUTH_USER' => $this->moderatorA->getAccountName(), 'PHP_AUTH_PW' => $password],
      ['HTTP_API_KEY' => $key],
    ] as $headers) {
      foreach ([NULL, $this->moderatorA] as $cookieAccount) {
        $this->assertSame(['error' => 'forbidden'], $this->dashboard($report, $cookieAccount, 403, headers: $headers));
      }
    }
  }

  /**
   * Keeps foreign proposals absent and city-move ends hidden after a return.
   */
  public function testCityMovesDoNotRevealForeignProposalsOrReviveLines(): void {
    $report = $this->seedDashboardProposal();
    $reader = $this->dashboardAccount('New city staff reader', 'moderator');
    $this->joinArea($this->otherCity, $reader, ['jur-moderator']);
    $oldProposal = $this->proposal;
    $this->container->get('current_user')->setAccount($this->operator);
    $report->set('field_jurisdiction', $this->otherCity->id())->set('field_organisation', NULL)->save();
    $report = Node::load($report->id());
    $this->assertSame('different_city', $this->proposalRow()['end_cause']);
    $this->assertSame(1, (int) $this->proposalRow()['field_line_hidden']);
    $this->assertSame(['error' => 'not_found'], $this->dashboard($report, $this->moderatorA, 404));
    $this->assertTrue($report->access('view', $reader));
    $this->assertFalse(AgentDashboardAccess::canEditCategory($report, $reader));
    $withoutProposal = $this->report('New city report without a proposal', root: $this->otherCity);
    $empty = $this->dashboard($withoutProposal, $reader, city: $this->otherCity);
    $this->assertSame(self::EMPTY_DOCUMENT, $empty);
    $this->assertSame($empty, $this->dashboard($report, $reader, city: $this->otherCity));

    $this->proposal = $this->propose($report, $this->otherCity);
    $this->assertSame(1, (int) $this->proposalRow()['open_slot']);
    $this->assertSame($empty, $this->dashboard($report, $reader, city: $this->otherCity));
    $this->container->get('current_user')->setAccount($this->operator);
    $report->set('field_jurisdiction', $this->city->id())->set('field_organisation', $this->officeA->id())->save();
    $report = Node::load($report->id());
    $this->assertSame('different_city', $this->proposalRow()['end_cause']);
    $this->assertSame(['error' => 'not_found'], $this->dashboard($report, $reader, 404, $this->otherCity));
    $this->assertSame(self::EMPTY_DOCUMENT, $this->dashboard($report, $this->moderatorA));
    $this->proposal = $oldProposal;
    $this->assertSame(1, (int) $this->proposalRow()['field_line_hidden']);
    $this->assertNull($this->proposalRow()['field_line_revision']);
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
    $this->assertDecisionState('reject', 'rejected');
    $this->assertSame('abgelehnt', $this->dashboard($report, $this->moderatorB)['line']['end']);
    $this->assertSame((int) $this->moderatorA->id(), (int) $this->proposalRow()['end_actor_id']);
    $this->withFixtureRequest($this->officeA->set('field_service_categories', [$this->target->id(), $this->third->id()])->save(...));
    $next = $this->propose($report, target: $this->third);
    $this->assertNull($this->proposalRow()['end_actor_id']);
    $this->assertSame((int) $this->moderatorA->id(), (int) $this->decisionEvents()[0]['actor_id']);
    $this->proposal = $next;
    $this->assertSame(self::EMPTY_DOCUMENT, $this->dashboard($report, $this->moderatorB));
    $this->assertSame($this->proposal, $this->dashboard($report, $this->moderatorA)['card']['proposalId']);
    $this->assertDecisionState('reject', 'rejected');
    $this->assertSame('abgelehnt', $this->dashboard($report, $this->moderatorB)['line']['end']);
  }

  /**
   * Serializes a missing source category on both the card and the line.
   */
  public function testProposalWithNullSourceCategory(): void {
    $report = $this->report('Uncategorized report', $this->officeA);
    $report->set('field_category', NULL)->save();
    $this->report = Node::load($report->id());
    $this->proposal = $this->propose($this->report);
    $card = $this->dashboard($this->report, $this->moderatorA)['card'];
    $this->assertSame($this->proposal, $card['proposalId']);
    $this->assertArrayHasKey('source', $card);
    $this->assertNull($card['source']);
    $this->assertDecisionState('reject', 'rejected');
    $line = $this->dashboard($this->report, $this->moderatorA)['line'];
    $this->assertSame('abgelehnt', $line['end']);
    $this->assertArrayHasKey('source', $line);
    $this->assertNull($line['source']);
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
