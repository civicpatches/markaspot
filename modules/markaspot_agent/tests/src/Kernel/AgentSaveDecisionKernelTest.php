<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Cache\NullBackend;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\rest\Entity\RestResourceConfig;
use Drupal\services_api_key_auth\Entity\ApiKey;
use Drupal\taxonomy\Entity\Term;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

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
    $request = Request::create('http://localhost/georeport/v2/requests/2026-001.json?_format=json', 'POST', content: json_encode([
      'service_code' => 'trees',
    ], JSON_THROW_ON_ERROR));
    $request->headers->add(['Content-Type' => 'application/json', 'Accept' => 'application/json']);
    $request->headers->set('api_key', $this->createKey());
    $this->assertSame(200, $this->http($request)->getStatusCode());
    $this->assertStoredCategory($this->target);
    $this->assertDecision('obsolete', NULL, 'api_key_auth');
  }

  /**
   * Cron is automatic even when run during a person's cookie request.
   */
  public function testCronCategoryChangeIsAutomatic(): void {
    $this->changeOnCron = TRUE;
    $this->withCookieAccount(function (): void {
      $this->assertTrue($this->container->get('cron')->run());
    });
    $this->assertStoredCategory($this->target);
    $this->assertDecision('obsolete', NULL, 'cookie_account_mismatch');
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
    $this->assertDecision('obsolete', NULL, 'cookie_account_mismatch');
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
   * An ordinary text edit leaves the proposal open in this proof.
   */
  public function testUnchangedCategoryLeavesProposalOpen(): void {
    $this->withCookieAccount(function (): void {
      $this->report->set('body', ['value' => 'Changed text', 'format' => 'plain_text'])->save();
    });
    $stored = $this->assertStoredCategory($this->source);
    $this->assertSame('Changed text', $stored->get('body')->value);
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
    $this->assertSame([$event], $this->events());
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
