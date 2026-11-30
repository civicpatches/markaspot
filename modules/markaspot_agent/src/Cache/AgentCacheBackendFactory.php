<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Cache;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheFactoryInterface;

/**
 * Preserves each configured cache backend outside agent uncached reads.
 */
final class AgentCacheBackendFactory implements CacheFactoryInterface {

  /**
   * Constructs the cache factory decorator.
   */
  public function __construct(private readonly CacheFactoryInterface $inner) {}

  /**
   * {@inheritdoc}
   */
  public function get($bin): CacheBackendInterface {
    return new AgentCacheBackend($this->inner->get($bin));
  }

}
