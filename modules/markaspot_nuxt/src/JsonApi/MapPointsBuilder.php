<?php

declare(strict_types=1);

namespace Drupal\markaspot_nuxt\JsonApi;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Drupal\Core\Session\AccountInterface;
use Drupal\group\Entity\GroupInterface;
use Drupal\markaspot_nuxt\Service\FeatureScopeResolver;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Turns the visible reports of a collection query into plain map points.
 *
 * The caller owns the visibility: build() reads values for the node IDs of an
 * access-checked query. It adds one check, because a point carries the values
 * of the original language, while an entity query also matches a report through
 * a published translation. See readableRows().
 *
 * Nothing is cached, and reports are not loaded: a point needs seven values,
 * which are read in chunks from the field tables of the default revision.
 *
 * @internal This class is part of the markaspot_nuxt module internals.
 */
final class MapPointsBuilder {

  /**
   * Largest number of reports a map answer may carry.
   */
  public const MAX_POINTS = 10000;

  /**
   * Cache-Control of the answer, and of the refusals of this class.
   *
   * On an error it only stays where Core would otherwise send "public": for a
   * visitor of a site with a page cache maximum age. Everywhere else Core
   * replaces it with its own uncacheable default.
   */
  public const CACHE_CONTROL = 'private, no-store';

  /**
   * Number of node IDs per value query.
   */
  private const CHUNK_SIZE = 1000;

  /**
   * Fields a point is made of that carry their own view access.
   */
  private const FIELDS = [
    'field_category',
    'field_status',
    'field_geolocation',
  ];

  /**
   * Constructs a map points builder.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Entity\EntityFieldManagerInterface $entityFieldManager
   *   The entity field manager.
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The current user.
   * @param \Drupal\markaspot_nuxt\Service\FeatureScopeResolver $featureScopeResolver
   *   Resolves which features the tier of a jurisdiction includes.
   * @param int $maxPoints
   *   Largest number of reports a map answer may carry.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityFieldManagerInterface $entityFieldManager,
    private readonly Connection $database,
    private readonly AccountInterface $currentUser,
    private readonly FeatureScopeResolver $featureScopeResolver,
    private readonly int $maxPoints = self::MAX_POINTS,
  ) {}

  /**
   * Requires a signed-in account that may view every field of a point.
   *
   * The check runs once per request, on an unsaved report without an owner, a
   * jurisdiction or an organisation. A right that depends on the single report
   * ("view own ...", or a private field that is only open to staff of the
   * report's jurisdiction) therefore does not count: the values are read
   * without asking again, so only a right that covers every report will do.
   * The field definition alone would not be enough, because field_permissions
   * stays neutral without a field item list. The report must not count as new
   * either, because field_permissions shows everyone the private fields of a
   * new entity.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException
   *   When the account is anonymous or lacks view access to a field, or when
   *   the site does not have one of the fields.
   */
  public function assertAccess(): void {
    if (!$this->currentUser->isAuthenticated()) {
      throw $this->denied('Map points are only available to signed-in accounts.');
    }

    // An entity without an ID is always new. No report has this one.
    $report = $this->entityTypeManager->getStorage('node')->create([
      'nid' => -1,
      'type' => 'service_request',
      'uid' => 0,
    ]);
    $report->enforceIsNew(FALSE);
    foreach (['request_id', 'field_jurisdiction', ...self::FIELDS] as $field) {
      if (!$report instanceof FieldableEntityInterface || !$report->hasField($field)) {
        throw $this->denied(sprintf('Map points require the field %s, which this site does not have.', $field));
      }
    }
    foreach (self::FIELDS as $field) {
      if (!$report->get($field)->access('view', $this->currentUser)) {
        throw $this->denied(sprintf('Map points require view access to %s.', $field));
      }
    }
  }

  /**
   * Returns how many node IDs build() needs to detect too many reports.
   */
  public function fetchLimit(): int {
    return $this->maxPoints + 1;
  }

