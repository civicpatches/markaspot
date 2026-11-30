<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Cache;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Cache\MemoryCache\MemoryCacheInterface;
use Drupal\Core\Cache\NullBackend;

/**
 * Selects the configured backend or an empty backend for a fresh read.
 */
final class AgentCacheBackend implements MemoryCacheInterface {

  /**
   * The backend used while persistent and memory caches are bypassed.
   */
  private readonly NullBackend $empty;

  /**
   * Constructs the cache backend decorator.
   */
  public function __construct(private readonly CacheBackendInterface $inner) {
    $this->empty = new NullBackend('markaspot_agent_uncached');
  }

  /**
   * Uses the empty backend for the duration of a cache-free read.
   */
  private function backend(): CacheBackendInterface {
    return UncachedReads::active() ? $this->empty : $this->inner;
  }

  /**
   * {@inheritdoc}
   */
  public function get($cid, $allow_invalid = FALSE) {
    return $this->backend()->get($cid, $allow_invalid);
  }

  /**
   * {@inheritdoc}
   */
  public function getMultiple(&$cids, $allow_invalid = FALSE) {
    return $this->backend()->getMultiple($cids, $allow_invalid);
  }

  /**
   * {@inheritdoc}
   */
  public function set($cid, $data, $expire = Cache::PERMANENT, array $tags = []) {
    $this->backend()->set($cid, $data, $expire, $tags);
  }

  /**
   * {@inheritdoc}
   */
  public function setMultiple(array $items) {
    $this->backend()->setMultiple($items);
  }

  /**
   * {@inheritdoc}
   */
  public function delete($cid) {
    $this->backend()->delete($cid);
  }

  /**
   * {@inheritdoc}
   */
  public function deleteMultiple(array $cids) {
    $this->backend()->deleteMultiple($cids);
  }

  /**
   * {@inheritdoc}
   */
  public function deleteAll() {
    $this->backend()->deleteAll();
  }

  /**
   * {@inheritdoc}
   */
  public function invalidate($cid) {
    $this->backend()->invalidate($cid);
  }

  /**
   * {@inheritdoc}
   */
  public function invalidateMultiple(array $cids) {
    $this->backend()->invalidateMultiple($cids);
  }

  /**
   * {@inheritdoc}
   */
  public function invalidateAll() {
    $this->backend()->invalidateAll();
  }

  /**
   * {@inheritdoc}
   */
  public function invalidateTags(array $tags): void {
    $backend = $this->backend();
    if ($backend instanceof CacheTagsInvalidatorInterface) {
      $backend->invalidateTags($tags);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function garbageCollection() {
    $this->backend()->garbageCollection();
  }

  /**
   * {@inheritdoc}
   */
  public function removeBin() {
    $this->backend()->removeBin();
  }

}
