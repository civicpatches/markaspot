<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\group\Entity\Group;
use Drupal\node\Entity\Node;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Symfony\Component\HttpFoundation\Request;

/**
 * Provides cookie reads and shipped-role fixtures for the dashboard route.
 */
abstract class AgentDashboardTestBase extends AgentProposalDecisionTestBase {

  protected const EMPTY_DOCUMENT = ['card' => NULL, 'line' => NULL];
  protected const REASON = 'The report concerns a tree.';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('user', ['users_data']);
    $this->field('node', 'service_request', 'field_assignee', 'entity_reference', 'user');
    foreach (['optional' => ['editorial_board'], 'install' => ['authenticated', 'tenant_admin', 'api_editor']] as $folder => $ids) {
      foreach ($ids as $id) {
        $data = Yaml::decode(file_get_contents(dirname(__DIR__, 5) . "/config/$folder/user.role.$id.yml"));
        $role = Role::load($id) ?? Role::create($data);
        $role->set('permissions', $data['permissions'])->save();
      }
    }
  }

  /**
   * Reads the route through Drupal and checks caching and response format.
   *
   * @param \Drupal\node\Entity\Node $report
   *   The report addressed by its UUID.
   * @param \Drupal\user\Entity\User|null $reader
   *   The cookie account, if any.
   * @param int $status
   *   The expected response status.
   * @param \Drupal\group\Entity\Group|null $city
   *   The addressed city, defaulting to the fixture root.
   * @param array<string, string> $headers
   *   Additional request headers in server variable form.
   *
   * @return array
   *   The JSON document.
   */
  protected function dashboard(Node $report, ?User $reader, int $status = 200, ?Group $city = NULL, array $headers = []): array {
    $path = '/api/markaspot-agent/' . ($city ?? $this->city)->id() . '/reports/' . $report->uuid() . '/proposal';
    [$response, $document] = $this->get($path, [], $reader, $headers + ['HTTP_ACCEPT' => 'application/json']);
    $this->assertSame($status, $response->getStatusCode(), (string) $response->getContent());
    $this->assertTrue($response->headers->hasCacheControlDirective('private'));
    $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
    return $document;
  }

  /**
   * Reads a private city dashboard route with the full cookie request path.
   *
   * @param string $suffix
   *   The route path after the addressed city.
   * @param \Drupal\user\Entity\User|null $reader
   *   The cookie account, if any.
   * @param array<string, string> $query
   *   Activity query parameters.
   * @param int $status
   *   The expected response status.
   * @param \Drupal\group\Entity\Group|null $city
   *   The addressed city, defaulting to the fixture root.
   *
   * @return array
   *   The JSON document.
   */
  protected function dashboardRead(string $suffix, ?User $reader, array $query = [], int $status = 200, ?Group $city = NULL): array {
    $path = '/api/markaspot-agent/' . ($city ?? $this->city)->id() . '/' . $suffix;
    [$response, $document] = $this->get($path, $query, $reader, ['HTTP_ACCEPT' => 'application/json']);
    $this->assertSame($status, $response->getStatusCode(), (string) $response->getContent());
    $this->assertTrue($response->headers->hasCacheControlDirective('private'));
    $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
    return $document;
  }

  /**
   * Opens a proposal with retained reasoning on a report editable by Office A.
   */
  protected function seedDashboardProposal(): Node {
    $this->seedProposal();
    $this->container->get('database')->update('markaspot_agent_proposal')
      ->fields(['reasoning' => self::REASON])->condition('id', $this->proposal)->execute();
    return $this->report;
  }

  /**
   * Creates a root or a directly nested jurisdiction.
   */
  protected function dashboardArea(string $label, ?Group $parent = NULL): Group {
    $group = Group::create([
      'type' => 'jur',
      'label' => $label,
      'uid' => 1,
      'status' => TRUE,
      'field_parent_jurisdiction' => $parent?->id(),
    ]);
    $this->withFixtureRequest($group->save(...));
    return $group;
  }

  /**
   * Adds membership with the product's reference validation in place.
   *
   * @param \Drupal\group\Entity\Group $area
   *   The area that the user joins.
   * @param \Drupal\user\Entity\User $user
   *   The account receiving a membership.
   * @param list<string> $roles
   *   The optional Group role IDs.
   */
  protected function joinArea(Group $area, User $user, array $roles = []): void {
    $this->withFixtureRequest(fn () => $area->addMember($user, ['group_roles' => $roles]));
  }

  /**
   * Provides the request context used by product entity validation.
   */
  protected function withFixtureRequest(callable $write): void {
    $this->container->get('current_user')->setAccount($this->operator);
    $stack = $this->container->get('request_stack');
    $stack->push(Request::create('/'));
    try {
      $write();
    }
    finally {
      $stack->pop();
    }
  }

  /**
   * Creates a cookie-capable account using the specified shipped Drupal roles.
   */
  protected function dashboardAccount(string $name, string ...$roles): User {
    $account = User::create(['name' => $name, 'status' => TRUE, 'roles' => $roles]);
    $account->save();
    return $account;
  }

}
