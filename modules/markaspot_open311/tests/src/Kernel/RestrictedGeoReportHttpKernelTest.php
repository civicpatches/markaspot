<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_open311\Kernel;

use Drupal\Core\Session\AnonymousUserSession;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\rest\Entity\RestResourceConfig;
use Drupal\services_api_key_auth\Entity\ApiKey;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests a credential-specific legacy GeoReport filter over HTTP.
 *
 * @group markaspot_open311
 */
final class RestrictedGeoReportHttpKernelTest extends KernelTestBase {

  protected static $modules = [
    'system', 'user', 'field', 'file', 'filter', 'text', 'node', 'taxonomy',
    'serialization', 'rest', 'token', 'services_api_key_auth', 'page_cache', 'dynamic_page_cache',
    'markaspot_request_id', 'markaspot_open311', 'markaspot_restricted_filter_test',
  ];

  /**
   * A filter grant follows the authenticated key even on a shared account.
   */
  public function testAuthenticatedListFilter(): void {
    foreach (['user', 'node', 'taxonomy_term'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'node', 'field', 'services_api_key_auth']);
    $this->config('system.performance')->set('cache.page.max_age', 300)->save();
    $format = ['supported_formats' => ['json'], 'supported_auth' => ['api_key_auth', 'cookie']];
    RestResourceConfig::create([
      'id' => 'georeport_request_index_resource',
      'plugin_id' => 'georeport_request_index_resource',
      'granularity' => 'method',
      'configuration' => ['GET' => $format],
    ])->save();
    $this->config('services_api_key_auth.settings')
      ->set('api_key_request_header_name', 'fixture-key')
      ->set('api_key_get_parameter_name', 'fixture_token')
      ->save();
    $this->config('markaspot_open311.restricted_list_filters')
      ->set('grants.integration', ['field_fixture_status'])
      ->save();
    NodeType::create(['type' => 'service_request', 'name' => 'Service request'])->save();
    foreach (['field_category', 'field_status', 'field_fixture_status'] as $field) {
      $isStatus = $field === 'field_fixture_status';
      FieldStorageConfig::create([
        'field_name' => $field,
        'entity_type' => 'node',
        'type' => $isStatus ? 'integer' : 'entity_reference',
        'settings' => $isStatus ? [] : ['target_type' => 'taxonomy_term'],
      ])->save();
      FieldConfig::create([
        'field_name' => $field,
        'entity_type' => 'node',
        'bundle' => 'service_request',
      ])->save();
    }
    foreach (['anonymous', 'authenticated'] as $role) {
      Role::load($role)
        ->grantPermission('access content')
        ->grantPermission('restful get georeport_request_index_resource')
        ->save();
    }
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    User::create(['uid' => 1, 'name' => 'root', 'status' => 1])->save();
    $account = User::create(['name' => 'integration-fixture', 'status' => 1]);
    $account->save();
    foreach (['integration', 'frontend'] as $id) {
      ApiKey::create([
        'id' => $id,
        'label' => $id,
        'key' => 'fixture-' . $id,
        'user_uuid' => $account->uuid(),
      ])->save();
    }
    foreach ([0 => 'REQ-NEW', 1 => 'REQ-TRANSFERRED'] as $status => $id) {
      Node::create([
        'type' => 'service_request', 'title' => $id, 'status' => 1, 'uid' => 1,
        'request_id' => $id, 'field_fixture_status' => $status,
        'created' => 100, 'changed' => 100,
      ])->save();
    }
    $this->container->get('router.builder')->rebuild();

    $path = '/georeport/v2/requests.json';
    $filter = $path . '?field_fixture_status=0';
    $baseline = ['REQ-NEW', 'REQ-TRANSFERRED'];
    $this->assertSame(['REQ-NEW'], $this->getIds($filter, 'fixture-integration'));
    $this->assertSame(['REQ-NEW'], $this->getIds($filter . '&fixture_token=fixture-integration'));
    $this->assertSame($baseline, $this->getIds($filter, 'fixture-frontend'));
    $this->assertSame($baseline, $this->getIds($filter . '&fixture_token=fixture-integration', 'fixture-frontend'));
    $this->assertSame(['REQ-NEW'], $this->getIds($filter . '&fixture_token=fixture-frontend', 'fixture-integration'));
    $this->assertSame($baseline, $this->getIds($filter));
  }

  /**
   * Executes a synthetic HTTP list request and returns its report IDs.
   */
  private function getIds(string $path, ?string $key = NULL): array {
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $request = Request::create($path);
    $request->headers->set('Accept', 'application/json');
    if ($key !== NULL) {
      $request->headers->set('fixture-key', $key);
    }
    $response = $this->container->get('http_kernel')->handle($request);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    if ($key !== NULL) {
      $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
      $this->assertSame('UNCACHEABLE (no cacheability)', $response->headers->get('X-Drupal-Dynamic-Cache'));
      $this->assertSame('UNCACHEABLE (request policy)', $response->headers->get('X-Drupal-Cache'));
    }
    $ids = array_column(json_decode((string) $response->getContent(), TRUE, flags: JSON_THROW_ON_ERROR), 'service_request_id');
    sort($ids);
    return $ids;
  }

}
