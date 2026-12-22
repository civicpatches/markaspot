<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_open311\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\markaspot_open311\Query\RestrictedListFilters;

/**
 * Verifies markaspot_open311 boots cleanly without services_api_key_auth.
 *
 * @group markaspot_open311
 */
final class RestrictedListFiltersWithoutApiKeyAuthKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'filter',
    'text',
    'node',
    'taxonomy',
    'serialization',
    'rest',
    'token',
    'entity',
    'flexible_permissions',
    'group',
    'gnode',
    'markaspot_validation',
    'markaspot_request_id',
    'markaspot_group',
    'markaspot_open311',
  ];

  /**
   * Container compiles and RestrictedListFilters resolves without API key auth.
   */
  public function testContainerCompilesWithoutServicesApiKeyAuth(): void {
    $this->assertFalse($this->container->has('services_api_key_auth.authentication.api_key_auth'));
    $this->assertInstanceOf(
      RestrictedListFilters::class,
      $this->container->get('markaspot_open311.restricted_list_filters'),
    );
  }

}
