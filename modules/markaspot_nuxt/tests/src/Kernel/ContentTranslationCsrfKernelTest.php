<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_nuxt\Kernel;

use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\services_api_key_auth\Entity\ApiKey;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Verifies CSRF header enforcement on content translation creation.
 */
#[Group('markaspot_nuxt')]
#[RunTestsInSeparateProcesses]
final class ContentTranslationCsrfKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'options',
    'text',
    'filter',
    'node',
    'taxonomy',
    'file',
    'image',
    'language',
    'content_translation',
    'serialization',
    'entity',
    'flexible_permissions',
    'group',
    'gnode',
    'basic_auth',
    'services_api_key_auth',
    'markaspot_group',
    'markaspot_nuxt',
  ];

  /**
   * Non-superuser editor account allowed to translate nodes.
   */
  private UserInterface $editor;

  /**
   * Translatable page node used as the translation target.
   */
  private Node $node;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // Keep enabled profile modules discoverable for permission providers.
    $container->setParameter('install_profile', NULL);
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
      'language',
      'content_translation',
      'services_api_key_auth',
    ]);

    foreach (['de', 'fr', 'nl'] as $langcode) {
      ConfigurableLanguage::createFromLangcode($langcode)->save();
    }

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'page', TRUE);
    $this->container->get('node.grant_storage')->writeDefault();

    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    User::create([
      'uid' => 1,
      'name' => 'admin_user',
      'mail' => 'admin@example.test',
      'status' => 1,
    ])->save();

    $role = Role::create([
      'id' => 'translator',
      'label' => 'Translator',
    ]);
    $role->grantPermission('access content')
      ->grantPermission('edit any page content')
      ->grantPermission('create content translations')
      ->save();

    $this->editor = User::create([
      'name' => 'editor_user',
      'mail' => 'editor@example.test',
      'pass' => 'editor-test-password',
      'status' => 1,
      'roles' => ['translator'],
    ]);
    $this->editor->save();
    $this->assertGreaterThan(1, (int) $this->editor->id());

    $this->config('services_api_key_auth.settings')
      ->set('api_key_request_header_name', 'api_key')
      ->save();

    ApiKey::create([
      'id' => 'editor_api_key',
      'label' => 'Editor API key',
      'key' => 'synthetic-translation-key',
      'user_uuid' => $this->editor->uuid(),
    ])->save();

    $this->node = Node::create([
      'type' => 'page',
      'title' => 'English title',
      'langcode' => 'en',
      'status' => 1,
      'uid' => $this->editor->id(),
    ]);
    $this->node->save();

    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Cookie POST requires a valid X-CSRF-Token; stateless auth still works.
   */
  public function testCookieRequestsRequireValidCsrfTokenWhileStatelessAuthStillWorks(): void {
    $route = $this->container->get('router.route_provider')
      ->getRouteByName('markaspot_nuxt.content_translation_create');
    $this->assertSame('TRUE', $route->getRequirement('_csrf_request_header_token'));

    $dePath = '/api/content-translation/node/' . $this->node->uuid() . '/de';
    $dePayload = json_encode(['attributes' => ['title' => 'Deutscher Titel']], JSON_THROW_ON_ERROR);

    // Initialize a real session CSRF seed before testing missing/invalid tokens
    // so step 2 exercises token mismatch rather than an empty seed.
    $this->container->get('session_manager.metadata_bag')->setCsrfTokenSeed('test-csrf-seed');

    // 1. Cookie session without X-CSRF-Token must be rejected with 403.
    $missingResponse = $this->handleHttp($this->createSessionPost($dePath, $dePayload));
    $this->assertSame(403, $missingResponse->getStatusCode(), $missingResponse->getContent());
    $missingBody = json_decode($missingResponse->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('X-CSRF-Token request header is missing', $missingBody['message'] ?? NULL);
    $this->assertFalse($this->reloadNode()->hasTranslation('de'));

    // 2. Cookie session with invalid X-CSRF-Token must be rejected with 403.
    $invalidResponse = $this->handleHttp($this->createSessionPost($dePath, $dePayload, [
      'HTTP_X_CSRF_TOKEN' => 'invalid-csrf-token-value',
    ]));
    $this->assertSame(403, $invalidResponse->getStatusCode(), $invalidResponse->getContent());
    $invalidBody = json_decode($invalidResponse->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('X-CSRF-Token request header is invalid', $invalidBody['message'] ?? NULL);
    $this->assertFalse($this->reloadNode()->hasTranslation('de'));

    // 3. Cookie session with valid X-CSRF-Token creates the translation (201).
    $validCsrf = $this->container->get('csrf_token')->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY);
    $validResponse = $this->handleHttp($this->createSessionPost($dePath, $dePayload, [
      'HTTP_X_CSRF_TOKEN' => $validCsrf,
    ]));
    $this->assertSame(201, $validResponse->getStatusCode(), $validResponse->getContent());
    $reloadedDe = $this->reloadNode();
    $this->assertTrue($reloadedDe->hasTranslation('de'));
    $this->assertSame('Deutscher Titel', $reloadedDe->getTranslation('de')->label());

    // 4. Stateless basic_auth without X-CSRF-Token still succeeds (201).
    $frPath = '/api/content-translation/node/' . $this->node->uuid() . '/fr';
    $frPayload = json_encode(['attributes' => ['title' => 'Titre francais']], JSON_THROW_ON_ERROR);
    $basicRequest = Request::create($frPath, 'POST', [], [], [], [
      'CONTENT_TYPE' => 'application/json',
      'HTTP_ACCEPT' => 'application/json',
      'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('editor_user:editor-test-password'),
    ], $frPayload);
    $basicResponse = $this->handleHttp($basicRequest);
    $this->assertSame(201, $basicResponse->getStatusCode(), $basicResponse->getContent());
    $this->assertTrue($this->reloadNode()->hasTranslation('fr'));

    // 5. Stateless api_key_auth without X-CSRF-Token still succeeds (201).
    $nlPath = '/api/content-translation/node/' . $this->node->uuid() . '/nl';
    $nlPayload = json_encode(['attributes' => ['title' => 'Nederlandse titel']], JSON_THROW_ON_ERROR);
    $apiKeyRequest = Request::create($nlPath, 'POST', [], [], [], [
      'CONTENT_TYPE' => 'application/json',
      'HTTP_ACCEPT' => 'application/json',
      'HTTP_API_KEY' => 'synthetic-translation-key',
    ], $nlPayload);
    $apiKeyResponse = $this->handleHttp($apiKeyRequest);
    $this->assertSame(201, $apiKeyResponse->getStatusCode(), $apiKeyResponse->getContent());
    $this->assertTrue($this->reloadNode()->hasTranslation('nl'));
  }

  /**
   * Builds a cookie-authenticated JSON POST request for the editor account.
   */
  private function createSessionPost(string $uri, string $body, array $server = []): Request {
    $request = Request::create($uri, 'POST', [], [], [], $server + [
      'CONTENT_TYPE' => 'application/json',
      'HTTP_ACCEPT' => 'application/json',
    ], $body);

    $sessionConfig = $this->container->get('session_configuration');
    $cookieName = $sessionConfig->getOptions($request)['name'];
    $request->cookies->set($cookieName, 'synthetic-session-id');

    $session = new Session(new MockArraySessionStorage());
    $session->set('uid', (int) $this->editor->id());
    $request->setSession($session);

    $this->assertTrue($sessionConfig->hasSession($request));
    return $request;
  }

  /**
   * Dispatches a request through the HTTP kernel with clean per-request state.
   */
  private function handleHttp(Request $request): Response {
    $request->setRequestFormat('json');
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $this->container->get('router.request_context')->fromRequest($request);
    $this->container->get('current_route_match')->resetRouteMatch();
    $this->container->get('entity.memory_cache')->deleteAll();
    $kernel = $this->container->get('http_kernel');
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    return $response;
  }

  /**
   * Reloads the target node uncached from storage.
   */
  private function reloadNode(): Node {
    /** @var \Drupal\node\Entity\Node $node */
    $node = $this->container->get('entity_type.manager')
      ->getStorage('node')
      ->loadUnchanged($this->node->id());
    return $node;
  }

}
