<?php

declare(strict_types=1);

namespace Drupal\markaspot_open311\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Drupal\Core\Session\AccountInterface;
use Drupal\markaspot_open311\Exception\GeoreportException;
use Drupal\markaspot_open311\Query\ReportReadScope;

/**
 * Builds the compact list of public reports for a map.
 *
 * Visibility comes from the entity query of the request list. The values are
 * then read from the field tables, so no report entity is loaded.
 */
final class ReportPointsBuilder {

  /**
   * The most points one response may contain.
   */
  public const MAX_POINTS = 10000;

  /**
   * Number of reports whose values are read with one query.
   */
  private const CHUNK_SIZE = 1000;

  /**
   * The texts a search covers, whatever the key account may see.
   */
  private const SEARCH_FIELDS = [
    'title',
    'body',
    'request_id',
    'address_line1',
    'postal_code',
  ];

  public function __construct(
    private readonly GeoreportProcessorService $processor,
    private readonly ReportReadScope $readScope,
    private readonly AccountInterface $currentUser,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityFieldManagerInterface $entityFieldManager,
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly SearchApiQueryService $searchService,
    private readonly int $maxPoints = self::MAX_POINTS,
  ) {}

  /**
   * Builds the points of a jurisdiction.
   *
   * @param string $jurisdictionId
   *   The claimed jurisdiction, as an ID or slug.
   * @param string $langcode
   *   The language for category and status names.
   * @param string $search
   *   The normalized search input; empty for all reports.
   *
   * @return array{total: int, complete: bool, categories: object, statuses: object, points: list<array{string, float, float, int|null, int|null, int}>}
   *   The response data.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
   *   When the request list would refuse the jurisdiction as well, or when the
   *   search is not available.
   */
  public function build(string $jurisdictionId, string $langcode, #[\SensitiveParameter] string $search = ''): array {
    $query = $this->createQuery([
      'jurisdiction_id' => $jurisdictionId,
      'langcode' => $langcode,
    ]);
    $unlimited = clone $query;

    $nids = array_values($query->range(0, $this->maxPoints + 1)->execute());
    if (count($nids) > $this->maxPoints) {
      return $this->response((int) $unlimited->count()->execute(), FALSE, [], $langcode);
    }
    if ($search !== '') {
      $nids = $this->search($nids, $unlimited, $search);
    }

    $points = $this->loadPoints($nids);
    return $this->response(count($points), TRUE, $points, $langcode);
  }

  /**
   * Narrows the public reports to those that match a search.
   *
   * @param int[]|string[] $nids
   *   Node IDs of all public reports in response order.
   * @param \Drupal\Core\Entity\Query\QueryInterface $query
   *   The query that found them.
   * @param string $search
   *   The normalized search input.
   *
   * @return int[]|string[]
   *   Node IDs of the matching reports in response order.
   */
  private function search(array $nids, QueryInterface $query, #[\SensitiveParameter] string $search): array {
    // The search would take an empty restriction for none.
    if ($nids === []) {
      return [];
    }

    $requestId = $this->searchService->getExactRequestIdCandidate($search);
    if ($requestId !== NULL && $this->searchService->countVisibleRequestId($query, $requestId) > 0) {
      return array_values($query->condition('request_id', $requestId)->execute());
    }
    if (!SearchApiQueryService::isSearchableQuery($search)) {
      return [];
    }

    $hits = [];
    $available = $this->searchService->isAvailable();
    if ($available) {
      $hits = $this->searchService->search($search, $this->currentUser, [
        'jurisdiction_nids' => $nids,
        'fulltext_fields' => self::SEARCH_FIELDS,
        'published_only' => TRUE,
        'require_words' => TRUE,
        // The node IDs are the limit. Each translation counts as a hit.
        'limit' => PHP_INT_MAX,
      ]);
    }
    if (!$available || $this->searchService->didLastSearchFail()) {
      throw new GeoreportException('The search is not available.', 503);
    }

    return array_values(array_intersect($nids, $hits));
  }

