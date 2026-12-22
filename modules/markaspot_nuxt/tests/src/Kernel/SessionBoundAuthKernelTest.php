<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_nuxt\Kernel;

use Drupal\Core\Cache\NullBackend;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\PageCache\ChainRequestPolicy;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupRole;
use Drupal\group\Entity\GroupType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\markaspot_nuxt\Authentication\SessionBoundApiKeyAuth;
use Drupal\markaspot_nuxt\Authentication\SessionBoundAuthenticationProviderInterface;
use Drupal\markaspot_nuxt\Authentication\SessionBoundChallengeAuthenticationProvider;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\services_api_key_auth\Authentication\Provider\ApiKeyAuth;
use Drupal\services_api_key_auth\Entity\ApiKey;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group as TestGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Tests single-identity authentication binding under the real Drupal container.
 */
#[TestGroup('markaspot_nuxt')]
#[RunTestsInSeparateProcesses]
final class SessionBoundAuthKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'options',
    'filter',
    'text',
    'node',
    'taxonomy',
    'file',
    'image',
    'serialization',
    'jsonapi',
    'jsonapi_extras',
    'dynamic_page_cache',
    'entity',
    'flexible_permissions',
    'group',
    'gnode',
    'services_api_key_auth',
    'basic_auth',
    'markaspot_group',
    'markaspot_nuxt',
  ];

  /**
   * Account bound to the Drupal session cookie.
   */
  private UserInterface $sessionUser;

  /**
   * Account bound to the API key and BasicAuth credentials.
   */
  private UserInterface $statelessUser;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // Keep enabled profile modules discoverable for permission providers.
    $container->setParameter('install_profile', NULL);
    // Avoid MemoryBackend serializing jsonapi_extras WeakMap instances.
    $container->register('test.jsonapi_resource_cache', NullBackend::class)
      ->setArguments(['jsonapi_resource_types']);
    $container->getDefinition('jsonapi.resource_type.repository')
      ->replaceArgument(3, new Reference('test.jsonapi_resource_cache'));
    // Keep all tagged dynamic_page_cache_request_policy services (including
    // markaspot_nuxt.disallow_api_key_dynamic_page_cache_policy) while removing
    // only the CLI exclusion so Dynamic Page Cache runs in kernel HTTP tests.
    $container->getDefinition('dynamic_page_cache_request_policy')
      ->setClass(SessionBoundTestBrowserRequestPolicy::class)
      ->setArguments([]);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'node', 'group', 'group_relationship', 'group_config_wrapper'] as $entityType) {
      $this->installEntitySchema($entityType);
    }
    $this->installSchema('node', ['node_access']);
    $this->installConfig([
      'system',
      'user',
      'field',
      'node',
      'group',
      'jsonapi',
      'jsonapi_extras',
      'services_api_key_auth',
    ]);

    $this->config('services_api_key_auth.settings')
      ->set('api_key_request_header_name', 'api_key')
      ->set('api_key_get_parameter_name', 'api_key')
      ->set('api_key_post_parameter_name', 'api_key')
      ->save();

    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    User::create([
      'uid' => 1,
      'name' => 'admin_user',
      'mail' => 'admin@example.test',
      'status' => 1,
    ])->save();

    $this->sessionUser = User::create([
      'name' => 'session_user',
      'mail' => 'session@example.test',
      'pass' => 'session-only-password',
      'status' => 1,
    ]);
    $this->sessionUser->save();

    $this->statelessUser = User::create([
      'name' => 'stateless_user',
      'mail' => 'stateless@example.test',
      'pass' => 'stateless-only-password',
      'status' => 1,
    ]);
    $this->statelessUser->save();

    $this->assertGreaterThan(1, (int) $this->sessionUser->id());
    $this->assertGreaterThan(1, (int) $this->statelessUser->id());

    ApiKey::create([
      'id' => 'test_api_key',
      'label' => 'Test API key',
      'key' => 'synthetic-api-key-value',
      'user_uuid' => $this->statelessUser->uuid(),
    ])->save();
  }

  /**
   * AuthenticationCollector registers only the session-bound wrappers.
   */
  public function testAuthenticationCollectorUsesWrappedProviders(): void {
    $collector = $this->container->get('authentication_collector');
    $apiKeyProvider = $collector->getProvider('api_key_auth');
    $this->assertInstanceOf(SessionBoundApiKeyAuth::class, $apiKeyProvider);
    $this->assertInstanceOf(ApiKeyAuth::class, $apiKeyProvider);
    $this->assertInstanceOf(SessionBoundAuthenticationProviderInterface::class, $apiKeyProvider);
    $this->assertInstanceOf(
      SessionBoundChallengeAuthenticationProvider::class,
      $collector->getProvider('basic_auth')
    );

    $providers = $this->container->getParameter('authentication_providers');
    $this->assertSame('services_api_key_auth', $providers['api_key_auth'] ?? NULL);
    $this->assertSame('basic_auth', $providers['basic_auth'] ?? NULL);
  }

  /**
   * Session cookies take precedence over default and custom-named API keys.
   */
  public function testSessionCookieWinsOverApiKeyHeaderQueryAndPostBody(): void {
    $authManager = $this->container->get('authentication');
    $apiKeyProvider = $this->container->get('services_api_key_auth.authentication.api_key_auth');

    $cases = [
      'header' => $this->createSessionRequest('/georeport/v2/requests.json', 'GET', (int) $this->sessionUser->id(), [], [
        'HTTP_API_KEY' => 'synthetic-api-key-value',
      ]),
      'query' => $this->createSessionRequest('/georeport/v2/requests.json?api_key=synthetic-api-key-value', 'GET', (int) $this->sessionUser->id()),
      'post_body' => $this->createSessionRequest('/georeport/v2/requests.json', 'POST', (int) $this->sessionUser->id(), [
        'api_key' => 'synthetic-api-key-value',
      ]),
    ];

    foreach ($cases as $label => $request) {
      $this->assertFalse($apiKeyProvider->applies($request), "$label: api_key_auth must decline when a session cookie exists.");
      $this->assertNull($apiKeyProvider->authenticate($request), "$label: direct authenticate() must fail closed with a session cookie.");
      $account = $authManager->authenticate($request);
      $this->assertNotNull($account, "$label: cookie session must authenticate.");
      $this->assertSame((int) $this->sessionUser->id(), (int) $account->id(), "$label: session user must win over api_key user.");
    }

    $this->config('services_api_key_auth.settings')
      ->set('api_key_request_header_name', 'x-tenant-api-token')
      ->set('api_key_get_parameter_name', 'tenant_token')
      ->set('api_key_post_parameter_name', 'tenant_post_token')
      ->save();

    $customCases = [
      'custom_header' => $this->createSessionRequest('/jsonapi/node/service_request', 'GET', (int) $this->sessionUser->id(), [], [
        'HTTP_X_TENANT_API_TOKEN' => 'synthetic-api-key-value',
      ]),
      'custom_query' => $this->createSessionRequest('/jsonapi/node/service_request?tenant_token=synthetic-api-key-value', 'GET', (int) $this->sessionUser->id()),
      'custom_post' => $this->createSessionRequest('/api/ai/analyze', 'POST', (int) $this->sessionUser->id(), [
        'tenant_post_token' => 'synthetic-api-key-value',
      ]),
    ];

    foreach ($customCases as $label => $request) {
      $this->assertFalse($apiKeyProvider->applies($request), "$label: custom-named api_key must decline when a session cookie exists.");
      $this->assertNull($apiKeyProvider->authenticate($request), "$label: direct authenticate() must fail closed with a session cookie.");
      $account = $authManager->authenticate($request);
      $this->assertNotNull($account, "$label: cookie session must authenticate.");
      $this->assertSame((int) $this->sessionUser->id(), (int) $account->id(), "$label: session user must win over custom api_key.");
    }
  }

  /**
   * Session cookies take precedence over BasicAuth and Php-Auth-* headers.
   */
  public function testSessionCookieWinsOverBasicAuthAndPhpAuthHeaders(): void {
    $authManager = $this->container->get('authentication');
    $basicProvider = $this->container->get('basic_auth.authentication.basic_auth');
    $basicHeader = 'Basic ' . base64_encode('stateless_user:stateless-only-password');

    $cases = [
      'authorization_basic' => $this->createSessionRequest('/jsonapi/node/service_request', 'GET', (int) $this->sessionUser->id(), [], [
        'HTTP_AUTHORIZATION' => $basicHeader,
      ]),
      'http_php_auth_headers' => $this->createSessionRequest('/jsonapi/node/service_request', 'GET', (int) $this->sessionUser->id(), [], [
        'HTTP_PHP_AUTH_USER' => 'stateless_user',
        'HTTP_PHP_AUTH_PW' => 'stateless-only-password',
      ]),
      'server_php_auth_vars' => $this->createSessionRequest('/jsonapi/node/service_request', 'GET', (int) $this->sessionUser->id(), [], [
        'PHP_AUTH_USER' => 'stateless_user',
        'PHP_AUTH_PW' => 'stateless-only-password',
      ]),
    ];

    foreach ($cases as $label => $request) {
      $this->assertFalse($basicProvider->applies($request), "$label: basic_auth must decline when a session cookie exists.");
      $this->assertNull($basicProvider->authenticate($request), "$label: direct authenticate() must fail closed with a session cookie.");
      $account = $authManager->authenticate($request);
      $this->assertNotNull($account, "$label: cookie session must authenticate.");
      $this->assertSame((int) $this->sessionUser->id(), (int) $account->id(), "$label: session user must win over basic_auth user.");
    }
  }

  /**
   * A stale or invalid session cookie never falls back to API key or BasicAuth.
   */
  public function testStaleSessionCookieDoesNotFallBackToApiKeyOrBasicAuth(): void {
    $authManager = $this->container->get('authentication');
    $apiKeyProvider = $this->container->get('services_api_key_auth.authentication.api_key_auth');
    $basicProvider = $this->container->get('basic_auth.authentication.basic_auth');

    $request = $this->createSessionRequest('/georeport/v2/requests.json', 'GET', NULL, [], [
      'HTTP_API_KEY' => 'synthetic-api-key-value',
      'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('stateless_user:stateless-only-password'),
    ]);

    $this->assertFalse($apiKeyProvider->applies($request));
    $this->assertFalse($basicProvider->applies($request));
    $this->assertNull($authManager->authenticate($request));
  }

  /**
   * Stateless API-key and BasicAuth callers work with unrelated cookies.
   */
  public function testStatelessApiKeyAndBasicAuthRemainFunctionalWithUnrelatedCookies(): void {
    $authManager = $this->container->get('authentication');

    $this->config('services_api_key_auth.settings')
      ->set('api_key_request_header_name', 'x-tenant-api-token')
      ->set('api_key_get_parameter_name', 'tenant_token')
      ->set('api_key_post_parameter_name', 'tenant_post_token')
      ->save();

    $apiKeyRequests = [
      'custom_header' => Request::create('/georeport/v2/requests.json', 'GET', [], ['cookie_consent' => '1'], [], [
        'HTTP_X_TENANT_API_TOKEN' => 'synthetic-api-key-value',
      ]),
      'custom_query' => Request::create('/georeport/v2/requests.json?tenant_token=synthetic-api-key-value', 'GET', [], ['cookie_consent' => '1']),
      'custom_post' => Request::create('/georeport/v2/requests.json', 'POST', [
        'tenant_post_token' => 'synthetic-api-key-value',
      ], ['cookie_consent' => '1']),
    ];

    foreach ($apiKeyRequests as $label => $request) {
      $account = $authManager->authenticate($request);
      $this->assertNotNull($account, "$label: stateless api_key must authenticate.");
      $this->assertSame((int) $this->statelessUser->id(), (int) $account->id(), "$label: stateless api_key user mismatch.");
    }

    $basicRequest = Request::create('/jsonapi/node/service_request', 'GET', [], ['cookie_consent' => '1'], [], [
      'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('stateless_user:stateless-only-password'),
    ]);
    $basicAccount = $authManager->authenticate($basicRequest);
    $this->assertNotNull($basicAccount);
    $this->assertSame((int) $this->statelessUser->id(), (int) $basicAccount->id());
  }

  /**
   * BasicAuth challenges stay active statelessly and yield to session cookies.
   */
  public function testBasicAuthChallengeWorksStatelesslyAndDeclinesSessionRequests(): void {
    $basicProvider = $this->container->get('basic_auth.authentication.basic_auth');
    $previous = new AccessDeniedHttpException('Access denied');

    $statelessRequest = Request::create('/jsonapi/node/service_request', 'GET');
    $challenge = $basicProvider->challengeException($statelessRequest, $previous);
    $this->assertInstanceOf(HttpExceptionInterface::class, $challenge);
    $this->assertSame(401, $challenge->getStatusCode());

    $sessionRequest = $this->createSessionRequest('/jsonapi/node/service_request', 'GET', (int) $this->sessionUser->id());
    $this->assertNull($basicProvider->challengeException($sessionRequest, $previous));
  }

  /**
   * Routed HTTP denials for stale session cookies never emit Basic challenges.
   */
  public function testStaleSessionCookieRoutedDenialOmitsBasicChallenge(): void {
    $jur = $this->installServiceRequestFixture('public');

    Role::load('authenticated')->grantPermission('access content')->grantPermission('bypass node access')->save();
    $draft = Node::create([
      'type' => 'service_request',
      'title' => 'Private draft',
      'status' => 0,
      'uid' => $this->statelessUser->id(),
      'field_jurisdiction' => ['target_id' => $jur->id()],
    ]);
    $draft->save();
    $path = '/jsonapi/node/service_request/' . $draft->uuid();

    // Stateless anonymous denial triggers the BasicAuth 401 challenge and warms
    // Dynamic Page Cache under session.exists=0.
    $anonymousFirst = Request::create($path, 'GET');
    $anonymousFirst->headers->set('Accept', 'application/vnd.api+json');
    $anonFirstResponse = $this->handleHttp($anonymousFirst);
    $this->assertSame(401, $anonFirstResponse->getStatusCode(), $anonFirstResponse->getContent());
    $this->assertTrue($anonFirstResponse->headers->has('WWW-Authenticate'));
    $this->assertSame('MISS', $anonFirstResponse->headers->get('X-Drupal-Dynamic-Cache'));

    $anonymousWarm = Request::create($path, 'GET');
    $anonymousWarm->headers->set('Accept', 'application/vnd.api+json');
    $anonWarmResponse = $this->handleHttp($anonymousWarm);
    $this->assertSame(401, $anonWarmResponse->getStatusCode(), $anonWarmResponse->getContent());
    $this->assertTrue($anonWarmResponse->headers->has('WWW-Authenticate'));
    $this->assertSame('HIT', $anonWarmResponse->headers->get('X-Drupal-Dynamic-Cache'));

    // With Dynamic Page Cache still warm from the anonymous 401, a stale
    // Drupal session cookie (alone or with valid BasicAuth) must not receive
    // the cached 401 challenge and must stay 403 without Basic fallback.
    $staleOnly = $this->createSessionRequest($path, 'GET', NULL, [], [
      'HTTP_ACCEPT' => 'application/vnd.api+json',
    ]);
    $staleOnlyResponse = $this->handleHttp($staleOnly);
    $this->assertSame(403, $staleOnlyResponse->getStatusCode(), $staleOnlyResponse->getContent());
    $this->assertFalse($staleOnlyResponse->headers->has('WWW-Authenticate'));

    $staleWithBasic = $this->createSessionRequest($path, 'GET', NULL, [], [
      'HTTP_ACCEPT' => 'application/vnd.api+json',
      'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('stateless_user:stateless-only-password'),
    ]);
    $staleBasicResponse = $this->handleHttp($staleWithBasic);
    $this->assertSame(403, $staleBasicResponse->getStatusCode(), $staleBasicResponse->getContent());
    $this->assertFalse($staleBasicResponse->headers->has('WWW-Authenticate'));
  }

  /**
   * Failed or orphaned stateless credentials return NULL without TypeError.
   */
  public function testFailedStatelessCredentialsReturnNullWithoutTypeError(): void {
    ApiKey::create([
      'id' => 'orphaned_api_key',
      'label' => 'Orphaned API key',
      'key' => 'orphaned-api-key-value',
      'user_uuid' => '00000000-0000-4000-8000-000000000000',
    ])->save();

    $authManager = $this->container->get('authentication');
    $apiKeyProvider = $this->container->get('services_api_key_auth.authentication.api_key_auth');
    $basicProvider = $this->container->get('basic_auth.authentication.basic_auth');

    $unknownKey = Request::create('/georeport/v2/requests.json', 'GET', [], [], [], [
      'HTTP_API_KEY' => 'unknown-key-value',
    ]);
    $this->assertTrue($apiKeyProvider->applies($unknownKey));
    $this->assertNull($apiKeyProvider->authenticate($unknownKey));
    $this->assertNull($authManager->authenticate($unknownKey));

    // Contrib ApiKeyAuth returns FALSE when reset($accounts) is empty; the
    // wrapper must normalize this to NULL instead of throwing a TypeError.
    $orphanedKey = Request::create('/georeport/v2/requests.json', 'GET', [], [], [], [
      'HTTP_API_KEY' => 'orphaned-api-key-value',
    ]);
    $this->assertTrue($apiKeyProvider->applies($orphanedKey));
    $this->assertNull($apiKeyProvider->authenticate($orphanedKey));
    $this->assertNull($authManager->authenticate($orphanedKey));

    $wrongBasic = Request::create('/jsonapi/node/service_request', 'GET', [], [], [], [
      'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('stateless_user:wrong-password'),
    ]);
    $this->assertTrue($basicProvider->applies($wrongBasic));
    $this->assertNull($basicProvider->authenticate($wrongBasic));
    $this->assertNull($authManager->authenticate($wrongBasic));
  }

  /**
   * Routed HTTP requests stay bound to the session user over privileged creds.
   */
  public function testRoutedSessionCookieBeatsPrivilegedBasicAuthAndApiKey(): void {
    $jur = $this->installServiceRequestFixture('public');

    Role::load('authenticated')->grantPermission('access content')->save();
    $privilegedRole = Role::create([
      'id' => 'draft_viewer',
      'label' => 'Draft viewer',
    ]);
    $privilegedRole->grantPermission('bypass node access')->save();
    $this->statelessUser = User::load($this->statelessUser->id());
    $this->statelessUser->addRole('draft_viewer');
    $this->statelessUser->save();

    $draft = Node::create([
      'type' => 'service_request',
      'title' => 'Privileged draft',
      'status' => 0,
      'uid' => $this->statelessUser->id(),
      'field_jurisdiction' => ['target_id' => $jur->id()],
    ]);
    $draft->save();
    $path = '/jsonapi/node/service_request/' . $draft->uuid();
    $basicHeader = 'Basic ' . base64_encode('stateless_user:stateless-only-password');

    // Stateless BasicAuth and API-key reads succeed without writing session
    // state or Set-Cookie. Under CLI, Drupal's Session middleware skips
    // persistent save(), so attach an unstarted empty session to verify neither
    // request starts a session or writes attributes (keeping SessionManager's
    // isSessionObsolete() TRUE so web SAPIs emit no session cookie).
    $sessionConfig = $this->container->get('session_configuration');

    $statelessBasic = Request::create($path, 'GET', [], [], [], [
      'HTTP_ACCEPT' => 'application/vnd.api+json',
      'HTTP_AUTHORIZATION' => $basicHeader,
    ]);
    $basicSession = new Session(new MockArraySessionStorage());
    $statelessBasic->setSession($basicSession);
    $statelessBasicResponse = $this->handleHttp($statelessBasic);
    $this->assertSame(200, $statelessBasicResponse->getStatusCode(), $statelessBasicResponse->getContent());
    $this->assertFalse($statelessBasicResponse->headers->has('Set-Cookie'));
    $this->assertFalse($sessionConfig->hasSession($statelessBasic));
    $this->assertFalse($basicSession->isStarted());
    $this->assertSame([], $basicSession->all());

    $statelessApiKey = Request::create($path, 'GET', [], [], [], [
      'HTTP_ACCEPT' => 'application/vnd.api+json',
      'HTTP_API_KEY' => 'synthetic-api-key-value',
    ]);
    $apiKeySession = new Session(new MockArraySessionStorage());
    $statelessApiKey->setSession($apiKeySession);
    $statelessApiKeyResponse = $this->handleHttp($statelessApiKey);
    $this->assertSame(200, $statelessApiKeyResponse->getStatusCode(), $statelessApiKeyResponse->getContent());
    $this->assertFalse($statelessApiKeyResponse->headers->has('Set-Cookie'));
    $this->assertFalse($sessionConfig->hasSession($statelessApiKey));
    $this->assertFalse($apiKeySession->isStarted());
    $this->assertSame([], $apiKeySession->all());

    // With the lower-privileged session cookie present, neither BasicAuth nor
    // API key can elevate the routed HTTP request to statelessUser.
    $mixedBasic = $this->createSessionRequest($path, 'GET', (int) $this->sessionUser->id(), [], [
      'HTTP_ACCEPT' => 'application/vnd.api+json',
      'HTTP_AUTHORIZATION' => $basicHeader,
    ]);
    $this->assertSame(403, $this->handleHttp($mixedBasic)->getStatusCode());

    $mixedApiKey = $this->createSessionRequest($path, 'GET', (int) $this->sessionUser->id(), [], [
      'HTTP_ACCEPT' => 'application/vnd.api+json',
      'HTTP_API_KEY' => 'synthetic-api-key-value',
    ]);
    $this->assertSame(403, $this->handleHttp($mixedApiKey)->getStatusCode());
  }

  /**
   * JSON:API counts and Dynamic Page Cache never cross form_only visibility.
   */
  public function testFormOnlyCountCacheAndDynamicPageCacheIsolateApiKeyRequests(): void {
    $this->config('jsonapi_extras.settings')->set('include_count', TRUE)->save();
    $jur = $this->installServiceRequestFixture('form_only');

    GroupRole::create([
      'id' => 'jur-moderator',
      'label' => 'Moderator',
      'group_type' => 'jur',
      'scope' => 'individual',
      'permissions' => [
        'view group',
        'view group_node:service_request entity',
      ],
    ])->save();
    Role::load('authenticated')->grantPermission('access content')->save();

    $jur->addMember($this->sessionUser, ['group_roles' => ['jur-moderator']]);

    foreach (['Report one', 'Report two'] as $title) {
      Node::create([
        'type' => 'service_request',
        'title' => $title,
        'status' => 1,
        'uid' => $this->sessionUser->id(),
        'field_jurisdiction' => ['target_id' => $jur->id()],
      ])->save();
    }
    $this->container->get('router.builder')->rebuild();

    $path = '/jsonapi/node/service_request';
    $groupPath = '/jsonapi/group/jur';

    // Order 1: clean staff session warms CountCacheQueryWrapper and
    // Dynamic Page Cache, then mixed staff session + api_key must bypass both.
    $staffFirst = $this->handleHttp($this->createSessionRequest($path, 'GET', (int) $this->sessionUser->id(), [], [
      'HTTP_ACCEPT' => 'application/vnd.api+json',
    ]));
    $this->assertSame(200, $staffFirst->getStatusCode(), $staffFirst->getContent());
    $staffDoc = json_decode($staffFirst->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertCount(2, $staffDoc['data']);
    $this->assertSame(2, $staffDoc['meta']['count'] ?? NULL);

    // skipCount=1 hits CountCacheQueryWrapper and returns the cached total 2
    // instead of the uncached sentinel -1, proving the count cache is warm.
    $staffWarmCount = $this->handleHttp($this->createSessionRequest($path . '?skipCount=1', 'GET', (int) $this->sessionUser->id(), [], [
      'HTTP_ACCEPT' => 'application/vnd.api+json',
    ]));
    $this->assertSame(200, $staffWarmCount->getStatusCode(), $staffWarmCount->getContent());
    $staffWarmDoc = json_decode($staffWarmCount->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(2, $staffWarmDoc['meta']['count'] ?? NULL);

    // Mixed session + api_key must bypass the warm count cache (skipCount=1
    // returns -1 instead of cached 2; regular read returns 0 rows and count 0).
    $mixedSkipAfterStaff = $this->handleHttp($this->createSessionRequest($path . '?skipCount=1', 'GET', (int) $this->sessionUser->id(), [], [
      'HTTP_ACCEPT' => 'application/vnd.api+json',
      'HTTP_API_KEY' => 'synthetic-api-key-value',
    ]));
    $this->assertSame(200, $mixedSkipAfterStaff->getStatusCode(), $mixedSkipAfterStaff->getContent());
    $mixedSkipDoc = json_decode($mixedSkipAfterStaff->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertCount(0, $mixedSkipDoc['data']);
    $this->assertSame(-1, $mixedSkipDoc['meta']['count'] ?? NULL);

    $mixedAfterStaff = $this->handleHttp($this->createSessionRequest($path, 'GET', (int) $this->sessionUser->id(), [], [
      'HTTP_ACCEPT' => 'application/vnd.api+json',
      'HTTP_API_KEY' => 'synthetic-api-key-value',
    ]));
    $this->assertSame(200, $mixedAfterStaff->getStatusCode(), $mixedAfterStaff->getContent());
    $this->assertNotSame('HIT', $mixedAfterStaff->headers->get('X-Drupal-Dynamic-Cache'));
    $mixedDoc = json_decode($mixedAfterStaff->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertCount(0, $mixedDoc['data']);
    $this->assertSame(0, $mixedDoc['meta']['count'] ?? NULL);

    // Confirm Dynamic Page Cache serves HIT to clean staff sessions on a
    // cacheable JSON:API route, while DisallowApiKeyDynamicPageCachePolicy
    // denies mixed session + api_key requests on both default and custom keys.
    $groupFirst = $this->handleHttp($this->createSessionRequest($groupPath, 'GET', (int) $this->sessionUser->id(), [], [
      'HTTP_ACCEPT' => 'application/vnd.api+json',
    ]));
    $this->assertSame(200, $groupFirst->getStatusCode(), $groupFirst->getContent());
    $this->assertSame('MISS', $groupFirst->headers->get('X-Drupal-Dynamic-Cache'));

    $groupWarm = $this->handleHttp($this->createSessionRequest($groupPath, 'GET', (int) $this->sessionUser->id(), [], [
      'HTTP_ACCEPT' => 'application/vnd.api+json',
    ]));
    $this->assertSame(200, $groupWarm->getStatusCode());
    $this->assertSame('HIT', $groupWarm->headers->get('X-Drupal-Dynamic-Cache'));

    $groupMixed = $this->handleHttp($this->createSessionRequest($groupPath, 'GET', (int) $this->sessionUser->id(), [], [
      'HTTP_ACCEPT' => 'application/vnd.api+json',
      'HTTP_API_KEY' => 'synthetic-api-key-value',
    ]));
    $this->assertSame(200, $groupMixed->getStatusCode(), $groupMixed->getContent());
    $this->assertSame('UNCACHEABLE (request policy)', $groupMixed->headers->get('X-Drupal-Dynamic-Cache'));

    // Same isolation with a tenant-custom services_api_key_auth header name.
    $this->config('services_api_key_auth.settings')
      ->set('api_key_request_header_name', 'x-tenant-api-token')
      ->save();
    $customMixed = $this->handleHttp($this->createSessionRequest($path, 'GET', (int) $this->sessionUser->id(), [], [
      'HTTP_ACCEPT' => 'application/vnd.api+json',
      'HTTP_X_TENANT_API_TOKEN' => 'synthetic-api-key-value',
    ]));
    $this->assertSame(200, $customMixed->getStatusCode(), $customMixed->getContent());
    $this->assertNotSame('HIT', $customMixed->headers->get('X-Drupal-Dynamic-Cache'));
    $customDoc = json_decode($customMixed->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertCount(0, $customDoc['data']);
    $this->assertSame(0, $customDoc['meta']['count'] ?? NULL);

    $groupCustomMixed = $this->handleHttp($this->createSessionRequest($groupPath, 'GET', (int) $this->sessionUser->id(), [], [
      'HTTP_ACCEPT' => 'application/vnd.api+json',
      'HTTP_X_TENANT_API_TOKEN' => 'synthetic-api-key-value',
    ]));
    $this->assertSame(200, $groupCustomMixed->getStatusCode(), $groupCustomMixed->getContent());
    $this->assertSame('UNCACHEABLE (request policy)', $groupCustomMixed->headers->get('X-Drupal-Dynamic-Cache'));

    // Order 2: clear caches and run mixed session + api_key FIRST for BOTH
    // default and tenant-custom headers, confirming neither populates
    // CountCacheQueryWrapper nor poisons Dynamic Page Cache.
    $reverseCases = [
      'default_header' => ['api_key', 'HTTP_API_KEY'],
      'custom_header' => ['x-tenant-api-token', 'HTTP_X_TENANT_API_TOKEN'],
    ];

    foreach ($reverseCases as $label => [$headerConfigName, $serverKey]) {
      $this->config('services_api_key_auth.settings')
        ->set('api_key_request_header_name', $headerConfigName)
        ->save();
      $this->container->get('cache.default')->deleteAll();
      $this->container->get('cache.dynamic_page_cache')->deleteAll();

      $mixedFirst = $this->handleHttp($this->createSessionRequest($path, 'GET', (int) $this->sessionUser->id(), [], [
        'HTTP_ACCEPT' => 'application/vnd.api+json',
        $serverKey => 'synthetic-api-key-value',
      ]));
      $this->assertSame(200, $mixedFirst->getStatusCode(), "$label: " . $mixedFirst->getContent());
      $mixedFirstDoc = json_decode($mixedFirst->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertCount(0, $mixedFirstDoc['data'], $label);
      $this->assertSame(0, $mixedFirstDoc['meta']['count'] ?? NULL, $label);

      $groupMixedFirst = $this->handleHttp($this->createSessionRequest($groupPath, 'GET', (int) $this->sessionUser->id(), [], [
        'HTTP_ACCEPT' => 'application/vnd.api+json',
        $serverKey => 'synthetic-api-key-value',
      ]));
      $this->assertSame(200, $groupMixedFirst->getStatusCode(), "$label: " . $groupMixedFirst->getContent());
      $this->assertSame('UNCACHEABLE (request policy)', $groupMixedFirst->headers->get('X-Drupal-Dynamic-Cache'), $label);

      $groupStaffAfterMixed = $this->handleHttp($this->createSessionRequest($groupPath, 'GET', (int) $this->sessionUser->id(), [], [
        'HTTP_ACCEPT' => 'application/vnd.api+json',
      ]));
      $this->assertSame(200, $groupStaffAfterMixed->getStatusCode(), $label);
      $this->assertSame('MISS', $groupStaffAfterMixed->headers->get('X-Drupal-Dynamic-Cache'), $label);

      // skipCount=1 must return -1 here, proving mixedFirst did not write 0.
      $staffSkipAfterMixed = $this->handleHttp($this->createSessionRequest($path . '?skipCount=1', 'GET', (int) $this->sessionUser->id(), [], [
        'HTTP_ACCEPT' => 'application/vnd.api+json',
      ]));
      $this->assertSame(200, $staffSkipAfterMixed->getStatusCode(), "$label: " . $staffSkipAfterMixed->getContent());
      $staffSkipDoc = json_decode($staffSkipAfterMixed->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertCount(2, $staffSkipDoc['data'], $label);
      $this->assertSame(-1, $staffSkipDoc['meta']['count'] ?? NULL, $label);

      $staffAfterMixed = $this->handleHttp($this->createSessionRequest($path, 'GET', (int) $this->sessionUser->id(), [], [
        'HTTP_ACCEPT' => 'application/vnd.api+json',
      ]));
      $this->assertSame(200, $staffAfterMixed->getStatusCode(), "$label: " . $staffAfterMixed->getContent());
      $staffAfterDoc = json_decode($staffAfterMixed->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertCount(2, $staffAfterDoc['data'], $label);
      $this->assertSame(2, $staffAfterDoc['meta']['count'] ?? NULL, $label);
    }
  }

  /**
   * Installs minimal service_request and jurisdiction fields for HTTP tests.
   */
  private function installServiceRequestFixture(string $visibility): Group {
    NodeType::create(['type' => 'service_request', 'name' => 'Service Request'])->save();
    GroupType::create(['id' => 'jur', 'label' => 'Jurisdiction', 'creator_membership' => FALSE])->save();
    $relationshipTypes = $this->container->get('entity_type.manager')->getStorage('group_relationship_type');
    foreach (['group_membership', 'group_node:service_request'] as $plugin) {
      $type = $relationshipTypes->createFromPlugin(GroupType::load('jur'), $plugin);
      if (!$relationshipTypes->load($type->id())) {
        $type->save();
      }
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

    FieldStorageConfig::create([
      'field_name' => 'field_parent_jurisdiction',
      'entity_type' => 'group',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'group'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_parent_jurisdiction',
      'entity_type' => 'group',
      'bundle' => 'jur',
      'label' => 'Parent jurisdiction',
      'settings' => ['handler' => 'default:group', 'handler_settings' => []],
    ])->save();

    FieldStorageConfig::create([
      'field_name' => 'field_visibility',
      'entity_type' => 'group',
      'type' => 'list_string',
      'settings' => [
        'allowed_values' => [
          'public' => 'Public',
          'form_only' => 'Form only',
        ],
      ],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_visibility',
      'entity_type' => 'group',
      'bundle' => 'jur',
      'label' => 'Visibility',
    ])->save();

    FieldStorageConfig::create([
      'field_name' => 'field_jurisdiction',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'cardinality' => FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED,
      'settings' => ['target_type' => 'group'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_jurisdiction',
      'entity_type' => 'node',
      'bundle' => 'service_request',
      'label' => 'Jurisdiction',
      'settings' => ['handler' => 'default:group', 'handler_settings' => []],
    ])->save();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();

    $jur = Group::create([
      'type' => 'jur',
      'label' => 'Test workspace',
      'field_visibility' => $visibility,
    ]);
    $jur->save();

    $this->container->get('node.grant_storage')->writeDefault();
    $this->container->get('router.builder')->rebuild();
    return $jur;
  }

  /**
   * Dispatches a request through the HTTP kernel with clean per-request state.
   */
  private function handleHttp(Request $request): Response {
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $this->container->get('router.request_context')->fromRequest($request);
    $this->container->get('current_route_match')->resetRouteMatch();
    $this->container->get('entity.memory_cache')->deleteAll();
    $this->container->get('variation_cache.dynamic_page_cache')->reset();
    $stack = $this->container->get('request_stack');
    $stack->push($request);
    try {
      $kernel = $this->container->get('http_kernel');
      $response = $kernel->handle($request);
      $kernel->terminate($request, $response);
      return $response;
    }
    finally {
      $stack->pop();
    }
  }

  /**
   * Builds a request carrying the site's configured Drupal session cookie.
   */
  private function createSessionRequest(
    string $uri,
    string $method,
    ?int $sessionUid,
    array $parameters = [],
    array $server = [],
  ): Request {
    $request = Request::create($uri, $method, $parameters, [], [], $server);
    $sessionConfig = $this->container->get('session_configuration');
    $cookieName = $sessionConfig->getOptions($request)['name'];
    $request->cookies->set($cookieName, 'synthetic-session-id');

    $session = new Session(new MockArraySessionStorage());
    if ($sessionUid !== NULL) {
      $session->set('uid', $sessionUid);
    }
    $request->setSession($session);

    $this->assertTrue($sessionConfig->hasSession($request));
    return $request;
  }

}

/**
 * Allows cacheable HTTP methods in CLI kernel tests while preserving policies.
 */
final class SessionBoundTestBrowserRequestPolicy extends ChainRequestPolicy {

  /**
   * {@inheritdoc}
   */
  public function check(Request $request): ?string {
    if (!$request->isMethodCacheable()) {
      return self::DENY;
    }
    return parent::check($request) ?? self::ALLOW;
  }

}
