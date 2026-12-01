<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\markaspot_agent\AgentDashboardAccess;
use Drupal\markaspot_agent\ReportProposalEligibility;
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
    $this->assertTrue(ReportProposalEligibility::canDecide($report, $this->moderatorA));
    $this->assertFalse(ReportProposalEligibility::canDecide($report, $this->moderatorB));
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
    [$response] = $this->postDecision('reject', $this->moderatorB);
    $this->assertSame(403, $response->getStatusCode());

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

}