  /**
   * Creates the request list query, narrowed to public reports on the map.
   */
  private function createQuery(array $parameters): QueryInterface {
    $query = $this->processor->createNodeQuery($parameters, $this->currentUser, $this->readScope->currentRequestUsesApiKey());

    $jurisdictionId = $this->processor->resolveJurisdictionId($parameters);
    $this->readScope->applyInvalidJurisdictionClaimScope($query, $parameters, $jurisdictionId);
    if ($this->readScope->anonymousJurisdictionClaimIsUnreadable($parameters, $jurisdictionId)) {
      $query->condition('nid', [0], 'IN');
    }
    else {
      $this->readScope->applyApiKeyJurisdictionReadScope($query, $parameters, $jurisdictionId);
    }
    $this->readScope->applyAnonymousWorkspaceReadScope($query);

    $bundle = $this->configFactory->get('markaspot_open311.settings')->get('bundle') ?? 'service_request';
    $query->condition('changed', $this->time->getRequestTime(), '<')
      ->condition('type', $bundle)
      // The base query leaves drafts in for uid 1 and privileged accounts.
      ->condition('status', 1)
      // loadPoints() reads the default translation, so that one must match.
      ->condition('default_langcode', 1)
      ->exists('field_geolocation.lat');

    $this->processor->applyRequestListSort($query, ['field' => 'created', 'direction' => 'DESC']);
    return $query;
  }

  /**
   * Reads the point values of reports from the field tables.
   *
   * @param int[]|string[] $nids
   *   Node IDs in response order.
   *
   * @return list<array{string, float, float, int|null, int|null, int}>
   *   Request ID, latitude, longitude, category, status and creation time.
   */
  private function loadPoints(array $nids): array {
    $points = [];
    foreach (array_chunk($nids, self::CHUNK_SIZE) as $chunk) {
      $rows = $this->loadRows($chunk);
      foreach ($chunk as $nid) {
        $row = $rows[$nid] ?? NULL;
        if ($row === NULL) {
          continue;
        }
        $points[] = [
          (string) $row->request_id,
          (float) $row->lat,
          (float) $row->lng,
          $row->category === NULL ? NULL : (int) $row->category,
          $row->status === NULL ? NULL : (int) $row->status,
          (int) $row->created,
        ];
      }
    }

    return $points;
  }

  /**
   * Reads the raw values of the given reports in their default translation.
   *
   * @param int[]|string[] $nids
   *   Node IDs.
   *
   * @return array<int, object>
   *   Rows keyed by node ID.
   */
  private function loadRows(array $nids): array {
    $storage = $this->entityTypeManager->getStorage('node');
    assert($storage instanceof SqlContentEntityStorage);
    $mapping = $storage->getTableMapping();
    $definitions = $this->entityFieldManager->getFieldStorageDefinitions('node');

    $select = $this->database->select((string) $storage->getDataTable(), 'n');
    $select->fields('n', ['nid', 'created'])
      ->condition('n.nid', $nids, 'IN')
      ->condition('n.default_langcode', 1)
      // Again: a report may be withdrawn between the two queries.
      ->condition('n.status', 1);
    $select->addField('n', $mapping->getFieldColumnName($definitions['request_id'], 'value'), 'request_id');

    $fields = [
      'field_geolocation' => ['lat' => 'lat', 'lng' => 'lng'],
      'field_category' => ['target_id' => 'category'],
      'field_status' => ['target_id' => 'status'],
    ];
    foreach ($fields as $field => $columns) {
      $alias = $select->addJoin(
        $field === 'field_geolocation' ? 'INNER' : 'LEFT',
        $mapping->getFieldTableName($field),
        $field,
        '[%alias].[entity_id] = [n].[nid] AND [%alias].[langcode] = [n].[langcode] AND [%alias].[delta] = 0 AND [%alias].[deleted] = 0',
      );
      foreach ($columns as $property => $name) {
        $select->addField($alias, $mapping->getFieldColumnName($definitions[$field], $property), $name);
      }
    }

    return $select->execute()->fetchAllAssoc('nid');
  }

  /**
   * Assembles the response with the terms its points refer to.
   */
  private function response(int $total, bool $complete, array $points, string $langcode): array {
    $categories = $this->distinctIds($points, 3);
    $statuses = $this->distinctIds($points, 4);
    if ($categories !== [] || $statuses !== []) {
      $this->entityTypeManager->getStorage('taxonomy_term')
        ->loadMultiple(array_unique(array_merge($categories, $statuses)));
    }

    $categoryMap = [];
    foreach ($categories as $tid) {
      $categoryMap[$tid] = $this->processor->getCategoryPresentation($tid, $langcode);
    }
    $statusMap = [];
    foreach ($statuses as $tid) {
      $statusMap[$tid] = $this->processor->getStatusPresentation($tid, $langcode);
    }

    return [
      'total' => $total,
      'complete' => $complete,
      // Objects, because an empty array would be encoded as a JSON list.
      'categories' => (object) $categoryMap,
      'statuses' => (object) $statusMap,
      'points' => $points,
    ];
  }

  /**
   * Returns the distinct term IDs at one position of the points.
   *
   * @return int[]
   *   Term IDs.
   */
  private function distinctIds(array $points, int $position): array {
    $ids = array_filter(array_column($points, $position), 'is_int');
    return array_values(array_unique($ids));
  }

}
