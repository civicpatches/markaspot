<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Cache\NullBackend;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupType;
use Drupal\markaspot_agent\AgentSettings;
use Drupal\markaspot_agent\ReportListRequest;
use Drupal\node\Entity\Node;
use Drupal\node\NodeAccessRebuild;
use Drupal\rest\Entity\RestResourceConfig;
use Drupal\taxonomy\Entity\Term;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Installs the real report collection, Group roles and GeoReport read route.
 */
abstract class AgentReportListTestBase extends AgentReportTestBase {

  protected const COLLECTION = '/jsonapi/node/service_request';
  protected const START_AGENT = TRUE;
  protected const ALLOW_JSONAPI_WRITES = FALSE;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'jsonapi', 'jsonapi_extras', 'basic_auth', 'dynamic_page_cache', 'page_cache',
    'markaspot_request_index',
  ];

  /**
   * A second root for cross-city checks.
   */
  protected Group $otherCity;

  /**
   * The first office.
   */
  protected Group $officeA;

  /**
   * The second office.
   */
  protected Group $officeB;

  /**
   * A moderator assigned to the first office.
   */
  protected User $moderatorA;

  /**
   * A moderator assigned to the second office.
   */
  protected User $moderatorB;

  /**
   * A contractor assigned to the first office.
   */
  protected User $contractor;

  /**
   * Sequence for unique fixture report numbers.
   */
  private int $nextReportNumber = 0;

  /**
   * Sessions reused for repeat requests by the same account.
   *
   * @var array<int, \Symfony\Component\HttpFoundation\Session\Session>
   */
  private array $sessions = [];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->setParameter('install_profile', NULL);
    $container->register('test.jsonapi_resource_cache', NullBackend::class)->setArguments(['jsonapi_resource_types']);
    $container->getDefinition('jsonapi.resource_type.repository')->replaceArgument(3, new Reference('test.jsonapi_resource_cache'));
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('api_key');
    $this->installSchema('markaspot_request_index', [
      'markaspot_request_index', 'markaspot_request_index_jur', 'markaspot_request_index_org',
    ]);
    $this->installConfig(['jsonapi', 'jsonapi_extras']);
    if (static::ALLOW_JSONAPI_WRITES) {
      $this->config('jsonapi.settings')->set('read_only', FALSE)->save();
    }
    $this->config('jsonapi_extras.settings')->set('include_count', TRUE)->save();
    $this->config('services_api_key_auth.settings')->set('api_key_request_header_name', 'api_key')->save();

    $open311 = $this->modulePath('markaspot_open311');
    RestResourceConfig::create(Yaml::decode(file_get_contents($open311 . '/config/install/rest.resource.georeport_request_resource.yml')))->save();
    RestResourceConfig::create([
      'id' => 'georeport_request_index_resource',
      'plugin_id' => 'georeport_request_index_resource',
      'granularity' => 'method',
      'configuration' => [
        'GET' => ['supported_formats' => ['json'], 'supported_auth' => ['cookie']],
      ],
    ])->save();
    Role::load('anonymous')->grantPermission('access content')
      ->grantPermission('restful get georeport_request_resource')
      ->grantPermission('restful get georeport_request_index_resource')->save();

    GroupType::create(['id' => 'org', 'label' => 'Organisation', 'creator_membership' => FALSE])->save();
    $this->installRelationshipType('org');
    $this->field('group', 'org', 'field_jurisdiction', 'entity_reference', 'group');
    $this->field('group', 'org', 'field_service_categories', 'entity_reference', 'taxonomy_term', -1);
    $this->field('node', 'service_request', 'field_organisation', 'entity_reference', 'group', -1);
    foreach (['moderator', 'contractor'] as $id) {
      Role::create(Yaml::decode(file_get_contents(dirname(__DIR__, 5) . "/config/optional/user.role.$id.yml")))->save();
    }
    $group = $this->modulePath('markaspot_group');
    $roles = $this->container->get('entity_type.manager')->getStorage('group_role');
    $rolePaths = [
      ...glob($group . '/config/install/group.role.*.yml'),
      $group . '/config/optional/group.role.org-contractor.yml',
    ];
    foreach ($rolePaths as $path) {
      $data = Yaml::decode(file_get_contents($path));
      $role = $roles->load($data['id']);
      if ($role === NULL) {
        $role = $roles->create($data);
      }
      else {
        foreach ($data as $key => $value) {
          $role->set($key, $value);
        }
      }
      $role->save();
    }
    $this->otherCity = $this->group('jur', 'Second city');
    $this->field('group', 'jur', 'field_nuxt_config', 'string_long');
    if (static::START_AGENT) {
      $this->city = Group::load($this->city->id());
      $this->city->set('field_nuxt_config', '{"features":{"aiProcessing":true}}')->save();
      $settings = $this->container->get(AgentSettings::class);
      $this->assertTrue($settings->enable((int) $this->city->id(), 12345));
      $this->assertTrue($settings->start((int) $this->city->id(), $this->operator));
    }
    $this->officeA = $this->group('org', 'Office A', $this->city);
    $this->officeB = $this->group('org', 'Office B', $this->city);
    if (static::START_AGENT) {
      $this->officeA->set('field_service_categories', $this->target->id())->save();
    }
    $this->moderatorA = $this->staff('office-a-moderator', 'moderator', $this->officeA);
    $this->moderatorB = $this->staff('office-b-moderator', 'moderator', $this->officeB);
    $this->contractor = $this->staff('office-a-contractor', 'contractor', $this->officeA);
    $this->container->get(NodeAccessRebuild::class)->rebuild();
    $this->container->get('router.builder')->rebuild();
    // KernelTestBase's bootstrap request must not shadow incoming requests.
    $this->container->get('request_stack')->pop();
  }

  /**
   * Creates an ordinary report, using Group's real relationship sync.
   */
  protected function report(string $title, ?Group $office = NULL, ?Group $root = NULL, ?Term $category = NULL): Node {
    $this->container->get('current_user')->setAccount($this->operator);
    $report = Node::create([
      'type' => 'service_request',
      'title' => $title,
      'body' => ['value' => 'Fictional report text', 'format' => 'plain_text'],
      'request_id' => sprintf('%d-2026', ++$this->nextReportNumber),
      'uid' => $this->operator->id(),
      'status' => TRUE,
      'created' => 1000,
      'changed' => 1000,
      'field_category' => ($category ?? $this->source)->id(),
      'field_jurisdiction' => ($root ?? $this->city)->id(),
      'field_organisation' => $office?->id(),
    ]);
    $report->save();
    $stored = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($report->id());
    $this->assertInstanceOf(Node::class, $stored);
    return $stored;
  }

  /**
   * Builds the constant-size filter with the report's addressed root.
   *
   * @return array<string, string>
   *   The private query parameter.
   */
  protected function narrowing(?Group $root = NULL): array {
    return [ReportListRequest::PARAMETER => (string) ($root ?? $this->city)->id()];
  }

  /**
   * Reads a JSON document through the real Drupal HTTP kernel.
   *
   * @param string $path
   *   The local path or a pager link.
   * @param array<string, mixed> $query
   *   The ordinary and private query parameters.
   * @param \Drupal\user\Entity\User|null $actor
   *   The actor authenticated through Drupal's cookie provider, if any.
   * @param array<string, string> $headers
   *   Additional request headers in server variable form.
   *
   * @return array{0: \Symfony\Component\HttpFoundation\Response, 1: array}
   *   The HTTP response and decoded document.
   */
  protected function get(string $path, array $query = [], ?User $actor = NULL, array $headers = []): array {
    $request = Request::create($path, 'GET', $query, [], [], $headers + [
      'HTTP_ACCEPT' => str_contains($path, '/georeport/') ? 'application/json' : 'application/vnd.api+json',
    ]);
    if ($actor !== NULL) {
      $uid = (int) $actor->id();
      $this->sessions[$uid] = $this->attachCookie($request, $actor, $this->sessions[$uid] ?? NULL);
    }
    $this->container->get('router.request_context')->fromRequest($request);
    $this->container->get('current_route_match')->resetRouteMatch();
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $response = $this->container->get('http_kernel')->handle($request);
    $this->container->get('kernel')->terminate($request, $response);
    return [$response, json_decode((string) $response->getContent(), TRUE, flags: JSON_THROW_ON_ERROR)];
  }

  /**
   * Asserts an ordinary or narrowed list page and its exact count.
   *
   * @param array{0: \Symfony\Component\HttpFoundation\Response, 1: array} $result
   *   The fetched collection.
   * @param list<\Drupal\node\Entity\Node> $reports
   *   Expected rows in order.
   * @param int $total
   *   Expected count across all pages.
   */
  protected function assertPage(array $result, array $reports, int $total): void {
    [$response, $document] = $result;
    $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame(array_map(static fn(Node $node): string => $node->uuid(), $reports), array_column($document['data'], 'id'));
    $this->assertSame($total, $document['meta']['count']);
  }

  /**
   * Returns the local module directory.
   */
  private function modulePath(string $name): string {
    return $this->container->get('extension.list.module')->getPath($name);
  }

  /**
   * Creates a Group workspace with an optional owning jurisdiction.
   */
  private function group(string $type, string $label, ?Group $city = NULL): Group {
    $values = ['type' => $type, 'label' => $label, 'uid' => 1, 'status' => TRUE];
    if ($city !== NULL) {
      $values['field_jurisdiction'] = $city->id();
    }
    $group = Group::create($values);
    $group->save();
    return $group;
  }

  /**
   * Joins an office with the shipped insider mapping and root sync.
   */
  private function staff(string $name, string $role, Group $office): User {
    $user = User::create(['name' => $name, 'status' => TRUE, 'roles' => [$role]]);
    $user->save();
    $office->addMember($user);
    return $user;
  }

}
