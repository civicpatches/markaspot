<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_nuxt\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Session\AccountInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupRole;
use Drupal\node\Entity\Node;
use Drupal\Tests\markaspot_request_index\Kernel\RequestIndexKernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shared fixture of the map points tests.
 *
 * Adds a position, a request number and the shipped group roles to the request
 * index fixture and reads the collection through the real HTTP kernel, so the
 * points and the paged table go through the same route, controller and
 * response subscribers. All names are fictional.
 */
abstract class MapPointsKernelTestBase extends RequestIndexKernelTestBase {

  /**
   * Path of the service request collection.
   */
  protected const PATH = '/jsonapi/node/service_request';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'file',
    'image',
    'serialization',
    'jsonapi',
    'geolocation',
    'page_cache',
    'dynamic_page_cache',
    'markaspot_request_id',
    'markaspot_nuxt',
  ];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // Kernel tests run in CLI, which both policies exclude. Lift only that, so
    // the dynamic page cache could really serve a stored answer and Core sends
    // the cache headers of a web request. The page cache itself never takes a
    // JSON:API request, see JsonApiPageCacheRequestPolicy.
    foreach (['page_cache_request_policy', 'dynamic_page_cache_request_policy'] as $id) {
      if ($container->hasDefinition($id)) {
        $container->getDefinition($id)->setClass(MapPointsTestRequestPolicy::class)->setArguments([]);
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['jsonapi']);

    $this->createField('node', 'service_request', 'field_geolocation', 'geolocation');
    $this->createField('group', 'jur', 'field_visibility', 'string');
    $this->createField('group', 'jur', 'field_tier', 'string');
    // As shipped: translations share the values of these fields.
    foreach (['category', 'geolocation', 'jurisdiction', 'organisation', 'status'] as $name) {
      FieldConfig::loadByName('node', 'service_request', 'field_' . $name)->setTranslatable(FALSE)->save();
    }
    // As shipped: the status is protected by field_permissions, and every
    // visitor may view it.
    FieldStorageConfig::loadByName('node', 'field_status')
      ->setThirdPartySetting('field_permissions', 'permission_type', 'custom')
      ->save();
    foreach (['anonymous' => 'Anonymous', 'authenticated' => 'Authenticated'] as $id => $label) {
      (Role::load($id) ?? Role::create(['id' => $id, 'label' => $label]))
        ->grantPermission('access content')
        ->grantPermission('view field_status')
        ->save();
    }
    $this->createShippedGroupRoles();
    // The groups were created before the fields above existed.
    $groups = $this->container->get('entity_type.manager')->getStorage('group');
    $groups->resetCache();
    $this->rootJurisdiction = $groups->load($this->rootJurisdiction->id());
    $this->childJurisdiction = $groups->load($this->childJurisdiction->id());
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Creates an account, optionally with memberships.
   *
   * @param string $name
   *   Account name.
   * @param list<string> $roles
   *   User roles: administrator, contractor, editorial_board or moderator.
   * @param list<array{\Drupal\group\Entity\Group, list<string>}> $memberships
   *   Groups to join and the individual roles held there.
   */
  protected function account(string $name, array $roles = [], array $memberships = []): UserInterface {
    $account = User::create(['name' => $name, 'status' => 1, 'roles' => $roles]);
    $account->save();
    foreach ($memberships as [$group, $group_roles]) {
      $group->addMember($account, ['group_roles' => $group_roles]);
    }
    return $account;
  }

  /**
   * Creates a jurisdiction.
   *
   * @param string $label
   *   Label.
   * @param array<string, mixed> $values
   *   Further field values.
   */
  protected function jurisdiction(string $label, array $values = []): Group {
    $jurisdiction = Group::create(['type' => 'jur', 'label' => $label] + $values);
    $jurisdiction->save();
    return $jurisdiction;
  }

  /**
   * Creates a report with a position and a request number.
   *
   * @param string $request_id
   *   Request number.
   * @param array<string, mixed> $values
   *   Values overriding the defaults.
   */
  protected function report(string $request_id, array $values = []): Node {
    static $sequence = 0;
    $sequence++;
    return $this->createRequest($values + [
      'request_id' => $request_id,
      'title' => $request_id,
      'langcode' => 'en',
      'created' => 1700000000 + $sequence,
      'field_geolocation' => ['lat' => 50 + $sequence / 100, 'lng' => 7 + $sequence / 1000],
    ]);
  }

  /**
   * Writes copies of the first report straight into the tables.
   *
   * The copies share its jurisdiction, its published flag and its grants, but
   * carry no position. The queries under test read these tables only, so no
   * entity save and no revision record is needed.
   *
   * @param int $count
   *   Number of reports.
   * @param int $first
   *   First node ID.
   */
  protected function bulkReports(int $count, int $first = 100000): void {
    $source = $this->database()->select('node', 'n')->fields('n', ['nid'])->orderBy('nid')->range(0, 1)->execute()->fetchField();
    $tables = [
      'node' => 'nid',
      'node_field_data' => 'nid',
      'node__field_jurisdiction' => 'entity_id',
      'node_access' => 'nid',
    ];
    foreach ($tables as $table => $key) {
      $rows = $this->database()->select($table, 't')->fields('t')->condition($key, $source)->execute()->fetchAll(\PDO::FETCH_ASSOC);
      foreach ($rows as $row) {
        foreach (array_chunk(range($first, $first + $count - 1), 2000) as $nids) {
          $insert = $this->database()->insert($table)->fields(array_keys($row));
          foreach ($nids as $nid) {
            $insert->values(array_replace($row, array_intersect_key([
              'nid' => $nid,
              'entity_id' => $nid,
              'vid' => $nid,
              'revision_id' => $nid,
              'uuid' => sprintf('ffffffff-ffff-4fff-8fff-%012d', $nid),
              'request_id' => 'BULK-' . $nid,
            ], $row)));
          }
          $insert->execute();
        }
      }
    }
  }

  /**
   * Sends a GET request to the service request collection.
   *
   * @param array<string, mixed>|string $query
   *   Query parameters, or a complete path.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   Account to send it as, or NULL to keep the current one.
   * @param array<string, string> $headers
   *   Additional request headers.
   */
  protected function get(array|string $query, ?AccountInterface $account = NULL, array $headers = []): Response {
    if ($account !== NULL) {
      $this->container->get('current_user')->setAccount($account);
    }
    $request = is_string($query) ? Request::create($query) : Request::create(self::PATH, 'GET', $query);
    $request->headers->set('Accept', 'application/vnd.api+json');
    foreach ($headers as $name => $value) {
      $request->headers->set($name, $value);
    }
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * Requests map points and returns the decoded answer.
   *
   * @param array<string, mixed> $query
   *   Further query parameters.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   Account to send it as, or NULL to keep the current one.
   * @param array<string, string> $headers
   *   Additional request headers.
   *
   * @return array<string, mixed>
   *   The answer.
   */
  protected function map(array $query = [], ?AccountInterface $account = NULL, array $headers = []): array {
    $response = $this->get(['mapPoints' => '1'] + $query, $account, $headers);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $answer = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(['complete', 'total', 'withoutPosition', 'points'], array_keys($answer));
    return $answer;
  }

  /**
   * Returns the sorted request numbers of an answer's points.
   *
   * @param array<string, mixed> $answer
   *   The map answer.
   *
   * @return list<string>
   *   Request numbers.
   */
  protected function numbers(array $answer): array {
    $numbers = array_column($answer['points'], 0);
    sort($numbers);
    return $numbers;
  }

  /**
   * Pages through the whole table and returns the sorted request numbers.
   *
   * Only rows the table really shows count: reports it leaves out for lack of
   * access are listed in the "omitted" metadata, not in the data.
   *
   * @param array<string, mixed> $query
   *   Query parameters.
   * @param array<string, string> $headers
   *   Additional request headers.
   *
   * @return list<string>
   *   Request numbers.
   */
  protected function table(array $query, array $headers = []): array {
    $numbers = [];
    $next = self::PATH . '?' . http_build_query($query + ['page' => ['limit' => 2]]);
    for ($page = 0; $next !== NULL; $page++) {
      $this->assertLessThan(100, $page, 'The table ends.');
      $response = $this->get($next, NULL, $headers);
      $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
      $document = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
      foreach ($document['data'] as $resource) {
        $numbers[] = $resource['attributes']['request_id'];
      }
      $next = $document['links']['next']['href'] ?? NULL;
    }
    sort($numbers);
    return $numbers;
  }

  /**
   * Creates a public single-value field.
   */
  protected function createField(string $entity_type, string $bundle, string $name, string $type): void {
    FieldStorageConfig::create(['field_name' => $name, 'entity_type' => $entity_type, 'type' => $type])->save();
    FieldConfig::create(['field_name' => $name, 'entity_type' => $entity_type, 'bundle' => $bundle, 'label' => $name])->save();
  }

  /**
   * Creates the shipped group roles with their service request permissions.
   */
  private function createShippedGroupRoles(): void {
    foreach (['administrator', 'contractor', 'editorial_board', 'moderator'] as $id) {
      $role = Role::create(['id' => $id, 'label' => $id, 'is_admin' => $id === 'administrator']);
      if ($id !== 'administrator') {
        $role->grantPermission('view own unpublished content')
          ->grantPermission('view field_organisation');
      }
      $role->save();
    }
    $module = $this->container->get('extension.list.module')->getPath('markaspot_group');
    foreach (['install', 'optional'] as $directory) {
      foreach (glob($module . '/config/' . $directory . '/group.role.*.yml') as $file) {
        $values = Yaml::decode((string) file_get_contents($file));
        if (GroupRole::load($values['id']) !== NULL) {
          continue;
        }
        $permissions = array_filter(
          $values['permissions'] ?? [],
          static fn(string $permission): bool => $permission === 'view group' || str_contains($permission, 'group_node:service_request entity'),
        );
        GroupRole::create(array_intersect_key($values, array_flip([
          'id', 'label', 'weight', 'admin', 'scope', 'global_role', 'group_type',
        ])) + ['permissions' => array_values($permissions)])->save();
      }
    }
  }

}
