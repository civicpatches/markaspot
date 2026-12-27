<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_open311\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Database\Database;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupInterface;
use Drupal\group\Entity\GroupRole;
use Drupal\group\Entity\GroupType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\markaspot_open311\Service\ReportPointsBuilder;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\rest\Entity\RestResourceConfig;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\services_api_key_auth\Entity\ApiKey;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group as TestGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Tests the map points endpoint over HTTP under real group grants.
 *
 * The expected reports are spelled out instead of derived from the request
 * list, so that a mistake in the shared query code cannot hide itself.
 */
#[TestGroup('markaspot_open311')]
#[RunTestsInSeparateProcesses]
final class GeoreportPointsHttpKernelTest extends KernelTestBase {

  private const KEY = 'points-test-key-plain';
  private const PATH = '/georeport/v2/points.json';
  private const EMPTY_BODY = '{"total":0,"complete":true,"categories":{},"statuses":{},"points":[]}';

  /**
   * The public reports of the open jurisdiction, newest first.
   */
  private const PUBLIC_IDS = ['CHILD-1', 'PLAIN-1', 'BARE-1', 'DISABLED-1', 'DRAFTNAME-1', 'PUB-1'];

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'field_permissions', 'file', 'filter', 'text',
    'node', 'taxonomy', 'language', 'serialization', 'rest', 'token',
    'page_cache', 'dynamic_page_cache', 'color_field', 'geolocation',
    'entity', 'flexible_permissions', 'group', 'gnode',
    'services_api_key_auth', 'markaspot_validation', 'markaspot_request_id',
    'markaspot_group', 'markaspot_nuxt', 'markaspot_open311',
    'address', 'search_api', 'search_api_db',
  ];

  /**
   * The shipped search index holds settings Search API has no schema for.
   *
   * @var string[]
   */
  protected static $configSchemaCheckerExclusions = ['search_api.index.service_requests'];

  /**
   * The account behind the plain key.
   */
  private UserInterface $keyAccount;

  /**
   * Jurisdictions keyed by their role in the fixture.
   *
   * @var array<string, \Drupal\group\Entity\GroupInterface>
   */
  private array $jurisdictions = [];

  /**
   * Taxonomy term IDs keyed by their role in the fixture.
   *
   * @var array<string, int>
   */
  private array $terms = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'node', 'taxonomy_term', 'group', 'group_relationship', 'group_config_wrapper'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'field', 'filter', 'node', 'language', 'group', 'services_api_key_auth']);
    ConfigurableLanguage::createFromLangcode('de')->save();
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $settings = Yaml::decode((string) file_get_contents(
      $this->container->get('extension.list.module')->getPath('markaspot_open311') . '/config/install/markaspot_open311.settings.yml'
    ));
    unset($settings['_core']);
    $this->config('markaspot_open311.settings')->setData($settings)->save();
    RestResourceConfig::create([
      'id' => 'georeport_request_index_resource',
      'plugin_id' => 'georeport_request_index_resource',
      'granularity' => 'method',
      'configuration' => [
        'GET' => [
          'supported_formats' => ['json'],
          'supported_auth' => ['api_key_auth', 'cookie'],
        ],
      ],
    ])->save();

    NodeType::create(['type' => 'service_request', 'name' => 'Service Request'])->save();
    $this->createFields();
    $this->createGroupTypes();
    Role::load('authenticated')
      ->grantPermission('access content')
      ->grantPermission('access open311 extension')
      ->grantPermission('restful get georeport_request_index_resource')
      ->save();

    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    $root = User::create(['uid' => 1, 'name' => 'root', 'status' => 1]);
    $root->save();
    $this->container->get('current_user')->setAccount($root);
    $this->keyAccount = User::create(['name' => 'api_user', 'status' => 1]);
    $this->keyAccount->save();
    $this->createKey('plain', self::KEY, $this->keyAccount);

    $this->createJurisdictions();
    $this->createTerms();
    $this->createReports();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * The response holds exactly the documented keys and the public reports.
   */
  public function testResponseHoldsOnlyPublicReports(): void {
    $response = $this->getPoints();
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame('application/json', $response->headers->get('Content-Type'));
    $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
    $this->assertSame('UNCACHEABLE (request policy)', $response->headers->get('X-Drupal-Cache'));

    [
      'full' => $full,
      'draft_name' => $draftName,
      'disabled' => $disabled,
      'plain' => $plain,
      'open' => $open,
      'closed' => $closed,
    ] = $this->terms;
    $expected = [
      'total' => 6,
      'complete' => TRUE,
      'categories' => [
        $full => ['name' => 'Street light', 'color' => '#111111', 'icon' => 'i-lucide-lamp'],
        $plain => ['name' => 'Other', 'color' => '', 'icon' => ''],
        $disabled => ['name' => 'Winter service', 'color' => '#333333', 'icon' => 'i-lucide-snowflake'],
        $draftName => ['name' => 'Road damage', 'color' => '#222222', 'icon' => 'i-lucide-road'],
      ],
      'statuses' => [
        $open => ['name' => 'In progress', 'color' => '#AA0000', 'icon' => 'i-lucide-clock', 'state' => 'open'],
        $closed => ['name' => 'Solved', 'color' => '#00AA00', 'icon' => 'i-lucide-check', 'state' => 'closed'],
      ],
      'points' => [
        ['CHILD-1', 51.5, 6.5, $full, $open, 1700000600],
        // Same creation time: the higher node ID comes first.
        ['PLAIN-1', 51.4, 6.4, $plain, $closed, 1700000400],
        ['BARE-1', -33.25, -70.5, NULL, NULL, 1700000400],
        ['DISABLED-1', 51.3, 6.3, $disabled, $closed, 1700000300],
        ['DRAFTNAME-1', 51.2, 6.2, $draftName, $open, 1700000200],
        ['PUB-1', 52.37403, 4.88969, $full, $open, 1700000100],
      ],
    ];
    $this->assertSame($expected, $this->decode($response));
    $this->assertSame((new JsonResponse($expected))->getContent(), $response->getContent());
  }

  /**
   * A report that is withdrawn after the visibility query stays away.
   */
  public function testValuesAreReadFromPublicReportsOnly(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $reports = $storage->loadByProperties(['request_id' => ['PUB-1', 'PLAIN-1']]);
    $this->assertCount(2, $reports);
    $load = new \ReflectionMethod(ReportPointsBuilder::class, 'loadPoints');
    $builder = $this->createBuilder(ReportPointsBuilder::MAX_POINTS);
    $this->assertCount(2, $load->invoke($builder, array_keys($reports)));

    foreach ($reports as $report) {
      if ($report->get('request_id')->value === 'PUB-1') {
        $report->setUnpublished()->save();
      }
    }
    $this->assertSame(['PLAIN-1'], array_column($load->invoke($builder, array_keys($reports)), 0));
  }

  /**
   * Privileged key accounts see drafts in the list, never on the map.
   */
  #[DataProvider('providerPrivilegedAccounts')]
  public function testPrivilegedKeysReceiveNoDrafts(bool $root): void {
    if ($root) {
      $account = User::load(1);
    }
    else {
      Role::create(['id' => 'staff', 'label' => 'Staff'])
        ->grantPermission('access open311 advanced properties')
        ->save();
      $account = User::create(['name' => 'staff', 'status' => 1, 'roles' => ['staff']]);
      $account->save();
    }
    $this->addMember($this->jurisdictions['open'], $account);
    $this->addMember($this->jurisdictions['child'], $account);
    $this->createKey('privileged', 'points-test-key-privileged', $account);

    $list = $this->listReports('points-test-key-privileged');
    $this->assertArrayHasKey('DRAFT-1', $list, 'The account can read the draft.');
    $this->assertSame(self::PUBLIC_IDS, $this->pointIds($this->getPoints(key: 'points-test-key-privileged')));
  }

  /**
   * Accounts that createNodeQuery() does not limit to published reports.
   */
  public static function providerPrivilegedAccounts(): array {
    return ['uid 1' => [TRUE], 'advanced properties' => [FALSE]];
  }

  /**
   * Restricted and unknown jurisdictions look empty, as in the list.
   */
  #[DataProvider('providerUnreadableJurisdictions')]
  public function testUnreadableJurisdictionsAreEmpty(string $jurisdiction): void {
    $id = isset($this->jurisdictions[$jurisdiction])
      ? (string) $this->jurisdictions[$jurisdiction]->id()
      : $jurisdiction;

    $response = $this->getPoints($id);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame(self::EMPTY_BODY, (string) $response->getContent());
    $this->assertSame([], $this->listReports(self::KEY, $id));
  }

  /**
   * Jurisdictions whose reports a key must not read.
   */
  public static function providerUnreadableJurisdictions(): array {
    return [
      'blocked' => ['blocked'],
      'form only' => ['form_only'],
      'signed-in only' => ['authenticated'],
      'unknown ID' => ['999999'],
      'unknown slug' => ['nowhere'],
    ];
  }

  /**
   * Terms that no longer exist look the same as in the list.
   */
  public function testDeletedTermsStayNeutral(): void {
    Term::load($this->terms['full'])->delete();
    Term::load($this->terms['closed'])->delete();

    $payload = $this->decode($this->getPoints());
    $this->assertSame(self::PUBLIC_IDS, array_column($payload['points'], 0));
    $this->assertSame(['name' => NULL, 'color' => '', 'icon' => ''], $payload['categories'][$this->terms['full']]);
    $this->assertSame(
      ['name' => '', 'color' => '', 'icon' => '', 'state' => 'closed'],
      $payload['statuses'][$this->terms['closed']],
    );

    $list = $this->listReports(self::KEY);
    $this->assertNull($list['PUB-1']['service_name']);
    $this->assertSame('', $list['PUB-1']['extended_attributes']['markaspot']['category_hex']);
    $this->assertSame('', $list['PLAIN-1']['extended_attributes']['markaspot']['status_descriptive_name']);
    $this->assertSame('closed', $list['PLAIN-1']['status']);
  }

  /**
   * A child jurisdiction only shows its own reports.
   */
  public function testChildJurisdictionShowsOwnReports(): void {
    $this->assertSame(['CHILD-1'], $this->pointIds($this->getPoints((string) $this->jurisdictions['child']->id())));
  }

  /**
   * A key cannot read a jurisdiction its account does not belong to.
   */
  public function testForeignKeyIsRefused(): void {
    $foreign = (string) $this->jurisdictions['foreign']->id();
    $this->assertSame(403, $this->getPoints($foreign)->getStatusCode());
    $this->assertSame(403, $this->get('/georeport/v2/requests.json?jurisdiction_id=' . $foreign, self::KEY)->getStatusCode());

    $stranger = User::create(['name' => 'stranger', 'status' => 1]);
    $stranger->save();
    $this->addMember($this->jurisdictions['foreign'], $stranger);
    $this->createKey('stranger', 'points-test-key-stranger', $stranger);
    $this->assertSame(403, $this->getPoints(key: 'points-test-key-stranger')->getStatusCode());
    $this->assertSame(['FOREIGN-1'], $this->pointIds($this->getPoints($foreign, 'points-test-key-stranger')));
  }

  /**
   * Only an API key without a session opens the endpoint.
   */
  public function testOnlyApiKeysAreAccepted(): void {
    $path = self::PATH . '?jurisdiction_id=' . $this->jurisdictions['open']->id();
    $list = '/georeport/v2/requests.json?jurisdiction_id=' . $this->jurisdictions['open']->id();
    Role::load('anonymous')
      ->grantPermission('access content')
      ->grantPermission('access open311 extension')
      ->grantPermission('restful get georeport_request_index_resource')
      ->save();
    $this->assertSame(200, $this->getPoints()->getStatusCode());

    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $this->assertSame(200, $this->get($list)->getStatusCode());
    $this->assertSame(200, $this->getWithSession($list)->getStatusCode());

    foreach ([
      'anonymous' => $this->get($path),
      'unknown key' => $this->get($path, 'unknown-key'),
      'session' => $this->getWithSession($path),
      'session and key' => $this->getWithSession($path, self::KEY),
    ] as $caller => $response) {
      $this->assertSame(403, $response->getStatusCode(), $caller);
      $this->assertSame('no-store, private', $response->headers->get('Cache-Control'), $caller);
    }
  }

  /**
   * The key account needs the permissions the list asks for.
   */
  #[DataProvider('providerRequiredPermissions')]
  public function testKeyAccountNeedsListPermissions(string $permission): void {
    Role::load('authenticated')->revokePermission($permission)->save();
    $this->assertSame(403, $this->getPoints()->getStatusCode());
  }

  /**
   * Permissions without which the list hides reports or their extensions.
   */
  public static function providerRequiredPermissions(): array {
    return [
      'list' => ['restful get georeport_request_index_resource'],
      'extensions' => ['access open311 extension'],
    ];
  }

  /**
   * Names, colors, icons and states equal those of the request list.
   */
  #[DataProvider('providerLanguages')]
  public function testTermsMatchTheRequestList(?string $langcode, array $names): void {
    $query = $langcode === NULL ? '' : '&langcode=' . $langcode;
    $payload = $this->decode($this->getPoints(query: $query));
    foreach ($names as $term => $name) {
      $terms = in_array($term, ['open', 'closed'], TRUE) ? 'statuses' : 'categories';
      $this->assertSame($name, $payload[$terms][$this->terms[$term]]['name'], $term);
    }
    $this->assertStringNotContainsString('Secret draft', (string) json_encode($payload));

    $list = array_filter(
      $this->listReports(self::KEY, NULL, $query),
      static fn(array $report): bool => isset($report['lat'], $report['long']),
    );
    $this->assertEqualsCanonicalizing(self::PUBLIC_IDS, array_keys($list));
    foreach ($payload['points'] as [$id, $lat, $long, $category, $status, $created]) {
      $report = $list[$id];
      $extended = $report['extended_attributes']['markaspot'];
      $this->assertSame([$report['lat'], $report['long']], [$lat, $long], $id);
      $this->assertSame(strtotime($report['requested_datetime']), $created, $id);
      if ($category === NULL) {
        $this->assertArrayNotHasKey('service_name', $report);
        $this->assertArrayNotHasKey('category_hex', $extended);
      }
      else {
        $this->assertSame([
          'name' => $report['service_name'],
          'color' => $extended['category_hex'],
          'icon' => $extended['category_icon'],
        ], $payload['categories'][$category], $id);
      }
      if ($status === NULL) {
        $this->assertArrayNotHasKey('status_descriptive_name', $extended);
      }
      else {
        $this->assertSame([
          'name' => $extended['status_descriptive_name'],
          'color' => $extended['status_hex'],
          'icon' => $extended['status_icon'],
          'state' => $report['status'],
        ], $payload['statuses'][$status], $id);
      }
    }
  }

  /**
   * Languages with a translation, without one, and the site default.
   */
  public static function providerLanguages(): array {
    $default = [
      'full' => 'Street light',
      'draft_name' => 'Road damage',
      'disabled' => 'Winter service',
      'open' => 'In progress',
      'closed' => 'Solved',
    ];
    return [
      'site default' => [NULL, $default],
      'unknown' => ['xx', $default],
      'untranslated' => ['fr', $default],
      'translated' => ['de', [
        'full' => 'Straßenlicht',
        // Its translation is unpublished.
        'draft_name' => 'Road damage',
        'disabled' => 'Winter service',
        'open' => 'In Arbeit',
        'closed' => 'Solved',
      ],
      ],
    ];
  }

  /**
   * Parameters of the request list and internal markers change nothing.
   */
  public function testOtherParametersAreIgnored(): void {
    $expected = (string) $this->getPoints()->getContent();
    $foreign = $this->jurisdictions['foreign']->id();
    foreach ([
      'id=DRAFT-1',
      'nids=1',
      'q=',
      'q=%20%09',
      'limit=1&offset=1&page=2',
      'cursor=abc&sort=created',
      'status=closed',
      'service_code=1',
      'bbox=0,0,1,1',
      'start_date=2030-01-01&updated=2030-01-01',
      'extensions=true&full=1&fields=body&meta=true&debug=1',
      'group_filter=1&org_id=1&group_id=1',
      "gid=$foreign&jurisdiction=$foreign",
      'field_status=999',
      '_extensions_summary=1&_omit_permissions=1&_jurisdiction_read_scope=1',
      '_request_list_sort=1&_request_list_pagination=1&_request_list_total=7',
      '_format=xml',
      'langcode[]=de',
    ] as $parameters) {
      $response = $this->getPoints(query: '&' . $parameters);
      $this->assertSame(200, $response->getStatusCode(), $parameters);
      $this->assertSame($expected, (string) $response->getContent(), $parameters);
    }
  }

  /**
   * The jurisdiction is mandatory and has no aliases.
   */
  public function testJurisdictionIsRequired(): void {
    $id = $this->jurisdictions['open']->id();
    foreach ([
      '',
      '?jurisdiction_id=',
      '?jurisdiction_id=%20',
      "?jurisdiction_id[]=$id",
      "?gid=$id",
      "?jurisdiction=$id",
    ] as $query) {
      $response = $this->get(self::PATH . $query, self::KEY);
      $this->assertSame(400, $response->getStatusCode(), $query);
      $this->assertSame('no-store, private', $response->headers->get('Cache-Control'), $query);
    }
  }

  /**
   * Above the limit the response has the total but no points.
   */
  public function testLimit(): void {
    $this->assertSame(10000, ReportPointsBuilder::MAX_POINTS);

    $atLimit = $this->buildWithLimit(6);
    $this->assertTrue($atLimit['complete']);
    $this->assertSame(6, $atLimit['total']);
    $this->assertSame(self::PUBLIC_IDS, array_column($atLimit['points'], 0));

    $aboveLimit = $this->buildWithLimit(5);
    $this->assertSame(
      '{"total":6,"complete":false,"categories":{},"statuses":{},"points":[]}',
      json_encode($aboveLimit),
    );
    $this->assertSame(6, $this->buildWithLimit(1)['total']);
    // A search would fail here, because there is no index to search in.
    $this->assertEquals($aboveLimit, $this->buildWithLimit(5, 'light'));
  }

  /**
   * Points and searches leave the rate limit of the list alone.
   */
  public function testRateLimitIsSeparateFromTheList(): void {
    $this->config('markaspot_open311.settings')->set('rate_limit.threshold', 2)->save();
    $list = '/georeport/v2/requests.json?jurisdiction_id=' . $this->jurisdictions['open']->id();

    $this->assertSame(200, $this->get($list, self::KEY)->getStatusCode());
    foreach (['', '', '', '&q=PUB-1', '&q=PUB-1', '&q=PUB-1'] as $query) {
      $this->assertSame(200, $this->getPoints(query: $query)->getStatusCode());
    }
    $this->assertSame(200, $this->get($list, self::KEY)->getStatusCode());
    $this->assertSame(429, $this->get($list, self::KEY)->getStatusCode());
    $this->assertSame(200, $this->getPoints()->getStatusCode());
    $this->assertSame(200, $this->getPoints(query: '&q=PUB-1')->getStatusCode());
  }

  /**
   * Points and searches have a fixed limit per minute each.
   */
  #[DataProvider('providerRateLimits')]
  public function testRateLimits(string $event, int $limit, string $query, string $otherQuery): void {
    $this->config('markaspot_open311.settings')->set('rate_limit.window', 3600)->save();
    for ($i = 1; $i < $limit; $i++) {
      $this->container->get('flood')->register($event, 60, (string) $this->keyAccount->id());
    }
    $this->assertSame(200, $this->getPoints(query: $query)->getStatusCode());

    $response = $this->getPoints(query: $query);
    $this->assertSame(429, $response->getStatusCode());
    $this->assertEqualsWithDelta(75, (int) $response->headers->get('Retry-After'), 15);
    $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
    $this->assertSame(200, $this->getPoints(query: $otherQuery)->getStatusCode());
  }

  /**
   * The flood events of the endpoint with their limits.
   */
  public static function providerRateLimits(): array {
    return [
      'all points' => ['georeport_api_points', 600, '', '&q=PUB-1'],
      'blank search' => ['georeport_api_points', 600, '&q=%20', '&q=PUB-1'],
      'search' => ['georeport_api_points_search', 60, '&q=PUB-1', ''],
    ];
  }

  /**
   * A search finds the public texts, also without permission to view them.
   */
  public function testSearchReturnsTheMatchingPoints(): void {
    $this->installSearch();
    $located = ['field_geolocation' => ['lat' => 50.5, 'lng' => 7.5]];
    // The title is made of the category and the request ID.
    $this->createReport('open', 'TITLE-1', 1700001000, $located + ['field_category' => $this->terms['unused']]);
    $this->createReport('open', 'BODY-1', 1700001000, $located + [
      'body' => 'A bench has no seat.',
      'field_category' => $this->terms['plain'],
    ]);
    $this->createReport('open', 'STREET-1', 1700001000, $located + [
      'field_address' => ['country_code' => 'DE', 'address_line1' => 'Lindenallee 5'],
    ]);
    $this->createReport('open', 'POSTAL-1', 1700001000, $located + [
      'field_address' => ['country_code' => 'DE', 'postal_code' => '54321'],
    ]);
    $this->indexReports();
    $this->assertFalse($this->keyAccount->hasPermission('view field_address'));

    foreach (['unused' => 'TITLE-1', 'Bench' => 'BODY-1', 'linden' => 'STREET-1', '54321' => 'POSTAL-1'] as $word => $id) {
      $this->assertSame([$id], $this->pointIds($this->getPoints(query: '&q=' . $word)), (string) $word);
    }
    $this->assertSame([
      'total' => 1,
      'complete' => TRUE,
      'categories' => [$this->terms['plain'] => ['name' => 'Other', 'color' => '', 'icon' => '']],
      'statuses' => [],
      'points' => [['BODY-1', 50.5, 7.5, $this->terms['plain'], NULL, 1700001000]],
    ], $this->decode($this->getPoints(query: '&q=bench%20seat')));
    // Several hits keep the order of all points.
    $this->assertSame(['STREET-1', 'CHILD-1', 'PUB-1'], $this->pointIds($this->getPoints(query: '&q=street')));
    $this->assertSame(self::EMPTY_BODY, (string) $this->getPoints(query: '&q=elephant')->getContent());
  }

  /**
   * A search returns all hits, however many there are.
   */
  public function testSearchHasNoLimitOfItsOwn(): void {
    $this->installSearch();
    for ($i = 1; $i <= 101; $i++) {
      $this->createReport('open', 'MANY-' . $i, 1700001000 + $i, [
        'body' => 'giraffe',
        'field_geolocation' => ['lat' => 50.5, 'lng' => 7.5],
      ]);
    }
    $this->indexReports();

    $payload = $this->decode($this->getPoints(query: '&q=giraffe'));
    $this->assertSame([101, TRUE], [$payload['total'], $payload['complete']]);
    $this->assertCount(101, $payload['points']);
  }

  /**
   * A search only looks at the public texts of the public reports.
   */
  #[DataProvider('providerSearchAccounts')]
  public function testSearchNeverLeavesThePublicTexts(string $caller): void {
    $this->installSearch();
    $located = ['langcode' => 'en', 'field_geolocation' => ['lat' => 50.5, 'lng' => 7.5]];
    $this->createReport('open', 'HIT-1', 1700001000, ['body' => 'giraffe'] + $located);
    $this->createReport('open', 'HIDDEN-DRAFT', 1700001000, ['body' => 'giraffe', 'status' => 0] + $located);
    $this->createReport('open', 'HIDDEN-NOPLACE', 1700001000, ['body' => 'giraffe']);
    $this->createReport('foreign', 'HIDDEN-FOREIGN', 1700001000, ['body' => 'giraffe'] + $located);
    $this->createReport('blocked', 'HIDDEN-BLOCKED', 1700001000, ['body' => 'giraffe'] + $located);
    $this->createReport('open', 'HIDDEN-MAIL', 1700001000, ['field_e_mail' => 'giraffe@example.org'] + $located);
    foreach (['HIT-TRANSLATION' => 1, 'HIDDEN-TRANSLATION' => 0] as $id => $status) {
      $this->createReport('open', $id, 1700000900, $located)->addTranslation('de', [
        'title' => 'Translated',
        'body' => 'giraffe',
        'status' => $status,
        'request_id' => $id,
        'field_jurisdiction' => $this->jurisdictions['open']->id(),
        'created' => 1700000900,
        'changed' => 1700000900,
      ])->save();
    }
    $this->indexReports();

    $key = self::KEY;
    if ($caller !== 'plain') {
      $key = 'points-test-key-privileged';
      $account = User::load(1);
      // The search index hides drafts of others from everyone but uid 1.
      $found = ['HIDDEN-MAIL', 'HIDDEN-DRAFT', 'HIDDEN-TRANSLATION'];
      if ($caller === 'staff') {
        $found = ['HIDDEN-MAIL'];
        Role::create(['id' => 'staff', 'label' => 'Staff'])
          ->grantPermission('access open311 advanced properties')
          ->grantPermission('view field_e_mail')
          ->save();
        $account = User::create(['name' => 'staff', 'status' => 1, 'roles' => ['staff']]);
        $account->save();
      }
      $this->addMember($this->jurisdictions['open'], $account);
      $this->addMember($this->jurisdictions['child'], $account);
      $this->createKey('privileged', $key, $account);

      $list = $this->listReports($key, NULL, '&q=giraffe');
      foreach ($found as $id) {
        $this->assertArrayHasKey($id, $list, 'The account finds the report in the list.');
      }
      $this->assertArrayHasKey('HIDDEN-DRAFT', $this->listReports($key), 'The account can read the draft.');
    }

    $this->assertSame(['HIT-1', 'HIT-TRANSLATION'], $this->pointIds($this->getPoints(key: $key, query: '&q=giraffe')));
    $this->assertSame(self::EMPTY_BODY, (string) $this->getPoints((string) $this->jurisdictions['blocked']->id(), $key, '&q=giraffe')->getContent());
  }

  /**
   * Key accounts with the usual, wide and unlimited permissions.
   */
  public static function providerSearchAccounts(): array {
    return ['plain' => ['plain'], 'staff' => ['staff'], 'uid 1' => ['root']];
  }

  /**
   * An input that equals a request ID returns that report only.
   */
  public function testSearchByRequestId(): void {
    $this->installSearch();
    // Its title and ID contain the other ID.
    $this->createReport('open', 'PUB-12', 1700001000, ['field_geolocation' => ['lat' => 50.5, 'lng' => 7.5]]);
    $this->indexReports();

    foreach (['PUB-1', '%23PUB-1', '%20PUB-1%20'] as $search) {
      $this->assertSame(['PUB-1'], $this->pointIds($this->getPoints(query: '&q=' . $search)), $search);
    }
    $this->assertSame(['PUB-12', 'PUB-1'], $this->pointIds($this->getPoints(query: '&q=PUB')));
    foreach (['DRAFT-1', 'FOREIGN-1', 'BOTH-1'] as $hidden) {
      $this->assertSame(self::EMPTY_BODY, (string) $this->getPoints(query: '&q=' . $hidden)->getContent(), $hidden);
    }
  }

  /**
   * Input without a usable word matches nothing instead of everything.
   */
  public function testUnsearchableInputMatchesNothing(): void {
    $this->installSearch();
    $this->indexReports();
    foreach (['ab', '%25%25', '_', 'a b c', '000', '①②③'] as $search) {
      $response = $this->getPoints(query: '&q=' . $search);
      $this->assertSame(200, $response->getStatusCode(), $search);
      $this->assertSame(self::EMPTY_BODY, (string) $response->getContent(), $search);
    }
  }

  /**
   * An invalid search is refused instead of answered with all points.
   */
  public function testInvalidSearchIsRefused(): void {
    foreach (['q[]=light', 'q[a]=light', 'q[]=', 'q=%FF%FEabc'] as $query) {
      $response = $this->getPoints(query: '&' . $query);
      $this->assertSame(400, $response->getStatusCode(), $query);
      $this->assertSame('no-store, private', $response->headers->get('Cache-Control'), $query);
    }
  }

  /**
   * Without a search index only request IDs can be found.
   */
  public function testSearchWithoutIndex(): void {
    $this->assertFalse($this->container->get('markaspot_open311.search_api_query')->isAvailable());
    $this->assertSearchIsUnavailable('light');
    $this->assertSearchIsUnavailable('PUB-99');
    $this->assertSame(['PUB-1'], $this->pointIds($this->getPoints(query: '&q=PUB-1')));
    $this->assertSame(self::EMPTY_BODY, (string) $this->getPoints(query: '&q=ab')->getContent());
    // Nothing to search in.
    $this->assertSame(self::EMPTY_BODY, (string) $this->getPoints('nowhere', query: '&q=light')->getContent());
  }

  /**
   * A search the database aborts is an error, not an empty result.
   */
  public function testFailedSearchIsNotAnEmptyResult(): void {
    $this->installSearch();
    $this->indexReports();
    $this->assertSame(200, $this->getPoints(query: '&q=light')->getStatusCode());

    $this->container->get('database')->schema()->dropTable('search_api_db_service_requests_text');
    $this->assertSearchIsUnavailable('light');
    $this->assertSame(['PUB-1'], $this->pointIds($this->getPoints(query: '&q=PUB-1')));
  }

  /**
   * Asserts that a search answers 503 and is not named in PHP's error log.
   */
  private function assertSearchIsUnavailable(string $search): void {
    $log = (string) tempnam(sys_get_temp_dir(), 'points');
    $previous = ini_set('error_log', $log);
    $response = $this->getPoints(query: '&q=' . $search);
    ini_set('error_log', (string) $previous);
    $logged = (string) file_get_contents($log);
    unlink($log);
    $this->assertStringContainsString('The search is not available.', $logged);
    $this->assertStringNotContainsString($search, $logged);
    $this->assertSame(503, $response->getStatusCode());
    $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
    $this->assertSame(
      '{"error":{"code":503,"description":"The search is not available."}}',
      (string) $response->getContent(),
    );
  }

  /**
   * No report is loaded as an entity.
   */
  public function testReportsAreNotLoadedAsEntities(): void {
    $nodes = $this->container->get('entity_type.manager')->getStorage('node');
    $nodes->resetCache();
    Database::startLog('points');
    $this->assertSame(self::PUBLIC_IDS, $this->pointIds($this->getPoints()));
    $this->assertSame([], $this->revisionQueries('points'));

    // Positive control: the list does load them.
    $nodes->resetCache();
    Database::startLog('list');
    $this->listReports(self::KEY);
    $this->assertNotSame([], $this->revisionQueries('list'));
  }

  /**
   * Translated reports appear once, with their default values.
   */
  public function testTranslatedReportsUseTheirDefaultTranslation(): void {
    $published = $this->createReport('open', 'TRANSLATED-1', 1700000700, [
      'langcode' => 'en',
      'field_geolocation' => ['lat' => 50.5, 'lng' => 7.5],
      'field_category' => $this->terms['full'],
      'field_status' => $this->terms['open'],
    ]);
    $published->addTranslation('de', [
      'title' => 'Translated',
      'status' => 1,
      'request_id' => 'TRANSLATED-DE',
      'field_jurisdiction' => $this->jurisdictions['open']->id(),
      'field_geolocation' => ['lat' => 1.5, 'lng' => 2.5],
      'field_category' => $this->terms['plain'],
      'field_status' => $this->terms['closed'],
      'created' => 1800000000,
      'changed' => 1700000700,
    ])->save();
    $draft = $this->createReport('open', 'TRANSLATED-DRAFT', 1700000800, [
      'langcode' => 'en',
      'status' => 0,
      'field_geolocation' => ['lat' => 50.6, 'lng' => 7.6],
    ]);
    $draft->addTranslation('de', [
      'title' => 'Published translation of a draft',
      'status' => 1,
      'request_id' => 'TRANSLATED-DRAFT',
      'field_jurisdiction' => $this->jurisdictions['open']->id(),
      'field_geolocation' => ['lat' => 50.6, 'lng' => 7.6],
      'created' => 1700000800,
      'changed' => 1700000800,
    ])->save();

    $payload = $this->decode($this->getPoints(query: '&langcode=de'));
    $this->assertSame(7, $payload['total']);
    $this->assertSame(
      ['TRANSLATED-1', 50.5, 7.5, $this->terms['full'], $this->terms['open'], 1700000700],
      $payload['points'][0],
    );
    $this->assertSame(['TRANSLATED-1', ...self::PUBLIC_IDS], array_column($payload['points'], 0));
  }

  /**
   * Requests the points of a jurisdiction, the open one by default.
   */
  private function getPoints(?string $jurisdiction = NULL, string $key = self::KEY, string $query = ''): Response {
    $jurisdiction ??= (string) $this->jurisdictions['open']->id();
    return $this->get(self::PATH . '?jurisdiction_id=' . $jurisdiction . $query, $key);
  }

  /**
   * Sends a GET request without a session through the HTTP kernel.
   */
  private function get(string $path, ?string $key = NULL): Response {
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $request = Request::create($path);
    $request->headers->set('Accept', 'application/json');
    if ($key !== NULL) {
      $request->headers->set('api_key', $key);
    }
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * Sends a GET request with the session of the key account.
   */
  private function getWithSession(string $path, ?string $key = NULL): Response {
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $request = Request::create($path);
    $configuration = $this->container->get('session_configuration');
    $request->cookies->set($configuration->getOptions($request)['name'], 'synthetic-session');
    $request->headers->set('Accept', 'application/json');
    if ($key !== NULL) {
      $request->headers->set('api_key', $key);
    }
    $session = new Session(new MockArraySessionStorage());
    $session->set('uid', (int) $this->keyAccount->id());
    $request->setSession($session);
    $this->assertTrue($configuration->hasSession($request));

    $response = $this->container->get('http_kernel')->handle($request);
    $this->assertSame((int) $this->keyAccount->id(), (int) $this->container->get('current_user')->id());
    return $response;
  }

  /**
   * Reads the request list, keyed by request ID.
   *
   * @return array<string, array<string, mixed>>
   *   Reports as the list returns them.
   */
  private function listReports(string $key, ?string $jurisdiction = NULL, string $query = ''): array {
    $jurisdiction ??= (string) $this->jurisdictions['open']->id();
    $response = $this->get('/georeport/v2/requests.json?extensions=summary&jurisdiction_id=' . $jurisdiction . $query, $key);
    return array_column($this->decode($response), NULL, 'service_request_id');
  }

  /**
   * Decodes a successful JSON response.
   */
  private function decode(Response $response): array {
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    return json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /**
   * Returns the request IDs of the points in response order.
   */
  private function pointIds(Response $response): array {
    return array_column($this->decode($response)['points'], 0);
  }

  /**
   * Returns the logged queries that load node revisions.
   *
   * @return string[]
   *   SQL statements.
   */
  private function revisionQueries(string $log): array {
    return array_values(array_filter(
      array_column(Database::getLog($log), 'query'),
      static fn(string $query): bool => (bool) preg_match('/node_revision|node_field_revision/', $query),
    ));
  }

  /**
   * Builds the points as the key account with a lower limit.
   */
  private function buildWithLimit(int $limit, string $search = ''): array {
    $request = Request::create(self::PATH);
    $request->headers->set('api_key', self::KEY);
    $this->container->get('request_stack')->push($request);
    $this->container->get('current_user')->setAccount($this->keyAccount);
    try {
      return $this->createBuilder($limit)->build((string) $this->jurisdictions['open']->id(), 'en', $search);
    }
    finally {
      $this->container->get('request_stack')->pop();
    }
  }

  /**
   * Creates the builder with a limit of its own.
   */
  private function createBuilder(int $limit): ReportPointsBuilder {
    return new ReportPointsBuilder(
      $this->container->get('markaspot_open311.processor'),
      $this->container->get('markaspot_open311.report_read_scope'),
      $this->container->get('current_user'),
      $this->container->get('entity_type.manager'),
      $this->container->get('entity_field.manager'),
      $this->container->get('database'),
      $this->container->get('datetime.time'),
      $this->container->get('config.factory'),
      $this->container->get('markaspot_open311.search_api_query'),
      $limit,
    );
  }

  /**
   * Creates an API key for an account.
   */
  private function createKey(string $id, string $key, UserInterface $account): void {
    ApiKey::create([
      'id' => $id,
      'label' => $id,
      'key' => $key,
      'user_uuid' => $account->uuid(),
    ])->save();
  }

  /**
   * Adds an account with a role that wrongly covers drafts.
   */
  private function addMember(GroupInterface $jurisdiction, UserInterface $account): void {
    $jurisdiction->addMember($account, ['group_roles' => ['jur-member']]);
  }

  /**
   * Creates the jurisdiction group type and its member role.
   */
  private function createGroupTypes(): void {
    GroupType::create(['id' => 'jur', 'label' => 'Jurisdiction'])->save();
    $relationshipTypes = $this->container->get('entity_type.manager')->getStorage('group_relationship_type');
    foreach (['group_membership', 'group_node:service_request'] as $plugin) {
      $type = $relationshipTypes->createFromPlugin(GroupType::load('jur'), $plugin);
      if (!$relationshipTypes->load($type->id())) {
        $type->save();
      }
    }
    GroupRole::create([
      'id' => 'jur-member',
      'label' => 'Member',
      'group_type' => 'jur',
      'scope' => 'individual',
      'permissions' => [
        'view group',
        'view group_node:service_request entity',
        'view own unpublished group_node:service_request entity',
        'view unpublished group_node:service_request entity',
      ],
    ])->save();
    $this->createField('group', 'jur', 'field_visibility', 'string');
    $this->createField('group', 'jur', 'field_parent_jurisdiction', 'entity_reference', ['target_type' => 'group']);
    // Saving a report with a category looks for a responsible organisation.
    GroupType::create(['id' => 'org', 'label' => 'Organisation'])->save();
    $this->createField('group', 'org', 'field_jurisdiction', 'entity_reference', ['target_type' => 'group']);
    $this->createField('group', 'org', 'field_service_categories', 'entity_reference', ['target_type' => 'taxonomy_term'], -1);
  }

  /**
   * Creates the jurisdictions; the key account belongs to all but one.
   */
  private function createJurisdictions(): void {
    foreach (['open', 'child', 'foreign', 'blocked', 'form_only', 'authenticated'] as $name) {
      $group = Group::create(['type' => 'jur', 'label' => $name, 'field_visibility' => 'public']);
      if (in_array($name, ['child', 'blocked'], TRUE)) {
        $group->set('field_parent_jurisdiction', $this->jurisdictions['open']->id());
      }
      $group->save();
      $this->jurisdictions[$name] = $group;
      if ($name !== 'foreign') {
        $this->addMember($group, $this->keyAccount);
      }
    }
  }

  /**
   * Creates the category and status terms.
   */
  private function createTerms(): void {
    $terms = [
      'full' => ['service_category', 'Street light', '#111111', 'i-lucide-lamp', 1],
      'draft_name' => ['service_category', 'Road damage', '#222222', 'i-lucide-road', 1],
      'disabled' => ['service_category', 'Winter service', '#333333', 'i-lucide-snowflake', 0],
      'plain' => ['service_category', 'Other', NULL, NULL, 1],
      'unused' => ['service_category', 'Unused', '#444444', 'i-lucide-x', 1],
      'open' => ['service_status', 'In progress', '#AA0000', 'i-lucide-clock', 1],
      'closed' => ['service_status', 'Solved', '#00AA00', 'i-lucide-check', 1],
    ];
    foreach ($terms as $name => [$vocabulary, $label, $color, $icon, $status]) {
      $prefix = $vocabulary === 'service_category' ? 'field_category' : 'field_status';
      $term = Term::create([
        'vid' => $vocabulary,
        'langcode' => 'en',
        'name' => $label,
        'status' => $status,
        $prefix . '_hex' => $color === NULL ? NULL : ['color' => $color, 'opacity' => NULL],
        $prefix . '_icon' => $icon,
      ]);
      $translation = match ($name) {
        'full' => ['Straßenlicht', 1],
        'draft_name' => ['Secret draft', 0],
        'open' => ['In Arbeit', 1],
        default => NULL,
      };
      if ($translation !== NULL) {
        $term->addTranslation('de', [
          'name' => $translation[0],
          'status' => $translation[1],
          $prefix . '_hex' => ['color' => '#999999', 'opacity' => NULL],
          $prefix . '_icon' => 'i-lucide-languages',
        ]);
      }
      $term->save();
      $this->terms[$name] = (int) $term->id();
    }
    $this->config('markaspot_open311.settings')
      ->set('status_open', [$this->terms['open']])
      ->set('status_closed', [$this->terms['closed']])
      ->save();
  }

  /**
   * Installs the search index the profile ships, with the fields it reads.
   */
  private function installSearch(): void {
    $this->installEntitySchema('search_api_task');
    $this->installSchema('search_api', ['search_api_item']);
    $this->installConfig(['search_api']);
    $this->createField('node', 'service_request', 'body', 'text_long');
    $this->createField('node', 'service_request', 'field_address', 'address');
    $this->createField('node', 'service_request', 'field_e_mail', 'email');
    // Creates the permission to view the field.
    FieldStorageConfig::loadByName('node', 'field_e_mail')
      ->setThirdPartySetting('field_permissions', 'permission_type', 'custom')
      ->save();

    $config = dirname(__DIR__, 5) . '/config/optional/search_api.';
    Server::create(Yaml::decode((string) file_get_contents($config . 'server.database.yml')))->save();
    Index::create(Yaml::decode((string) file_get_contents($config . 'index.service_requests.yml')))->save();
  }

  /**
   * Indexes all reports.
   */
  private function indexReports(): void {
    $index = Index::load('service_requests');
    $this->container->get('search_api.index_task_manager')->addItemsAll($index);
    $this->assertGreaterThan(0, $index->indexItems());
    $this->assertSame(0, $index->getTrackerInstance()->getRemainingItemsCount());
  }

  /**
   * Creates the reports, then restricts three of the jurisdictions.
   */
  private function createReports(): void {
    $located = static fn(float $lat, float $lng, array $values = []): array => [
      'field_geolocation' => ['lat' => $lat, 'lng' => $lng],
    ] + $values;
    $terms = fn(string $category, string $status): array => [
      'field_category' => $this->terms[$category],
      'field_status' => $this->terms[$status],
    ];

    $this->createReport('open', 'PUB-1', 1700000100, $located(52.37403, 4.88969, $terms('full', 'open')));
    $this->createReport('open', 'DRAFTNAME-1', 1700000200, $located(51.2, 6.2, $terms('draft_name', 'open')));
    $this->createReport('open', 'DISABLED-1', 1700000300, $located(51.3, 6.3, $terms('disabled', 'closed')));
    $this->createReport('open', 'BARE-1', 1700000400, $located(-33.25, -70.5));
    $this->createReport('open', 'PLAIN-1', 1700000400, $located(51.4, 6.4, $terms('plain', 'closed')));
    $this->createReport('child', 'CHILD-1', 1700000600, $located(51.5, 6.5, $terms('full', 'open')));

    $hidden = $located(51.9, 6.9, $terms('unused', 'open'));
    $this->createReport('open', 'NOPLACE-1', 1700000500, $terms('unused', 'open'));
    $this->createReport('open', 'DRAFT-1', 1700000500, ['status' => 0] + $hidden);
    $this->createReport('open', 'FUTURE-1', 1700000500, ['changed' => 2147480000] + $hidden);
    $this->createReport('open', 'BOTH-1', 1700000500, $hidden, 'blocked');
    foreach (['foreign', 'blocked', 'form_only', 'authenticated'] as $name) {
      $this->createReport($name, strtoupper($name) . '-1', 1700000500, $hidden);
    }

    foreach (['blocked', 'form_only', 'authenticated'] as $name) {
      $this->jurisdictions[$name]->set('field_visibility', $name)->save();
    }
  }

  /**
   * Creates a published report, authored by uid 1.
   */
  private function createReport(string $jurisdiction, string $requestId, int $created, array $values, ?string $second = NULL): Node {
    $groups = [$this->jurisdictions[$jurisdiction]];
    if ($second !== NULL) {
      $groups[] = $this->jurisdictions[$second];
    }
    $node = Node::create($values + [
      'type' => 'service_request',
      'langcode' => 'und',
      'title' => 'Title of ' . $requestId,
      'uid' => 1,
      'status' => 1,
      'request_id' => $requestId,
      'field_jurisdiction' => array_map(static fn(GroupInterface $group) => $group->id(), $groups),
      'created' => $created,
      'changed' => $created,
    ]);
    $node->save();
    foreach ($groups as $group) {
      if ($group->getRelationshipsByEntity($node, 'group_node:service_request') === []) {
        $group->addRelationship($node, 'group_node:service_request');
      }
    }
    return $node;
  }

  /**
   * Creates the fields the query, the list and the points read.
   */
  private function createFields(): void {
    Vocabulary::create(['vid' => 'service_category', 'name' => 'Category'])->save();
    Vocabulary::create(['vid' => 'service_status', 'name' => 'Status'])->save();
    foreach (['service_category' => 'field_category', 'service_status' => 'field_status'] as $vocabulary => $prefix) {
      $this->createField('taxonomy_term', $vocabulary, $prefix . '_hex', 'color_field_type');
      $this->createField('taxonomy_term', $vocabulary, $prefix . '_icon', 'string');
    }
    $this->createField('taxonomy_term', 'service_category', 'field_service_code', 'string');
    $this->createField('node', 'service_request', 'field_geolocation', 'geolocation');
    $this->createField('node', 'service_request', 'field_category', 'entity_reference', ['target_type' => 'taxonomy_term']);
    $this->createField('node', 'service_request', 'field_status', 'entity_reference', ['target_type' => 'taxonomy_term']);
    $this->createField('node', 'service_request', 'field_jurisdiction', 'entity_reference', ['target_type' => 'group'], -1);
    $this->createField('node', 'service_request', 'field_organisation', 'entity_reference', ['target_type' => 'group'], -1);
    $this->createField('user', 'user', 'field_all_groups_member', 'boolean');
  }

  /**
   * Creates one field with its storage.
   */
  private function createField(string $entityType, string $bundle, string $name, string $type, array $settings = [], int $cardinality = 1): void {
    FieldStorageConfig::create([
      'field_name' => $name,
      'entity_type' => $entityType,
      'type' => $type,
      'settings' => $settings,
      'cardinality' => $cardinality,
    ])->save();
    FieldConfig::create([
      'field_name' => $name,
      'entity_type' => $entityType,
      'bundle' => $bundle,
      'label' => $name,
    ])->save();
  }

}
