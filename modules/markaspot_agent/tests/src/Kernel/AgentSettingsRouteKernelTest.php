<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\group\Entity\Group as City;
use Drupal\markaspot_agent\AgentBudget;
use Drupal\markaspot_agent\AgentDashboardAccess;
use Drupal\markaspot_agent\AgentSettings;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Exercises cookie settings reads and the audited settings writes.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentSettingsRouteKernelTest extends AgentDashboardTestBase {

  protected const START_AGENT = FALSE;

  /**
   * Requires both rights and rejects every write without CSRF or city scope.
   */
  public function testSettingsPermissionsAndWriteBoundary(): void {
    $role = $this->settingsRole();
    $permissionOnly = $this->dashboardAccount('Configure permission only', $role);
    $affiliationOnly = $this->dashboardAccount('City administration only');
    $admin = $this->dashboardAccount('Settings administrator', $role);
    foreach ([$affiliationOnly, $admin] as $account) {
      $this->joinArea($this->city, $account, ['jur-tenant_admin']);
    }
    $affiliationOnly = User::load($affiliationOnly->id());
    $admin = User::load($admin->id());
    $this->assertFalse($affiliationOnly->hasPermission(AgentDashboardAccess::CONFIGURE));
    $foreign = $this->otherCity;
    foreach ([$permissionOnly, $affiliationOnly, NULL] as $denied) {
      $this->assertSame(['error' => 'not_found'], $this->dashboardRead('settings', $denied, status: 404));
    }
    foreach (['start', 'stop', 'instruction'] as $action) {
      $this->assertSame(['error' => 'forbidden'], $this->postSettings($action, $admin, 403, csrf: FALSE));
      $this->assertSame(['error' => 'not_found'], $this->postSettings($action, $admin, 404, city: $foreign));
      $this->assertSame(['error' => 'not_found'], $this->postSettings($action, $permissionOnly, 404));
      $this->assertSame(['error' => 'not_found'], $this->postSettings($action, $affiliationOnly, 404));
    }
    $this->assertFalse($this->dashboardRead('settings', $admin)['enabled']);

    $this->withFixtureRequest($foreign->delete(...));
    $child = $this->dashboardArea('Child area', $this->city);
    $childAdmin = $this->dashboardAccount('Subarea administration', $role);
    $this->joinArea($child, $childAdmin, ['jur-tenant_admin']);
    $childAdmin = User::load($childAdmin->id());
    $this->assertTrue($childAdmin->hasRole('tenant_admin'));
    $this->assertTrue($childAdmin->hasPermission(AgentDashboardAccess::CONFIGURE));
    $this->assertSame(['error' => 'not_found'], $this->dashboardRead('settings', $childAdmin, status: 404));
    foreach (['start', 'stop', 'instruction'] as $action) {
      $this->assertSame(['error' => 'not_found'], $this->postSettings($action, $childAdmin, 404));
    }
    $this->assertSame([], $this->personEvents());
  }

  /**
   * Writes exactly one event per accepted change and keeps every version.
   */
  public function testTransitionsVersionHistoryAndDayUsage(): void {
    $admin = $this->dashboardAccount('Settings administrator', $this->settingsRole());
    $this->joinArea($this->city, $admin, ['jur-tenant_admin']);
    $admin = User::load($admin->id());
    $city = (int) $this->city->id();
    $settings = $this->container->get(AgentSettings::class);

    foreach (['start', 'stop', 'instruction'] as $action) {
      $this->assertSame(['reason' => 'not_enabled'], $this->postSettings($action, $admin, 409));
    }
    $this->assertTrue($settings->enable($city, 12345));
    $this->assertSame(['reason' => 'already_stopped'], $this->postSettings('stop', $admin, 409));
    $before = $this->dashboardRead('settings', $admin);
    $this->assertTrue($before['stopped']);
    $this->assertFalse($before['hasStarted']);
    $this->assertSame(['text' => NULL, 'version' => 0, 'effectiveSince' => NULL], $before['instruction']);

    $this->assertSame(['stopped' => FALSE], $this->postSettings('start', $admin));
    $this->assertSame(['reason' => 'already_started'], $this->postSettings('start', $admin, 409));
    $this->assertSame(['stopped' => TRUE], $this->postSettings('stop', $admin));
    $this->assertSame(['reason' => 'already_stopped'], $this->postSettings('stop', $admin, 409));
    $this->assertSame(['stopped' => FALSE], $this->postSettings('start', $admin));

    $text = "  <Text>\n&Text  ";
    $this->assertSame(['version' => 1], $this->postSettings('instruction', $admin, text: $text));
    $this->assertSame(['reason' => 'instruction_unchanged'], $this->postSettings('instruction', $admin, 409, text: $text));
    $this->assertSame(['reason' => 'instruction_too_long'], $this->postSettings('instruction', $admin, 409, text: str_repeat('ü', 2001)));
    $this->assertSame(['reason' => 'instruction_invalid_text'], $this->postSettings('instruction', $admin, 409, text: "\0"));
    $this->assertSame(['error' => 'invalid_instruction'], $this->postSettings('instruction', $admin, 400, text: NULL));
    $second = str_repeat('ü', 2000);
    $this->assertSame(['version' => 2], $this->postSettings('instruction', $admin, text: $second));

    $time = $this->container->get('datetime.time')->getCurrentTime();
    $zone = (int) gmdate('G', $time) < 10 ? 'Pacific/Honolulu' : 'Pacific/Kiritimati';
    $this->config('system.date')->set('timezone.default', $zone)->save();
    $local = AgentBudget::localTime($this->container->get('config.factory'), $time)->format('Y-m-d');
    $this->assertNotSame(gmdate('Y-m-d', $time), $local);
    $this->database->insert('markaspot_agent_budget_day')->fields([
      'gid' => $city, 'day' => $local, 'tokens' => 81, 'limit_reached' => 0,
    ])->execute();
    $current = $this->dashboardRead('settings', $admin);
    $this->assertTrue($current['enabled']);
    $this->assertTrue($current['hasStarted']);
    $this->assertFalse($current['stopped']);
    $this->assertSame(['day' => $local, 'tokens' => 81, 'limit' => 12345], $current['usage']);
    $this->assertSame('Der Agent schlägt vor, ein Mensch entscheidet.', $current['decisionNotice']);
    $this->assertSame(2, $current['instruction']['version']);
    $this->assertSame($second, $current['instruction']['text']);
    $this->assertSame($text, $settings->instruction($city, 'category', 1));
    $versions = $this->database->select('markaspot_agent_instruction', 'i')->fields('i')
      ->condition('gid', $city)->orderBy('version')->execute()->fetchAll(FetchAs::Associative);
    $this->assertSame([$text, $second], array_column($versions, 'instruction'));
    $this->assertSame([(int) $admin->id(), (int) $admin->id()], array_map('intval', array_column($versions, 'uid')));
    $this->assertSame(gmdate('Y-m-d\TH:i:s\Z', (int) $versions[1]['created_at']), $current['instruction']['effectiveSince']);

    $events = $this->personEvents();
    $this->assertSame(['started', 'stopped', 'resumed', 'instruction_changed', 'instruction_changed'], array_column($events, 'kind'));
    $transitions = array_slice($events, 0, 3);
    $this->assertSame(['0', '1', '0'], array_map('strval', array_column($transitions, 'category_before')));
    $this->assertSame(['1', '0', '1'], array_map('strval', array_column($transitions, 'category_after')));
    $this->assertSame(['an', 'aus', 'an', '1', '2'], array_column($events, 'value_after_name'));
    $this->assertSame(['aus', 'an', 'aus', NULL, '1'], array_column($events, 'value_before_name'));
    $this->assertSame(array_fill(0, 5, (int) $admin->id()), array_map('intval', array_column($events, 'actor_id')));
    $this->assertSame(array_fill(0, 5, 'city_administration'), array_column($events, 'affiliation'));
  }

  /**
   * Creates the specific settings permission without a shipped role bundle.
   */
  private function settingsRole(): string {
    $id = 'agent_configure';
    Role::create(['id' => $id, 'label' => 'Agent settings', 'permissions' => [AgentDashboardAccess::CONFIGURE]])->save();
    return $id;
  }

  /**
   * Sends a write through Drupal routing and checks the private JSON response.
   *
   * @return array
   *   The returned document.
   */
  private function postSettings(string $action, User $account, int $status = 200, bool $csrf = TRUE, ?City $city = NULL, ?string $text = 'Fixture instruction'): array {
    $id = ($city ?? $this->city)->id();
    $request = Request::create("/api/markaspot-agent/$id/settings/$action", 'POST', server: [
      'HTTP_ACCEPT' => 'application/json',
      'CONTENT_TYPE' => 'application/json',
    ], content: json_encode(['text' => $text], JSON_THROW_ON_ERROR));
    $this->attachCookie($request, $account);
    if ($csrf) {
      $stack = $this->container->get('request_stack');
      $stack->push($request);
      try {
        $request->headers->set('X-CSRF-Token', $this->container->get('csrf_token')->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY));
      }
      finally {
        $stack->pop();
      }
    }
    $this->container->get('router.request_context')->fromRequest($request);
    $this->container->get('current_route_match')->resetRouteMatch();
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $response = $this->container->get('http_kernel')->handle($request);
    $this->container->get('kernel')->terminate($request, $response);
    $this->assertSame($status, $response->getStatusCode(), (string) $response->getContent());
    $this->assertTrue($response->headers->hasCacheControlDirective('private'));
    $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
    return json_decode((string) $response->getContent(), TRUE, flags: JSON_THROW_ON_ERROR);
  }

  /**
   * Returns person events in sequence order.
   *
   * @return list<array<string, mixed>>
   *   The audited person events.
   */
  private function personEvents(): array {
    return $this->database->select('markaspot_agent_event', 'e')->fields('e')
      ->condition('actor_kind', 'person')->orderBy('id')->execute()->fetchAll(FetchAs::Associative);
  }

}
