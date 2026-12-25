<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_moderation\Kernel;

use Drupal\Core\Session\AnonymousUserSession;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupRole;
use Drupal\group\Entity\GroupType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\markaspot_moderation\Controller\ModerationController;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

require_once dirname(__DIR__, 4) . '/markaspot_group/src/Service/TenantAdminHelper.php';
require_once dirname(__DIR__, 4) . '/service_request/src/RevisionLog.php';

/**
 * Tests flag persistence, moderation lifecycle and jurisdiction access.
 *
 * @group markaspot_moderation
 */
#[RunTestsInSeparateProcesses]
final class ModerationKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'entity',
    'flexible_permissions', 'group', 'gnode', 'markaspot_request_id',
    'markaspot_moderation',
  ];

  /**
   * Exercise actual permissions even for the first saved user.
   */
  protected bool $usesSuperUserAccessPolicy = FALSE;

  /**
   * The jurisdiction containing the report.
   */
  private Group $jurisdiction;

  /**
   * The persisted report.
   */
  private Node $report;

  /**
   * The real endpoint controller.
   */
  private ModerationController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'node', 'group', 'group_relationship', 'group_config_wrapper'] as $entityType) {
      $this->installEntitySchema($entityType);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('markaspot_moderation', ['markaspot_moderation_flags']);
    $this->installConfig(['system', 'user', 'node', 'group', 'markaspot_moderation']);
    $this->config('system.mail')->set('interface.default', 'test_mail_collector')->save();
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    NodeType::create(['type' => 'service_request', 'name' => 'Service request'])->save();
    $type = GroupType::create(['id' => 'jur', 'label' => 'Jurisdiction']);
    $type->save();
    $types = $this->container->get('entity_type.manager')->getStorage('group_relationship_type');
    foreach (['group_membership', 'group_node:service_request'] as $plugin) {
      if (!$types->loadByProperties(['group_type' => 'jur', 'content_plugin' => $plugin])) {
        $types->createFromPlugin($type, $plugin)->save();
      }
    }
    GroupRole::create([
      'id' => 'jur-tenant_admin', 'label' => 'Tenant administrator',
      'group_type' => 'jur', 'scope' => 'individual',
    ])->save();
    $this->jurisdiction = Group::create(['type' => 'jur', 'label' => 'Jurisdiction A']);
    $this->jurisdiction->save();
    $this->report = Node::create([
      'type' => 'service_request', 'title' => 'Flagged report',
      'request_id' => 'TEST-1', 'status' => 1,
    ]);
    $this->report->save();
    $this->jurisdiction->addRelationship($this->report, 'group_node:service_request');
    $this->controller = ModerationController::create($this->container);
  }

  /**
   * The endpoint persists active flags and hides exactly at the threshold.
   */
  public function testSubmissionAndAutoHide(): void {
    $revision = $this->report->getRevisionId();
    for ($index = 1; $index <= 3; $index++) {
      $response = $this->controller->submitFlag($this->flagRequest('192.0.2.' . $index));
      $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
      $payload = json_decode((string) $response->getContent(), TRUE);
      $this->assertTrue($payload['success']);
      $row = $this->container->get('database')->select('markaspot_moderation_flags', 'f')
        ->fields('f')->condition('fid', $payload['flagId'])->execute()->fetchAssoc();
      $this->assertSame((int) $this->report->id(), (int) $row['nid']);
      $this->assertSame((int) $this->jurisdiction->id(), (int) $row['jurisdiction_id']);
      $this->assertSame('TEST-1', $row['service_request_id']);
      $this->assertSame('spam', $row['reason']);
      $this->assertSame('Repeated advertising', $row['details']);
      $this->assertSame(0, (int) $row['dismissed']);
      $this->assertSame(hash_hmac('sha256', '192.0.2.' . $index, 'mas_default_salt'), $row['ip_hash']);
      $this->assertSame($index < 3, $this->reloadReport()->isPublished());
    }
    $this->assertNotSame($revision, $this->reloadReport()->getRevisionId());
    $flags = $this->container->get('markaspot_moderation.service')->getFlagsForRequest((int) $this->report->id());
    $this->assertCount(3, $flags);
    $this->assertArrayNotHasKey('ip_hash', $flags[0]);
    $this->assertArrayNotHasKey('session_hash', $flags[0]);
  }

  /**
   * Duplicate sources and invalid submissions do not add flag rows.
   */
  public function testDuplicateAndInvalidSubmission(): void {
    $this->assertSame(201, $this->controller->submitFlag($this->flagRequest())->getStatusCode());
    $this->assertSame(409, $this->controller->submitFlag($this->flagRequest())->getStatusCode());
    $unknown = $this->flagRequest('192.0.2.2', ['service_request_id' => 'MISSING']);
    $this->assertSame(404, $this->controller->submitFlag($unknown)->getStatusCode());
    $invalid = $this->flagRequest('192.0.2.3', ['reason' => 'other', 'details' => '']);
    $this->assertSame(400, $this->controller->submitFlag($invalid)->getStatusCode());
    $flags = $this->container->get('markaspot_moderation.service')->getFlagsForRequest((int) $this->report->id());
    $this->assertCount(1, $flags);
    $this->assertTrue($this->reloadReport()->isPublished());
  }

  /**
   * Route permission gates separate public submission from staff review.
   */
  public function testRoutePermissions(): void {
    $this->container->get('router.builder')->rebuild();
    $access = $this->container->get('access_manager');
    $anonymous = new AnonymousUserSession();
    $this->assertFalse($access->checkNamedRoute('markaspot_moderation.submit_flag', [], $anonymous));
    $role = Role::load('anonymous');
    $role->grantPermission('submit flags')->save();
    $this->assertTrue($access->checkNamedRoute('markaspot_moderation.submit_flag', [], $anonymous));
    $this->assertFalse($access->checkNamedRoute('markaspot_moderation.flagged_requests', [], $anonymous));
    $staff = $this->staff('staff');
    $this->assertTrue($access->checkNamedRoute('markaspot_moderation.flagged_requests', [], $staff));
    $this->assertFalse($access->checkNamedRoute('markaspot_moderation.delete_request', ['nid' => $this->report->id()], $staff));
  }

  /**
   * Moderation is restricted to the actor's jurisdiction and records dismissal.
   */
  public function testJurisdictionAccessAndHide(): void {
    $this->controller->submitFlag($this->flagRequest());
    $staff = $this->staff('moderator');
    $this->container->get('current_user')->setAccount($staff);
    $nid = (int) $this->report->id();
    $request = new Request();
    $foreign = Group::create(['type' => 'jur', 'label' => 'Jurisdiction B']);
    $foreign->save();
    $foreign->addMember($staff, ['group_roles' => ['jur-tenant_admin']]);
    $this->assertSame(403, $this->controller->getFlagsForRequest($nid, $request)->getStatusCode());
    $this->assertSame(403, $this->controller->hideRequest($nid, $request)->getStatusCode());
    $this->assertTrue($this->reloadReport()->isPublished());

    $this->jurisdiction->addMember($staff, ['group_roles' => ['jur-tenant_admin']]);
    $this->assertSame(200, $this->controller->getFlagsForRequest($nid, $request)->getStatusCode());
    $this->assertSame(200, $this->controller->hideRequest($nid, $request)->getStatusCode());
    $this->assertFalse($this->reloadReport()->isPublished());
    $flags = $this->container->get('markaspot_moderation.service')->getFlagsForRequest($nid);
    $this->assertSame(1, $flags[0]['dismissed']);
    $this->assertSame((int) $staff->id(), $flags[0]['dismissed_by']);
    $this->assertGreaterThan(0, $flags[0]['dismissed_at']);
    $this->assertSame(0, $this->container->get('markaspot_moderation.service')
      ->getFlagCountForJurisdictions([(int) $this->jurisdiction->id()]));
  }

  /**
   * The list total applies the same filters before paging as the returned rows.
   */
  public function testFilteredPaginationTotal(): void {
    $staff = $this->staff('pagination-reviewer');
    $this->jurisdiction->addMember($staff, ['group_roles' => ['jur-tenant_admin']]);
    $this->container->get('current_user')->setAccount($staff);
    $database = $this->container->get('database');
    foreach ([['spam', 100, 2], ['spam', 200, 1], ['offensive', 300, 1]] as $index => [$reason, $created, $count]) {
      $node = Node::create([
        'type' => 'service_request', 'title' => 'Fixture ' . $index,
        'request_id' => 'PAGE-' . $index, 'status' => 1,
      ]);
      $node->save();
      for ($flag = 0; $flag < $count; $flag++) {
        $database->insert('markaspot_moderation_flags')->fields([
          'nid' => $node->id(), 'service_request_id' => 'PAGE-' . $index,
          'jurisdiction_id' => $this->jurisdiction->id(), 'reason' => $reason,
          'created' => $created, 'dismissed' => 0,
        ])->execute();
      }
    }
    foreach ([
      [[], 3, 1],
      [['reason' => 'spam'], 2, 1],
      [['reason' => 'spam', 'offset' => 1], 2, 1],
      [['reason' => 'spam', 'offset' => 2], 2, 0],
      [['reason' => 'personal'], 0, 0],
      [['start_date' => 150, 'end_date' => 250], 1, 1],
      [['min_count' => 2], 1, 1],
      [['reason' => 'spam', 'start_date' => 150, 'min_count' => 2], 0, 0],
    ] as [$filters, $total, $rows]) {
      $response = $this->controller->getFlaggedRequests(new Request($filters + [
        'jurisdiction_id' => $this->jurisdiction->id(), 'limit' => 1,
      ]));
      $this->assertSame(200, $response->getStatusCode());
      $payload = json_decode((string) $response->getContent(), TRUE);
      $this->assertSame($total, $payload['meta']['total']);
      $this->assertCount($rows, $payload['data']);
    }
    // The navigation badge deliberately remains unfiltered.
    $this->assertSame(3, $this->container->get('markaspot_moderation.service')
      ->getFlagCountForJurisdictions([(int) $this->jurisdiction->id()]));
    $this->assertSame(0, $this->container->get('markaspot_moderation.service')
      ->getFilteredFlaggedRequestCount([], ['reason' => 'spam']));
  }

  /**
   * Tenant queries exclude foreign jurisdictions and dismissed flags.
   */
  public function testForeignJurisdictionAndDismissedFlags(): void {
    $staff = $this->staff('scoped-reviewer');
    $this->jurisdiction->addMember($staff, ['group_roles' => ['jur-tenant_admin']]);
    $this->container->get('current_user')->setAccount($staff);
    $foreign = Group::create(['type' => 'jur', 'label' => 'Jurisdiction B']);
    $foreign->save();
    $own = $this->flaggedFixture('OWN', $this->jurisdiction, 1000, 2);
    $other = $this->flaggedFixture('FOREIGN', $foreign, 2000, 3);
    $dismissed = $this->flaggedFixture('DONE', $this->jurisdiction, 3000, 4);
    $service = $this->container->get('markaspot_moderation.service');
    $service->dismissFlags((int) $dismissed->id(), (int) $staff->id());
    $this->container->get('database')->insert('markaspot_moderation_flags')->fields([
      'nid' => $own->id(), 'service_request_id' => 'OWN',
      'jurisdiction_id' => $this->jurisdiction->id(), 'reason' => 'spam',
      'created' => 4000, 'dismissed' => 1,
    ])->execute();

    foreach ([[], ['jurisdiction_id' => $foreign->id()]] as $scope) {
      $response = $this->controller->getFlaggedRequests(new Request($scope + ['reason' => 'spam', 'min_count' => 2]));
      $this->assertSame(200, $response->getStatusCode());
      $payload = json_decode((string) $response->getContent(), TRUE);
      $this->assertSame(1, $payload['meta']['total']);
      $this->assertSame([(int) $own->id()], array_column($payload['data'], 'nid'));
      $this->assertSame(2, $payload['data'][0]['flag_count']);
      $this->assertSame(1000, $payload['data'][0]['last_flag_date']);
    }
    $payload = json_decode((string) $this->controller->getFlaggedRequests(new Request(['min_count' => 3]))->getContent(), TRUE);
    $this->assertSame(0, $payload['meta']['total']);
    $this->assertSame([], $payload['data']);
    $this->assertSame(1, $service->getFlagCountForJurisdictions([(int) $this->jurisdiction->id()]));
    $this->assertSame(403, $this->controller->getFlagsForRequest((int) $other->id(), new Request())->getStatusCode());
    $this->assertSame(200, $this->controller->getFlagsForRequest((int) $own->id(), new Request())->getStatusCode());
  }

  /**
   * Equal timestamps have a stable nid tie-break across repeated page reads.
   */
  public function testPaginationWithEqualTimestamps(): void {
    $staff = $this->staff('tie-reviewer');
    $this->jurisdiction->addMember($staff, ['group_roles' => ['jur-tenant_admin']]);
    $this->container->get('current_user')->setAccount($staff);
    $ids = [];
    for ($index = 0; $index < 3; $index++) {
      $ids[] = (int) $this->flaggedFixture('TIE-' . $index, $this->jurisdiction, 2000)->id();
    }
    rsort($ids);
    for ($repeat = 0; $repeat < 2; $repeat++) {
      $seen = [];
      for ($offset = 0; $offset < 4; $offset++) {
        $response = $this->controller->getFlaggedRequests(new Request([
          'limit' => 1, 'offset' => $offset, 'reason' => 'spam',
          'start_date' => 2000, 'end_date' => 2000, 'min_count' => 1,
        ]));
        $this->assertSame(200, $response->getStatusCode());
        $payload = json_decode((string) $response->getContent(), TRUE);
        $this->assertSame(3, $payload['meta']['total']);
        $this->assertSame($offset, $payload['meta']['offset']);
        $this->assertSame(array_slice($ids, $offset, 1), array_column($payload['data'], 'nid'));
        $seen = array_merge($seen, array_column($payload['data'], 'nid'));
      }
      $this->assertSame($ids, $seen);
    }
  }

  /**
   * Platform administrators can select a jurisdiction or query all of them.
   */
  public function testPlatformAdministratorScope(): void {
    $staff = $this->staff('platform-reviewer');
    Role::load('flag_reviewer')->grantPermission('administer all flags')->save();
    $this->container->get('current_user')->setAccount($staff);
    $foreign = Group::create(['type' => 'jur', 'label' => 'Jurisdiction B']);
    $foreign->save();
    $own = $this->flaggedFixture('PLATFORM-A', $this->jurisdiction, 1000);
    $other = $this->flaggedFixture('PLATFORM-B', $foreign, 2000);
    foreach ([
      [[], [(int) $other->id(), (int) $own->id()]],
      [['jurisdiction_id' => $foreign->id()], [(int) $other->id()]],
      [['jurisdiction_id' => $this->jurisdiction->id()], [(int) $own->id()]],
    ] as [$params, $ids]) {
      $response = $this->controller->getFlaggedRequests(new Request($params));
      $this->assertSame(200, $response->getStatusCode());
      $payload = json_decode((string) $response->getContent(), TRUE);
      $this->assertSame(count($ids), $payload['meta']['total']);
      $this->assertSame($ids, array_column($payload['data'], 'nid'));
    }
  }

  /**
   * Creates synthetic reports and deterministic flag rows in the test database.
   */
  private function flaggedFixture(string $requestId, Group $jurisdiction, int $created, int $count = 1): Node {
    $node = Node::create([
      'type' => 'service_request', 'title' => 'Fixture ' . $requestId,
      'request_id' => $requestId, 'status' => 1,
    ]);
    $node->save();
    $jurisdiction->addRelationship($node, 'group_node:service_request');
    for ($index = 0; $index < $count; $index++) {
      $this->container->get('database')->insert('markaspot_moderation_flags')->fields([
        'nid' => $node->id(), 'service_request_id' => $requestId,
        'jurisdiction_id' => $jurisdiction->id(), 'reason' => 'spam',
        'created' => $created, 'dismissed' => 0,
      ])->execute();
    }
    return $node;
  }

  /**
   * Creates a request with a distinct documentation-range source address.
   */
  private function flagRequest(string $ip = '192.0.2.1', array $values = []): Request {
    return Request::create('/api/moderation/flags', 'POST', [], [], [], [
      'REMOTE_ADDR' => $ip,
      'CONTENT_TYPE' => 'application/json',
    ], json_encode($values + [
      'service_request_id' => 'TEST-1',
      'reason' => 'spam',
      'details' => 'Repeated advertising',
    ], JSON_THROW_ON_ERROR));
  }

  /**
   * Creates a real account with the moderation permission.
   */
  private function staff(string $name): User {
    $role = Role::create(['id' => 'flag_reviewer', 'label' => 'Flag reviewer']);
    $role->grantPermission('administer flags')->save();
    $user = User::create(['name' => $name, 'status' => 1, 'roles' => ['flag_reviewer']]);
    $user->save();
    return $user;
  }

  /**
   * Reloads the persisted publication state.
   */
  private function reloadReport(): Node {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([$this->report->id()]);
    return $storage->load($this->report->id());
  }

}
