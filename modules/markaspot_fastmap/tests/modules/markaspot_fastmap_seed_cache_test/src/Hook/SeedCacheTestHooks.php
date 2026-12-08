<?php

declare(strict_types=1);

namespace Drupal\markaspot_fastmap_seed_cache_test\Hook;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\Core\State\StateInterface;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Simulates concurrent readers caching the previous revision during re-seeding.
 */
final class SeedCacheTestHooks {

  /**
   * The pre-seed version of each report.
   *
   * @var \Drupal\node\NodeInterface[]
   */
  private array $originals = [];

  public function __construct(
    private readonly StateInterface $state,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'cache.entity')]
    private readonly CacheBackendInterface $entityCache,
  ) {}

  /**
   * Implements hook_node_update().
   */
  #[Hook('node_update', order: Order::First)]
  public function nodeUpdate(NodeInterface $node): void {
    if ($node->bundle() !== 'service_request' || !$this->state->get('markaspot_fastmap_seed_cache_test.outcome')) {
      return;
    }

    $original = $node->getOriginal();
    if ($original !== NULL) {
      $this->originals[$node->id()] ??= clone $original;
      $this->cacheRevision($this->originals[$node->id()]);
    }
  }

  /**
   * Implements hook_group_update().
   */
  #[Hook('group_update')]
  public function groupUpdate(): void {
    if ($this->originals === []) {
      return;
    }

    if ($this->state->get('markaspot_fastmap_seed_cache_test.outcome') === 'rollback') {
      // Model the seeder itself caching rows that are about to roll back.
      $storage = $this->entityTypeManager->getStorage('node');
      foreach ($storage->loadMultiple(array_keys($this->originals)) as $node) {
        assert($node instanceof NodeInterface);
        $this->cacheRevision($node);
      }
      throw new \RuntimeException('Seed cache test forced rollback.');
    }

    // Report updates trigger Group's own cache resets. Reproduce a reader
    // writing the old committed rows after the seeder's last report load.
    foreach ($this->originals as $node) {
      $this->cacheRevision($node);
    }
    $this->originals = [];
  }

  /**
   * Writes the revision with the same cache ID and tags as storage.
   */
  private function cacheRevision(NodeInterface $node): void {
    $this->entityCache->set('values:node:' . $node->id(), $node, Cache::PERMANENT, ['entity_field_info']);
  }

}
