<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_nuxt\Kernel;

use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\jsonapi\Controller\EntityResource;
use Drupal\jsonapi\ResourceResponse;
use Drupal\markaspot_nuxt\JsonApi\MapPointsBuilder;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Request handling, refusals, limits and headers of mapPoints=1.
 */
#[Group('markaspot_nuxt')]
#[RunTestsInSeparateProcesses]
final class MapPointsHttpKernelTest extends MapPointsKernelTestBase {

  /**
   * Moderator of the root jurisdiction.
   */
  private UserInterface $moderator;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // The table varies by account, which the dynamic page cache considers not
    // worth storing. Let it store the table, or no test could show that the
    // map does not get a stored table.
    $config = $container->getParameter('renderer.config');
    $config['auto_placeholder_conditions'] = ['max-age' => 0, 'contexts' => [], 'tags' => []];
    $container->setParameter('renderer.config', $config);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->moderator = $this->account('moderator', ['moderator'], [[$this->rootJurisdiction, ['jur-moderator']]]);
    $root = $this->rootJurisdiction->id();
    $child = $this->childJurisdiction->id();
    $this->report('R-1', [
      'field_jurisdiction' => [$root],
      'created' => 1766650000,
      'field_geolocation' => ['lat' => 50.12345, 'lng' => 7.12345],
    ]);
    $this->report('R-2', ['field_jurisdiction' => [$root], 'status' => 0]);
    // Two jurisdictions: every join on the field returns two rows.
    $this->report('R-3', ['field_jurisdiction' => [$root, $child]]);
    $this->report('R-4', ['field_jurisdiction' => [$root, $child]]);
  }

  /**
   * The answer is plain JSON with real numbers and no request may store it.
   */
  public function testAnswerAndHeaders(): void {
    $category = (int) $this->category->id();
    $status = (int) $this->statusOpen->id();
    foreach ([1, 2] as $attempt) {
      $response = $this->get(['mapPoints' => '1', 'filter' => ['created' => '1766650000']], $this->moderator);
      $this->assertSame(200, $response->getStatusCode());
      $this->assertSame(
        '{"complete":true,"total":1,"withoutPosition":0,"points":[["R-1",50.12345,7.12345,' . $category . ',' . $status . ',1766650000,1]]}',
        $response->getContent(),
      );
      $this->assertSame('application/json', $response->headers->get('Content-Type'));
      $this->assertPrivate($response);
      $this->assertStringStartsWith('UNCACHEABLE', (string) $response->headers->get('X-Drupal-Dynamic-Cache'), "Request $attempt");
      $this->assertNull($response->getEtag());
    }

    // Requested fields, includes, sort and page change nothing.
    $plain = $this->map();
    $this->assertSame(4, $plain['total']);
    $extra = [
      'fields' => ['node--service_request' => 'request_id'],
      'sort' => '-created',
      'page' => ['offset' => '2', 'limit' => '1'],
    ];
    $this->assertSame($plain, $this->map($extra));
    $this->assertSame($plain, $this->map(['fields' => ['node--service_request' => '']]));
    $this->assertSame($plain, $this->map(['sort' => 'no_such_field']));
  }

  /**
   * A cached table never answers for the map, nor the map for the table.
   */
  public function testMapAndTableDoNotShareCachedAnswers(): void {
    $citizen = $this->account('citizen');
    $table = $this->get([], $citizen);
    $this->assertSame('MISS', $table->headers->get('X-Drupal-Dynamic-Cache'));
    $this->assertSame('HIT', $this->get([])->headers->get('X-Drupal-Dynamic-Cache'));
    $this->assertSame(['R-1', 'R-3', 'R-4'], $this->numbers($this->map()));
    $again = $this->get([]);
    $this->assertSame('HIT', $again->headers->get('X-Drupal-Dynamic-Cache'));
    $this->assertSame($table->getContent(), $again->getContent());

    // Without a cache a change of access counts immediately.
    $this->container->get('current_user')->setAccount(User::load(1));
    $this->report('R-5', ['field_jurisdiction' => [$this->rootJurisdiction->id()]]);
    $this->assertSame(['R-1', 'R-3', 'R-4', 'R-5'], $this->numbers($this->map([], $citizen)));
  }

  /**
   * Visitors without a session account get a 403, whatever they may list.
   */
  public function testAnonymousIsRefused(): void {
    $anonymous = new AnonymousUserSession();
    $this->assertSame(['R-1', 'R-3', 'R-4'], $this->tableAs($anonymous));
    foreach ([[], ['resourceVersion' => 'rel:latest-version'], ['filter' => ['created' => '1']]] as $query) {
      $this->assertRefused(403, $this->get(['mapPoints' => '1'] + $query, $anonymous));
    }
    // With a page cache maximum age Core marks a visitor's 403 as public.
    $this->config('system.performance')->set('cache.page.max_age', 300)->save();
    $this->assertStringContainsString('public', (string) $this->get('/jsonapi/user/user/no-such-user')->headers->get('Cache-Control'));
    $this->assertPrivate($this->get(['mapPoints' => '1'], $anonymous));
  }

  /**
   * Earlier revisions cannot be combined with the map.
   */
  public function testResourceVersionIsRejected(): void {
    foreach (['rel:latest-version', 'rel:working-copy', 'id:1', ''] as $version) {
      $this->assertRefused(400, $this->get(['mapPoints' => '1', 'resourceVersion' => $version], $this->moderator));
    }
  }

  /**
   * Without view access to a field of the points there is no answer.
   */
  public function testMissingFieldAccessIsRefused(): void {
    $this->assertCount(4, $this->map([], $this->moderator)['points']);

    // As shipped, but without the permission on the status.
    foreach (['anonymous', 'authenticated'] as $role) {
      Role::load($role)->revokePermission('view field_status')->save();
    }
    $this->assertRefused(403, $this->get(['mapPoints' => '1'], $this->moderator));
    // A right on one's own reports does not cover the others.
    Role::load('authenticated')->grantPermission('view own field_status')->save();
    $this->assertRefused(403, $this->get(['mapPoints' => '1'], $this->moderator));
    // While visitors may not view the status, staff may only view it in their
    // own jurisdictions. That depends on the report, so it does not suffice.
    Role::load('authenticated')->grantPermission('view field_status')->save();
    $this->assertRefused(403, $this->get(['mapPoints' => '1'], $this->moderator));
    Role::load('anonymous')->grantPermission('view field_status')->save();
    $this->assertCount(4, $this->map([], $this->moderator)['points']);

    foreach (['field_category', 'field_geolocation'] as $field) {
      FieldStorageConfig::loadByName('node', $field)->setThirdPartySetting('field_permissions', 'permission_type', 'custom')->save();
      $this->assertRefused(403, $this->get(['mapPoints' => '1'], $this->moderator));
      foreach (['anonymous', 'authenticated'] as $role) {
        Role::load($role)->grantPermission('view ' . $field)->save();
      }
      $this->assertCount(4, $this->map([], $this->moderator)['points']);
    }
  }

  /**
   * A field that only the owner of a report may view is never mapped.
   */
  public function testPrivateFieldIsRefused(): void {
    $role = Role::load('moderator');
    foreach (['field_category' => 'public', 'field_geolocation' => 'public', 'field_status' => 'custom'] as $field => $shipped) {
      $storage = FieldStorageConfig::loadByName('node', $field);
      $storage->setThirdPartySetting('field_permissions', 'permission_type', 'private')->save();
      $response = $this->get(['mapPoints' => '1'], $this->moderator);
      $this->assertRefused(403, $response);
      $this->assertStringContainsString("view access to $field", (string) $response->getContent());
      $role->grantPermission('access private fields')->save();
      $this->assertCount(4, $this->map()['points'], $field);
      $role->revokePermission('access private fields')->save();
      $storage->setThirdPartySetting('field_permissions', 'permission_type', $shipped)->save();
    }
    $this->assertCount(4, $this->map()['points']);
  }

  /**
   * A site without a field of the points gets a refusal that says so.
   */
  #[DataProvider('missingFields')]
  public function testMissingFieldIsRefused(string $field): void {
    if ($field === 'request_id') {
      $this->disableModules(['markaspot_request_id']);
    }
    else {
      FieldConfig::loadByName('node', 'service_request', $field)->delete();
    }
    $response = $this->get(['mapPoints' => '1'], $this->moderator);
    $this->assertRefused(403, $response);
    $this->assertStringContainsString("the field $field, which this site does not have", (string) $response->getContent());
  }

  /**
   * Provides fields a site may lack.
   *
   * @return array<string, array{string}>
   *   Field names.
   */
  public static function missingFields(): array {
    return [
      'request number' => ['request_id'],
      'position' => ['field_geolocation'],
      'jurisdiction' => ['field_jurisdiction'],
    ];
  }

  /**
   * Above the limit there is no subset, at the limit nothing is missing.
   */
  public function testLimit(): void {
    $this->container->get('markaspot_request_index.rebuilder')->drain();
    $this->container->get('markaspot_request_index.reader')->resetParity();
    $this->assertTrue($this->container->get('markaspot_request_index.reader')->isUsable());

    // Four reports, six joined rows.
    $this->useLimit(4);
    $answer = $this->map([], $this->moderator);
    $this->assertTrue($answer['complete']);
    $this->assertSame(4, $answer['total']);
    $this->assertSame(['R-1', 'R-2', 'R-3', 'R-4'], $this->numbers($answer));

    $this->useLimit(3);
    $this->assertSame(
      '{"complete":false,"total":null,"withoutPosition":null,"points":[]}',
      $this->get(['mapPoints' => '1'])->getContent(),
    );
    // The limit counts what the account may read, not what exists.
    $this->assertSame(['R-1', 'R-3', 'R-4'], $this->numbers($this->map([], $this->account('citizen'))));
  }

  /**
   * The shipped limit answers 10,000 reports in full and refuses 10,001.
   */
  public function testShippedLimit(): void {
    $administrator = $this->account('administrator', ['administrator']);
    $this->bulkReports(MapPointsBuilder::MAX_POINTS - 3);
    $answer = $this->map([], $administrator);
    $this->assertTrue($answer['complete']);
    $this->assertSame(10000, $answer['total']);
    // The bulk rows carry no position.
    $this->assertSame(9997, $answer['withoutPosition']);
    $this->assertSame(['R-1', 'R-3', 'R-4'], $this->numbers($answer));

    $this->bulkReports(1, 200000);
    $this->assertSame(
      ['complete' => FALSE, 'total' => NULL, 'withoutPosition' => NULL, 'points' => []],
      $this->map(),
    );
    // A filter that narrows the hits brings the points back.
    $this->assertSame(['R-1'], $this->numbers($this->map(['filter' => ['request_id' => 'R-1']])));
  }

  /**
   * Malformed parameters are answered like in the table.
   *
   * @param int $status
   *   Status of the table.
   * @param array<string, mixed> $query
   *   Query parameters.
   */
  #[DataProvider('malformedParameters')]
  public function testMalformedParametersAnswerLikeTheTable(int $status, array $query): void {
    $account = $status === 403
      ? $this->moderator
      : $this->account('administrator', ['administrator'], [[$this->rootJurisdiction, []]]);
    $table = $this->get($query, $account);
    // Core remembers half of a failed lookup of a config entity's fields for
    // the rest of the process; a second request starts without that.
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    $map = $this->get(['mapPoints' => '1'] + $query);
    $this->assertSame($status, $table->getStatusCode(), (string) $table->getContent());
    $this->assertSame($status, $map->getStatusCode(), (string) $map->getContent());
    $detail = static fn(Response $response): string => json_decode((string) $response->getContent(), TRUE)['errors'][0]['detail'];
    $this->assertSame($detail($table), $detail($map));
    $this->assertNotSame('HIT', $this->get(['mapPoints' => '1'])->headers->get('X-Drupal-Dynamic-Cache'));
    $this->assertSame(4, $this->map()['total'], 'A rejected request does not stick.');
  }

  /**
   * Provides parameters the table rejects.
   *
   * @return array<string, array{int, array<string, mixed>}>
   *   Expected status and query parameters.
   */
  public static function malformedParameters(): array {
    return [
      'unknown filter field' => [400, ['filter' => ['no_such_field' => '1']]],
      'unknown operator' => [
        400,
        ['filter' => ['x' => ['condition' => ['path' => 'title', 'operator' => 'NOPE', 'value' => '1']]]],
      ],
      'config entity filter' => [400, ['filter' => ['uid.roles.label' => 'x']]],
      'filter without field access' => [403, ['filter' => ['uid.roles.label' => 'x']]],
      'sort' => [400, ['sort' => ['x' => ['direction' => 'ASC']]]],
      'page' => [400, ['page' => 'x']],
    ];
  }

  /**
   * Only the string "1" switches the answer, and only for reports.
   */
  public function testEveryOtherRequestKeepsItsAnswer(): void {
    $this->container->get('current_user')->setAccount($this->moderator);
    $queries = [
      'none' => [],
      'filter, sort, page' => ['filter' => ['status' => '1'], 'sort' => '-created', 'page' => ['limit' => '2']],
      'count' => ['countCap' => '2', 'skipCount' => '1'],
      'zero' => ['mapPoints' => '0'],
      'empty' => ['mapPoints' => ''],
      'true' => ['mapPoints' => 'true'],
      'leading zero' => ['mapPoints' => '01'],
      'space' => ['mapPoints' => ' 1'],
      'array' => ['mapPoints' => ['1']],
      'other case' => ['mappoints' => '1', 'MapPoints' => '1'],
    ];
    foreach ($queries as $label => $query) {
      $this->assertSameAsParent('node', 'service_request', self::PATH, $query, $label);
    }
    $this->assertSameAsParent('taxonomy_term', 'service_category', '/jsonapi/taxonomy_term/service_category', ['mapPoints' => '1'], 'categories');
    $query = ['mapPoints' => '1', 'resourceVersion' => 'rel:latest-version'];
    $this->assertSameAsParent('group', 'jur', '/jsonapi/group/jur', $query, 'jurisdictions');

    $response = $this->get('/jsonapi/taxonomy_term/service_category?mapPoints=1');
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame('application/vnd.api+json', $response->headers->get('Content-Type'));
    $response = $this->get(['mapPoints' => ['1']]);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame('application/vnd.api+json', $response->headers->get('Content-Type'));
  }

  /**
   * Compares the controller with Core's own collection method.
   *
   * @param string $entity_type
   *   Entity type.
   * @param string $bundle
   *   Bundle.
   * @param string $path
   *   Collection path.
   * @param array<string, mixed> $query
   *   Query parameters.
   * @param string $label
   *   Label of the case.
   */
  private function assertSameAsParent(string $entity_type, string $bundle, string $path, array $query, string $label): void {
    $resource = $this->container->get('jsonapi.entity_resource');
    $type = $this->container->get('jsonapi.resource_type.repository')->get($entity_type, $bundle);
    $parent = new \ReflectionMethod(EntityResource::class, 'getCollection');
    $answers = [];
    $calls = [
      'parent' => fn(Request $request) => $parent->invoke($resource, $type, $request),
      'shipped' => fn(Request $request) => $resource->getCollection($type, $request),
    ];
    foreach ($calls as $source => $call) {
      $stack = $this->container->get('request_stack');
      $request = Request::create($path, 'GET', $query);
      $request->setSession($stack->getCurrentRequest()->getSession());
      $stack->push($request);
      try {
        $response = $call($request);
      }
      finally {
        $stack->pop();
      }
      $this->assertInstanceOf(ResourceResponse::class, $response, $label);
      $this->assertInstanceOf(CacheableDependencyInterface::class, $response->getCacheableMetadata());
      $headers = $response->headers->all();
      unset($headers['date']);
      $data = $response->getResponseData();
      $answers[$source] = [
        'status' => $response->getStatusCode(),
        'headers' => $headers,
        'contexts' => $response->getCacheableMetadata()->getCacheContexts(),
        'tags' => $response->getCacheableMetadata()->getCacheTags(),
        'max-age' => $response->getCacheableMetadata()->getCacheMaxAge(),
        'rows' => array_map(static fn(object $object): string => $object->getId(), $data->getData()->toArray()),
        'meta' => $data->getMeta(),
        'links' => array_keys(iterator_to_array($data->getLinks())),
      ];
    }
    $this->assertNotSame([], $answers['parent']['rows'], $label);
    $this->assertSame($answers['parent'], $answers['shipped'], $label);
  }

  /**
   * Asserts a JSON:API error without any point.
   */
  private function assertRefused(int $status, Response $response): void {
    $this->assertSame($status, $response->getStatusCode(), (string) $response->getContent());
    $document = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertArrayHasKey('errors', $document);
    $this->assertArrayNotHasKey('points', $document);
    $this->assertStringNotContainsString('R-1', (string) $response->getContent());
    $cache_control = (string) $response->headers->get('Cache-Control');
    $this->assertStringContainsString('private', $cache_control);
    $this->assertMatchesRegularExpression('/no-store|no-cache/', $cache_control);
    $this->assertStringNotContainsString('public', $cache_control);
    $this->assertNotSame('HIT', $response->headers->get('X-Drupal-Dynamic-Cache'));
  }

  /**
   * Asserts Cache-Control: private, no-store, in any order.
   */
  private function assertPrivate(Response $response): void {
    $directives = array_map('trim', explode(',', (string) $response->headers->get('Cache-Control')));
    sort($directives);
    $this->assertSame(['no-store', 'private'], $directives);
  }

  /**
   * Returns the table of an account.
   */
  private function tableAs(AnonymousUserSession $account): array {
    $this->container->get('current_user')->setAccount($account);
    return $this->table([]);
  }

  /**
   * Replaces the limit of the map answer.
   */
  private function useLimit(int $limit): void {
    $this->container->set('markaspot_nuxt.map_points_builder', new MapPointsBuilder(
      $this->container->get('entity_type.manager'),
      $this->container->get('entity_field.manager'),
      $this->container->get('database'),
      $this->container->get('current_user'),
      $this->container->get('markaspot_nuxt.feature_scope_resolver'),
      $limit,
    ));
  }

}