  /**
   * Builds the answer for the given reports.
   *
   * @param array<int|string, int|string> $result
   *   Entity query result: the visible reports, at most fetchLimit() of them.
   *
   * @return array{complete: bool, total: int|null, withoutPosition: int|null, points: list<array{string, float, float, int|null, int|null, int, int}>}
   *   Request ID, latitude, longitude, category term ID, status term ID,
   *   creation time and published flag of every report with a position. Above
   *   the limit there are no points at all, never a silent subset.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException
   *   When the tier of a jurisdiction among the reports excludes the map.
   */
  public function build(array $result): array {
    $nids = array_map('intval', array_values($result));
    // Without a sort the database may return any order.
    sort($nids);

    // Checked on the reports found, not on the filter: JSON:API filters can be
    // nested in ways that hide which jurisdictions they reach.
    $this->assertTierAllowed($nids);

    if (count($nids) > $this->maxPoints) {
      return [
        'complete' => FALSE,
        'total' => NULL,
        'withoutPosition' => NULL,
        'points' => [],
      ];
    }

    $total = 0;
    $points = [];
    foreach (array_chunk($nids, self::CHUNK_SIZE) as $chunk) {
      foreach ($this->readableRows($this->loadRows($chunk)) as $row) {
        $total++;
        // Both columns are NOT NULL, so a report without a position has no
        // row in the field table and the join leaves NULL.
        if ($row->lat === NULL || $row->lng === NULL) {
          continue;
        }
        $points[] = [
          (string) $row->request_id,
          (float) $row->lat,
          (float) $row->lng,
          $row->category === NULL ? NULL : (int) $row->category,
          $row->status === NULL ? NULL : (int) $row->status,
          (int) $row->created,
          (int) $row->published,
        ];
      }
    }

    return [
      'complete' => TRUE,
      'total' => $total,
      'withoutPosition' => $total - count($points),
      'points' => $points,
    ];
  }

  /**
   * Requires the operations dashboard tier in every jurisdiction found.
   *
   * Platform administrators are exempt, as in the dashboard: it treats the
   * "administrator" role as such and adds that role for user 1. No other
   * account can skip the check, not even on a self-hosted site, because a tier
   * recorded on a jurisdiction counts in every operating mode.
   *
   * @param list<int> $nids
   *   Node IDs of the reports found.
   */
  private function assertTierAllowed(array $nids): void {
    if ((int) $this->currentUser->id() === 1
      || in_array('administrator', $this->currentUser->getRoles(), TRUE)) {
      return;
    }

    $ids = $this->jurisdictionIds($nids);
    $jurisdictions = $this->entityTypeManager->getStorage('group')->loadMultiple($ids);
    foreach ($ids as $id) {
      $jurisdiction = $jurisdictions[$id] ?? NULL;
      // A reference to a missing group has no tier that could allow the map.
      if (!$jurisdiction instanceof GroupInterface
        || !$this->featureScopeResolver->isTierFeatureAllowed('operationsDashboard', $jurisdiction)) {
        throw $this->denied('The map is not included in the plan of every jurisdiction among the requested reports.');
      }
    }
  }

  /**
   * Returns the distinct jurisdictions the given reports reference.
   *
   * @param list<int> $nids
   *   Node IDs.
   *
   * @return array<int, int>
   *   Group IDs keyed by themselves.
   */
  private function jurisdictionIds(array $nids): array {
    [$table, $columns] = $this->fieldTable('field_jurisdiction', ['target_id']);
    $ids = [];
    foreach (array_chunk($nids, self::CHUNK_SIZE) as $chunk) {
      $select = $this->database->select($table, 'j')->distinct();
      $select->addField('j', $columns['target_id'], 'gid');
      $found = $select->condition('j.entity_id', $chunk, 'IN')
        ->condition('j.deleted', 0)
        ->execute()
        ->fetchCol();
      foreach ($found as $gid) {
        $ids[(int) $gid] = (int) $gid;
      }
    }
    return $ids;
  }

