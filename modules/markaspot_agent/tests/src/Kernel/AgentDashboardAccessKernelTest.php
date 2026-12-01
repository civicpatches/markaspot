<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\markaspot_agent\AgentDashboardAccess;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies city-wide authorizations and product access with shipped roles.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentDashboardAccessKernelTest extends AgentDashboardTestBase {

  /**
   * Requires both permission and the appropriate city-wide role.
   */
  public function testCityWideRightsCountRootsAndExcludeMirroredRoles(): void {
    $this->otherCity->delete();
    $child = $this->dashboardArea('Subarea', $this->city);
    $city = (int) $this->city->id();
    $access = $this->container->get(AgentDashboardAccess::class);
    $declared = $this->container->get('user.permissions')->getPermissions();
    $agentPermissions = array_filter($declared, static fn(array $permission): bool => $permission['provider'] === 'markaspot_agent');
    $this->assertSame([AgentDashboardAccess::VIEW_WORK, AgentDashboardAccess::CONFIGURE], array_keys($agentPermissions));
    foreach (Role::loadMultiple() as $role) {
      $this->assertEmpty(array_intersect($role->getPermissions(), array_keys($agentPermissions)));
    }
    $global = $this->dashboardAccount('Global tenant administration', 'tenant_admin');
    $combined = $this->dashboardAccount('Root editor with global administration', 'tenant_admin', 'editorial_board');
    $this->joinArea($this->city, $combined, ['jur-editorial']);
    $editor = $this->dashboardAccount('Global editor', 'editorial_board');
    $subarea = $this->dashboardAccount('Subarea administration');
    $this->joinArea($child, $subarea, ['jur-tenant_admin']);
    $subarea = User::load($subarea->id());
    $this->assertTrue($subarea->hasRole('tenant_admin'));
    $this->assertFalse($access->canViewWork($global, $city));
    $this->assertFalse($access->canConfigure($global, $city));
    foreach (['tenant_admin', 'editorial_board', 'moderator'] as $roleId) {
      Role::load($roleId)->grantPermission(AgentDashboardAccess::VIEW_WORK)
        ->grantPermission(AgentDashboardAccess::CONFIGURE)->save();
    }
    $this->assertTrue($access->canViewWork($global, $city));
    $this->assertTrue($access->canConfigure($global, $city));
    $this->assertTrue($access->canConfigure($combined, $city));
    $this->assertTrue($access->canViewWork($editor, $city));
    $this->assertFalse($access->canConfigure($editor, $city));
    $this->assertFalse($access->canViewWork($this->moderatorA, $city));
    $this->assertFalse($access->canViewWork($subarea, $city));
    $this->assertFalse($access->canConfigure($subarea, $city));
    $this->joinArea($this->city, $subarea, ['jur-tenant_admin']);
    $this->assertTrue($access->canViewWork($subarea, $city));
    $this->assertTrue($access->canConfigure($subarea, $city));

    $other = (int) $this->dashboardArea('Other root')->id();
    $this->assertNotSame($city, $other);
    $this->assertFalse($access->canViewWork($global, $city));
    $this->assertFalse($access->canConfigure($global, $city));
    $this->assertFalse($access->canConfigure($combined, $city));
    $this->assertFalse($access->canViewWork($editor, $city));
    $this->assertFalse($access->canViewWork($subarea, $other));
    $this->assertTrue($access->canConfigure($subarea, $city));
    $this->joinArea($this->city, $editor, ['jur-editorial']);
    $this->assertTrue($access->canViewWork($editor, $city));
    $this->assertFalse($access->canConfigure($editor, $city));
  }

  /**
   * Applies node and category field update access to the card and list.
   */
  public function testCardAndListUseShippedOfficeAndContractorAccess(): void {
    $report = $this->seedDashboardProposal();
    $this->assertTrue(AgentDashboardAccess::canEditCategory($report, $this->moderatorA));
    $this->assertFalse(AgentDashboardAccess::canEditCategory($report, $this->moderatorB));
    $this->assertTrue($report->access('update', $this->contractor));
    $this->assertFalse($report->get('field_category')->access('edit', $this->contractor));
    $this->assertSame([
      'card' => [
        'proposalId' => $this->proposal,
        'source' => ['id' => (int) $this->source->id(), 'name' => $this->source->getName()],
        'target' => ['id' => (int) $this->target->id(), 'name' => $this->target->getName()],
        'reason' => self::REASON,
        'consequence' => ['offices' => [['id' => (int) $this->officeA->id(), 'name' => 'Office A']], 'stays' => TRUE],
      ],
      'line' => NULL,
    ], $this->dashboard($report, $this->moderatorA));
    $this->assertDelivered(TRUE);
    $this->assertDelivered(FALSE, $this->moderatorB);
    $this->assertSame(self::EMPTY_DOCUMENT, $this->dashboard($report, $this->moderatorB));
    $this->assertSame(['error' => 'not_found'], $this->dashboard($report, $this->contractor, 404));

    $this->withFixtureRequest(function (): void {
      $this->officeA->set('field_service_categories', NULL)->save();
      $this->officeB->set('field_service_categories', $this->target->id())->save();
    });
    $card = $this->dashboard($report, $this->moderatorA)['card'];
    $this->assertSame([
      'offices' => [['id' => (int) $this->officeB->id(), 'name' => 'Office B']],
      'stays' => FALSE,
    ], $card['consequence']);
    $this->withFixtureRequest($this->officeB->set('field_service_categories', NULL)->save(...));
    $this->assertSame(self::EMPTY_DOCUMENT, $this->dashboard($report, $this->moderatorA));
    $this->assertDelivered(FALSE);
  }

  /**
   * Uses the office's effective city scope without a derived membership.
   */
  public function testOwnOfficeModeratorWithoutDerivedMembership(): void {
    $report = $this->seedDashboardProposal();
    $relationships = $this->container->get('entity_type.manager')->getStorage('group_relationship');
    $derived = $relationships->loadByProperties([
      'gid' => $this->city->id(),
      'entity_id' => $this->moderatorA->id(),
      'plugin_id' => 'group_membership',
    ]);
    $this->assertNotEmpty($derived);
    $this->withFixtureRequest(fn () => $relationships->delete($derived));
    $relationships->resetCache();
    $this->container->get('cache.group_memberships_chained')->deleteAll();
    $scope = $this->container->get('markaspot_group.jurisdiction_scope_validator');
    $this->assertSame([], $scope->getAllowedJurisdictionIds($this->moderatorA));

    $this->assertSame($this->proposal, $this->dashboard($report, $this->moderatorA)['card']['proposalId']);
    $this->assertDelivered(TRUE);
    $this->assertDecisionState('reject', 'rejected');
  }

  /**
   * Conceals decisions from foreign editors and other-office moderators.
   */
  public function testDecisionsUseTheSameCityScopeAsTheCard(): void {
    $report = $this->seedDashboardProposal();
    $editor = $this->dashboardAccount('Foreign editor', 'editorial_board');
    $this->joinArea($this->otherCity, $editor, ['jur-editorial']);
    $this->assertTrue($editor->hasPermission('bypass node access'));
    $this->assertTrue(AgentDashboardAccess::canEditCategory($report, $editor));
    $this->assertPage($this->get(self::COLLECTION, $this->narrowing(), $editor), [], 0);
    [$signs] = $this->get('/api/markaspot-agent/' . $this->city->id() . '/list-signs', [
      '_format' => 'json',
      'uuids' => $report->uuid(),
    ], $editor);
    $this->assertSame(404, $signs->getStatusCode());
    foreach (['reject', 'undo'] as $decision) {
      if ($decision === 'undo') {
        $this->assertDecisionState('reject', 'rejected');
      }
      $proposal = $this->proposalRow();
      $events = $this->events();
      foreach ([$editor, $this->moderatorB] as $reader) {
        [$missing, $missingDocument] = $this->postDecision($decision, $reader, proposal: $this->proposal + 100);
        [$denied, $deniedDocument] = $this->postDecision($decision, $reader);
        $this->assertSame(404, $missing->getStatusCode());
        $this->assertSame(404, $denied->getStatusCode());
        $this->assertSame(['error' => 'not_found'], $deniedDocument);
        $this->assertSame($missingDocument, $deniedDocument);
        $this->assertSame($proposal, $this->proposalRow());
        $this->assertSame($events, $this->events());
      }
    }
  }

}
