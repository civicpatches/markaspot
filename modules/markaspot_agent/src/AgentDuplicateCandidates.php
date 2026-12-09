<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\markaspot_agent\Cache\UncachedReads;
use Drupal\markaspot_ai\Service\DuplicateDetectionService;
use Drupal\node\NodeInterface;

/**
 * Selects pre-authorized, same-city open neighbor reports for duplicate checks.
 *
 * @phpstan-type Candidate array{handle: string, nid: int, uuid: string, number: ?string, body: string, category: ?string, address: ?string, created: int, distance_meters: ?int, similarity: ?float}
 */
final class AgentDuplicateCandidates {

  public const MAX_CANDIDATES = 5;
  public const GEO_RADIUS_METERS = 150;
  public const TIME_WINDOW_DAYS = 14;
  private const GEO_QUERY_LIMIT = 30;
  private const EARTH_RADIUS_METERS = 6_371_000.0;

  /**
   * Constructs the duplicate candidate selector.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly AgentReportVisibility $visibility,
    private readonly ProposalStore $proposals,
    private readonly ?DuplicateDetectionService $duplicateDetection = NULL,
  ) {}

  /**
   * Checks whether at least one authorized duplicate candidate exists.
   */
  public function hasCandidates(NodeInterface $report, int $city): bool {
    return UncachedReads::run(fn (): array => $this->readCandidates($report, $city, 1)) !== [];
  }

  /**
   * Returns up to 5 authorized neighbor reports keyed by run-local handles.
   *
   * @return array<string, Candidate>
   *   Candidates keyed by candidate_1..candidate_5 in deterministic order.
   */
  public function candidates(NodeInterface $report, int $city): array {
    return UncachedReads::run(fn (): array => $this->readCandidates($report, $city));
  }

  /**
   * Validates that a target report can still be proposed or confirmed.
   *
   * @return array{report: \Drupal\node\NodeInterface, distance_meters: ?int}|null
   *   The accessible open target report in the same city, or NULL if invalid.
   */
  public function eligibleTarget(NodeInterface $report, int $city, int $targetNid, ?int $ignoreRejection = NULL): ?array {
    $reportId = (int) $report->id();
    if ($targetNid <= 0 || $targetNid === $reportId) {
      return NULL;
    }
    if ($this->reviewedMatchTargets($reportId, [$targetNid]) !== []) {
      return NULL;
    }
    if ($this->proposals->isTargetBlocked($reportId, $targetNid, ProposalStore::DUPLICATE_CAPABILITY, ignoreRejection: $ignoreRejection)) {
      return NULL;
    }
    $decision = $this->visibility->assessProposals([$targetNid], $city)[$targetNid] ?? NULL;
    $targetReport = $decision['report'] ?? NULL;
    if ($targetReport === NULL || $decision['reason'] !== NULL || !$this->visibility->canViewBody($targetReport)) {
      return NULL;
    }
    return [
      'report' => $targetReport,
      'distance_meters' => self::distanceBetween($report, $targetReport),
    ];
  }