  /**
   * Reads the raw values of the given reports in their original language.
   *
   * @param list<int> $nids
   *   Node IDs.
   *
   * @return array<int, object>
   *   One row per report, ordered by node ID.
   */
  private function loadRows(array $nids): array {
    $storage = $this->nodeStorage();
    $definitions = $this->entityFieldManager->getFieldStorageDefinitions('node');
    $mapping = $storage->getTableMapping();

    $select = $this->database->select((string) $storage->getDataTable(), 'n');
    foreach (['request_id' => 'request_id', 'created' => 'created', 'status' => 'published'] as $field => $alias) {
      $select->addField('n', $mapping->getFieldColumnName($definitions[$field], 'value'), $alias);
    }
    $select->addField('n', 'nid');
    $select->condition('n.nid', $nids, 'IN')
      ->condition('n.default_langcode', 1)
      ->orderBy('n.nid');

    $values = [
      'field_geolocation' => ['lat' => 'lat', 'lng' => 'lng'],
      'field_category' => ['target_id' => 'category'],
      'field_status' => ['target_id' => 'status'],
    ];
    foreach ($values as $field => $properties) {
      [$table, $columns] = $this->fieldTable($field, array_keys($properties));
      // LEFT JOIN: a report without the value still counts.
      $alias = $select->leftJoin(
        $table,
        $field,
        '[%alias].[entity_id] = [n].[nid] AND [%alias].[langcode] = [n].[langcode] AND [%alias].[delta] = 0 AND [%alias].[deleted] = 0',
      );
      foreach ($properties as $property => $name) {
        $select->addField($alias, $columns[$property], $name);
      }
    }

    return $select->execute()->fetchAllAssoc('nid');
  }

  /**
   * Drops drafts the account found only through a published translation.
   *
   * The query finds such a report, and the list then checks access on the
   * translation it shows. A point always shows the original, so access to the
   * original decides here. Node access is recorded per translation in ways a
   * query on the original cannot repeat; the reports concerned are therefore
   * loaded and checked one by one. Only drafts with a published translation
   * qualify, which untranslated sites never have.
   *
   * @param array<int, object> $rows
   *   Rows of loadRows().
   *
   * @return array<int, object>
   *   The rows whose original the account may view.
   */
  private function readableRows(array $rows): array {
    $drafts = array_keys(array_filter($rows, static fn(object $row): bool => (int) $row->published === 0));
    if ($drafts === []) {
      return $rows;
    }

    $translated = $this->database->select((string) $this->nodeStorage()->getDataTable(), 'n')
      ->distinct()
      ->fields('n', ['nid'])
      ->condition('n.nid', $drafts, 'IN')
      ->condition('n.default_langcode', 0)
      ->condition('n.status', 1)
      ->execute()
      ->fetchCol();
    // Entities load in their original language.
    foreach ($this->nodeStorage()->loadMultiple($translated) as $nid => $report) {
      if (!$report->access('view', $this->currentUser)) {
        unset($rows[$nid]);
      }
    }
    return $rows;
  }

  /**
   * Returns the default revision table of a field and its column names.
   *
   * @param string $field
   *   Field name.
   * @param list<string> $properties
   *   Field properties.
   *
   * @return array{string, array<string, string>}
   *   Table name, and column names keyed by property.
   */
  private function fieldTable(string $field, array $properties): array {
    $mapping = $this->nodeStorage()->getTableMapping();
    $definition = $this->entityFieldManager->getFieldStorageDefinitions('node')[$field];
    $columns = [];
    foreach ($properties as $property) {
      $columns[$property] = $mapping->getFieldColumnName($definition, $property);
    }
    return [$mapping->getFieldTableName($field), $columns];
  }

  /**
   * Returns the SQL storage of the reports.
   */
  private function nodeStorage(): SqlContentEntityStorage {
    $storage = $this->entityTypeManager->getStorage('node');
    assert($storage instanceof SqlContentEntityStorage);
    return $storage;
  }

  /**
   * Creates an access error that no shared cache may keep.
   */
  private function denied(string $message): AccessDeniedHttpException {
    return new AccessDeniedHttpException($message, NULL, 0, ['Cache-Control' => self::CACHE_CONTROL]);
  }

}
