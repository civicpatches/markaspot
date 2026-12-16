<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Service;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\markaspot_areas\Entity\AreaSetInterface;
use Drupal\markaspot_areas\Model\AreaSetDocument;

/**
 * Internal runtime active-document loader for geographic intake resolution.
 *
 * Registered as a non-public container service so external callers cannot
 * bypass AreaSetManager's account-aware administrative authorization boundary.
 * Always verifies pointer and revision-state integrity via a single indexed
 * SQL join before consulting static or persistent payload caches, and never
 * reads or writes payload caches while a database transaction is open.
 *
 * @internal
 */
final class AreaRuntimeDocumentLoader {

  /**
   * Cache key prefix for compiled active documents.
   */
  private const CACHE_PREFIX = 'markaspot_areas:active_doc:';

  /**
   * In-request static cache keyed by root_jurisdiction_id (committed only).
   *
   * @var array<int, array{revision_id: int, document: \Drupal\markaspot_areas\Model\AreaSetDocument}|null>
   */
  private array $staticActiveCache = [];

  /**
   * Constructs an AreaRuntimeDocumentLoader.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   Entity type manager.
   * @param \Drupal\Core\Database\Connection $database
   *   Database connection.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   Persistent cache backend.
   * @param \Drupal\Core\Cache\CacheTagsInvalidatorInterface $cacheTagsInvalidator
   *   Cache tags invalidator for per-tenant post-commit invalidation.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly CacheBackendInterface $cache,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
  ) {}

  /**
   * Loads the active published document for a verified root jurisdiction.
   *
   * @param int $rootJurisdictionId
   *   Verified root jurisdiction ID.
   *
   * @return array{revision_id: int, document: \Drupal\markaspot_areas\Model\AreaSetDocument}|null
   *   Active revision ID + document, or NULL when no active version is set.
   *
   * @throws \RuntimeException
   *   When active_revision_id is non-null but points to an invalid revision.
   */
  public function loadActiveDocument(int $rootJurisdictionId): ?array {
    $inTransaction = $this->database->inTransaction();

    $query = $this->database->select('markaspot_area_set', 's');
    $query->leftJoin('markaspot_area_set_revision', 'r', 'r.revision_id = s.active_revision_id');
    $query->fields('s', ['id', 'active_revision_id', 'draft_revision_id']);
    $query->addField('r', 'id', 'rev_entity_id');
    $query->fields('r', ['revision_id', 'revision_state']);
    $row = $query
      ->condition('s.root_jurisdiction_id', $rootJurisdictionId)
      ->execute()
      ?->fetchAssoc();

    if (!is_array($row) || $row['active_revision_id'] === NULL) {
      if (!$inTransaction) {
        unset($this->staticActiveCache[$rootJurisdictionId]);
      }
      return NULL;
    }

    $activeRevId = (int) $row['active_revision_id'];
    $draftRevId = $row['draft_revision_id'] !== NULL ? (int) $row['draft_revision_id'] : NULL;
    if ($draftRevId !== NULL && $activeRevId === $draftRevId) {
      unset($this->staticActiveCache[$rootJurisdictionId]);
      throw new \RuntimeException(sprintf(
        'Active area set revision %d for root jurisdiction %d collides with draft pointer.',
        $activeRevId,
        $rootJurisdictionId,
      ));
    }

    if ($row['revision_id'] === NULL
      || (int) $row['revision_id'] !== $activeRevId
      || (int) $row['rev_entity_id'] !== (int) $row['id']
      || (string) $row['revision_state'] !== AreaSetInterface::STATE_ACTIVE) {
      unset($this->staticActiveCache[$rootJurisdictionId]);
      throw new \RuntimeException(sprintf(
        'Active area set revision %d for root jurisdiction %d is missing, mismatched, or not active.',
        $activeRevId,
        $rootJurisdictionId,
      ));
    }

    if (!$inTransaction
      && isset($this->staticActiveCache[$rootJurisdictionId])
      && $this->staticActiveCache[$rootJurisdictionId]['revision_id'] === $activeRevId) {
      return $this->staticActiveCache[$rootJurisdictionId];
    }

    $cid = self::CACHE_PREFIX . $rootJurisdictionId . ':' . $activeRevId;
    if (!$inTransaction) {
      $cached = $this->cache->get($cid);
      if ($cached && is_array($cached->data) && isset($cached->data['payload_json'])) {
        $result = [
          'revision_id' => $activeRevId,
          'document' => AreaSetDocument::fromJson((string) $cached->data['payload_json']),
        ];
        $this->staticActiveCache[$rootJurisdictionId] = $result;
        return $result;
      }
    }

    /** @var \Drupal\Core\Entity\RevisionableStorageInterface $storage */
    $storage = $this->entityTypeManager->getStorage('markaspot_area_set');
    $revision = $storage instanceof RevisionableStorageInterface
      ? $storage->loadRevision($activeRevId)
      : NULL;
    if (!$revision instanceof AreaSetInterface
      || $revision->getRootJurisdictionId() !== $rootJurisdictionId
      || $revision->getRevisionState() !== AreaSetInterface::STATE_ACTIVE) {
      unset($this->staticActiveCache[$rootJurisdictionId]);
      throw new \RuntimeException(sprintf(
        'Active area set revision %d for root jurisdiction %d is missing, mismatched, or not active.',
        $activeRevId,
        $rootJurisdictionId,
      ));
    }

    $payloadJson = $revision->getPayloadJson();
    try {
      $document = AreaSetDocument::fromJson($payloadJson);
    }
    catch (\Throwable $e) {
      throw new \RuntimeException(sprintf(
        'Active area set revision %d for root jurisdiction %d contains unreadable payload data.',
        $activeRevId,
        $rootJurisdictionId,
      ), 0, $e);
    }

    $result = [
      'revision_id' => $activeRevId,
      'document' => $document,
    ];

    if (!$inTransaction) {
      $this->cache->set(
        $cid,
        ['payload_json' => $payloadJson],
        CacheBackendInterface::CACHE_PERMANENT,
        ['markaspot_areas:root:' . $rootJurisdictionId],
      );
      $this->staticActiveCache[$rootJurisdictionId] = $result;
    }

    return $result;
  }

  /**
   * Clears in-request static cache for a single root jurisdiction.
   */
  public function clearStaticCache(int $rootJurisdictionId): void {
    unset($this->staticActiveCache[$rootJurisdictionId]);
  }

  /**
   * Invalidates static and persistent active-document caches for a root.
   */
  public function invalidateRootCache(int $rootJurisdictionId): void {
    unset($this->staticActiveCache[$rootJurisdictionId]);
    $this->cacheTagsInvalidator->invalidateTags(['markaspot_areas:root:' . $rootJurisdictionId]);
  }

}
