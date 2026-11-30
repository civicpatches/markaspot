<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;

/**
 * Makes the kernel test observe real shared cache storage.
 */
trait AgentDatabaseCacheTestTrait {

  /**
   * Restores persistent database caches for the bins used in production.
   */
  protected function useDatabaseCacheBins(ContainerBuilder $container): void {
    foreach ($container->findTaggedServiceIds('cache.bin') as $id => $tags) {
      if ($id === 'cache.static') {
        continue;
      }
      $tags[0]['default_backend'] = 'cache.backend.database';
      $container->getDefinition($id)->clearTag('cache.bin')->addTag('cache.bin', $tags[0]);
    }
  }

  /**
   * Compares database cache tables without reading their payloads into PHP.
   *
   * @return array<string, string>
   *   The checksums of the existing bin and cache tag tables.
   */
  protected function cacheTableChecksums(): array {
    $checksums = [];
    foreach ($this->database->schema()->findTables('cache%') as $table) {
      $result = $this->database->query('CHECKSUM TABLE {' . $this->database->escapeTable($table) . '} EXTENDED');
      $checksums[$table] = (string) $result->fetchField(1);
    }
    ksort($checksums);
    $this->assertArrayHasKey('cache_entity', $checksums);
    return $checksums;
  }

}