  /**
   * Builds the deterministic candidate list under fresh uncached reads.
   *
   * @param \Drupal\node\NodeInterface $report
   *   The source report.
   * @param int $city
   *   The root jurisdiction ID.
   * @param int $limit
   *   Maximum authorized candidates to return.
   *
   * @return array<string, Candidate>
   *   Authorized candidates keyed by candidate_1..candidate_N.
   */
  private function readCandidates(NodeInterface $report, int $city, int $limit = self::MAX_CANDIDATES): array {
    $reportId = (int) $report->id();
    if ($reportId <= 0 || $limit <= 0) {
      return [];
    }

    $raw = [];
    if ($this->duplicateDetection !== NULL && $this->hasContentEmbedding($reportId)) {
      foreach ($this->duplicateDetection->findDuplicates($report, [
        'jurisdiction_id' => $city,
        'limit' => 10,
      ]) as $match) {
        $nid = (int) ($match['nid'] ?? 0);
        if ($nid <= 0 || $nid === $reportId) {
          continue;
        }
        $raw[$nid] = [
          'distance' => isset($match['distance_meters']) ? (int) round((float) $match['distance_meters']) : NULL,
          'similarity' => isset($match['similarity']) ? (float) $match['similarity'] : NULL,
        ];
      }
    }

    foreach ($this->geoFallback($report, $city) as $nid => $distance) {
      if (!isset($raw[$nid])) {
        $raw[$nid] = [
          'distance' => $distance,
          'similarity' => NULL,
        ];
      }
    }

    if ($raw === []) {
      return [];
    }

    $reviewed = $this->reviewedMatchTargets($reportId, array_keys($raw));
    $candidateIds = [];
    foreach (array_keys($raw) as $nid) {
      if (isset($reviewed[$nid])) {
        continue;
      }
      if ($this->proposals->isTargetBlocked($reportId, $nid, ProposalStore::DUPLICATE_CAPABILITY)) {
        continue;
      }
      $candidateIds[] = $nid;
    }
    if ($candidateIds === []) {
      return [];
    }

    $assessed = $this->visibility->assessProposals($candidateIds, $city);
    $eligible = [];
    foreach ($candidateIds as $nid) {
      $decision = $assessed[$nid] ?? NULL;
      $node = $decision['report'] ?? NULL;
      if ($node === NULL || $decision['reason'] !== NULL) {
        continue;
      }
      if (!$this->visibility->canViewBody($node)) {
        continue;
      }
      $body = AgentReportVisibility::bodyText($node);
      if (trim($body) === '') {
        continue;
      }
      if ($limit === 1) {
        return [
          'candidate_1' => [
            'handle' => 'candidate_1',
            'nid' => $nid,
            'uuid' => $node->uuid(),
            'number' => NULL,
            'body' => $body,
            'category' => NULL,
            'address' => NULL,
            'created' => (int) $node->getCreatedTime(),
            'distance_meters' => $raw[$nid]['distance'] ?? self::distanceBetween($report, $node),
            'similarity' => $raw[$nid]['similarity'],
          ],
        ];
      }
      $term = $node->hasField('field_category') ? $node->get('field_category')->entity : NULL;
      $eligible[] = [
        'nid' => $nid,
        'uuid' => $node->uuid(),
        'number' => $node->hasField('request_id') ? ($node->get('request_id')->value ?: NULL) : NULL,
        'body' => $body,
        'category' => $term !== NULL ? (string) $term->label() : NULL,
        'address' => $this->visibility->publicAddress($node),
        'created' => (int) $node->getCreatedTime(),
        'distance_meters' => $raw[$nid]['distance'] ?? self::distanceBetween($report, $node),
        'similarity' => $raw[$nid]['similarity'],
      ];
    }

    usort($eligible, static function (array $a, array $b): int {
      $simA = $a['similarity'] ?? -1.0;
      $simB = $b['similarity'] ?? -1.0;
      if ($simA !== $simB) {
        return $simB <=> $simA;
      }
      $distA = $a['distance_meters'] ?? PHP_INT_MAX;
      $distB = $b['distance_meters'] ?? PHP_INT_MAX;
      if ($distA !== $distB) {
        return $distA <=> $distB;
      }
      return $a['nid'] <=> $b['nid'];
    });

    $handles = [];
    foreach (array_slice($eligible, 0, $limit) as $index => $item) {
      $handle = 'candidate_' . ($index + 1);
      $handles[$handle] = ['handle' => $handle] + $item;
    }
    return $handles;
  }

  /**
   * Checks whether a content embedding exists to avoid warning log noise.
   */
  private function hasContentEmbedding(int $reportId): bool {
    if (!$this->database->schema()->tableExists('markaspot_ai_embeddings')) {
      return FALSE;
    }
    return $this->database->select('markaspot_ai_embeddings', 'e')
      ->fields('e', ['entity_id'])
      ->condition('e.entity_type', 'node')
      ->condition('e.entity_id', $reportId)
      ->condition('e.embedding_type', 'content')
      ->range(0, 1)
      ->execute()
      ->fetchField() !== FALSE;
  }

  /**
   * Finds nearby recent published open service requests in the same city.
   *
   * @return array<int, int>
   *   Rounded distance in meters keyed by candidate node ID.
   */
  private function geoFallback(NodeInterface $report, int $city): array {
    $coords = self::coordinates($report);
    if ($coords === NULL || !$this->database->schema()->tableExists('node__field_geolocation')) {
      return [];
    }
    [$lat, $lng] = $coords;
    $bbox = self::boundingBox($lat, $lng, self::GEO_RADIUS_METERS);
    $reportCreated = (int) $report->getCreatedTime();
    $cutoff = max(0, $reportCreated - (self::TIME_WINDOW_DAYS * 86400));

    $query = $this->database->select('node_field_data', 'n');
    $query->innerJoin('node__field_geolocation', 'g', 'g.entity_id = n.nid AND g.deleted = 0 AND g.delta = 0');
    $areas = $this->visibility->cityAreaIds($city);
    if ($areas !== [] && $this->database->schema()->tableExists('node__field_jurisdiction')) {
      $query->innerJoin('node__field_jurisdiction', 'j', 'j.entity_id = n.nid AND j.deleted = 0');
      $query->condition('j.field_jurisdiction_target_id', $areas, 'IN');
    }
    $closedTids = $this->visibility->closedStatusIds();
    if ($closedTids !== [] && $this->database->schema()->tableExists('node__field_status')) {
      $query->leftJoin('node__field_status', 's', 's.entity_id = n.nid AND s.deleted = 0 AND s.delta = 0');
      $query->condition($query->orConditionGroup()
        ->isNull('s.field_status_target_id')
        ->condition('s.field_status_target_id', $closedTids, 'NOT IN'));
    }
    $rows = $query->distinct()
      ->fields('n', ['nid', 'created'])
      ->fields('g', ['field_geolocation_lat', 'field_geolocation_lng'])
      ->condition('n.type', 'service_request')
      ->condition('n.status', 1)
      ->condition('n.default_langcode', 1)
      ->condition('n.nid', (int) $report->id(), '<>')
      ->condition('n.created', $cutoff, '>=')
      ->condition('g.field_geolocation_lat', $bbox['minLat'], '>=')
      ->condition('g.field_geolocation_lat', $bbox['maxLat'], '<=')
      ->condition('g.field_geolocation_lng', $bbox['minLon'], '>=')
      ->condition('g.field_geolocation_lng', $bbox['maxLon'], '<=')
      ->orderBy('n.created', 'DESC')
      ->orderBy('n.nid', 'DESC')
      ->range(0, self::GEO_QUERY_LIMIT)
      ->execute()
      ->fetchAll(FetchAs::Associative);

    $nearby = [];
    foreach ($rows as $row) {
      $distance = (int) round(self::haversine($lat, $lng, (float) $row['field_geolocation_lat'], (float) $row['field_geolocation_lng']));
      if ($distance <= self::GEO_RADIUS_METERS) {
        $nearby[(int) $row['nid']] = $distance;
      }
    }
    return $nearby;
  }

