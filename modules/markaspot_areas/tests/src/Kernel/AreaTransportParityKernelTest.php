<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_areas\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupInterface;
use Drupal\group\Entity\GroupRole;
use Drupal\group\Entity\GroupType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\markaspot_areas\Model\AreaDefinition;
use Drupal\markaspot_areas\Model\AreaRule;
use Drupal\markaspot_areas\Model\AreaScope;
use Drupal\markaspot_areas\Model\AreaSetDocument;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\rest\Entity\RestResourceConfig;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Verifies real Open311 and JSON:API transport parity for markaspot_areas.
 *
 * Exercises actual Open311 serialization and creation mapping alongside real
 * Drupal JSON:API HTTP GET/filter/POST requests for both coordinate provenance
 * and public recipient confidentiality.
 *
 * @group markaspot_areas
 */
final class AreaTransportParityKernelTest extends KernelTestBase {

  /**
   * Non-zero default map center inside the SW quadrant.
   */
  private const DEFAULT_LAT = 51.30;
  private const DEFAULT_LNG = 6.55;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'field_permissions',
    'file',
    'image',
    'filter',
    'text',
    'node',
    'taxonomy',
    'serialization',
    'jsonapi',
    'rest',
    'token',
    'entity',
    'flexible_permissions',
    'group',
    'gnode',
    'geolocation',
    'services_api_key_auth',
    'markaspot_validation',
    'markaspot_request_id',
    'markaspot_group',
    'markaspot_nuxt',
    'markaspot_open311',
    'markaspot_areas',
  ];

  /**
   * Root jurisdiction with an active area set.
   */
  private GroupInterface $rootA;

  /**
   * Legacy root jurisdiction without an area set.
   */
  private GroupInterface $rootB;

  /**
   * NW quadrant organisation in root A.
   */
  private GroupInterface $orgNw;

  /**
   * SW quadrant organisation in root A.
   */
  private GroupInterface $orgSw;

  /**
   * Fallback organisation in root A.
   */
  private GroupInterface $orgFallback;

  /**
   * Legacy organisation in root B.
   */
  private GroupInterface $orgTenantB;

  /**
   * Routed litter category in root A.
   */
  private Term $catLitter;

  /**
   * Legacy litter category in root B.
   */
  private Term $catLitterB;

  /**
   * Open status term.
   */
  private Term $statusOpen;

  /**
   * Root A area administrator account.
   */
  private User $rootAdminA;

  /**
   * Root A editorial staff account.
   */
  private User $staffA;

  /**
   * Root B editorial staff account.
   */
  private User $staffB;

  /**
   * Plain view-only root A jurisdiction member.
   */
  private User $plainMemberA;

  /**
   * Anonymous user session.
   */
  private AnonymousUserSession $anonymous;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    foreach ([
      'user',
      'node',
      'taxonomy_term',
      'group',
      'group_relationship',
      'group_config_wrapper',
      'markaspot_area_set',
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('markaspot_request_id', ['markaspot_request_id']);
    $this->installSchema('markaspot_areas', ['markaspot_areas_decision']);
    $this->installConfig(['system', 'user', 'field', 'filter', 'node', 'group', 'services_api_key_auth']);

    $open311Settings = Yaml::decode((string) file_get_contents(
      $this->container->get('extension.list.module')->getPath('markaspot_open311') . '/config/install/markaspot_open311.settings.yml'
    ));
    unset($open311Settings['_core']);
    // Enable public_organisation to prove areas-governed reports stay hidden
    // on public Open311 responses while legacy tenants preserve visibility.
    $open311Settings['response_visibility']['public_organisation'] = TRUE;
    $open311Settings['status_open_start'] = 1;
    $this->config('markaspot_open311.settings')->setData($open311Settings)->save();
    foreach (['georeport_request_index_resource', 'georeport_request_resource'] as $resource) {
      RestResourceConfig::create([
        'id' => $resource,
        'plugin_id' => $resource,
        'granularity' => 'method',
        'configuration' => [
          'GET' => [
            'supported_formats' => ['json'],
            'supported_auth' => ['api_key_auth', 'cookie'],
          ],
        ],
      ])->save();
    }
    $this->config('jsonapi.settings')->set('read_only', FALSE)->save();
    $this->container->get('config.storage')->write('markaspot_group.settings', [
      'jurisdiction_group_type' => 'jur',
      'org_group_type' => 'org',
      'org_hierarchy_mode' => 'most_specific',
    ]);
    $this->container->get('config.factory')->reset('markaspot_group.settings');
    $this->container->get('config.storage')->write('markaspot_validation.settings', [
      'defaultLocation' => '0',
    ]);
    $this->container->get('config.factory')->reset('markaspot_validation.settings');

    $this->setUpSchemaAndRoles();
    $this->setUpFixtures();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Verifies real Open311 and JSON:API public recipient confidentiality.
   */
  public function testOpen311AndJsonApiRecipientConfidentiality(): void {
    $this->container->get('current_user')->setAccount($this->anonymous);

    $nodeA = Node::create([
      'type' => 'service_request',
      'title' => 'Governed Report NW',
      'status' => 1,
      'request_id' => 'REQ-AREA-1',
      'field_jurisdiction' => [$this->rootA->id()],
      'field_category' => [$this->catLitter->id()],
      'field_status' => [$this->statusOpen->id()],
      'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
    ]);
    $nodeA->save();
    $nodeA = $this->reloadNode((int) $nodeA->id());
    $this->assertSame([(int) $this->orgNw->id()], $this->extractIds($nodeA, 'field_organisation'));

    $nodeB = Node::create([
      'type' => 'service_request',
      'title' => 'Legacy Tenant B Report',
      'status' => 1,
      'request_id' => 'REQ-LEGACY-B',
      'field_jurisdiction' => [$this->rootB->id()],
      'field_category' => [$this->catLitterB->id()],
      'field_status' => [$this->statusOpen->id()],
      'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
    ]);
    $nodeB->save();
    $nodeB = $this->reloadNode((int) $nodeB->id());
    $this->assertSame([(int) $this->orgTenantB->id()], $this->extractIds($nodeB, 'field_organisation'));

    // Backdate changed timestamps so Open311 HTTP list queries (changed < now)
    // are deterministic regardless of wall-clock tick alignment.
    $past = time() - 120;
    $this->container->get('database')->update('node_field_data')
      ->fields(['changed' => $past])
      ->condition('nid', [(int) $nodeA->id(), (int) $nodeB->id()], 'IN')
      ->execute();
    $this->container->get('entity_type.manager')
      ->getStorage('node')
      ->resetCache([
        (int) $nodeA->id(),
        (int) $nodeB->id(),
      ]);
    $nodeA = $this->reloadNode((int) $nodeA->id());
    $nodeB = $this->reloadNode((int) $nodeB->id());

    // 1. Real Open311 HTTP GET /georeport/v2/requests.json and single-item GET
    // with public_organisation = TRUE: anonymous response omits organisation
    // on governed Tenant A report while retaining it on legacy Tenant B report.
    $this->container->get('current_user')->setAccount($this->anonymous);
    $httpAnonList = $this->open311Get('/georeport/v2/requests.json');
    $this->assertSame(200, $httpAnonList['status'], $httpAnonList['raw']);
    $byIdAnon = [];
    foreach ($httpAnonList['body'] as $item) {
      if (is_array($item) && isset($item['service_request_id'])) {
        $byIdAnon[(string) $item['service_request_id']] = $item;
      }
    }
    $this->assertArrayHasKey('REQ-AREA-1', $byIdAnon);
    $this->assertArrayNotHasKey('organisation', $byIdAnon['REQ-AREA-1']);
    $this->assertArrayNotHasKey('organisations', $byIdAnon['REQ-AREA-1']);
    $this->assertArrayHasKey('REQ-LEGACY-B', $byIdAnon);
    $this->assertArrayHasKey('organisation', $byIdAnon['REQ-LEGACY-B']);
    $this->assertSame((string) $this->orgTenantB->id(), $byIdAnon['REQ-LEGACY-B']['organisation']['id']);

    $httpAnonSingle = $this->open311Get('/georeport/v2/requests/REQ-AREA-1.json');
    $this->assertSame(200, $httpAnonSingle['status'], $httpAnonSingle['raw']);
    $this->assertCount(1, $httpAnonSingle['body']);
    $this->assertArrayNotHasKey('organisation', $httpAnonSingle['body'][0]);
    $this->assertArrayNotHasKey('organisations', $httpAnonSingle['body'][0]);

    // Real Open311 HTTP GET as authorized Tenant A manager includes orgNw.
    $this->container->get('current_user')->setAccount($this->staffA);
    $httpMgrSingle = $this->open311Get('/georeport/v2/requests/REQ-AREA-1.json');
    $this->assertSame(200, $httpMgrSingle['status'], $httpMgrSingle['raw']);
    $this->assertCount(1, $httpMgrSingle['body']);
    $this->assertArrayHasKey('organisation', $httpMgrSingle['body'][0]);
    $this->assertSame((string) $this->orgNw->id(), $httpMgrSingle['body'][0]['organisation']['id']);

    /** @var \Drupal\markaspot_open311\Service\GeoreportProcessorService $processor */
    $processor = $this->container->get('markaspot_open311.processor');

    // 2. Open311 API-key degraded 'anonymous' response where underlying user
    // holds a plain jur-member membership on root A MUST STILL omit org!
    $this->container->get('current_user')->setAccount($this->plainMemberA);
    $mappedDegradedA = $processor->mapNodeToServiceRequest($nodeA, 'anonymous', []);
    $this->assertArrayNotHasKey('organisation', $mappedDegradedA);
    $this->assertArrayNotHasKey('organisations', $mappedDegradedA);

    // 3. Open311 authenticated foreign-tenant staff ('user') MUST omit org.
    $this->container->get('current_user')->setAccount($this->staffB);
    $mappedForeignA = $processor->mapNodeToServiceRequest($nodeA, 'user', []);
    $this->assertArrayNotHasKey('organisation', $mappedForeignA);
    $this->assertArrayNotHasKey('organisations', $mappedForeignA);

    // 4. Real Drupal JSON:API HTTP GET /jsonapi/node/service_request/{uuid}:
    // Anonymous response omits relationships.field_organisation on governed
    // Tenant A report, keeps it on legacy Tenant B report, and returns 403 on
    // filter[field_organisation...]. Tenant A staff sees the relationship.
    $this->container->get('current_user')->setAccount($this->anonymous);
    $jsonAnonA = $this->jsonApiRequest('GET', '/jsonapi/node/service_request/' . $nodeA->uuid());
    $this->assertSame(200, $jsonAnonA['status'], $jsonAnonA['raw']);
    $this->assertArrayNotHasKey(
      'field_organisation',
      $jsonAnonA['body']['data']['relationships'] ?? [],
      'Anonymous JSON:API response must omit field_organisation on areas-governed reports.',
    );

    $jsonAnonB = $this->jsonApiRequest('GET', '/jsonapi/node/service_request/' . $nodeB->uuid());
    $this->assertSame(200, $jsonAnonB['status'], $jsonAnonB['raw']);
    $this->assertArrayHasKey(
      'field_organisation',
      $jsonAnonB['body']['data']['relationships'] ?? [],
      'Legacy tenant without active area set keeps existing JSON:API field_organisation visibility.',
    );

    $jsonAnonFilter = $this->jsonApiRequest(
      'GET',
      '/jsonapi/node/service_request?filter[field_organisation.meta.drupal_internal__target_id]=' . $this->orgNw->id(),
    );
    $this->assertSame(403, $jsonAnonFilter['status'], 'Anonymous JSON:API filter on field_organisation must return 403.');

    // Foreign-tenant staff must neither read nor filter Tenant A recipients.
    $this->container->get('current_user')->setAccount($this->staffB);
    $jsonForeignA = $this->jsonApiRequest('GET', '/jsonapi/node/service_request/' . $nodeA->uuid());
    $this->assertSame(200, $jsonForeignA['status'], $jsonForeignA['raw']);
    $this->assertArrayNotHasKey(
      'field_organisation',
      $jsonForeignA['body']['data']['relationships'] ?? [],
      'Foreign-tenant staff JSON:API response must omit field_organisation on Tenant A governed reports.',
    );
    $jsonForeignFilter = $this->jsonApiRequest(
      'GET',
      '/jsonapi/node/service_request?filter[field_organisation.meta.drupal_internal__target_id]=' . $this->orgNw->id(),
    );
    $this->assertSame(403, $jsonForeignFilter['status'], 'Foreign-tenant staff JSON:API filter on field_organisation must return 403.');

    // Isolate the field-level edit veto from entity-level update access:
    // create an authenticated citizen author who HAS genuine node 'update'
    // access on their own governed report (via update own group_node + edit
    // own service_request content) while remaining forbidden from viewing or
    // editing field_organisation. All three JSON:API relationship write methods
    // MUST return 403 solely due to the field-edit protection, without leaking
    // the assigned organisation UUID.
    $rootUser = User::load(1);
    $this->assertNotNull($rootUser);
    $this->container->get('current_user')->setAccount($rootUser);
    $citizenAuthor = User::create([
      'name' => 'citizen_author_a',
      'mail' => 'citizen_author_a@example.test',
      'status' => 1,
      'roles' => ['citizen_author'],
    ]);
    $citizenAuthor->save();
    $this->rootA->addMember($citizenAuthor, ['group_roles' => ['jur-author_editor']]);

    $this->container->get('current_user')->setAccount($citizenAuthor);
    $authoredNodeA = Node::create([
      'type' => 'service_request',
      'title' => 'Author Editable Governed Report',
      'uid' => $citizenAuthor->id(),
      'status' => 1,
      'request_id' => 'REQ-AREA-AUTHOR',
      'field_jurisdiction' => [$this->rootA->id()],
      'field_category' => [$this->catLitter->id()],
      'field_status' => [$this->statusOpen->id()],
      'field_geolocation' => ['lat' => 51.40, 'lng' => 6.53],
    ]);
    $authoredNodeA->save();
    $authoredNodeA = $this->reloadNode((int) $authoredNodeA->id());
    $this->assertSame([(int) $this->orgNw->id()], $this->extractIds($authoredNodeA, 'field_organisation'));

    // Prove entity update access IS allowed while field_organisation view &
    // edit are explicitly forbidden by markaspot_areas_entity_field_access().
    $this->assertTrue(
      $authoredNodeA->access('update', $citizenAuthor),
      'Control assertion: citizen author must hold genuine entity update access.',
    );
    $this->assertTrue($authoredNodeA->get('field_organisation')->access('view', $citizenAuthor, TRUE)->isForbidden());
    $this->assertTrue($authoredNodeA->get('field_organisation')->access('edit', $citizenAuthor, TRUE)->isForbidden());

    foreach (['PATCH', 'POST', 'DELETE'] as $relMethod) {
      $relResp = $this->jsonApiRequest(
        $relMethod,
        '/jsonapi/node/service_request/' . $authoredNodeA->uuid() . '/relationships/field_organisation',
        ['data' => []],
      );
      $this->assertSame(
        403,
        $relResp['status'],
        sprintf('Author with update access but forbidden recipient view must get 403 on %s relationship endpoint.', $relMethod),
      );
      $this->assertStringNotContainsString($this->orgNw->uuid(), $relResp['raw']);
    }

    // Authorized Tenant A staff sees the relationship on Tenant A's report and
    // can filter while only Tenant A has an active area set.
    $this->container->get('current_user')->setAccount($this->staffA);
    $jsonStaffA = $this->jsonApiRequest('GET', '/jsonapi/node/service_request/' . $nodeA->uuid());
    $this->assertSame(200, $jsonStaffA['status'], $jsonStaffA['raw']);
    $this->assertArrayHasKey(
      'field_organisation',
      $jsonStaffA['body']['data']['relationships'] ?? [],
      'Authorized Tenant A staff must keep JSON:API access to field_organisation.',
    );

    // 5. Multi-active-root JSON:API filter policy: once root B ALSO publishes
    // an active area set, tenant-local staffA (who only belongs to root A)
    // must receive 403 on unscoped field_organisation filters, while global
    // root admin (uid 1) retains filter access.
    $this->container->get('current_user')->setAccount($rootUser);
    $adminB = User::create([
      'name' => 'admin_b',
      'mail' => 'admin_b@example.test',
      'status' => 1,
      'roles' => ['area_admin'],
    ]);
    $adminB->save();
    $this->rootB->addMember($adminB, ['group_roles' => ['jur-tenant_admin']]);
    $this->publishMinimalAreaSet($this->rootB, $this->orgTenantB, $this->catLitterB, $adminB);

    $this->container->get('current_user')->setAccount($this->staffA);
    $jsonStaffAMultiRootFilter = $this->jsonApiRequest(
      'GET',
      '/jsonapi/node/service_request?filter[field_organisation.meta.drupal_internal__target_id]=' . $this->orgTenantB->id(),
    );
    $this->assertSame(
      403,
      $jsonStaffAMultiRootFilter['status'],
      'Tenant-local staff must receive 403 on global JSON:API field_organisation filter when another root also has an active area set.',
    );

    $this->container->get('current_user')->setAccount($rootUser);
    $jsonRootFilter = $this->jsonApiRequest(
      'GET',
      '/jsonapi/node/service_request?filter[field_organisation.meta.drupal_internal__target_id]=' . $this->orgNw->id(),
    );
    $this->assertSame(200, $jsonRootFilter['status'], $jsonRootFilter['raw']);
  }

  /**
   * Verifies coordinate provenance across Open311 and JSON:API creation.
   */
  public function testOpen311AndJsonApiCoordinateProvenance(): void {
    /** @var \Drupal\markaspot_open311\Service\GeoreportProcessorService $processor */
    $processor = $this->container->get('markaspot_open311.processor');
    $nodeStorage = $this->container->get('entity_type.manager')->getStorage('node');

    // 1. Open311 prepareNodeProperties() with OMITTED lat/long MUST abort even
    // when defaultLocation = 0 (field default must never route as real GPS).
    $this->container->get('current_user')->setAccount($this->anonymous);
    $this->setValidationDefaultLocation('0');
    $open311OmittedValues = $processor->prepareNodeProperties([
      'service_code' => 'LITTER',
      'description' => 'Open311 missing coordinates',
      'jurisdiction_id' => (int) $this->rootA->id(),
    ], 'create');
    $open311OmittedValues['field_jurisdiction'] = [['target_id' => (int) $this->rootA->id()]];
    $open311OmittedValues['field_category'] = [['target_id' => (int) $this->catLitter->id()]];
    try {
      $nodeStorage->create($open311OmittedValues)->save();
      $this->fail('Open311 creation without coordinates must abort before DB write.');
    }
    catch (EntityStorageException) {
      // Expected.
    }

    // 2. Open311 prepareNodeProperties() with EXPLICIT map-center coordinates
    // MUST succeed and route to SW even when defaultLocation = 1!
    $this->setValidationDefaultLocation('1');
    $open311CenterValues = $processor->prepareNodeProperties([
      'service_code' => 'LITTER',
      'description' => 'Open311 explicit map center',
      'jurisdiction_id' => (int) $this->rootA->id(),
      'lat' => (string) self::DEFAULT_LAT,
      'long' => (string) self::DEFAULT_LNG,
    ], 'create');
    $open311CenterValues['field_jurisdiction'] = [['target_id' => (int) $this->rootA->id()]];
    $open311CenterValues['field_category'] = [['target_id' => (int) $this->catLitter->id()]];
    $open311CenterNode = $nodeStorage->create($open311CenterValues);
    $open311CenterNode->save();
    $this->assertSame(
      [(int) $this->orgSw->id()],
      $this->extractIds($this->reloadNode((int) $open311CenterNode->id()), 'field_organisation'),
    );

    // 3. Real JSON:API POST with OMITTED field_geolocation MUST abort (even
    // with defaultLocation = 0) and write ZERO nodes.
    $this->container->get('current_user')->setAccount($this->staffA);
    $this->setValidationDefaultLocation('0');
    $countBefore = (int) $this->container->get('database')->select('node')->countQuery()->execute()->fetchField();

    $omittedPayload = [
      'data' => [
        'type' => 'node--service_request',
        'attributes' => [
          'title' => 'JSON:API Omitted Coords',
        ],
        'relationships' => [
          'field_jurisdiction' => [
            'data' => [
              ['type' => 'group--jur', 'id' => $this->rootA->uuid()],
            ],
          ],
          'field_category' => [
            'data' => [
              'type' => 'taxonomy_term--service_category',
              'id' => $this->catLitter->uuid(),
            ],
          ],
        ],
      ],
    ];
    try {
      $this->jsonApiRequest('POST', '/jsonapi/node/service_request', $omittedPayload, FALSE);
      $this->fail('JSON:API POST without coordinates must abort with EntityStorageException.');
    }
    catch (EntityStorageException $e) {
      $this->assertStringContainsString('Explicit report coordinates are required', $e->getMessage());
    }
    $countAfterOmitted = (int) $this->container->get('database')->select('node')->countQuery()->execute()->fetchField();
    $this->assertSame($countBefore, $countAfterOmitted, 'Failed JSON:API POST must not persist a node.');

    // 4. Real JSON:API POST with EXPLICIT map-center field_geolocation MUST
    // succeed (201) and route to SW under defaultLocation = 0 (proving
    // TrackedGeolocationFieldItemList distinguishes explicit center input
    // from Drupal's auto-applied default value on the same JSON:API path).
    $centerPayload = $omittedPayload;
    $centerPayload['data']['attributes']['title'] = 'JSON:API Explicit Center Coords';
    $centerPayload['data']['attributes']['field_geolocation'] = [
      'lat' => self::DEFAULT_LAT,
      'lng' => self::DEFAULT_LNG,
    ];
    $jsonCenterResp = $this->jsonApiRequest('POST', '/jsonapi/node/service_request', $centerPayload);
    $this->assertSame(201, $jsonCenterResp['status'], $jsonCenterResp['raw']);
    $createdNid = (int) ($jsonCenterResp['body']['data']['attributes']['drupal_internal__nid'] ?? 0);
    $this->assertGreaterThan(0, $createdNid);
    $this->assertSame(
      [(int) $this->orgSw->id()],
      $this->extractIds($this->reloadNode($createdNid), 'field_organisation'),
    );
  }

  /**
   * Sends a JSON:API HTTP request through the Drupal kernel.
   *
   * @param string $method
   *   HTTP method.
   * @param string $uri
   *   Request URI.
   * @param array<string, mixed>|null $payload
   *   Optional JSON:API body.
   * @param bool $catch
   *   Whether the HTTP kernel should catch exceptions.
   *
   * @return array{status: int, body: array<string, mixed>, raw: string}
   *   Status code, decoded JSON body, and raw response body.
   */
  private function jsonApiRequest(string $method, string $uri, ?array $payload = NULL, bool $catch = TRUE): array {
    $content = $payload !== NULL ? json_encode($payload, JSON_THROW_ON_ERROR) : NULL;
    $request = Request::create($uri, $method, [], [], [], [], $content);
    $request->headers->set('Accept', 'application/vnd.api+json');
    if ($payload !== NULL) {
      $request->headers->set('Content-Type', 'application/vnd.api+json');
    }
    $response = $this->container->get('http_kernel')->handle($request, HttpKernelInterface::MAIN_REQUEST, $catch);
    $raw = (string) $response->getContent();
    $decoded = json_decode($raw, TRUE);
    return [
      'status' => $response->getStatusCode(),
      'body' => is_array($decoded) ? $decoded : [],
      'raw' => $raw,
    ];
  }

  /**
   * Sends a GeoReport v2 HTTP GET request through the Drupal kernel.
   *
   * @param string $uri
   *   GeoReport request URI.
   *
   * @return array{status: int, body: array<int|string, mixed>, raw: string}
   *   Status code, decoded JSON body, and raw response body.
   */
  private function open311Get(string $uri): array {
    $request = Request::create($uri, 'GET');
    $request->headers->set('Accept', 'application/json');
    $response = $this->container->get('http_kernel')->handle($request);
    $raw = (string) $response->getContent();
    $decoded = json_decode($raw, TRUE);
    return [
      'status' => $response->getStatusCode(),
      'body' => is_array($decoded) ? $decoded : [],
      'raw' => $raw,
    ];
  }

  /**
   * Publishes a minimal single-quadrant + fallback area set for a root.
   */
  private function publishMinimalAreaSet(
    GroupInterface $root,
    GroupInterface $org,
    Term $category,
    User $admin,
  ): void {
    $normalizer = $this->container->get('markaspot_areas.geojson_normalizer');
    $geom = $normalizer->normalizeFeatureCollection(json_encode([
      'type' => 'FeatureCollection',
      'features' => [
        [
          'type' => 'Feature',
          'properties' => ['key' => 'B1'],
          'geometry' => [
            'type' => 'Polygon',
            'coordinates' => [[[6.50, 51.35], [6.60, 51.35], [6.60, 51.45], [6.50, 51.45], [6.50, 51.35]]],
          ],
        ],
      ],
    ], JSON_THROW_ON_ERROR))['features'][0]['geometry'];
    $doc = new AreaSetDocument(
      [new AreaDefinition('b-zone', 'Zone B', $geom, 'B1')],
      [
        new AreaRule('r-b1', AreaRule::EFFECT_ASSIGN_ORG, 'b-zone', (string) $org->uuid(), (int) $org->id(), [(int) $category->id()], 10),
        new AreaRule('r-bfb', AreaRule::EFFECT_ASSIGN_ORG, NULL, (string) $org->uuid(), (int) $org->id(), [(int) $category->id()], 10),
      ],
    );
    $manager = $this->container->get('markaspot_areas.set_manager');
    $scope = new AreaScope((int) $root->id());
    $draft = $manager->saveDraft($scope, $doc, NULL, NULL, $admin, 'Draft B');
    $manager->publish($scope, (int) $draft->getDraftRevisionId(), NULL, $admin, 'Publish B');
  }

  /**
   * Creates node type, fields, group types, and roles.
   */
  private function setUpSchemaAndRoles(): void {
    NodeType::create(['type' => 'service_request', 'name' => 'Service Request'])->save();
    Vocabulary::create(['vid' => 'service_category', 'name' => 'Category'])->save();
    Vocabulary::create(['vid' => 'service_status', 'name' => 'Status'])->save();

    foreach (['jur' => 'Jurisdiction', 'org' => 'Organisation'] as $id => $label) {
      GroupType::create(['id' => $id, 'label' => $label])->save();
    }

    $relTypeStorage = $this->container->get('entity_type.manager')->getStorage('group_relationship_type');
    foreach (['jur', 'org'] as $bundle) {
      $groupType = GroupType::load($bundle);
      foreach (['group_membership', 'group_node:service_request'] as $plugin) {
        $type = $relTypeStorage->createFromPlugin($groupType, $plugin);
        if (!$relTypeStorage->load($type->id())) {
          $type->save();
        }
      }
    }

    $this->createField('group', 'jur', 'field_parent_jurisdiction', 'entity_reference', ['target_type' => 'group']);
    $this->createField('group', 'org', 'field_jurisdiction', 'entity_reference', ['target_type' => 'group']);
    $this->createField('group', 'org', 'field_service_categories', 'entity_reference', ['target_type' => 'taxonomy_term'], -1);
    $this->createField('taxonomy_term', 'service_category', 'field_jurisdiction', 'entity_reference', ['target_type' => 'group'], -1);
    $this->createField('taxonomy_term', 'service_category', 'field_service_code', 'string');
    $this->createField('taxonomy_term', 'service_category', 'field_category_gid', 'entity_reference', ['target_type' => 'group']);
    $this->createField('taxonomy_term', 'service_status', 'field_open311_mapping', 'string');
    $this->createField('node', 'service_request', 'field_jurisdiction', 'entity_reference', ['target_type' => 'group'], -1);
    $this->createField('node', 'service_request', 'field_organisation', 'entity_reference', ['target_type' => 'group'], -1);
    $this->createField('node', 'service_request', 'field_category', 'entity_reference', ['target_type' => 'taxonomy_term']);
    $this->createField('node', 'service_request', 'field_status', 'entity_reference', ['target_type' => 'taxonomy_term']);
    $this->createField('node', 'service_request', 'field_geolocation', 'geolocation', [], 1, [
      ['lat' => self::DEFAULT_LAT, 'lng' => self::DEFAULT_LNG],
    ]);
    $this->createField('user', 'user', 'field_all_groups_member', 'boolean');

    Role::load('anonymous')
      ->grantPermission('access content')
      ->grantPermission('restful get georeport_request_index_resource')
      ->grantPermission('restful get georeport_request_resource')
      ->save();
    Role::load('authenticated')
      ->grantPermission('access content')
      ->grantPermission('restful get georeport_request_index_resource')
      ->grantPermission('restful get georeport_request_resource')
      ->save();
    Role::create([
      'id' => 'area_admin',
      'label' => 'Area Admin',
      'permissions' => [
        'access content',
        'view markaspot areas',
        'edit markaspot areas',
        'publish markaspot areas',
        'view markaspot area decisions',
      ],
    ])->save();
    Role::create([
      'id' => 'citizen_author',
      'label' => 'Citizen Author',
      'permissions' => [
        'access content',
        'create service_request content',
        'edit own service_request content',
      ],
    ])->save();
    Role::create([
      'id' => 'staff_editor',
      'label' => 'Staff Editor',
      'permissions' => [
        'access content',
        'create service_request content',
        'edit any service_request content',
        'access open311 advanced properties',
      ],
    ])->save();

    GroupRole::create([
      'id' => 'jur-tenant_admin',
      'label' => 'Tenant Admin',
      'group_type' => 'jur',
      'scope' => 'individual',
      'permissions' => [
        'administer group',
        'view group',
        'view group_node:service_request entity',
        'view unpublished group_node:service_request entity',
        'create group_node:service_request entity',
        'update any group_node:service_request entity',
      ],
    ])->save();
    GroupRole::create([
      'id' => 'jur-editorial',
      'label' => 'Editorial',
      'group_type' => 'jur',
      'scope' => 'individual',
      'permissions' => [
        'view group',
        'view group_node:service_request entity',
        'view unpublished group_node:service_request entity',
        'create group_node:service_request entity',
        'update any group_node:service_request entity',
      ],
    ])->save();
    GroupRole::create([
      'id' => 'jur-author_editor',
      'label' => 'Author Editor',
      'group_type' => 'jur',
      'scope' => 'individual',
      'permissions' => [
        'view group',
        'view group_node:service_request entity',
        'update own group_node:service_request entity',
      ],
    ])->save();
    GroupRole::create([
      'id' => 'jur-member',
      'label' => 'Plain Member',
      'group_type' => 'jur',
      'scope' => 'individual',
      'permissions' => [
        'view group',
        'view group_node:service_request entity',
      ],
    ])->save();
    GroupRole::create([
      'id' => 'jur-anonymous',
      'label' => 'Anonymous',
      'group_type' => 'jur',
      'scope' => 'outsider',
      'global_role' => 'anonymous',
      'permissions' => ['view group', 'view group_node:service_request entity'],
    ])->save();
    GroupRole::create([
      'id' => 'jur-outsider',
      'label' => 'Outsider',
      'group_type' => 'jur',
      'scope' => 'outsider',
      'global_role' => 'authenticated',
      'permissions' => ['view group', 'view group_node:service_request entity'],
    ])->save();
    GroupRole::create([
      'id' => 'org-anonymous',
      'label' => 'Org Anonymous',
      'group_type' => 'org',
      'scope' => 'outsider',
      'global_role' => 'anonymous',
      'permissions' => ['view group', 'view group_node:service_request entity'],
    ])->save();
    GroupRole::create([
      'id' => 'org-outsider',
      'label' => 'Org Outsider',
      'group_type' => 'org',
      'scope' => 'outsider',
      'global_role' => 'authenticated',
      'permissions' => ['view group', 'view group_node:service_request entity'],
    ])->save();
  }

  /**
   * Creates root jurisdictions, organisations, users, and publishes root A set.
   */
  private function setUpFixtures(): void {
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    $root = User::create(['uid' => 1, 'name' => 'root', 'status' => 1]);
    $root->save();
    $this->container->get('current_user')->setAccount($root);
    $this->anonymous = new AnonymousUserSession();

    $this->rootA = Group::create(['type' => 'jur', 'label' => 'North City']);
    $this->rootA->save();
    $this->rootB = Group::create(['type' => 'jur', 'label' => 'South City']);
    $this->rootB->save();

    $this->statusOpen = Term::create(['vid' => 'service_status', 'name' => 'Open']);
    $this->statusOpen->save();
    $this->catLitter = Term::create([
      'vid' => 'service_category',
      'name' => 'Litter',
      'field_service_code' => 'LITTER',
      'field_jurisdiction' => [$this->rootA->id()],
    ]);
    $this->catLitter->save();
    $this->catLitterB = Term::create([
      'vid' => 'service_category',
      'name' => 'Litter South',
      'field_service_code' => 'LITTER_B',
      'field_jurisdiction' => [$this->rootB->id()],
    ]);
    $this->catLitterB->save();

    $this->orgNw = $this->createOrg('Unit NW', $this->rootA);
    $this->orgSw = $this->createOrg('Unit SW', $this->rootA);
    $this->orgFallback = $this->createOrg('Central Sanitation', $this->rootA);
    $this->orgTenantB = $this->createOrg('South Unit', $this->rootB, [$this->catLitterB->id()]);

    $this->rootAdminA = User::create([
      'name' => 'admin_a',
      'mail' => 'admin_a@example.test',
      'status' => 1,
      'roles' => ['area_admin'],
    ]);
    $this->rootAdminA->save();
    $this->rootA->addMember($this->rootAdminA, ['group_roles' => ['jur-tenant_admin']]);

    $this->staffA = User::create([
      'name' => 'staff_a',
      'mail' => 'staff_a@example.test',
      'status' => 1,
      'roles' => ['staff_editor'],
    ]);
    $this->staffA->save();
    $this->rootA->addMember($this->staffA, ['group_roles' => ['jur-editorial']]);

    $this->staffB = User::create([
      'name' => 'staff_b',
      'mail' => 'staff_b@example.test',
      'status' => 1,
      'roles' => ['staff_editor'],
    ]);
    $this->staffB->save();
    $this->rootB->addMember($this->staffB, ['group_roles' => ['jur-editorial']]);

    $this->plainMemberA = User::create([
      'name' => 'plain_member_a',
      'mail' => 'plain_a@example.test',
      'status' => 1,
    ]);
    $this->plainMemberA->save();
    $this->rootA->addMember($this->plainMemberA, ['group_roles' => ['jur-member']]);

    $normalizer = $this->container->get('markaspot_areas.geojson_normalizer');
    $nwGeom = $normalizer->normalizeFeatureCollection(json_encode([
      'type' => 'FeatureCollection',
      'features' => [
        [
          'type' => 'Feature',
          'properties' => ['key' => 'NW'],
          'geometry' => [
            'type' => 'Polygon',
            'coordinates' => [[[6.50, 51.35], [6.60, 51.35], [6.60, 51.45], [6.50, 51.45], [6.50, 51.35]]],
          ],
        ],
      ],
    ], JSON_THROW_ON_ERROR))['features'][0]['geometry'];
    $swGeom = $normalizer->normalizeFeatureCollection(json_encode([
      'type' => 'FeatureCollection',
      'features' => [
        [
          'type' => 'Feature',
          'properties' => ['key' => 'SW'],
          'geometry' => [
            'type' => 'Polygon',
            'coordinates' => [[[6.50, 51.25], [6.60, 51.25], [6.60, 51.35], [6.50, 51.35], [6.50, 51.25]]],
          ],
        ],
      ],
    ], JSON_THROW_ON_ERROR))['features'][0]['geometry'];

    $doc = new AreaSetDocument(
      [
        new AreaDefinition('q-nw', 'Quadrant NW', $nwGeom, 'NW'),
        new AreaDefinition('q-sw', 'Quadrant SW', $swGeom, 'SW'),
      ],
      [
        new AreaRule('r-nw', AreaRule::EFFECT_ASSIGN_ORG, 'q-nw', (string) $this->orgNw->uuid(), (int) $this->orgNw->id(), [(int) $this->catLitter->id()], 10),
        new AreaRule('r-sw', AreaRule::EFFECT_ASSIGN_ORG, 'q-sw', (string) $this->orgSw->uuid(), (int) $this->orgSw->id(), [(int) $this->catLitter->id()], 10),
        new AreaRule('r-fb', AreaRule::EFFECT_ASSIGN_ORG, NULL, (string) $this->orgFallback->uuid(), (int) $this->orgFallback->id(), [(int) $this->catLitter->id()], 10),
      ],
    );

    $manager = $this->container->get('markaspot_areas.set_manager');
    $scope = new AreaScope((int) $this->rootA->id());
    $draft = $manager->saveDraft($scope, $doc, NULL, NULL, $this->rootAdminA, 'Initial draft');
    $manager->publish($scope, (int) $draft->getDraftRevisionId(), NULL, $this->rootAdminA, 'Publish parity set');
  }

  /**
   * Creates an organisation group.
   *
   * @param string $label
   *   Group label.
   * @param \Drupal\group\Entity\GroupInterface $jurisdiction
   *   Owning jurisdiction.
   * @param int[] $categoryIds
   *   Optional bound category term IDs.
   */
  private function createOrg(string $label, GroupInterface $jurisdiction, array $categoryIds = []): GroupInterface {
    $values = [
      'type' => 'org',
      'label' => $label,
      'field_jurisdiction' => $jurisdiction->id(),
    ];
    if ($categoryIds !== []) {
      $values['field_service_categories'] = $categoryIds;
    }
    $org = Group::create($values);
    $org->save();
    return $org;
  }

  /**
   * Creates a field storage + config if absent.
   *
   * @param string $entityType
   *   Entity type ID.
   * @param string $bundle
   *   Bundle machine name.
   * @param string $fieldName
   *   Field machine name.
   * @param string $fieldType
   *   Field type plugin ID.
   * @param array<string, mixed> $settings
   *   Field storage settings.
   * @param int $cardinality
   *   Field storage cardinality.
   * @param array<int, array<string, mixed>> $defaultValue
   *   Optional field default value.
   */
  private function createField(
    string $entityType,
    string $bundle,
    string $fieldName,
    string $fieldType,
    array $settings = [],
    int $cardinality = 1,
    array $defaultValue = [],
  ): void {
    if (!FieldStorageConfig::loadByName($entityType, $fieldName)) {
      FieldStorageConfig::create([
        'field_name' => $fieldName,
        'entity_type' => $entityType,
        'type' => $fieldType,
        'settings' => $settings,
        'cardinality' => $cardinality,
      ])->save();
    }
    if (!FieldConfig::loadByName($entityType, $bundle, $fieldName)) {
      $values = [
        'field_name' => $fieldName,
        'entity_type' => $entityType,
        'bundle' => $bundle,
        'label' => $fieldName,
      ];
      if ($defaultValue !== []) {
        $values['default_value'] = $defaultValue;
      }
      FieldConfig::create($values)->save();
    }
  }

  /**
   * Writes validation defaultLocation bypassing config schema checks.
   */
  private function setValidationDefaultLocation(string $value): void {
    $this->container->get('config.storage')->write('markaspot_validation.settings', [
      'defaultLocation' => $value,
    ]);
    $this->container->get('config.factory')->reset('markaspot_validation.settings');
  }

  /**
   * Reloads a node fresh from storage.
   */
  private function reloadNode(int $nid): Node {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([$nid]);
    $node = $storage->load($nid);
    $this->assertInstanceOf(Node::class, $node);
    return $node;
  }

  /**
   * Extracts sorted integer target IDs from a node field.
   *
   * @return int[]
   *   Sorted target IDs.
   */
  private function extractIds(Node $node, string $fieldName): array {
    $ids = [];
    foreach ($node->get($fieldName)->getValue() as $item) {
      if (isset($item['target_id']) && is_numeric($item['target_id'])) {
        $ids[] = (int) $item['target_id'];
      }
    }
    sort($ids);
    return $ids;
  }

}
