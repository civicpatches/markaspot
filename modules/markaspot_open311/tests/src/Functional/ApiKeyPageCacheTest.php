<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_open311\Functional;

use Drupal\markaspot_open311\PageCache\ApiKeyRequestPolicy;
use Drupal\services_api_key_auth\Entity\ApiKey;
use Drupal\taxonomy\Entity\Term;
use Drupal\user\Entity\Role;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Exercises the API key policy through Drupal's real HTTP page cache.
 */
#[Group('markaspot_open311')]
#[RunTestsInSeparateProcesses]
final class ApiKeyPageCacheTest extends ApiKeyPageCacheTestBase {

  private const BYPASS = 'UNCACHEABLE (request policy)';
  private const ANONYMOUS_PATH = 'api-key-cache-test/anonymous';
  private const IDENTITY_PATH = 'api-key-cache-test/identity';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'page_cache',
    'views',
    'markaspot_open311',
    'markaspot_api_key_cache_test',
  ];

  /**
   * Legacy category icon and field-permission settings lack schema.
   *
   * @var bool
   */
  // phpcs:ignore DrupalPractice.Objects.StrictSchemaDisabled.StrictConfigSchema
  protected $strictConfigSchema = FALSE;

  /**
   * The value of the test key.
   */
  private string $apiKey;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->config('system.performance')->set('cache.page.max_age', 300)->save();
    $this->config('services_api_key_auth.settings')
      ->set('api_key_request_header_name', 'api_key')
      ->set('api_key_post_parameter_name', 'form_key')
      ->set('api_key_get_parameter_name', 'api_key')
      ->save();

    $account = $this->drupalCreateUser([], 'key-account');
    $this->assertNotFalse($account);
    $this->apiKey = $this->randomMachineName();
    ApiKey::create([
      'id' => 'page_cache_test',
      'label' => 'Page cache test',
      'key' => $this->apiKey,
      'user_uuid' => $account->uuid(),
    ])->save();
  }

  /**
   * Covers cases 1 to 3, including both directions of cache isolation.
   */
  public function testCacheIsolation(): void {
    $this->assertForbidden('api-key');
    $this->assertAnonymousCache($this->request(self::ANONYMOUS_PATH), 'MISS');
    $this->assertAnonymousCache($this->request(self::ANONYMOUS_PATH), 'HIT');

    $this->assertKeyResponse($this->request(self::IDENTITY_PATH, ['api-key' => $this->apiKey]));
    $this->assertAnonymousCache($this->request(self::IDENTITY_PATH), 'MISS');
    $this->assertAnonymousCache($this->request(self::IDENTITY_PATH), 'HIT');
    $this->assertKeyResponse($this->request(self::IDENTITY_PATH, ['api-key' => $this->apiKey]));
    $this->assertAnonymousCache($this->request(self::IDENTITY_PATH), 'HIT');
  }

  /**
   * Covers case 4, including name changes and malformed input.
   */
  public function testCredentialNamesAndValues(): void {
    $this->assertForbidden('api_key');

    $path = self::IDENTITY_PATH . '?api_key=' . $this->apiKey;
    $this->assertKeyResponse($this->request($path));

    $this->assertAnonymousCache($this->request(self::IDENTITY_PATH, ['api-key' => '']), 'MISS');
    $this->assertResponse($this->request(self::IDENTITY_PATH, ['api-key' => '0']), 200, '{"account":"anonymous"}', self::BYPASS);
    $this->assertResponse($this->request(self::IDENTITY_PATH . '?api_key=0'), 200, '{"account":"anonymous"}', self::BYPASS);
    $this->assertAnonymousCache($this->request(self::IDENTITY_PATH . '?api_key='), 'MISS');
    $this->assertAnonymousCache($this->request(self::IDENTITY_PATH . '?api_key='), 'HIT');

    // GET warms the same cache entry HEAD would otherwise read.
    $this->assertResponse($this->request(self::IDENTITY_PATH, [], 'HEAD'), 200, '', 'HIT');
    $this->assertResponse($this->request(self::IDENTITY_PATH, ['api-key' => $this->apiKey], 'HEAD'), 200, '', self::BYPASS);

    $this->config('services_api_key_auth.settings')->set('api_key_request_header_name', 'apikey')->save();
    $this->assertForbidden('apikey');
    $this->assertKeyResponse($this->request(self::IDENTITY_PATH, ['apikey' => $this->apiKey]));

    // POST is already excluded by core. No X-Drupal-Cache is sent for POST.
    $response = $this->request(self::IDENTITY_PATH, [], 'POST', ['form_params' => ['form_key' => $this->apiKey]]);
    $this->assertResponse($response, 200, '{"account":"key-account"}', '');

    // Contrib rejects array input. The cache policy itself must return NULL
    // without throwing so it leaves the existing error handling in place.
    $path = self::IDENTITY_PATH . '?_format=json&api_key%5B%5D=x';
    $policy = new ApiKeyRequestPolicy($this->container->get('config.factory'));
    $this->assertNull($policy->check(Request::create('/' . $path)));
    $this->assertSame(ApiKeyRequestPolicy::DENY, $policy->check(Request::create('/' . self::IDENTITY_PATH, 'POST', ['form_key' => '0'])));
    $response = $this->request($path);
    $this->assertResponse($response, 400, '{"message":"Input value \u0022api_key\u0022 contains a non-scalar value."}', 'UNCACHEABLE (no cacheability)');

    $settings = $this->config('services_api_key_auth.settings');
    $settings->set('api_key_request_header_name', '')
      ->set('api_key_post_parameter_name', '')
      ->set('api_key_get_parameter_name', '')
      ->save();
    $request = Request::create('/' . self::IDENTITY_PATH . '?api_key=x', 'POST', ['form_key' => 'x'], [], [], ['HTTP_APIKEY' => 'x']);
    $this->assertNull($policy->check($request));
    $settings->delete();
    $this->assertNull($policy->check($request));
  }

  /**
   * Covers case 5 with an actual logged-in session and a separate key owner.
   */
  public function testSessionCookie(): void {
    $password = $this->randomMachineName();
    $account = $this->drupalCreateUser([], 'session-account', FALSE, ['pass' => $password]);
    $this->assertNotFalse($account);
    $cookies = new CookieJar();
    $login = $this->request('user/login?_format=json', [], 'POST', [
      'cookies' => $cookies,
      'json' => ['name' => $account->getAccountName(), 'pass' => $password],
    ]);
    $this->assertSame(200, $login->getStatusCode(), (string) $login->getBody());
    $cookie = $cookies->getCookieByName($this->getSessionName());
    $this->assertNotNull($cookie);
    $headers = ['Cookie' => $cookie->getName() . '=' . $cookie->getValue()];

    $this->assertAnonymousCache($this->request(self::IDENTITY_PATH), 'MISS');
    $session = $this->request(self::IDENTITY_PATH, $headers);
    $this->assertResponse($session, 200, '{"account":"session-account"}', self::BYPASS);
    $key = $this->request(self::IDENTITY_PATH, $headers + ['api-key' => $this->apiKey]);
    $this->assertKeyResponse($key);
    $this->assertSame($session->getHeaderLine('Cache-Control'), $key->getHeaderLine('Cache-Control'));
    $this->assertSame($session->getHeaderLine('Vary'), $key->getHeaderLine('Vary'));
    $this->assertAnonymousCache($this->request(self::IDENTITY_PATH), 'HIT');
  }

  /**
   * Covers case 6 and the GeoReport cache-header invariants on real routes.
   */
  public function testReadResponseHeaders(): void {
    $this->assertAnonymousCache($this->request(self::ANONYMOUS_PATH), 'MISS');
    $this->assertAnonymousCache($this->request(self::ANONYMOUS_PATH), 'HIT');

    foreach (['anonymous', 'authenticated'] as $roleId) {
      $role = Role::load($roleId);
      $this->assertNotNull($role);
      $role->grantPermission('access content')
        ->grantPermission('restful get georeport_service_index_resource')
        ->save();
    }
    $term = Term::create([
      'vid' => 'service_category',
      'name' => 'Cache test category',
      'field_service_code' => 'cache-test',
    ]);
    $term->save();

    $jsonApiPath = 'jsonapi/taxonomy_term/service_category/' . $term->uuid()
      . '?fields%5Btaxonomy_term--service_category%5D=name';
    $jsonApiHeaders = ['Accept' => 'application/vnd.api+json'];
    $anonymous = $this->request($jsonApiPath, $jsonApiHeaders);
    $this->assertSame(200, $anonymous->getStatusCode());
    $body = (string) $anonymous->getBody();
    $data = json_decode($body, TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('Cache test category', $data['data']['attributes']['name']);
    $this->assertResponse($anonymous, 200, $body, self::BYPASS);
    $this->assertSame('max-age=300, public', $anonymous->getHeaderLine('Cache-Control'));
    $this->assertSame('Cookie, Accept-Language', $anonymous->getHeaderLine('Vary'));

    $key = $this->request($jsonApiPath, $jsonApiHeaders + ['api-key' => $this->apiKey]);
    $this->assertResponse($key, 200, $body, self::BYPASS);
    $this->assertSame('must-revalidate, no-cache, private', $key->getHeaderLine('Cache-Control'));
    $this->assertSame('Accept-Language', $key->getHeaderLine('Vary'));

    $geoReportPath = 'georeport/v2/services.json';
    $anonymous = $this->request($geoReportPath);
    $body = (string) $anonymous->getBody();
    $this->assertStringContainsString('Cache test category', $body);
    $this->assertResponse($anonymous, 200, $body, 'UNCACHEABLE (no cacheability)');
    $this->assertSame('max-age=60, public', $anonymous->getHeaderLine('Cache-Control'));
    $this->assertSame('Accept-Language, api_key', $anonymous->getHeaderLine('Vary'));

    $key = $this->request($geoReportPath, ['api-key' => $this->apiKey]);
    $this->assertResponse($key, 200, $body, self::BYPASS);
    $this->assertSame('no-store, private', $key->getHeaderLine('Cache-Control'));
    $this->assertSame('Accept-Language, api_key, Authorization, Cookie', $key->getHeaderLine('Vary'));
  }

  /**
   * Asserts that a key reaches the route's HTML access-denied handler.
   */
  private function assertForbidden(string $header): void {
    $response = $this->request(self::ANONYMOUS_PATH, [$header => 'x', 'Accept' => 'text/html']);
    $this->assertSame(403, $response->getStatusCode(), (string) $response->getBody());
    $this->assertStringContainsString('You are not authorized to access this page.', (string) $response->getBody());
    $this->assertSame(self::BYPASS, $response->getHeaderLine('X-Drupal-Cache'));
  }

  /**
   * Asserts the HTTP response and the middleware's cache decision.
   */
  private function assertResponse(ResponseInterface $response, int $status, string $body, string $cache): void {
    $this->assertSame($status, $response->getStatusCode(), (string) $response->getBody());
    $this->assertSame($body, (string) $response->getBody());
    $this->assertSame($cache, $response->getHeaderLine('X-Drupal-Cache'));
  }

  /**
   * Asserts that an anonymous response still permits HTTP caching.
   */
  private function assertAnonymousCache(ResponseInterface $response, string $cache): void {
    $this->assertResponse($response, 200, '{"account":"anonymous"}', $cache);
    $this->assertSame('max-age=300, public', $response->getHeaderLine('Cache-Control'));
    $this->assertSame('Cookie', $response->getHeaderLine('Vary'));
  }

  /**
   * Asserts that the API key response is excluded from both caches.
   */
  private function assertKeyResponse(ResponseInterface $response): void {
    $this->assertResponse($response, 200, '{"account":"key-account"}', self::BYPASS);
    $this->assertSame('must-revalidate, no-cache, private', $response->getHeaderLine('Cache-Control'));
  }

}