  /**
   * Returns candidate IDs already confirmed or rejected in AI match storage.
   *
   * @param int $reportId
   *   The source report node ID.
   * @param list<int> $candidateIds
   *   Candidate node IDs to check.
   *
   * @return array<int, true>
   *   Already-reviewed target node IDs.
   */
  private function reviewedMatchTargets(int $reportId, array $candidateIds): array {
    if ($candidateIds === [] || !$this->database->schema()->tableExists('markaspot_ai_duplicate_matches')) {
      return [];
    }
    $query = $this->database->select('markaspot_ai_duplicate_matches', 'm')
      ->fields('m', ['source_nid', 'match_nid'])
      ->condition('m.status', ['confirmed', 'rejected'], 'IN');
    $pair = $query->orConditionGroup()
      ->condition($query->andConditionGroup()
        ->condition('m.source_nid', $reportId)
        ->condition('m.match_nid', $candidateIds, 'IN'))
      ->condition($query->andConditionGroup()
        ->condition('m.match_nid', $reportId)
        ->condition('m.source_nid', $candidateIds, 'IN'));
    $query->condition($pair);

    $reviewed = [];
    foreach ($query->execute() as $row) {
      $other = (int) $row->source_nid === $reportId ? (int) $row->match_nid : (int) $row->source_nid;
      $reviewed[$other] = TRUE;
    }
    return $reviewed;
  }

  /**
   * Computes rounded integer distance in meters between two reports.
   */
  public static function distanceBetween(NodeInterface $a, NodeInterface $b): ?int {
    $coordsA = self::coordinates($a);
    $coordsB = self::coordinates($b);
    if ($coordsA === NULL || $coordsB === NULL) {
      return NULL;
    }
    return (int) round(self::haversine($coordsA[0], $coordsA[1], $coordsB[0], $coordsB[1]));
  }

  /**
   * Extracts latitude and longitude from a report when available.
   *
   * @return array{float, float}|null
   *   Latitude and longitude, or NULL if absent.
   */
  private static function coordinates(NodeInterface $report): ?array {
    if (!$report->hasField('field_geolocation') || $report->get('field_geolocation')->isEmpty()) {
      return NULL;
    }
    $item = $report->get('field_geolocation')->first();
    if ($item === NULL) {
      return NULL;
    }
    $lat = $item->get('lat')->getValue();
    $lng = $item->get('lng')->getValue();
    if (!is_numeric($lat) || !is_numeric($lng)) {
      return NULL;
    }
    return [(float) $lat, (float) $lng];
  }

  /**
   * Calculates a geographic bounding box around a coordinate.
   *
   * @return array{minLat: float, maxLat: float, minLon: float, maxLon: float}
   *   Degree bounds.
   */
  private static function boundingBox(float $lat, float $lng, float $radiusMeters): array {
    $angular = $radiusMeters / self::EARTH_RADIUS_METERS;
    $latRad = deg2rad($lat);
    $lngRad = deg2rad($lng);
    $cosLat = max(0.0001, abs(cos($latRad)));
    $deltaLng = asin(min(1.0, sin($angular) / $cosLat));
    return [
      'minLat' => rad2deg($latRad - $angular),
      'maxLat' => rad2deg($latRad + $angular),
      'minLon' => rad2deg($lngRad - $deltaLng),
      'maxLon' => rad2deg($lngRad + $deltaLng),
    ];
  }

  /**
   * Calculates Haversine distance in meters.
   */
  private static function haversine(float $lat1, float $lon1, float $lat2, float $lon2): float {
    $lat1Rad = deg2rad($lat1);
    $lat2Rad = deg2rad($lat2);
    $deltaLat = deg2rad($lat2 - $lat1);
    $deltaLon = deg2rad($lon2 - $lon1);
    $a = sin($deltaLat / 2) ** 2 + cos($lat1Rad) * cos($lat2Rad) * sin($deltaLon / 2) ** 2;
    return self::EARTH_RADIUS_METERS * 2 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));
  }

}
