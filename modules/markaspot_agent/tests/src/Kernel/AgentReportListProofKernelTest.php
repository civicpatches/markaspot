<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Database\Database;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\ProposalValidityInterface;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\services_api_key_auth\Entity\ApiKey;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Proves server-side narrowing on the shipped report collection.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentReportListProofKernelTest extends AgentReportListTestBase {

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->getDefinition(ProposalValidityInterface::class)
      ->setClass(AgentReportListValidityFixture::class)
      ->setArguments([]);
  }

  /**
   * Proves Core's UUID filter before following the private filter's pager.
   */
  public function testUuidFilterAndPrivatePaging(): void {
    $withoutProposal = $this->report('Match', $this->officeA);
    $excludedByFilter = $this->report('Other category', $this->officeA, category: $this->third);
    $this->propose($excludedByFilter);
    $reports = [];
    for ($i = 0; $i < 120; $i++) {
      $report = $this->report('Match', $this->officeA);
      $this->propose($report);
      $reports[] = $report;
    }
    $this->assertTrue($this->container->get('markaspot_request_index.reader')->isUsable());
    $resource = $this->container->get('jsonapi.resource_type.repository')->get('node', 'service_request');
    $this->assertFalse($resource->isFieldEnabled('nid'));

    $page = ['page' => ['limit' => 50], 'sort' => 'created'];
    $uuids = array_map(static fn(Node $node): string => $node->uuid(), $reports);
    $uuidFilter = static fn(array $ids): array => [
      'filter' => ['proof-ids' => ['condition' => ['path' => 'id', 'operator' => 'IN', 'value' => $ids]]],
    ];
    $firstUuid = $this->get(self::COLLECTION, $uuidFilter(array_slice($uuids, 0, 51)) + $page, $this->moderatorA);
    $this->assertPage($firstUuid, array_slice($reports, 0, 50), 51);
    $this->assertPage($this->get($firstUuid[1]['links']['next']['href'], actor: $this->moderatorA), [$reports[50]], 51);
    $this->assertGreaterThan(8192, strlen(http_build_query($uuidFilter($uuids))));

    $filter = ['field_category.meta.drupal_internal__target_id' => (string) $this->source->id()];
    $active = ['filter' => $filter] + $page;
    $ordinary = $this->get(self::COLLECTION, $active, $this->moderatorA);
    $this->assertPage($ordinary, [$withoutProposal, ...array_slice($reports, 0, 49)], 121);
    $query = $this->narrowing() + $active;
    $this->assertLessThan(160, strlen(http_build_query($query)));

    Database::startLog('agent_candidate');
    $result = $this->get(self::COLLECTION, $query, $this->moderatorA);
    $candidateQueries = array_filter(Database::getLog('agent_candidate'), static fn(array $entry): bool =>
      str_contains($entry['query'], 'markaspot_request_index') && str_contains($entry['query'], 'ORDER BY'));
    $this->assertNotEmpty($candidateQueries, 'The broader request-index candidate pass must run.');
    foreach ([0, 50, 100] as $offset) {
      $this->assertPage($result, array_slice($reports, $offset, 50), 120);
      foreach (['self', 'first', 'prev', 'next', 'last'] as $relation) {
        if (!isset($result[1]['links'][$relation])) {
          continue;
        }
        $href = $result[1]['links'][$relation]['href'];
        parse_str((string) parse_url($href, PHP_URL_QUERY), $linkQuery);
        $this->assertSame($query['agent-open'], $linkQuery['agent-open']);
        $this->assertSame($filter, $linkQuery['filter']);
        $this->assertSame('created', $linkQuery['sort']);
        $this->assertLessThan(250, strlen($href));
      }
      if ($offset < 100) {
        $result = $this->get($result[1]['links']['next']['href'], actor: $this->moderatorA);
      }
    }
    $this->assertArrayNotHasKey('next', $result[1]['links']);
    $this->assertSame(end($uuids), $result[1]['data'][19]['id']);
  }

  /**
   * Tests shipped-role access and independent root and validity predicates.
   */
  public function testOfficeAndRootScope(): void {
    $a = $this->report('A', $this->officeA);
    $b = $this->report('B', $this->officeB);
    $stale = $this->report('Stale', $this->officeA);
    $wrongProposal = $this->report('Proposal recorded in the other city', $this->officeA);
    $wrongReport = $this->report('Report now in the other city', root: $this->otherCity);
    $other = $this->report('Second city', root: $this->otherCity);
    foreach ([$a, $b, $stale, $wrongReport] as $report) {
      $this->propose($report);
    }
    $this->propose($wrongProposal, $this->otherCity);
    $this->propose($other, $this->otherCity);
    $this->assertSame((int) $this->otherCity->id(), (int) $wrongReport->get('field_jurisdiction')->target_id);
    $this->container->get(ProposalValidityInterface::class)->staleReport = (int) $stale->id();

    $this->assertTrue($a->access('update', $this->moderatorA));
    $this->assertFalse($b->access('update', $this->moderatorA));
    $this->assertTrue($b->access('update', $this->moderatorB));
    $this->assertFalse($a->access('update', $this->moderatorB));
    $this->assertTrue($a->access('update', $this->contractor));
    $this->assertFalse($a->get('field_category')->access('edit', $this->contractor));

    $sort = ['sort' => 'created'];
    $ordinary = [$a, $b, $stale, $wrongProposal, $wrongReport, $other];
    $this->assertPage($this->get(self::COLLECTION, $sort, $this->operator), $ordinary, 6);
    $this->assertPage($this->get(self::COLLECTION, $sort, $this->contractor), [$a, $stale, $wrongProposal], 3);
    $this->assertPage($this->get(self::COLLECTION, $this->narrowing() + $sort, $this->operator), [$a, $b], 2);
    $this->assertPage($this->get(self::COLLECTION, $this->narrowing($this->otherCity) + $sort, $this->operator), [], 0);
    $this->assertPage($this->get(self::COLLECTION, $this->narrowing() + $sort, $this->moderatorA), [$a], 1);
    $this->assertPage($this->get(self::COLLECTION, $this->narrowing() + $sort, $this->moderatorB), [$b], 1);
    $this->assertPage($this->get(self::COLLECTION, $this->narrowing() + $sort, $this->contractor), [], 0);
    $this->assertPage($this->get(self::COLLECTION, $this->narrowing($this->otherCity) + $sort, $this->moderatorA), [], 0);
  }

  /**
   * A deleted city cannot match either the report or the proposal root.
   */
  public function testDanglingJurisdictionReturnsEmptyPage(): void {
    $report = $this->report('Dangling jurisdiction');
    $root = (int) $this->otherCity->id();
    $query = $this->narrowing($this->otherCity);
    $this->propose($report, $this->otherCity);
    $this->otherCity->delete();
    // Simulate a legacy dangling reference. Group prevents creating one by
    // deleting a city that still has reports.
    $this->database->update('node__field_jurisdiction')
      ->fields(['field_jurisdiction_target_id' => $root])
      ->condition('entity_id', $report->id())
      ->execute();
    $reports = $this->container->get('entity_type.manager')->getStorage('node');
    $reports->resetCache([$report->id()]);
    $reloaded = $reports->load($report->id());
    $this->assertSame($root, (int) $reloaded->get('field_jurisdiction')->target_id);
    $this->assertNull($reloaded->get('field_jurisdiction')->entity);
    $this->assertPage($this->get(self::COLLECTION, actor: $this->operator), [$report], 1);
    $this->assertPage($this->get(self::COLLECTION, $query, $this->operator), [], 0);
  }

  /**
   * A secondary paged OR query keeps its own rows and total.
   */
  public function testSecondaryPagedOrQueryKeepsItsResults(): void {
    $first = $this->report('First', $this->officeA);
    $second = $this->report('Second', $this->officeA);
    $proposal = $this->report('Proposal', $this->officeA);
    $this->propose($proposal);

    $expectedIds = [$first->id(), $second->id()];
    $results = [];
    $this->container->get('event_dispatcher')->addListener(KernelEvents::RESPONSE, function () use ($expectedIds, &$results): void {
      // Isolate the fixture query's conditions from node grant rewrites.
      $query = $this->container->get('entity_type.manager')->getStorage('node')->getQuery('OR')
        ->accessCheck(FALSE)
        ->condition('nid', $expectedIds[0])
        ->condition('nid', $expectedIds[1])
        ->sort('nid')
        ->pager(10, 1)
        ->addMetaData('pager_size', 10);
      $ids = array_values($query->execute());
      $total = $this->container->get('pager.manager')->getPager(1)->getTotalItems();
      $results[] = [$ids, $total];
    });
    $ordinary = $this->get(self::COLLECTION, ['sort' => 'created'], $this->moderatorA);
    $this->assertPage($ordinary, [$first, $second, $proposal], 3);
    $this->assertPage($this->get(self::COLLECTION, $this->narrowing(), $this->moderatorA), [$proposal], 1);
    $this->assertSame([$expectedIds, 2], $results[0]);
    $this->assertSame($results[0], $results[1]);
  }

  /**
   * Keeps the ordinary private-filter guard on the direct Drupal route.
   */
  public function testPrivateFilterKeepsItsOwnScope(): void {
    FieldStorageConfig::loadByName('node', 'field_organisation')
      ->setThirdPartySetting('field_permissions', 'permission_type', 'custom')->save();
    Role::load('moderator')->grantPermission('view field_organisation')->save();
    $a = $this->report('A', $this->officeA);
    $b = $this->report('B', $this->officeB);
    $this->propose($a);
    $this->propose($b);
    foreach ([[$this->officeA, [$a]], [$this->officeB, []]] as [$office, $rows]) {
      $query = [
        'filter' => ['field_organisation.meta.drupal_internal__target_id' => (string) $office->id()],
      ];
      $this->assertPage($this->get(self::COLLECTION, $query, $this->moderatorA), $rows, count($rows));
      $this->assertPage($this->get(self::COLLECTION, $this->narrowing() + $query, $this->moderatorA), $rows, count($rows));
    }
    $forbidden = $query + ['sort' => 'organisation_order'];
    foreach ([$forbidden, $this->narrowing() + $forbidden] as $params) {
      [$response] = $this->get(self::COLLECTION, $params, $this->moderatorA);
      $this->assertSame(403, $response->getStatusCode());
    }
  }

  /**
   * Anonymous, API-key and Basic calls retain ordinary rows and denials.
   */
  public function testNonCookieRequestsIgnoreTheParameter(): void {
    $this->field('node', 'service_request', 'field_assigned_team', 'entity_reference', 'group');
    $report = $this->report('A', $this->officeA);
    $this->propose($report);
    $this->report('B', $this->officeB);

    $key = bin2hex(random_bytes(20));
    ApiKey::create([
      'id' => 'list-fixture',
      'label' => 'Fictional list account',
      'key' => $key,
      'user_uuid' => $this->operator->uuid(),
    ])->save();
    $password = bin2hex(random_bytes(20));
    $this->moderatorA->setPassword($password)->save();

    $credentials = [
      [NULL, [], 0],
      [NULL, ['HTTP_API_KEY' => $key], 1],
      [$this->operator, ['HTTP_API_KEY' => $key], 1],
      [NULL, [
        'PHP_AUTH_USER' => $this->moderatorA->getAccountName(),
        'PHP_AUTH_PW' => $password,
      ], (int) $this->moderatorA->id()],
    ];
    $queries = [
      200 => ['sort' => 'created'],
      403 => ['filter' => ['field_assigned_team.meta.drupal_internal__target_id' => '1']],
    ];
    foreach ($credentials as [$cookie, $headers, $uid]) {
      foreach ($queries as $status => $ordinary) {
        [$unfilteredResponse, $unfiltered] = $this->get(self::COLLECTION, $ordinary, $cookie, $headers);
        $this->assertSame($uid, (int) $this->container->get('current_user')->id());
        [$filteredResponse, $filtered] = $this->get(self::COLLECTION, $this->narrowing() + $ordinary, $cookie, $headers);
        $this->assertSame($uid === 0 && $status === 403 ? 401 : $status, $unfilteredResponse->getStatusCode());
        $this->assertSame($unfilteredResponse->getStatusCode(), $filteredResponse->getStatusCode());
        $this->assertSame($unfiltered['data'] ?? NULL, $filtered['data'] ?? NULL);
        $this->assertSame($unfiltered['meta'] ?? NULL, $filtered['meta'] ?? NULL);
        $this->assertSame(array_column($unfiltered['errors'] ?? [], 'detail'), array_column($filtered['errors'] ?? [], 'detail'));
      }
    }
  }

  /**
   * Opening a proposal leaves each report representation unchanged.
   */
  public function testReportOutputsAreUnchanged(): void {
    $report = $this->report('A', $this->officeA);
    $individual = self::COLLECTION . '/' . $report->uuid();
    $georeport = '/georeport/v2/requests/' . $report->get('request_id')->value . '.json';
    $paths = [$individual, self::COLLECTION, $georeport];
    $before = [];
    foreach ($paths as $path) {
      [$response, $document] = $this->get($path, $path === $georeport ? ['_format' => 'json'] : []);
      $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
      $before[$path] = $document;
    }
    $this->assertSame('paving', $before[$georeport][0]['service_code']);

    $this->propose($report);
    foreach (['cache.dynamic_page_cache', 'cache.page'] as $bin) {
      $this->container->get($bin)->deleteAll();
    }
    foreach ($paths as $path) {
      [$response, $document] = $this->get($path, $path === $georeport ? ['_format' => 'json'] : []);
      $this->assertSame(200, $response->getStatusCode());
      $this->assertSame($before[$path], $document);
    }

    [, $ordinaryIndividual] = $this->get($individual, actor: $this->moderatorA);
    [, $withParameter] = $this->get($individual, $this->narrowing($this->otherCity), $this->moderatorA);
    $this->assertSame($ordinaryIndividual['data'], $withParameter['data']);
    [, $ordinary] = $this->get(self::COLLECTION, actor: $this->moderatorA);
    [, $narrowed] = $this->get(self::COLLECTION, $this->narrowing(), $this->moderatorA);
    $this->assertSame($ordinary['data'], $narrowed['data']);
  }

}

/**
 * Stands in for full proposal validity in the collection proof.
 */
final class AgentReportListValidityFixture implements ProposalValidityInterface {

  /**
   * A report whose proposal target is stale.
   */
  public ?int $staleReport = NULL;

  /**
   * {@inheritdoc}
   */
  public function invalidCause(NodeInterface $report, int $city, array $proposal, ?Cause $visibility, bool $undo = FALSE): ?Cause {
    return (int) $report->id() === $this->staleReport ? Cause::TargetUnavailable : $visibility;
  }

}
