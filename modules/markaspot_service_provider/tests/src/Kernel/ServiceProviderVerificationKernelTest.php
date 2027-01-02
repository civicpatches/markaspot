<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_service_provider\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\Extension;
use Drupal\Core\Flood\DatabaseBackend;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\KernelTests\KernelTestBase;
use Drupal\markaspot_service_provider\Controller\ServiceProviderController;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;

/**
 * Tests provider verification and flood protection on both response endpoints.
 *
 * @group markaspot_service_provider
 */
#[RunTestsInSeparateProcesses]
final class ServiceProviderVerificationKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'taxonomy',
    'markaspot_service_provider',
  ];

  /**
   * The assigned provider.
   */
  private Term $provider;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Exercise production flood storage, including its identifier length limit.
    $this->container->set('flood', new DatabaseBackend(
      $this->container->get('database'),
      $this->container->get('request_stack'),
      $this->container->get('datetime.time'),
    ));
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'field', 'filter', 'node']);
    NodeType::create(['type' => 'service_request', 'name' => 'Service request'])->save();
    NodeType::create(['type' => 'other', 'name' => 'Other'])->save();
    Vocabulary::create(['vid' => 'service_provider', 'name' => 'Providers'])->save();

    foreach ([
      ['taxonomy_term', 'service_provider', 'field_sp_email', 'email', []],
      ['node', 'service_request', 'field_service_provider', 'entity_reference', ['target_type' => 'taxonomy_term']],
      ['node', 'service_request', 'field_service_provider_notes', 'text_long', []],
      ['node', 'service_request', 'field_reassign_sp', 'boolean', []],
    ] as [$entity_type, $bundle, $name, $type, $settings]) {
      // Optional module configuration may already provide these fields.
      if (!FieldStorageConfig::loadByName($entity_type, $name)) {
        FieldStorageConfig::create([
          'field_name' => $name,
          'entity_type' => $entity_type,
          'type' => $type,
          'settings' => $settings,
          'cardinality' => -1,
        ])->save();
      }
      if (!FieldConfig::loadByName($entity_type, $bundle, $name)) {
        FieldConfig::create([
          'field_name' => $name,
          'entity_type' => $entity_type,
          'bundle' => $bundle,
          'label' => $name,
        ])->save();
      }
    }
    $this->provider = Term::create([
      'vid' => 'service_provider',
      'name' => 'Example provider',
      'field_sp_email' => 'provider@example.org',
    ]);
    $this->provider->save();
  }

  /**
   * Provides the handlers and their existing wrong-address status codes.
   */
  public static function endpoints(): array {
    return [
      'auth' => ['authenticateServiceProvider', 'POST', 401],
      'update POST' => ['updateResponse', 'POST', 403],
      'update PATCH' => ['updateResponse', 'PATCH', 403],
    ];
  }

  /**
   * The removed public form cannot expose completion notes or provider emails.
   */
  public function testPublicResponseFormReturnsNotFound(): void {
    $report = $this->report();
    $this->assertSame(200, $this->send('updateResponse', 'POST', $report->uuid(), 'provider@example.org')->getStatusCode());
    // Discover this checkout's routing YAML, including when run in a worktree.
    $module_path = Path::makeRelative(dirname(__DIR__, 3), $this->root);
    $module_handler = $this->container->get('module_handler');
    $modules = $module_handler->getModuleList();
    $modules['markaspot_service_provider'] = new Extension(
      $this->root, 'module', $module_path . '/markaspot_service_provider.info.yml', 'markaspot_service_provider.module',
    );
    $module_handler->setModuleList($modules);
    $this->container->get('router.builder')->rebuild();
    foreach ([$report->uuid(), '00000000-0000-4000-8000-000000000000'] as $uuid) {
      $request = Request::create('/service-response/' . $uuid, 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
      $response = $this->container->get('http_kernel')->handle($request);
      $this->assertSame(404, $response->getStatusCode(), (string) $response->getContent());
      $this->assertStringNotContainsString('provider@example.org', (string) $response->getContent());
      $this->assertStringNotContainsString('Work completed.', (string) $response->getContent());
    }
  }

  /**
   * GET reveals neither existence, content type nor unpublished report titles.
   */
  public function testGetRequiresVerificationForEveryUuid(): void {
    $report = $this->report();
    $unpublished = $this->report();
    $unpublished->setUnpublished()->setTitle('Private example report')->save();
    $this->assertFalse($unpublished->access('view'));
    $other = Node::create(['type' => 'other', 'title' => 'Other content']);
    $other->save();
    $expected = json_encode([
      'message' => 'Authentication required',
      'error_code' => 'AUTH_REQUIRED',
    ]);
    foreach ([$report->uuid(), $unpublished->uuid(), $other->uuid(), '00000000-0000-4000-8000-000000000000'] as $uuid) {
      foreach (['', '?email=provider@example.org&email_verification=provider@example.org'] as $query) {
        $request = Request::create('/api/service-response/' . $uuid . $query, 'GET', [], [], [], [
          'CONTENT_TYPE' => 'application/json',
        ], '{"email":"provider@example.org","email_verification":"provider@example.org"}');
        $response = ServiceProviderController::create($this->container)->getServiceRequest($uuid, $request);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame($expected, $response->getContent());
      }
    }
    // Verified data still comes from POST /auth with its existing contract.
    $verified = $this->send('authenticateServiceProvider', 'POST', $report->uuid(), 'provider@example.org');
    $this->assertSame(200, $verified->getStatusCode());
    $data = json_decode((string) $verified->getContent(), TRUE);
    $this->assertTrue($data['authenticated']);
    $this->assertSame($report->uuid(), $data['uuid']);
    $this->assertSame($report->getTitle(), $data['title']);
    $this->assertSame(0, $this->floodCount());
  }

  /**
   * GET cannot acquire an existence-dependent response through storage errors.
   */
  public function testGetDoesNotLoadReports(): void {
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->expects($this->never())->method('getStorage');
    $this->container->set('entity_type.manager', $manager);
    $response = $this->send('getServiceRequest', 'GET', '00000000-0000-4000-8000-000000000000', NULL);
    $this->assertSame(401, $response->getStatusCode());
  }

  /**
   * Unknown reports and failed verifications all have the same answer.
   */
  #[DataProvider('endpoints')]
  public function testVerificationFailures(string $handler, string $method, int $status): void {
    $report = $this->report();
    $wrong = $this->send($handler, $method, $report->uuid(), 'wrong@example.org');
    $this->assertSame($status, $wrong->getStatusCode());
    $other = Node::create(['type' => 'other', 'title' => 'Other content']);
    $other->save();
    foreach ([
      $this->send($handler, $method, '00000000-0000-4000-8000-000000000000', 'provider@example.org'),
      $this->send($handler, $method, $other->uuid(), 'provider@example.org'),
      $this->send($handler, $method, $report->uuid(), NULL),
      $this->send($handler, $method, $report->uuid(), ['provider@example.org']),
    ] as $response) {
      $this->assertSame($status, $response->getStatusCode());
      $this->assertSame($wrong->getContent(), $response->getContent());
    }
    $this->provider->set('field_sp_email', NULL)->save();
    // A new HTTP request reloads the report and its referenced provider.
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $response = $this->send($handler, $method, $report->uuid(), 'provider@example.org');
    $this->assertSame($wrong->getContent(), $response->getContent());
    $this->assertUnchanged($report);
  }

  /**
   * A query address cannot authorize an empty or malformed update body.
   */
  public function testInvalidUpdateBodyIsRefused(): void {
    $report = $this->report();
    $wrong = $this->send('updateResponse', 'POST', $report->uuid(), 'wrong@example.org');
    foreach (['', '{', '{}', 'null', '"text"'] as $body) {
      $request = Request::create('/api/service-response/' . $report->uuid() . '?email_verification=provider@example.org', 'POST', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'REMOTE_ADDR' => '192.0.2.1',
      ], $body);
      $response = ServiceProviderController::create($this->container)->updateResponse($report->uuid(), $request);
      $this->assertSame(403, $response->getStatusCode());
      $this->assertSame($wrong->getContent(), $response->getContent());
    }
    $this->assertUnchanged($report);
  }

  /**
   * Invalid UUIDs fail without loading a report or writing a flood event.
   */
  #[DataProvider('endpoints')]
  public function testInvalidUuidsAreRefusedBeforeLoading(string $handler, string $method, int $status): void {
    $report = $this->report();
    $failure = $this->send($handler, $method, $report->uuid(), 'wrong@example.org');
    $before = $this->floodCount();
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->expects($this->never())->method('getStorage');
    $this->container->set('entity_type.manager', $manager);

    foreach ([
      $report->uuid() . ' ',
      $report->uuid() . '  ',
      'malformed',
      'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeeg',
      str_repeat('a', 129),
      $report->uuid() . "\n",
    ] as $uuid) {
      $response = $this->send($handler, $method, $uuid, 'provider@example.org');
      $this->assertSame($status, $response->getStatusCode());
      $this->assertSame($failure->getContent(), $response->getContent());
      $this->assertSame($before, $this->floodCount());
    }
  }

  /**
   * Body credentials are required even when a query address would match.
   */
  #[DataProvider('endpoints')]
  public function testQueryStringEmailIsRefused(string $handler, string $method, int $status): void {
    $report = $this->report();
    $failure = $this->send($handler, $method, $report->uuid(), 'wrong@example.org');
    $request = Request::create('/api/service-response/' . $report->uuid() . '?email=provider@example.org&email_verification=provider@example.org', $method, [], [], [], [
      'CONTENT_TYPE' => 'application/json',
      'REMOTE_ADDR' => '192.0.2.1',
    ], '{"completion_notes":"Work completed."}');
    $response = ServiceProviderController::create($this->container)->$handler($report->uuid(), $request);
    $this->assertSame($status, $response->getStatusCode());
    $this->assertSame($failure->getContent(), $response->getContent());
    $this->assertSame(2, $this->floodCount());
    $this->assertUnchanged($report);
  }

  /**
   * Upper-case input is canonicalized for the actual entity lookup too.
   */
  #[DataProvider('endpoints')]
  public function testCanonicalUuidLookup(string $handler, string $method, int $status): void {
    $report = $this->report();
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->expects($this->once())->method('loadByProperties')
      ->with(['uuid' => $report->uuid()])->willReturn([$report->id() => $report]);
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->expects($this->once())->method('getStorage')
      ->with('node')->willReturn($storage);
    $real_manager = $this->container->get('entity_type.manager');
    $this->container->set('entity_type.manager', $manager);
    $controller = ServiceProviderController::create($this->container);
    $this->container->set('entity_type.manager', $real_manager);
    $response = $this->send($handler, $method, strtoupper($report->uuid()), 'provider@example.org', '192.0.2.1', $controller);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(0, $this->floodCount());
  }

  /**
   * Every UUID route accepts both cases and rejects malformed identifiers.
   */
  public function testUuidRouteRequirements(): void {
    $definitions = Yaml::decode(file_get_contents(dirname(__DIR__, 3) . '/markaspot_service_provider.routing.yml'));
    $uuid = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
    foreach ($definitions as $definition) {
      if (!str_contains($definition['path'], '{uuid}')) {
        continue;
      }
      $route = new Route($definition['path'], [], $definition['requirements']);
      $pattern = $route->compile()->getRegex();
      foreach ([$uuid, strtoupper($uuid)] as $valid) {
        $this->assertMatchesRegularExpression($pattern, str_replace('{uuid}', $valid, $definition['path']));
      }
      foreach ([
        $uuid . ' ',
        $uuid . '  ',
        'malformed',
        'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeeg',
        str_repeat('a', 129),
        $uuid . "\n",
      ] as $invalid) {
        $this->assertDoesNotMatchRegularExpression($pattern, str_replace('{uuid}', $invalid, $definition['path']));
      }
    }
  }

  /**
   * Correct addresses work before the threshold, including after failures.
   */
  #[DataProvider('endpoints')]
  public function testSuccessfulVerification(string $handler, string $method, int $status): void {
    $report = $this->report();
    for ($i = 0; $i < ServiceProviderController::FLOOD_THRESHOLD - 1; $i++) {
      $this->assertSame($status, $this->send($handler, $method, $report->uuid(), 'wrong@example.org')->getStatusCode());
    }
    $response = $this->send($handler, $method, $report->uuid(), ' Provider@Example.org ');
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $data = json_decode((string) $response->getContent(), TRUE);
    $this->assertSame($report->id(), $data['nid']);
    if ($handler === 'authenticateServiceProvider') {
      $this->assertTrue($data['authenticated']);
      $this->assertSame($report->uuid(), $data['uuid']);
      $this->assertSame([], $data['completions']);
      $this->assertUnchanged($report);
    }
    else {
      $this->assertSame(['message', 'nid', 'success'], array_keys($data));
      $this->assertTrue($data['success']);
      $saved = Node::load($report->id());
      $this->assertStringContainsString('Work completed.', $saved->get('field_service_provider_notes')->value);
    }
  }

  /**
   * Both handlers share a limit scoped to client IP and case-normalized UUID.
   */
  #[DataProvider('endpoints')]
  public function testVerificationIsRateLimited(string $handler, string $method, int $status): void {
    $report = $this->report();
    for ($i = 0; $i < ServiceProviderController::FLOOD_THRESHOLD; $i++) {
      $failure = $this->send($handler, $method, $report->uuid(), "guess$i@example.org");
      $this->assertSame($status, $failure->getStatusCode());
    }
    foreach (self::endpoints() as [$blocked_handler, $blocked_method]) {
      $blocked = $this->send($blocked_handler, $blocked_method, strtoupper($report->uuid()), 'provider@example.org');
      $this->assertSame(429, $blocked->getStatusCode());
      $this->assertSame((string) ServiceProviderController::FLOOD_WINDOW, $blocked->headers->get('Retry-After'));
    }
    $before = $this->floodCount();
    $padded = $this->send($handler, $method, $report->uuid() . ' ', 'provider@example.org');
    $this->assertSame($status, $padded->getStatusCode());
    $this->assertSame($failure->getContent(), $padded->getContent());
    $this->assertSame($before, $this->floodCount());
    $this->assertUnchanged($report);
    $this->assertSame(200, $this->send($handler, $method, $report->uuid(), 'provider@example.org', '192.0.2.2')->getStatusCode());
    $this->assertSame(200, $this->send($handler, $method, $this->report()->uuid(), 'provider@example.org')->getStatusCode());
  }

  /**
   * Unknown UUID failures count, and blocking happens before any entity load.
   */
  #[DataProvider('endpoints')]
  public function testUnknownUuidIsRateLimitedBeforeLoading(string $handler, string $method, int $status): void {
    $uuid = '00000000-0000-4000-8000-000000000000';
    for ($i = 0; $i < ServiceProviderController::FLOOD_THRESHOLD; $i++) {
      $this->assertSame($status, $this->send($handler, $method, $uuid, 'wrong@example.org')->getStatusCode());
    }
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->expects($this->never())->method('getStorage');
    $this->container->set('entity_type.manager', $manager);
    $this->assertSame(429, $this->send($handler, $method, $uuid, 'provider@example.org')->getStatusCode());
  }

  /**
   * Failures across reports from a shared proxy IP do not block another report.
   */
  #[DataProvider('endpoints')]
  public function testFailuresAcrossReportsDoNotBlockAnotherReport(string $handler, string $method, int $status): void {
    for ($i = 0; $i < 50; $i++) {
      $report = $this->report();
      $response = $this->send($handler, $method, $report->uuid(), 'wrong@example.org');
      $this->assertSame($status, $response->getStatusCode());
      $this->assertUnchanged($report);
    }
    $response = $this->send($handler, $method, $this->report()->uuid(), 'provider@example.org');
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(50, $this->floodCount());
  }

  /**
   * A request blocked by the per-report limit logs one warning.
   */
  #[DataProvider('endpoints')]
  public function testBlockedRequestLogsOneWarning(string $handler, string $method, int $status): void {
    $report = $this->report();
    $flood = $this->container->get('flood');
    for ($i = 0; $i < ServiceProviderController::FLOOD_THRESHOLD; $i++) {
      $flood->register(ServiceProviderController::FLOOD_EVENT, 3600, '192.0.2.1:' . $report->uuid());
    }
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->expects($this->once())->method('warning')->with(
      'Service provider verification rate limit exceeded for client IP @ip and report @uuid',
      ['@ip' => '192.0.2.1', '@uuid' => $report->uuid()],
    );
    $factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $factory->method('get')->with('markaspot_service_provider')->willReturn($logger);
    $this->container->set('logger.factory', $factory);
    $response = $this->send($handler, $method, strtoupper($report->uuid()), 'provider@example.org');
    $this->assertSame(429, $response->getStatusCode());
  }

  /**
   * Already-completed warnings do not contain the provider's address.
   */
  public function testAlreadyCompletedWarningOmitsEmail(): void {
    $report = $this->report();
    $this->assertSame(200, $this->send('updateResponse', 'POST', $report->uuid(), 'provider@example.org')->getStatusCode());
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->expects($this->exactly(2))->method('warning')->with(
      'Service provider attempted completion without reassignment flag for node @nid',
      ['@nid' => $report->id()],
    );
    $factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $factory->method('get')->with('markaspot_service_provider')->willReturn($logger);
    $this->container->set('logger.factory', $factory);
    foreach (['POST', 'PATCH'] as $method) {
      $response = $this->send('updateResponse', $method, $report->uuid(), 'provider@example.org');
      $this->assertSame(403, $response->getStatusCode());
      $this->assertSame('ALREADY_COMPLETED', json_decode((string) $response->getContent(), TRUE)['error_code']);
    }
    $this->assertSame(0, $this->floodCount());
  }

  /**
   * Authenticated responses return canonical request_id and body fields.
   */
  public function testAuthenticatedResponseIncludesCanonicalRequestIdAndBody(): void {
    $this->attachNodeField('request_id', 'string');
    $this->attachNodeField('body', 'text_with_summary');

    $report = Node::create([
      'type' => 'service_request',
      'title' => 'Damaged sign',
      'uid' => 0,
      'status' => 1,
      'field_service_provider' => $this->provider->id(),
      'request_id' => '42-2026',
      'body' => [
        'value' => 'Street sign is bent near the crossing.',
        'format' => 'plain_text',
      ],
    ]);
    $report->save();

    $response = $this->send('authenticateServiceProvider', 'POST', $report->uuid(), 'provider@example.org');
    $this->assertSame(200, $response->getStatusCode());
    $data = json_decode((string) $response->getContent(), TRUE);
    $this->assertSame('42-2026', $data['request_id']);
    $this->assertSame('Street sign is bent near the crossing.', $data['description']);

    // String zero values must not be treated as empty.
    $zero_report = Node::create([
      'type' => 'service_request',
      'title' => 'Zero value check',
      'uid' => 0,
      'status' => 1,
      'field_service_provider' => $this->provider->id(),
      'request_id' => '0',
      'body' => [
        'value' => '0',
        'format' => 'plain_text',
      ],
    ]);
    $zero_report->save();

    $zero_response = $this->send('authenticateServiceProvider', 'POST', $zero_report->uuid(), 'provider@example.org');
    $this->assertSame(200, $zero_response->getStatusCode());
    $zero_data = json_decode((string) $zero_response->getContent(), TRUE);
    $this->assertSame('0', $zero_data['request_id']);
    $this->assertSame('0', $zero_data['description']);

    // Empty canonical fields resolve to NULL.
    $empty_report = $this->report();
    $empty_response = $this->send('authenticateServiceProvider', 'POST', $empty_report->uuid(), 'provider@example.org');
    $this->assertSame(200, $empty_response->getStatusCode());
    $empty_data = json_decode((string) $empty_response->getContent(), TRUE);
    $this->assertNull($empty_data['request_id']);
    $this->assertNull($empty_data['description']);
  }

  /**
   * Legacy field_request_id and field_description work as fallback only.
   */
  public function testAuthenticatedResponseFallsBackToLegacyFields(): void {
    $this->attachNodeField('field_request_id', 'string');
    $this->attachNodeField('field_description', 'text_long');

    $legacy_only = Node::create([
      'type' => 'service_request',
      'title' => 'Legacy fields report',
      'uid' => 0,
      'status' => 1,
      'field_service_provider' => $this->provider->id(),
      'field_request_id' => 'LEGACY-7',
      'field_description' => [
        'value' => 'Legacy description text.',
        'format' => 'plain_text',
      ],
    ]);
    $legacy_only->save();

    $legacy_response = $this->send('authenticateServiceProvider', 'POST', $legacy_only->uuid(), 'provider@example.org');
    $this->assertSame(200, $legacy_response->getStatusCode());
    $legacy_data = json_decode((string) $legacy_response->getContent(), TRUE);
    $this->assertSame('LEGACY-7', $legacy_data['request_id']);
    $this->assertSame('Legacy description text.', $legacy_data['description']);

    // Canonical fields take precedence over legacy fields when populated,
    // and empty canonical values still fall back to legacy values.
    $this->attachNodeField('request_id', 'string');
    $this->attachNodeField('body', 'text_with_summary');

    $both = Node::create([
      'type' => 'service_request',
      'title' => 'Both fields report',
      'uid' => 0,
      'status' => 1,
      'field_service_provider' => $this->provider->id(),
      'request_id' => 'CANON-9',
      'field_request_id' => 'LEGACY-9',
      'body' => [
        'value' => 'Canonical body text.',
        'format' => 'plain_text',
      ],
      'field_description' => [
        'value' => 'Legacy body text.',
        'format' => 'plain_text',
      ],
    ]);
    $both->save();

    $both_response = $this->send('authenticateServiceProvider', 'POST', $both->uuid(), 'provider@example.org');
    $this->assertSame(200, $both_response->getStatusCode());
    $both_data = json_decode((string) $both_response->getContent(), TRUE);
    $this->assertSame('CANON-9', $both_data['request_id']);
    $this->assertSame('Canonical body text.', $both_data['description']);

    $fallback = Node::create([
      'type' => 'service_request',
      'title' => 'Empty canonical fallback report',
      'uid' => 0,
      'status' => 1,
      'field_service_provider' => $this->provider->id(),
      'request_id' => '   ',
      'field_request_id' => 'FALLBACK-10',
      'body' => [
        'value' => "  \t\n ",
        'format' => 'plain_text',
      ],
      'field_description' => [
        'value' => 'Fallback description text.',
        'format' => 'plain_text',
      ],
    ]);
    $fallback->save();

    $fallback_response = $this->send('authenticateServiceProvider', 'POST', $fallback->uuid(), 'provider@example.org');
    $this->assertSame(200, $fallback_response->getStatusCode());
    $fallback_data = json_decode((string) $fallback_response->getContent(), TRUE);
    $this->assertSame('FALLBACK-10', $fallback_data['request_id']);
    $this->assertSame('Fallback description text.', $fallback_data['description']);
  }

  /**
   * A single-value field keeps the staff note, its format and the reply.
   */
  #[DataProvider('singleNoteFormats')]
  public function testReplyJoinsSingleNote(?string $format, string $stored): void {
    $report = $this->singleNoteReport('Check the lamp.', $format);
    $this->assertSame(200, $this->reply($report, 'Done & <b>tested</b>.')->getStatusCode());
    $notes = Node::load($report->id())->get('field_service_provider_notes');
    $this->assertCount(1, $notes);
    $this->assertStringStartsWith($stored, $notes->value);
    $this->assertStringEndsWith(str_contains($stored, '<br>') ? "Smith &amp; Sons &lt;East&gt;<br>\n" : "Smith & Sons <East>\n", $notes->value);
    $this->assertSame($format, $notes->format);

    $response = $this->send('authenticateServiceProvider', 'POST', $report->uuid(), 'provider@example.org');
    $completions = json_decode((string) $response->getContent(), TRUE)['completions'];
    $this->assertCount(2, $completions);
    $this->assertSame('Check the lamp.', $completions[0]['text']);
    $this->assertSame(['unknown', 'service_provider'], array_column($completions, 'source'));

    // The reply is now known, so a second one needs a reassignment.
    $second = $this->reply($report, 'Again.');
    $this->assertSame('ALREADY_COMPLETED', json_decode((string) $second->getContent(), TRUE)['error_code']);
    $this->assertSame($notes->value, $this->storedNote($report));
    Node::load($report->id())->set('field_reassign_sp', TRUE)->save();
    $this->assertSame(200, $this->reply($report, 'Again.')->getStatusCode());
    $this->assertStringStartsWith($notes->value, $this->storedNote($report));
    $this->assertStringContainsString('Again.', $this->storedNote($report));
  }

  /**
   * Provides staff note formats. Provider markup stays text in rich formats.
   */
  public static function singleNoteFormats(): array {
    $html = "Check the lamp.<br>\n<br>\n<!-- source:sp -->Done &amp; &lt;b&gt;tested&lt;/b&gt;.<br>\n<br>\n---<br>\n";
    $plain = "Check the lamp.\n\n<!-- source:sp -->Done & <b>tested</b>.\n\n---\n";
    return [
      'dashboard note' => ['plain_text', $plain],
      'no format' => [NULL, $plain],
      'formatted note' => ['basic_html', $html],
      'open format' => ['full_html', $html],
    ];
  }

  /**
   * The next provider receives what staff wrote, never an appended reply.
   */
  #[DataProvider('singleNoteFormats')]
  public function testReassignmentTakesRepliesOut(?string $format, string $stored): void {
    $next = Term::create(['vid' => 'service_provider', 'name' => 'Next']);
    $next->save();
    $replied = function (string $note = "Check the lamp.\n") use ($format): NodeInterface {
      $report = $this->singleNoteReport($note, $format);
      // Text below an imitated footer must not pass for a staff note.
      $this->reply($report, "Not ours.\n\n---\noffice@example.org\n01.01.2027 - 10:00\nOffice\n\nCall us first.");
      return Node::load($report->id());
    };
    $assign = function (NodeInterface $report, ?Term $provider, ?string $value = NULL): string {
      $report->set('field_service_provider', $provider);
      if ($value !== NULL) {
        // The dashboard always sends plain text.
        $report->set('field_service_provider_notes', ['value' => $value, 'format' => 'plain_text']);
      }
      $report->save();
      return $this->storedNote($report);
    };

    $this->assertSame("Check the lamp.\n", $assign($replied(), $next));

    // Additions typed right at the end of the text area stay, whether saved
    // before or together with the assignment.
    $expected = "Check the lamp.\n" . (str_ends_with($stored, "<br>\n") ? '<br>' : '') . "\nNow urgent.";
    $report = $replied();
    $value = $this->storedNote($report) . 'Now urgent.';
    $this->assertSame($expected, $assign($report, $next, $value));
    $report = $replied();
    $value = $this->storedNote($report) . 'Now urgent.';
    $this->assertSame($value, $assign($report, $this->provider, $value));
    $this->assertSame($expected, $assign($report, $next));

    // A form that was opened before the assignment sends the old note again.
    $this->assertSame($expected, $assign($report, $next, $value));

    // Browsers submit text areas with CRLF.
    $report = $replied();
    $crlf = str_replace("\n", "\r\n", $this->storedNote($report));
    $this->assertSame("Check the lamp.\r\n", $assign($report, $next, $crlf));

    // Every appended reply leaves, and only once somebody else takes over.
    $report = $replied();
    $report->set('field_reassign_sp', TRUE)->save();
    $this->reply($report, 'Still not ours.');
    $report = Node::load($report->id());
    $both = $this->storedNote($report);
    $this->assertSame(2, substr_count($both, '<!-- source:sp -->'));
    $this->assertSame($both, $assign($report, NULL));
    $this->assertSame('Check the lamp.', trim(strip_tags($assign($report, $next))));

    // A reply to a report without a note leaves as well.
    $report = $replied('');
    $value = $this->storedNote($report);
    $this->assertStringStartsWith('<!-- source:sp -->Not ours.', $value);
    $this->assertSame($value, $assign($report, $this->provider));
    $this->assertSame('', $assign($report, $next));
    $this->assertSame("Check the lamp.\n", $assign($report, $next, "Check the lamp.\n\n\n" . $value));
    $this->assertSame("<br>\nNow urgent.", $assign($replied(''), $next, $value . 'Now urgent.'));
  }

  /**
   * A multi-value field keeps separate entries while nobody else takes over.
   */
  public function testMultipleNotesStaySeparate(): void {
    $report = $this->repliedThread();
    $entries = $report->get('field_service_provider_notes')->getValue();
    $this->assertCount(2, $entries);
    $this->assertSame('Check the lamp.', $entries[0]['value']);
    $this->assertStringStartsWith('<!-- source:sp -->Done.<br>', $entries[1]['value']);
    $report->setTitle('Changed')->save();
    $this->assertSame($entries, Node::load($report->id())->get('field_service_provider_notes')->getValue());
    $report->set('field_service_provider', NULL)->save();
    $this->assertSame($entries, Node::load($report->id())->get('field_service_provider_notes')->getValue());
  }

  /**
   * The mail to the next provider never prints replies of the former one.
   */
  #[DataProvider('assignmentPaths')]
  public function testNextProviderMailHasNoFormerReplies(bool $removed_first): void {
    $this->enableModules(['token']);
    FilterFormat::create(['format' => 'basic_html', 'name' => 'Basic HTML'])->save();
    $next = Term::create(['vid' => 'service_provider', 'name' => 'Next']);
    $next->save();
    $mail = fn(NodeInterface $report): string => $this->container->get('token')
      ->replacePlain('[node:field_service_provider_notes]', ['node' => Node::load($report->id())], ['clear' => TRUE]);
    $assign = function (NodeInterface $report) use ($next, $removed_first): void {
      if ($removed_first) {
        $report->set('field_service_provider', NULL)->save();
        $report = Node::load($report->id());
      }
      $report->set('field_service_provider', $next)->save();
    };

    $report = $this->repliedThread();
    $revision = $report->getRevisionId();
    $this->assertStringContainsString('provider@example.org', $mail($report));
    $report->setNewRevision();
    $assign($report);
    $this->assertSame('', $mail($report));
    $this->assertCount(2, $this->container->get('entity_type.manager')->getStorage('node')
      ->loadRevision($revision)->get('field_service_provider_notes'));

    // A note that nobody has answered is meant for the next provider, whether
    // it was saved before or together with the assignment.
    $report = $this->repliedThread();
    $report->get('field_service_provider_notes')->appendItem(['value' => 'Now urgent.', 'format' => 'plain_text']);
    $assign($report);
    $this->assertSame('Now urgent.', trim($mail($report)));

    // Without a reply there is no former conversation.
    $report = $this->report();
    $report->set('field_service_provider_notes', ['value' => 'Check the lamp.', 'format' => 'plain_text'])->save();
    $assign($report);
    $this->assertSame('Check the lamp.', trim($mail($report)));
  }

  /**
   * A staff note keeps its footer although the replies before it leave.
   */
  public function testNoteSentWithAssignmentKeepsFooter(): void {
    $next = Term::create(['vid' => 'service_provider', 'name' => 'Next']);
    $next->save();
    $report = $this->repliedThread();
    // The first account may do everything.
    $this->createUser();
    $this->container->get('current_user')->setAccount($this->createUser(['edit any service_request content'], 'Office'));
    $report->get('field_service_provider_notes')->appendItem(['value' => 'Now urgent.', 'format' => 'plain_text']);
    $report->set('field_service_provider', $next)->save();
    $this->assertCount(1, Node::load($report->id())->get('field_service_provider_notes'));
    $this->assertStringStartsWith('<!-- source:moderator -->Now urgent.', $this->storedNote($report));
    $this->assertStringContainsString('Office', $this->storedNote($report));
  }

  /**
   * Notes name their author for staff only, on new and on existing reports.
   *
   * Tenant admins edit reports through their group. Accounts of interfaces and
   * citizens must not pass for staff.
   */
  #[DataProvider('noteAuthors')]
  public function testNoteNamesItsAuthor(array $permissions, bool $is_staff, int $cardinality = -1): void {
    FieldStorageConfig::loadByName('node', 'field_service_provider_notes')->setCardinality($cardinality)->save();
    $this->writeAs($permissions);

    $note = ['value' => 'Check the lamp.', 'format' => 'plain_text'];
    $report = $this->report();
    $report->set('field_service_provider_notes', $note)->save();
    $new = Node::create(['type' => 'service_request', 'title' => 'New', 'field_service_provider_notes' => $note]);
    $new->save();
    foreach ([$report, $new] as $node) {
      $stored = $this->storedNote($node);
      if ($is_staff) {
        $this->assertStringStartsWith('<!-- source:moderator -->Check the lamp.', $stored);
        $this->assertStringContainsString('Rückmeldung von: Office', $stored);
        $this->assertMatchesRegularExpression('/Datum: \d{2}\.\d{2}\.\d{4} - \d{2}:\d{2}$/', $stored);
      }
      else {
        $this->assertSame('Check the lamp.', $stored);
      }
    }
  }

  /**
   * Provides the permissions of accounts that add a note.
   */
  public static function noteAuthors(): array {
    return [
      'moderator' => [['edit any service_request content'], TRUE],
      'tenant admin' => [['access dashboard notifications', 'edit field_service_provider_notes'], TRUE],
      // The dashboard edits a single note as it is stored.
      'tenant admin, single note' => [['access dashboard notifications', 'edit field_service_provider_notes'], FALSE, 1],
      'moderator, single note' => [['edit any service_request content'], TRUE, 1],
      'interface' => [['create service_request content', 'create field_service_provider_notes'], FALSE],
      'citizen' => [['create service_request content', 'edit own service_request content'], FALSE],
    ];
  }

  /**
   * Plain text is no markup: what staff typed in angle brackets stays.
   */
  public function testNoteKeepsAngleBrackets(): void {
    $this->writeAs(['edit any service_request content']);
    $report = $this->report();
    $text = "Call Meier <meier@example.org>.\nHole <3m deep & wet";
    $report->set('field_service_provider_notes', [
      ['value' => $text, 'format' => 'plain_text'],
      ['value' => '<p>Typed in an <em>editor</em> &amp; sent.</p>', 'format' => 'basic_html'],
      // Automated notes name no format and hold escaped token values.
      ['value' => 'Assigned by o&#039;neil@example.org'],
    ])->save();
    $notes = Node::load($report->id())->get('field_service_provider_notes');
    $this->assertStringStartsWith("<!-- source:moderator -->Call Meier &lt;meier@example.org&gt;.<br>\nHole &lt;3m deep &amp; wet<br>", $notes[0]->value);
    $this->assertSame('basic_html', $notes[0]->format);
    $this->assertStringStartsWith('<!-- source:moderator -->Typed in an editor &amp; sent.<br>', $notes[1]->value);
    $this->assertStringStartsWith('<!-- source:moderator -->Assigned by o&#039;neil@example.org<br>', $notes[2]->value);
  }

  /**
   * A note to the next provider names its author although it replaces the rest.
   *
   * The dashboard sends such a note alone. Stored notes that other clients send
   * along keep the author they have, or none. Edit forms change their line
   * breaks and markup.
   */
  public function testNoteToNextProviderNamesItsAuthor(): void {
    $next = Term::create(['vid' => 'service_provider', 'name' => 'Next']);
    $next->save();
    $stored = ['value' => "At the <b>gate</b>,\n<3m & deep. Call <one@example.org>.", 'format' => 'plain_text'];
    $new = ['value' => str_replace('one@', 'two@', $stored['value']), 'format' => 'plain_text'];
    $resent = [
      $stored['value'],
      str_replace("\n", "\r\n", $stored['value']),
      '<p>At the <strong>gate</strong>,<br>&lt;3m &amp; deep. Call &lt;one@example.org&gt;.</p>',
    ];
    foreach ([[], ...array_chunk($resent, 1)] as $sent) {
      $this->container->get('current_user')->setAccount(new AnonymousUserSession());
      $report = $this->report();
      $report->set('field_service_provider_notes', [$stored, ['value' => 'Second.', 'format' => 'plain_text']])->save();
      $this->writeAs(['edit any service_request content']);
      $report->set('field_service_provider', $next)->set('field_service_provider_notes', [...$sent, $new])->save();

      $notes = array_column(Node::load($report->id())->get('field_service_provider_notes')->getValue(), 'value');
      $note = array_pop($notes);
      $this->assertStringStartsWith('<!-- source:moderator -->At the', $note);
      $this->assertStringContainsString('&lt;3m &amp; deep. Call &lt;two@example.org&gt;.', $note);
      $this->assertStringContainsString('Rückmeldung von: Office', $note);
      $this->assertSame($sent, $notes);
    }
  }

  /**
   * Provides the ways to another provider.
   */
  public static function assignmentPaths(): array {
    return ['directly' => [FALSE], 'removed first' => [TRUE]];
  }

  /**
   * Staff who may not use the format of a reply can still add a note to it.
   */
  public function testNoteJoinsReplyInForbiddenFormat(): void {
    $report = $this->repliedThread();
    $stored = $report->get('field_service_provider_notes')->getValue();
    FilterFormat::create(['format' => 'basic_html', 'name' => 'Basic HTML'])->save();
    // The first account may do everything.
    $this->createUser();
    $this->container->get('current_user')->setAccount($this->createUser(['access content']));
    $violations = function (array $notes) use (&$report): int {
      $report->set('field_service_provider_notes', $notes);
      return count($report->validate()->getByField('field_service_provider_notes'));
    };
    $new = ['value' => 'Thanks.', 'format' => 'plain_text'];
    $this->assertSame(1, $violations([...$stored, $new]));
    $unformatted = array_map(fn(array $note): array => ['value' => $note['value']], $stored);
    $this->assertSame(0, $violations([...$unformatted, $new]));
    $report->save();
    $this->assertSame([...$stored, $new], Node::load($report->id())->get('field_service_provider_notes')->getValue());

    // The same text may be stored twice, and only one of them as HTML.
    $twice = [['value' => '<b>1</b>', 'format' => NULL], ['value' => '<b>1</b>', 'format' => 'basic_html']];
    $report->set('field_service_provider_notes', $twice)->save();
    $report = Node::load($report->id());
    $this->assertSame(0, $violations([['value' => '<b>1</b>'], ['value' => '<b>1</b>'], ['value' => '<b>1</b>']]));
    $report->save();
    $saved = Node::load($report->id())->get('field_service_provider_notes')->getValue();
    $this->assertSame([NULL, 'basic_html', NULL], array_column($saved, 'format'));

    // Only unchanged text gets a format the account may not use.
    $this->assertSame(0, $violations([$new, ['value' => '<b>1</b><b>2</b>']]));
    $report->save();
    $saved = Node::load($report->id())->get('field_service_provider_notes')->getValue();
    $this->assertSame(['plain_text', NULL], array_column($saved, 'format'));
  }

  /**
   * Creates a report with a staff note and the reply to it as two values.
   */
  private function repliedThread(): NodeInterface {
    $report = $this->report();
    $report->set('field_service_provider_notes', ['value' => 'Check the lamp.', 'format' => 'plain_text'])->save();
    $this->assertSame(200, $this->reply($report, 'Done.')->getStatusCode());
    return Node::load($report->id());
  }

  /**
   * Sends a provider reply with the given text.
   */
  private function reply(NodeInterface $report, string $text): JsonResponse {
    $request = Request::create('/api/service-response/' . $report->uuid(), 'POST', [], [], [], [
      'CONTENT_TYPE' => 'application/json',
      'REMOTE_ADDR' => '192.0.2.1',
    ], (string) json_encode(['email_verification' => 'provider@example.org', 'completion_notes' => $text]));
    return ServiceProviderController::create($this->container)->updateResponse($report->uuid(), $request);
  }

  /**
   * Continues as the account "Office" with exactly the given permissions.
   */
  private function writeAs(array $permissions): void {
    $account = $this->createStub(AccountInterface::class);
    $account->method('isAnonymous')->willReturn(FALSE);
    $account->method('getDisplayName')->willReturn('Office');
    $account->method('hasPermission')->willReturnCallback(fn(string $permission): bool => in_array($permission, $permissions, TRUE));
    $this->container->get('current_user')->setAccount($account);
  }

  /**
   * Reads the stored single note.
   */
  private function storedNote(NodeInterface $report): string {
    return (string) Node::load($report->id())->get('field_service_provider_notes')->value;
  }

  /**
   * Creates a report with one staff note in a single-value field.
   */
  private function singleNoteReport(string $note, ?string $format): NodeInterface {
    $this->provider->setName('Smith & Sons <East>')->save();
    FieldStorageConfig::loadByName('node', 'field_service_provider_notes')->setCardinality(1)->save();
    $report = $this->report();
    $report->set('field_service_provider_notes', $note === '' ? [] : ['value' => $note, 'format' => $format])->save();
    return $report;
  }

  /**
   * Attaches a field to service_request nodes for payload assertions.
   */
  private function attachNodeField(string $field_name, string $field_type): void {
    if (!FieldStorageConfig::loadByName('node', $field_name)) {
      FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'node',
        'type' => $field_type,
      ])->save();
    }
    if (!FieldConfig::loadByName('node', 'service_request', $field_name)) {
      FieldConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'node',
        'bundle' => 'service_request',
        'label' => $field_name,
      ])->save();
    }
  }

  /**
   * Counts real database flood rows, including the initially absent table.
   */
  private function floodCount(?string $event = NULL): int {
    $database = $this->container->get('database');
    if (!$database->schema()->tableExists('flood')) {
      return 0;
    }
    $query = $database->select('flood', 'f');
    if ($event !== NULL) {
      $query->condition('event', $event);
    }
    return (int) $query->countQuery()->execute()->fetchField();
  }

  /**
   * Creates a report assigned to the provider.
   */
  private function report(): NodeInterface {
    $node = Node::create([
      'type' => 'service_request',
      'title' => 'Example report',
      'uid' => 0,
      'status' => 1,
      'field_service_provider' => $this->provider->id(),
    ]);
    $node->save();
    return $node;
  }

  /**
   * Calls a response handler as an anonymous client.
   */
  private function send(string $handler, string $method, string $uuid, mixed $email, string $ip = '192.0.2.1', ?ServiceProviderController $controller = NULL): JsonResponse {
    $body = [
      $handler === 'authenticateServiceProvider' ? 'email' : 'email_verification' => $email,
      'completion_notes' => 'Work completed.',
    ];
    $path = '/api/service-response/' . rawurlencode($uuid);
    if ($handler === 'authenticateServiceProvider') {
      $path .= '/auth';
    }
    $request = Request::create($path, $method, [], [], [], [
      'CONTENT_TYPE' => 'application/json',
      'REMOTE_ADDR' => $ip,
    ], (string) json_encode($body));
    $controller ??= ServiceProviderController::create($this->container);
    return $controller->$handler($uuid, $request);
  }

  /**
   * Checks that a rejected request did not write completion notes.
   */
  private function assertUnchanged(NodeInterface $report): void {
    $this->assertTrue(Node::load($report->id())->get('field_service_provider_notes')->isEmpty());
  }

}
