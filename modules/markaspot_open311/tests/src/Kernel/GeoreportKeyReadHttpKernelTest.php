<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_open311\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Authentication\AuthenticationProviderInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupInterface;
use Drupal\group\Entity\GroupRole;
use Drupal\group\Entity\GroupType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\markaspot_nuxt\Authentication\SessionBoundApiKeyAuth;
use Drupal\markaspot_open311\Authentication\VerifiedApiKeyAuth;
use Drupal\markaspot_open311\Authentication\VerifiedApiKeyStore;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\rest\Entity\RestResourceConfig;
use Drupal\services_api_key_auth\Authentication\Provider\ApiKeyAuth;
use Drupal\services_api_key_auth\Entity\ApiKey;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests plain API-key GeoReport reads over HTTP under real group grants.
 *
 * Secures that list and single reads with a real API key return only
 * published requests while the reading account's group grants also cover
 * unpublished ones: its member role carries the draft permission, group
 * relationships and markaspot_group node grants are real, and it holds
 * neither the Open311 advanced permission nor bypass node access.
 *
 * @group markaspot_open311
 */
#[RunTestsInSeparateProcesses]
final class GeoreportKeyReadHttpKernelTest extends KernelTestBase {

  /**
   * The API key value sent in the request header.
   */
  private const KEY = 'kernel-test-key-0001';
  private const INTEGRATION_KEY = 'kernel-test-key-0002';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'field_permissions', 'file', 'filter', 'text',
    'node', 'taxonomy', 'serialization', 'rest', 'token', 'page_cache', 'dynamic_page_cache',
    'entity', 'flexible_permissions', 'group', 'gnode',
    'services_api_key_auth', 'markaspot_validation', 'markaspot_request_id',
    'markaspot_group', 'markaspot_nuxt', 'markaspot_open311', 'markaspot_restricted_filter_test',
  ];

  /**
   * The account the key maps to.
   */
  private UserInterface $keyAccount;

  /**
   * The test jurisdiction group.
   */
  private GroupInterface $jurisdiction;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'node', 'taxonomy_term', 'group', 'group_relationship', 'group_config_wrapper'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'field', 'filter', 'node', 'group', 'services_api_key_auth']);
    $settings = Yaml::decode((string) file_get_contents(
      $this->container->get('extension.list.module')->getPath('markaspot_open311') . '/config/install/markaspot_open311.settings.yml'
    ));
    unset($settings['_core']);
    $this->config('markaspot_open311.settings')->setData($settings)->save();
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

    NodeType::create(['type' => 'service_request', 'name' => 'Service Request'])->save();
    $this->createRequestFields();
    GroupType::create(['id' => 'jur', 'label' => 'Jurisdiction'])->save();
    $relationshipTypes = $this->container->get('entity_type.manager')->getStorage('group_relationship_type');
    foreach (['group_membership', 'group_node:service_request'] as $plugin) {
      $type = $relationshipTypes->createFromPlugin(GroupType::load('jur'), $plugin);
      if (!$relationshipTypes->load($type->id())) {
        $type->save();
      }
    }
    // A simple member role that wrongly carries the draft permission.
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
    Role::load('authenticated')
      ->grantPermission('access content')
      ->grantPermission('restful get georeport_request_index_resource')
      ->grantPermission('restful get georeport_request_resource')
      ->save();

    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    $root = User::create(['uid' => 1, 'name' => 'root', 'status' => 1]);
    $root->save();
    $this->container->get('current_user')->setAccount($root);

    $this->keyAccount = User::create(['name' => 'api_user', 'status' => 1]);
    $this->keyAccount->save();
    ApiKey::create([
      'id' => 'frontend',
      'label' => 'Frontend',
      'key' => self::KEY,
      'user_uuid' => $this->keyAccount->uuid(),
    ])->save();

    $jurisdiction = Group::create(['type' => 'jur', 'label' => 'Jurisdiction']);
    $jurisdiction->save();
    $this->jurisdiction = $jurisdiction;
    $jurisdiction->addMember($this->keyAccount, ['group_roles' => ['jur-member']]);
    // No category: organisation routing on save is not under test here.
    $this->createRequest($jurisdiction, TRUE, 'REQ-PUB-1');
    $this->createRequest($jurisdiction, FALSE, 'REQ-DRAFT-1');

    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Positive control: the group grants apply to the reading account.
   *
   * Without it the key read assertions below could pass vacuously.
   */
  public function testSessionReadSeesDraft(): void {
    $this->assertFalse($this->keyAccount->hasPermission('bypass node access'));
    $this->assertFalse($this->keyAccount->hasPermission('access open311 advanced properties'));
    $this->assertArrayHasKey('markaspot_jurisdiction', markaspot_group_node_grants($this->keyAccount, 'view'));
    $this->container->get('current_user')->setAccount($this->keyAccount);

    $this->assertSame(['REQ-DRAFT-1', 'REQ-PUB-1'], $this->requestIds($this->get('/georeport/v2/requests.json')));
  }

  /**
   * The wrapped API key auth provider remains compatible with ApiKeyAuth hints.
   */
  public function testWrappedApiKeyAuthPreservesTypeAndProviderMetadata(): void {
    $provider = $this->container->get('services_api_key_auth.authentication.api_key_auth');
    $this->assertInstanceOf(ApiKeyAuth::class, $provider);

    $providers = $this->container->getParameter('authentication_providers');
    $this->assertIsArray($providers);
    $this->assertSame('services_api_key_auth', $providers['api_key_auth'] ?? NULL);
  }

  /**
   * A key read of the list returns only the published request.
   */
  public function testKeyReadListReturnsPublishedOnly(): void {
    $response = $this->get('/georeport/v2/requests.json', self::KEY);

    $this->assertSame(['REQ-PUB-1'], $this->requestIds($response));
  }

  /**
   * Only key callers can drop the permission flags, and nothing else changes.
   */
  public function testKeyReadCanOmitPermissionFlags(): void {
    Role::load('authenticated')->grantPermission('access open311 extension')->save();
    $list = '/georeport/v2/requests.json?extensions=summary';
    $flags = ['permissions' => TRUE, 'editable' => TRUE];

    $full = $this->firstRequest($this->get($list, self::KEY));
    $this->assertSame(['view', 'update', 'delete'], array_keys($full['extended_attributes']['markaspot']['permissions']));
    $this->assertFalse($full['extended_attributes']['markaspot']['editable']);

    // Every other value, and the internal marker sent from outside, keep the
    // response as it was.
    foreach (['&permissions=true', '&permissions=0', '&permissions[]=false', '&_omit_permissions=1'] as $suffix) {
      $this->assertSame($full, $this->firstRequest($this->get($list . $suffix, self::KEY)), $suffix);
    }

    $lean = $this->firstRequest($this->get($list . '&permissions=false', self::KEY));
    $this->assertSame([], array_intersect_key($lean['extended_attributes']['markaspot'], $flags));
    $expected = $full;
    $expected['extended_attributes']['markaspot'] = array_diff_key($full['extended_attributes']['markaspot'], $flags);
    $this->assertSame($expected, $lean);

    // The visible reports stay the same: published ones only.
    $this->assertSame(['REQ-PUB-1'], $this->requestIds($this->get($list . '&permissions=false', self::KEY)));

    // The single request ignores the opt-out.
    $single = $this->firstRequest($this->get('/georeport/v2/requests/REQ-PUB-1.json?extensions=true&permissions=false&_omit_permissions=1', self::KEY));
    $this->assertArrayHasKey('permissions', $single['extended_attributes']['markaspot']);

    // A signed-in user keeps the flags although the client opts out.
    $this->container->get('current_user')->setAccount($this->keyAccount);
    $session = $this->firstRequest($this->get($list . '&permissions=false'));
    $this->assertArrayHasKey('permissions', $session['extended_attributes']['markaspot']);
    $this->assertArrayHasKey('editable', $session['extended_attributes']['markaspot']);
  }

  /**
   * The grant follows the authenticated credential when accounts are shared.
   */
  public function testRestrictedFilterUsesAuthenticatedCredential(): void {
    $this->createRequest($this->jurisdiction, TRUE, 'REQ-TRANSFERRED-1', 1);
    ApiKey::create([
      'id' => 'integration',
      'label' => 'Integration',
      'key' => self::INTEGRATION_KEY,
      'user_uuid' => $this->keyAccount->uuid(),
    ])->save();
    $this->config('markaspot_open311.restricted_list_filters')
      ->set('grants.integration', ['field_fixture_status'])
      ->save();
    $this->config('services_api_key_auth.settings')
      ->set('api_key_get_parameter_name', 'fixture_token')
      ->save();
    $this->config('system.performance')->set('cache.page.max_age', 300)->save();

    $path = '/georeport/v2/requests.json';
    $filter = $path . '?field_fixture_status=0';
    $baseline = ['REQ-PUB-1', 'REQ-TRANSFERRED-1'];
    $response = $this->get($filter, self::INTEGRATION_KEY);
    $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    $this->assertSame('UNCACHEABLE (no cacheability)', $response->headers->get('X-Drupal-Dynamic-Cache'));
    $this->assertSame('UNCACHEABLE (request policy)', $response->headers->get('X-Drupal-Cache'));
    $this->assertSame(['REQ-PUB-1'], $this->requestIds($response));
    $this->assertSame(['REQ-PUB-1'], $this->requestIds($this->get($filter . '&fixture_token=' . self::INTEGRATION_KEY)));
    $response = $this->get($filter, self::KEY);
    $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    $this->assertSame('UNCACHEABLE (no cacheability)', $response->headers->get('X-Drupal-Dynamic-Cache'));
    $this->assertSame('UNCACHEABLE (request policy)', $response->headers->get('X-Drupal-Cache'));
    $this->assertSame($baseline, $this->requestIds($response));
    $this->assertSame($baseline, $this->requestIds($this->get($filter . '&fixture_token=' . self::INTEGRATION_KEY, self::KEY)));
    $this->assertSame(['REQ-PUB-1'], $this->requestIds($this->get($filter . '&fixture_token=' . self::KEY, self::INTEGRATION_KEY)));
    $this->assertSame($baseline, $this->requestIds($this->get($path . '?field_fixture_status[]=0', self::INTEGRATION_KEY)));

    // Direct ?id= collection lookups also honor granted restricted filters.
    $this->assertSame([], $this->requestIds($this->get($path . '?id=REQ-TRANSFERRED-1&field_fixture_status=0', self::INTEGRATION_KEY)));
    $this->assertSame(['REQ-PUB-1'], $this->requestIds($this->get($path . '?id=REQ-PUB-1&field_fixture_status=0', self::INTEGRATION_KEY)));
    $this->assertSame(['REQ-TRANSFERRED-1'], $this->requestIds($this->get($path . '?id=REQ-TRANSFERRED-1&field_fixture_status=0', self::KEY)));

    // Blocked API-only accounts only receive grants when allow_blocked_user is
    // explicitly TRUE on the key entity; blocked accounts without it stay off.
    $blockedAllowed = User::create(['name' => 'api_blocked_allowed', 'status' => 0]);
    $blockedAllowed->save();
    $this->jurisdiction->addMember($blockedAllowed, ['group_roles' => ['jur-member']]);
    ApiKey::create([
      'id' => 'integration_blocked_allowed',
      'label' => 'Integration blocked allowed',
      'key' => 'kernel-test-key-blocked-allow',
      'user_uuid' => $blockedAllowed->uuid(),
      'allow_blocked_user' => TRUE,
    ])->save();

    $blockedDenied = User::create(['name' => 'api_blocked_denied', 'status' => 0]);
    $blockedDenied->save();
    $this->jurisdiction->addMember($blockedDenied, ['group_roles' => ['jur-member']]);
    ApiKey::create([
      'id' => 'integration_blocked_denied',
      'label' => 'Integration blocked denied',
      'key' => 'kernel-test-key-blocked-deny',
      'user_uuid' => $blockedDenied->uuid(),
    ])->save();

    $this->config('markaspot_open311.restricted_list_filters')
      ->set('grants.integration_blocked_allowed', ['field_fixture_status'])
      ->set('grants.integration_blocked_denied', ['field_fixture_status'])
      ->save();

    $apiKeyDef = $this->container->get('entity_type.manager')->getDefinition('api_key');
    $supportsAllowBlocked = in_array('allow_blocked_user', $apiKeyDef->get('config_export') ?? [], TRUE);
    $provider = $this->container->get('services_api_key_auth.authentication.api_key_auth');
    // markaspot_nuxt may wrap the provider once more, so read the recorded
    // identity from the store that the list filters use.
    $store = $this->container->get('markaspot_open311.verified_api_key_store');
    $this->assertInstanceOf(VerifiedApiKeyStore::class, $store);

    if ($supportsAllowBlocked) {
      // Newer contrib persists allow_blocked_user in config; reload from
      // storage so the persisted flag is exercised end to end.
      $this->container->get('entity_type.manager')->getStorage('api_key')->resetCache();
      $allowedReq = Request::create($filter);
      $allowedReq->headers->set('api_key', 'kernel-test-key-blocked-allow');
      $allowedAccount = $provider->authenticate($allowedReq);
      $this->assertInstanceOf(UserInterface::class, $allowedAccount);
      $this->assertSame('integration_blocked_allowed', $store->credentialId($allowedReq, $allowedAccount));
    }

    // Exercise VerifiedApiKeyAuth directly with in-memory ApiKey entities so
    // the allow_blocked_user === TRUE vs FALSE/NULL contract is verified on
    // both older and newer contrib versions.
    foreach ([
      ['allow_blocked_user' => TRUE, 'expected' => 'integration_blocked_allowed'],
      ['allow_blocked_user' => FALSE, 'expected' => NULL],
      ['allow_blocked_user' => NULL, 'expected' => NULL],
    ] as $case) {
      $keyEntity = ApiKey::create([
        'id' => 'integration_blocked_allowed',
        'label' => 'Blocked key',
        'key' => 'kernel-test-key-blocked-allow',
        'user_uuid' => $blockedAllowed->uuid(),
      ]);
      $keyEntity->set('allow_blocked_user', $case['allow_blocked_user']);
      $this->assertSame($case['allow_blocked_user'], $keyEntity->get('allow_blocked_user'));
      $storage = $this->createStub(EntityStorageInterface::class);
      $storage->method('loadByProperties')->willReturn([$keyEntity]);
      $etm = $this->createStub(EntityTypeManagerInterface::class);
      $etm->method('getStorage')->with('api_key')->willReturn($storage);
      $inner = new class ($blockedAllowed) implements AuthenticationProviderInterface {

        /**
         * Constructs the stub provider.
         */
        public function __construct(private readonly UserInterface $account) {}

        /**
         * {@inheritdoc}
         */
        public function applies(Request $request): bool {
          return TRUE;
        }

        /**
         * {@inheritdoc}
         */
        public function authenticate(Request $request): UserInterface {
          return $this->account;
        }

        /**
         * Returns the test key value.
         */
        public function getKey(Request $request): string {
          return 'kernel-test-key-blocked-allow';
        }

      };
      $wrapper = new VerifiedApiKeyAuth(
        $inner,
        $this->container->get('config.factory'),
        $etm,
        new VerifiedApiKeyStore(),
      );
      $req = Request::create($filter);
      $this->assertSame($blockedAllowed, $wrapper->authenticate($req));
      $this->assertSame($case['expected'], $wrapper->credentialId($req, $blockedAllowed));
    }

    // Newer services_api_key_auth returns NULL for blocked accounts without
    // allow_blocked_user while older contrib returns the UserInterface; either
    // way, no restricted-filter credential identity may be recorded.
    $deniedReq = Request::create($filter);
    $deniedReq->headers->set('api_key', 'kernel-test-key-blocked-deny');
    $deniedAccount = $provider->authenticate($deniedReq);
    $this->assertTrue($deniedAccount === NULL || $deniedAccount instanceof UserInterface);
    $this->assertNull($store->credentialId($deniedReq, $blockedDenied));

    // Explicit cleanup, failed reauthentication, and duplicated requests must
    // not retain or inherit a recorded credential identity.
    $lifecycleReq = Request::create($filter);
    $lifecycleReq->headers->set('api_key', self::INTEGRATION_KEY);
    $authAccount = $provider->authenticate($lifecycleReq);
    $this->assertInstanceOf(UserInterface::class, $authAccount);
    $this->assertSame('integration', $store->credentialId($lifecycleReq, $authAccount));
    $duplicatedReq = clone $lifecycleReq;
    $this->assertNull($store->credentialId($duplicatedReq, $authAccount));

    $provider->cleanup($lifecycleReq);
    $this->assertNull($store->credentialId($lifecycleReq, $authAccount));

    $provider->authenticate($lifecycleReq);
    $this->assertSame('integration', $store->credentialId($lifecycleReq, $authAccount));
    $lifecycleReq->headers->set('api_key', 'invalid-unknown-key');
    $this->assertNull($provider->authenticate($lifecycleReq));
    $this->assertNull($store->credentialId($lifecycleReq, $authAccount));

    Role::load('anonymous')
      ->grantPermission('access content')
      ->grantPermission('restful get georeport_request_index_resource')
      ->save();
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $this->assertSame($this->requestIds($this->get($path)), $this->requestIds($this->get($filter)));
    $this->container->get('current_user')->setAccount($this->keyAccount);
    $this->assertSame($this->requestIds($this->get($path)), $this->requestIds($this->get($filter)));
  }

  /**
   * Both provider wrappers stack: the session wins and drops the key grant.
   */
  public function testSessionPrecedenceWrapsCredentialVerification(): void {
    ApiKey::create([
      'id' => 'integration',
      'label' => 'Integration',
      'key' => self::INTEGRATION_KEY,
      'user_uuid' => $this->keyAccount->uuid(),
    ])->save();
    $this->config('markaspot_open311.restricted_list_filters')
      ->set('grants.integration', ['field_fixture_status'])
      ->save();

    $provider = $this->container->get('services_api_key_auth.authentication.api_key_auth');
    $this->assertInstanceOf(SessionBoundApiKeyAuth::class, $provider);
    $store = $this->container->get('markaspot_open311.verified_api_key_store');
    $this->assertInstanceOf(VerifiedApiKeyStore::class, $store);

    // Without a session the inner wrapper still records the credential.
    $request = Request::create('/georeport/v2/requests.json');
    $request->headers->set('api_key', self::INTEGRATION_KEY);
    $this->assertTrue($provider->applies($request));
    $account = $provider->authenticate($request);
    $this->assertInstanceOf(UserInterface::class, $account);
    $this->assertSame((string) $this->keyAccount->id(), (string) $account->id());
    $this->assertSame('integration', $store->credentialId($request, $account));

    // With a session cookie the key neither authenticates nor grants filters.
    $options = $this->container->get('session_configuration')->getOptions($request);
    $mixed = Request::create('/georeport/v2/requests.json', 'GET', [], [$options['name'] => 'synthetic-session']);
    $mixed->headers->set('api_key', self::INTEGRATION_KEY);
    $this->assertFalse($provider->applies($mixed));
    $this->assertNull($provider->authenticate($mixed));
    $this->assertNull($store->credentialId($mixed, $this->keyAccount));
    $this->assertTrue($provider->hasUnderlyingCredentials($mixed));

    // Over HTTP the key alone narrows the list; next to a session cookie it
    // neither narrows the list nor authenticates.
    $this->createRequest($this->jurisdiction, TRUE, 'REQ-TRANSFERRED-1', 1);
    Role::load('anonymous')
      ->grantPermission('access content')
      ->grantPermission('restful get georeport_request_index_resource')
      ->save();
    GroupRole::create([
      'id' => 'jur-anonymous',
      'label' => 'Anonymous',
      'group_type' => 'jur',
      'scope' => 'outsider',
      'global_role' => 'anonymous',
      'permissions' => ['view group', 'view group_node:service_request entity'],
    ])->save();
    $filter = '/georeport/v2/requests.json?field_fixture_status=0';
    $this->assertSame(['REQ-PUB-1'], $this->requestIds($this->get($filter, self::INTEGRATION_KEY)));

    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $http = Request::create($filter, 'GET', [], [$options['name'] => 'synthetic-session']);
    $http->headers->set('Accept', 'application/json');
    $http->headers->set('api_key', self::INTEGRATION_KEY);
    $response = $this->container->get('http_kernel')->handle($http);
    $this->assertSame(['REQ-PUB-1', 'REQ-TRANSFERRED-1'], $this->requestIds($response));
    $this->assertTrue($this->container->get('current_user')->isAnonymous());
  }

  /**
   * A key read of a single draft answers like an unknown request ID.
   */
  public function testKeyReadSingleRequestReturnsPublishedOnly(): void {
    $draft = $this->get('/georeport/v2/requests/REQ-DRAFT-1.json', self::KEY);
    $missing = $this->get('/georeport/v2/requests/REQ-NONE-1.json', self::KEY);

    // Current behaviour for an unknown ID: 200 with an empty list. The draft
    // must not be distinguishable from it.
    $this->assertSame(200, $missing->getStatusCode(), (string) $missing->getContent());
    $this->assertSame([], json_decode((string) $missing->getContent(), TRUE, 512, JSON_THROW_ON_ERROR));
    $this->assertSame(200, $draft->getStatusCode(), (string) $draft->getContent());
    $this->assertSame([], json_decode((string) $draft->getContent(), TRUE, 512, JSON_THROW_ON_ERROR));
    $this->assertSame((string) $missing->getContent(), (string) $draft->getContent());
    $this->assertSame($missing->headers->get('Content-Type'), $draft->headers->get('Content-Type'));

    $published = $this->get('/georeport/v2/requests/REQ-PUB-1.json', self::KEY);
    $this->assertSame(['REQ-PUB-1'], $this->requestIds($published));
  }

  /**
   * Sends a GET request through the HTTP kernel.
   */
  private function get(string $path, ?string $key = NULL): Response {
    if ($key !== NULL || str_contains($path, 'fixture_token=')) {
      // The key alone must authenticate; no session account carries over.
      $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    }
    $request = Request::create($path);
    $request->headers->set('Accept', 'application/json');
    if ($key !== NULL) {
      $request->headers->set('api_key', $key);
    }
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * Returns the first service request of a successful GeoReport response.
   */
  private function firstRequest(Response $response): array {
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $decoded = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertNotEmpty($decoded);
    return $decoded[0];
  }

  /**
   * Extracts the service request IDs of a GeoReport JSON response.
   *
   * @return string[]
   *   Sorted service request IDs.
   */
  private function requestIds(Response $response, bool $expectOk = TRUE): array {
    if ($expectOk) {
      $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }
    $decoded = json_decode((string) $response->getContent(), TRUE);
    $ids = [];
    foreach (is_array($decoded) && array_is_list($decoded) ? $decoded : [] as $item) {
      if (is_array($item) && isset($item['service_request_id'])) {
        $ids[] = (string) $item['service_request_id'];
      }
    }
    sort($ids);
    return $ids;
  }

  /**
   * Creates the fields the request mapper and the group grants read.
   */
  private function createRequestFields(): void {
    Vocabulary::create(['vid' => 'service_category', 'name' => 'Category'])->save();
    Vocabulary::create(['vid' => 'service_status', 'name' => 'Status'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_fixture_status',
      'entity_type' => 'node',
      'type' => 'integer',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_fixture_status',
      'entity_type' => 'node',
      'bundle' => 'service_request',
    ])->save();
    $fields = [
      'field_category' => ['taxonomy_term', 'service_category'],
      'field_status' => ['taxonomy_term', 'service_status'],
      'field_jurisdiction' => ['group', NULL],
      'field_organisation' => ['group', NULL],
    ];
    foreach ($fields as $name => [$target, $bundle]) {
      FieldStorageConfig::create([
        'field_name' => $name,
        'entity_type' => 'node',
        'type' => 'entity_reference',
        'settings' => ['target_type' => $target],
      ])->save();
      FieldConfig::create([
        'field_name' => $name,
        'entity_type' => 'node',
        'bundle' => 'service_request',
        'label' => $name,
        'settings' => $bundle === NULL ? [] : [
          'handler' => 'default:taxonomy_term',
          'handler_settings' => ['target_bundles' => [$bundle => $bundle]],
        ],
      ])->save();
    }
    FieldStorageConfig::create([
      'field_name' => 'field_all_groups_member',
      'entity_type' => 'user',
      'type' => 'boolean',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_all_groups_member',
      'entity_type' => 'user',
      'bundle' => 'user',
      'label' => 'All groups member',
    ])->save();
  }

  /**
   * Creates a service request in a jurisdiction, authored by uid 1.
   */
  private function createRequest(GroupInterface $jurisdiction, bool $published, string $requestId, int $fixtureStatus = 0): void {
    $node = Node::create([
      'type' => 'service_request',
      'field_fixture_status' => $fixtureStatus,
      'title' => $published ? 'Published request' : 'Draft request',
      'uid' => 1,
      'status' => (int) $published,
      'request_id' => $requestId,
      'field_jurisdiction' => $jurisdiction->id(),
      'created' => 100,
      'changed' => 100,
    ]);
    $node->save();
    if ($jurisdiction->getRelationshipsByEntity($node, 'group_node:service_request') === []) {
      $jurisdiction->addRelationship($node, 'group_node:service_request');
    }
  }

}
