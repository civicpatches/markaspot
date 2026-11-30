<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Authentication\AuthenticationProviderInterface;
use Drupal\Core\Cache\NullBackend;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Queue\QueueWorkerInterface;
use Drupal\Core\Queue\QueueWorkerManagerInterface;
use Drupal\Core\Routing\RouteBuildEvent;
use Drupal\Core\Routing\RoutingEvents;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\group\Entity\GroupRole;
use Drupal\markaspot_agent\AgentReportVisibility;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\ProposalValidityInterface;
use Drupal\markaspot_ai\Controller\ProcessingController;
use Drupal\markaspot_ai\Service\DuplicateDetectionService;
use Drupal\markaspot_ai\Service\EmbeddingService;
use Drupal\node\NodeAccessRebuild;
use Drupal\rest\Entity\RestResourceConfig;
use Drupal\services_api_key_auth\Entity\ApiKey;
use Drupal\taxonomy\Entity\Term;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Route;

/**
 * Exercises the report save decision through Drupal's real write paths.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentSaveDecisionKernelTest extends AgentReportTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['jsonapi', 'basic_auth'];

  /**
   * Whether this test wants the cron hook to save its report.
   */
  private bool $changeOnCron = FALSE;

  /**
   * Number of loads that saw the updated category during the save.
   */
  private ?int $updatedReportLoads = NULL;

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
    $this->installConfig(['jsonapi']);
    $this->config('jsonapi.settings')->set('read_only', FALSE)->save();
    $this->config('services_api_key_auth.settings')->set('api_key_request_header_name', 'api_key')->save();
    $open311 = $this->container->get('extension.list.module')->getPath('markaspot_open311');
    RestResourceConfig::create(Yaml::decode(file_get_contents($open311 . '/config/install/rest.resource.georeport_request_resource.yml')))->save();
    $this->city->addMember($this->operator);
    $this->createReport();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * The dashboard PATCH accepts the proposal using the acting cookie account.
   */
  public function testCookiePatchAcceptsProposedCategory(): void {
    $this->assertSame(200, $this->patch($this->target)->getStatusCode());
    $stored = $this->assertStoredCategory($this->target);
    $event = $this->assertDecision('accepted', (int) $this->operator->id());
    $this->assertSame((int) $stored->getRevisionId(), (int) $event['revision_id']);
    $this->assertSame((int) $this->source->id(), (int) $event['category_before']);
    $this->assertSame((int) $this->target->id(), (int) $event['category_after']);
  }

  /**
   * The Open311 resource changes the same category using API key credentials.
   */
  public function testGeoreportServiceCodeIsAutomatic(): void {
    $this->assertSame(200, $this->writeGeoreportCategory()->getStatusCode());
    $this->assertStoredCategory($this->target);
    $this->assertDecision('obsolete', NULL, 'api_key_auth');
  }

  /**
   * An inner API write is automatic even with the same outer cookie account.
   */
  public function testNestedGeoreportWithSameAccountIsAutomatic(): void {
    $this->withCookieAccount(function (): void {
      $this->assertSame(200, $this->writeGeoreportCategory()->getStatusCode());
    });
    $this->assertStoredCategory($this->target);
    $this->assertDecision('obsolete', NULL, 'api_key_auth');
  }

  /**
   * A subrequest with only the same session cookie is still a system save.
   */
  public function testNestedCookieWithSameAccountIsAutomatic(): void {
    $this->withCookieAccount(function (): void {
      $stack = $this->container->get('request_stack');
      $main = $stack->getMainRequest();
      $nested = Request::create('http://localhost/nested-edit', 'POST', cookies: $main->cookies->all());
      $nested->setSession($main->getSession());
      $authenticated = $this->container->get('authentication')->authenticate($nested);
      $this->assertNotNull($authenticated);
      $this->assertSame((int) $this->operator->id(), (int) $authenticated->id());
      $stack->push($nested);
      try {
        $this->report->set('field_category', $this->target->id())->save();
      }
      finally {
        $stack->pop();
      }
    });
    $this->assertStoredCategory($this->target);
    $this->assertDecision('obsolete', NULL, 'subrequest');
  }

  /**
   * Writes the proposed category through the real API resource.
   */
  private function writeGeoreportCategory(): Response {
    $request = Request::create('http://localhost/georeport/v2/requests/2026-001.json?_format=json', 'POST', content: json_encode([
      'service_code' => 'trees',
    ], JSON_THROW_ON_ERROR));
    $request->headers->add(['Content-Type' => 'application/json', 'Accept' => 'application/json']);
    $request->headers->set('api_key', $this->createKey());
    return $this->http($request);
  }

  /**
   * Cron is automatic even when run during a person's cookie request.
   */
  public function testCronCategoryChangeIsAutomatic(): void {
    RestResourceConfig::create([
      'id' => 'georeport_request_index_resource',
      'plugin_id' => 'georeport_request_index_resource',
      'granularity' => 'method',
      'configuration' => [
        'GET' => ['supported_formats' => ['json'], 'supported_auth' => ['cookie']],
      ],
    ])->save();
    Role::load('anonymous')->grantPermission('access content')
      ->grantPermission('restful get georeport_request_index_resource')->save();
    $this->container->get('router.builder')->rebuild();
    $group = $this->container->get('extension.list.module')->getPath('markaspot_group');
    $data = Yaml::decode(file_get_contents($group . '/config/install/group.role.jur-anonymous.yml'));
    $anonymousRole = GroupRole::load($data['id']) ?? GroupRole::create($data);
    $anonymousRole->set('permissions', $data['permissions'])->save();
    $this->installOfficeFields();
    $this->withCookieAccount(fn () => $this->createOffice('Target office', $this->target));
    $this->container->get(NodeAccessRebuild::class)->rebuild();
    $this->report = $this->assertStoredCategory($this->source);
    $city = (int) $this->city->id();
    $nid = (int) $this->report->id();
    $current = $this->container->get(AgentReportVisibility::class)->assessProposalContext([$nid], $city)[$nid];
    $proposal = $this->container->get(ProposalStore::class)->findOpen($nid, ProposalStore::CATEGORY_CAPABILITY);
    $this->assertNotNull($proposal);
    $this->assertNull($this->container->get(ProposalValidityInterface::class)
      ->invalidCause($this->report, $city, $proposal, $current['reason']));

    $this->changeOnCron = TRUE;
    $this->withCookieAccount(function (): void {
      $this->assertTrue($this->container->get('cron')->run());
    });
    $this->assertStoredCategory($this->target);
    $this->assertDecision('obsolete', NULL, 'session_write_disabled');
  }

  /**
   * The dashboard queue runner's category write is automatic under a cookie.
   */
  public function testWebQueueCategoryChangeIsAutomatic(): void {
    // Load the controller without enabling AI hooks or provider services.
    $this->classLoader->addPsr4('Drupal\\markaspot_ai\\', dirname(__DIR__, 4) . '/markaspot_ai/src');
    $queues = $this->container->get('queue');
    $queue = $queues->get('markaspot_ai_embedding');
    $queue->createItem((int) $this->target->id());
    $worker = $this->createMock(QueueWorkerInterface::class);
    $worker->expects($this->once())->method('processItem')->with((int) $this->target->id())
      ->willReturnCallback(function (int $category): void {
        $this->report->set('field_category', $category)->save();
      });
    $manager = $this->createMock(QueueWorkerManagerInterface::class);
    $manager->expects($this->once())->method('createInstance')->with('markaspot_ai_embedding')->willReturn($worker);
    $stack = $this->container->get('request_stack');
    $controller = new ProcessingController($this->database, $queues, $manager, $this->createStub(EmbeddingService::class), $stack);
    $this->withCookieAccount(function () use ($stack, $controller): void {
      $request = $stack->getCurrentRequest();
      $request->attributes->set('_route', 'markaspot_ai.processing_run');
      $result = json_decode($controller->processQueue($request)->getContent(), TRUE, flags: JSON_THROW_ON_ERROR);
      $this->assertSame(1, $result['processed']);
      $this->assertSame(0, $result['errors']);
    });
    $this->assertSame(0, $queue->numberOfItems());
    $this->assertStoredCategory($this->target);
    $this->assertDecision('obsolete', NULL, 'queue_worker');
  }

  /**
   * The admin queue route also saves as a worker under a cookie login.
   */
  public function testAdminQueueCategoryChangeIsAutomatic(): void {
    $ai = dirname(__DIR__, 4) . '/markaspot_ai';
    $this->classLoader->addPsr4('Drupal\\markaspot_ai\\', $ai . '/src');
    // Use the product routes and controller with a local fixture queue worker.
    $routes = Yaml::decode(file_get_contents($ai . '/markaspot_ai.routing.yml'));
    $this->container->get('event_dispatcher')->addListener(RoutingEvents::DYNAMIC, static function (RouteBuildEvent $event) use ($routes): void {
      foreach (['markaspot_ai.admin_process_queue', 'markaspot_ai.admin_processing_status'] as $name) {
        $definition = $routes[$name];
        $event->getRouteCollection()->add($name, new Route($definition['path'], $definition['defaults'], $definition['requirements'], $definition['options']));
      }
    });
    $this->container->get('router.builder')->rebuild();

    $queue = $this->container->get('queue')->get('markaspot_ai_embedding');
    $queue->createItem((int) $this->target->id());
    $worker = $this->createMock(QueueWorkerInterface::class);
    $worker->expects($this->once())->method('processItem')->with((int) $this->target->id())
      ->willReturnCallback(function (int $category): void {
        $this->assertSame((int) $this->operator->id(), (int) $this->container->get('current_user')->id());
        $this->report->set('field_category', $category)->save();
      });
    $manager = $this->createMock(QueueWorkerManagerInterface::class);
    $manager->expects($this->once())->method('createInstance')->with('markaspot_ai_embedding')->willReturn($worker);
    $this->container->set('plugin.manager.queue_worker', $manager);
    $this->container->set('markaspot_ai.duplicate_detection', $this->createStub(DuplicateDetectionService::class));
    $this->container->set('markaspot_ai.embedding', $this->createStub(EmbeddingService::class));

    $path = $routes['markaspot_ai.admin_process_queue']['path'];
    $request = Request::create('http://localhost' . $path);
    $this->attachCookie($request);
    $this->container->get('session_manager.metadata_bag')->setCsrfTokenSeed('decision-test-seed');
    $request->query->set('token', $this->container->get('csrf_token')->get(ltrim($path, '/')));
    $this->assertSame(302, $this->http($request)->getStatusCode());
    $this->assertSame(0, $queue->numberOfItems());
    $this->assertStoredCategory($this->target);
    $this->assertDecision('obsolete', NULL, 'queue_worker');
  }

  /**
   * Cron fixture writes an ordinary report without changing its actor.
   */
  #[Hook('cron')]
  public function writeDuringCron(): void {
    if ($this->changeOnCron) {
      $this->report->set('field_category', $this->target->id())->save();
    }
  }

  /**
   * An ordinary manual save records the third category that was chosen.
   */
  public function testManualSaveRecordsThirdCategory(): void {
    $this->withCookieAccount(function (): void {
      $this->report->set('field_category', $this->third->id())->save();
    });
    $this->assertStoredCategory($this->third);
    $event = $this->assertDecision('set_manually', (int) $this->operator->id());
    $this->assertSame((int) $this->third->id(), (int) $event['category_after']);
    $this->assertSame((int) $this->third->id(), (int) $this->proposalRow()['chosen_category']);
  }

  /**
   * A real cookie login with applicable API key credentials is automatic.
   */
  public function testMixedCredentialsAreAutomatic(): void {
    $this->assertSame(200, $this->patch($this->target, ['api_key' => $this->createKey()])->getStatusCode());
    $this->assertStoredCategory($this->target);
    $this->assertDecision('obsolete', NULL, 'api_key_auth');
  }

  /**
   * A real HTTP Basic login remains a system actor.
   */
  public function testBasicAuthenticationIsAutomatic(): void {
    $password = bin2hex(random_bytes(20));
    $this->operator->setPassword($password)->save();
    $response = $this->patch($this->target, headers: [
      'PHP_AUTH_USER' => $this->operator->getAccountName(),
      'PHP_AUTH_PW' => $password,
    ], cookie: FALSE);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertStoredCategory($this->target);
    $this->assertDecision('obsolete', NULL, 'basic_auth');
  }

  /**
   * An account switch prevents attribution to either account as a person.
   */
  public function testSwitchedAccountIsAutomatic(): void {
    $other = User::create(['name' => 'worker', 'status' => 1]);
    $other->save();
    $this->withCookieAccount(function () use ($other): void {
      $switcher = $this->container->get('account_switcher');
      $switcher->switchTo($other);
      try {
        $this->report->set('field_category', $this->target->id())->save();
      }
      finally {
        $switcher->switchBack();
      }
    });
    $this->assertStoredCategory($this->target);
    $this->assertDecision('obsolete', NULL, 'session_write_disabled');
  }

  /**
   * Switching to the very same cookie account still makes a save automatic.
   */
  public function testSwitchToSameAccountIsAutomatic(): void {
    $this->withCookieAccount(function (): void {
      $currentUser = $this->container->get('current_user');
      $switcher = $this->container->get('account_switcher');
      $switcher->switchTo($currentUser->getAccount());
      try {
        $this->report->set('field_category', $this->target->id())->save();
      }
      finally {
        $switcher->switchBack();
      }
    });
    $this->assertStoredCategory($this->target);
    $this->assertDecision('obsolete', NULL, 'session_write_disabled');
  }

  /**
   * A provider failure leaves a successfully saved report without a decision.
   */
  public function testThrowingProviderLeavesProposalOpen(): void {
    $this->withCookieAccount(function (): void {
      $provider = $this->createMock(AuthenticationProviderInterface::class);
      $provider->expects($this->once())->method('applies')->willThrowException(new \RuntimeException('Fixture provider failed.'));
      $this->container->get('authentication_collector')->addProvider($provider, 'fixture_failure', 100);
      $this->report->set('field_category', $this->target->id())->save();
    });
    $this->assertStoredCategory($this->target);
    $this->assertOpen();
  }

  /**
   * Without agent work, only Group reloads the newly saved report.
   */
  public function testCategoryChangeWithoutAgentWorkSkipsAgentReload(): void {
    $this->database->delete('markaspot_agent_proposal')->condition('id', $this->proposal)->execute();
    $this->database->delete('markaspot_agent_check')->condition('nid', $this->report->id())->execute();
    $this->withCookieAccount(function (): void {
      $provider = $this->createMock(AuthenticationProviderInterface::class);
      $provider->expects($this->never())->method('applies');
      $this->container->get('authentication_collector')->addProvider($provider, 'unused_fixture', 100);
      $this->updatedReportLoads = 0;
      $this->report->set('field_category', $this->target->id())->save();
      $this->assertSame(1, $this->updatedReportLoads);
      $this->updatedReportLoads = NULL;
    });
    $this->assertStoredCategory($this->target);
    $this->assertSame([], $this->decisionEvents());
  }

  /**
   * Counts storage loads of the report after its category has been written.
   *
   * @param \Drupal\node\NodeInterface[] $nodes
   *   The loaded nodes.
   */
  #[Hook('node_load')]
  public function observeReportLoads(array $nodes): void {
    if ($this->updatedReportLoads !== NULL && isset($nodes[$this->report->id()]) && (int) $nodes[$this->report->id()]->get('field_category')->target_id === (int) $this->target->id()) {
      $this->updatedReportLoads++;
    }
  }

  /**
   * A rejected event insert undoes the proposal update but keeps the report.
   */
  public function testFailedEventInsertRollsBackAgentWrites(): void {
    $proposal = $this->proposalRow();
    $schema = $this->database->schema();
    $schema->renameTable('markaspot_agent_event', 'fixture_agent_event');
    try {
      $this->withCookieAccount(function (): void {
        $this->report->set('field_category', $this->target->id())->save();
      });
    }
    finally {
      $schema->renameTable('fixture_agent_event', 'markaspot_agent_event');
    }
    $this->assertStoredCategory($this->target);
    $this->assertSame($proposal, $this->proposalRow());
    $this->assertOpen();
  }

  /**
   * A save with an account but no web request is automatic.
   */
  public function testSaveWithoutWebRequestIsAutomatic(): void {
    $this->report->set('field_category', $this->target->id())->save();
    $this->assertStoredCategory($this->target);
    $this->assertDecision('obsolete', NULL, 'no_web_request');
  }

  /**
   * A title-only edit leaves the proposal open.
   */
  public function testTitleChangeLeavesProposalOpen(): void {
    $this->source->setName('Renamed paving')->save();
    $this->withCookieAccount(function (): void {
      $this->report->save();
    });
    $stored = $this->assertStoredCategory($this->source);
    $this->assertSame('#2026-001 Renamed paving', $stored->label());
    $this->assertOpen();
  }

  /**
   * Report validation rejects a PATCH before it can decide the proposal.
   */
  public function testRejectedPatchLeavesProposalOpen(): void {
    $this->assertSame(422, $this->patch($this->target, attributes: ['title' => str_repeat('a', 256)])->getStatusCode());
    $this->assertStoredCategory($this->source);
    $this->assertOpen();
  }

  /**
   * A later category change does not append another end.
   */
  public function testSubsequentChangeLeavesDecisionAlone(): void {
    $this->withCookieAccount(function (): void {
      $this->report->set('field_category', $this->target->id())->save();
    });
    $this->assertStoredCategory($this->target);
    $event = $this->assertDecision('accepted', (int) $this->operator->id());

    $report = $this->assertStoredCategory($this->target);
    $report->set('field_category', $this->third->id())->save();
    $this->assertStoredCategory($this->third);
    $this->assertSame([$event], $this->decisionEvents());
  }

  /**
   * Creates a throwaway key representing an authenticated API writer.
   */
  private function createKey(): string {
    $key = bin2hex(random_bytes(20));
    ApiKey::create([
      'id' => 'decision-fixture',
      'label' => 'Decision fixture',
      'key' => $key,
      'user_uuid' => $this->operator->uuid(),
    ])->save();
    return $key;
  }

  /**
   * Performs the Dashboard JSON:API category update over the HTTP kernel.
   *
   * @param \Drupal\taxonomy\Entity\Term $category
   *   The category submitted in the PATCH.
   * @param array<string, string> $headers
   *   Additional credential headers.
   * @param array<string, mixed> $attributes
   *   Additional report attributes.
   * @param bool $cookie
   *   Whether to authenticate with a Drupal session.
   */
  private function patch(Term $category, array $headers = [], array $attributes = [], bool $cookie = TRUE): Response {
    $data = [
      'type' => 'node--service_request',
      'id' => $this->report->uuid(),
      'relationships' => [
        'field_category' => ['data' => ['type' => 'taxonomy_term--service_category', 'id' => $category->uuid()]],
      ],
    ];
    if ($attributes !== []) {
      $data['attributes'] = $attributes;
    }
    $request = Request::create('http://localhost/jsonapi/node/service_request/' . $this->report->uuid(), 'PATCH', content: json_encode(['data' => $data], JSON_THROW_ON_ERROR));
    if ($cookie) {
      $this->attachCookie($request);
      $this->container->get('session_manager.metadata_bag')->setCsrfTokenSeed('decision-test-seed');
      $headers['X-CSRF-Token'] = $this->container->get('csrf_token')->get('X-CSRF-Token request header');
    }
    $request->headers->add($headers + [
      'Accept' => 'application/vnd.api+json',
      'Content-Type' => 'application/vnd.api+json',
    ]);
    return $this->http($request);
  }

  /**
   * Routes, authenticates and processes a request without a network hop.
   */
  private function http(Request $request): Response {
    $this->container->get('router.request_context')->fromRequest($request);
    $this->container->get('current_route_match')->resetRouteMatch();
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    return $this->container->get('http_kernel')->handle($request);
  }

}
