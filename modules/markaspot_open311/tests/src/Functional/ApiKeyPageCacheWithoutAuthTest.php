<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_open311\Functional;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the page cache container works without API key authentication.
 */
#[Group('markaspot_open311')]
#[RunTestsInSeparateProcesses]
final class ApiKeyPageCacheWithoutAuthTest extends ApiKeyPageCacheTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'page_cache',
    'markaspot_api_key_cache_test',
  ];

  /**
   * Covers case 7 with a built container and functioning page cache.
   */
  public function testPageCacheWithoutApiKeyAuth(): void {
    $this->assertFalse($this->container->get('module_handler')->moduleExists('services_api_key_auth'));
    $this->assertFalse($this->container->has('markaspot_open311.api_key_request_policy'));
    $this->config('system.performance')->set('cache.page.max_age', 300)->save();

    foreach (['MISS', 'HIT'] as $cache) {
      $response = $this->request('api-key-cache-test/anonymous', ['api-key' => 'x']);
      $this->assertSame(200, $response->getStatusCode());
      $this->assertSame('{"account":"anonymous"}', (string) $response->getBody());
      $this->assertSame($cache, $response->getHeaderLine('X-Drupal-Cache'));
    }
  }

}
