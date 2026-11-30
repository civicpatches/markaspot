<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupMembership;
use Drupal\group\Entity\GroupRole;
use Drupal\markaspot_agent\AgentAffiliation;
use Drupal\markaspot_agent\Enum\Affiliation;
use Drupal\markaspot_agent\Record\EventActor;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group as TestGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Exercises historical affiliation with the actual Group membership checks.
 */
#[TestGroup('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentAffiliationKernelTest extends AgentReportTestBase {

  /**
   * The office for the original category.
   */
  private Group $pavingOffice;

  /**
   * The office for the target category.
   */
  private Group $treeOffice;

  /**
   * The account whose affiliation is under test.
   */
  private User $staff;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installOfficeFields();
    $this->pavingOffice = $this->createOffice('First by name', $this->source);
    $this->treeOffice = $this->createOffice('Second by name', $this->target);
    $this->staff = User::create(['name' => 'fixture-staff', 'status' => TRUE]);
    $this->staff->save();
  }

  /**
   * A report office membership takes precedence over a direct city role.
   */
  public function testReportOfficeMembershipTakesPrecedence(): void {
    $this->grantCityRole($this->city, 'editorial');
    $this->pavingOffice->addMember($this->staff);
    $this->createReport(['field_organisation' => $this->pavingOffice->id()]);
    $actor = $this->capture([(int) $this->pavingOffice->id()]);
    $this->assertSame(Affiliation::Office, $actor->affiliation);
    $this->assertSame((int) $this->staff->id(), $actor->account);
    $this->assertSame((int) $this->pavingOffice->id(), $actor->office?->id);
    $this->assertSame('First by name', $actor->office?->name);
  }

  /**
   * Two memberships are resolved in report field order.
   */
  public function testFirstOfficeInFieldOrderWins(): void {
    $this->config('markaspot_group.settings')->set('single_organisation_assignment', FALSE)->save();
    $this->pavingOffice->addMember($this->staff);
    $this->treeOffice->addMember($this->staff);
    $this->createReport(['field_organisation' => [$this->treeOffice->id(), $this->pavingOffice->id()]]);
    $this->assertSame($this->treeOffice->id(), $this->report->get('field_organisation')->target_id);

    $this->withCookieAccount(function (): void {
      $this->report->set('field_category', $this->target->id())->save();
    }, $this->staff);
    $event = $this->assertDecision('accepted', (int) $this->staff->id());
    $this->assertSame('office', $event['affiliation']);
    $this->assertSame((int) $this->treeOffice->id(), (int) $event['affiliation_office_id']);
    $this->assertSame('Second by name', $event['affiliation_office_name']);
  }

  /**
   * Direct root editorial membership suffices without office membership.
   */
  public function testCityEditorialMembership(): void {
    $this->grantCityRole($this->city, 'editorial');
    $this->createReport();
    $this->assertTrue(_markaspot_group_user_can_manage_jurisdiction($this->staff, (int) $this->city->id()));
    $this->assertSame(Affiliation::Editorial, $this->capture([(int) $this->pavingOffice->id()])->affiliation);
  }

  /**
   * Direct root tenant administration suffices without office membership.
   */
  public function testCityTenantAdministrationMembership(): void {
    $this->grantCityRole($this->city, 'tenant_admin');
    $this->createReport();
    $this->assertTrue(_markaspot_group_user_can_manage_jurisdiction($this->staff, (int) $this->city->id()));
    $this->assertSame(Affiliation::CityAdministration, $this->capture([(int) $this->pavingOffice->id()])->affiliation);
  }

  /**
   * An office in another city's jurisdiction gives no affiliation here.
   */
  public function testForeignOfficeIsOther(): void {
    $otherCity = $this->createJurisdiction('Other city');
    $foreign = $this->createOffice('Foreign office', city: $otherCity);
    $foreign->addMember($this->staff);
    $this->createReport();
    $actor = $this->capture([(int) $this->pavingOffice->id()]);
    $this->assertSame(Affiliation::Other, $actor->affiliation);
    $this->assertNull($actor->office);
  }

  /**
   * A role in a child is insufficient to represent the root city.
   */
  public function testChildManagementIsOther(): void {
    $child = $this->createJurisdiction('Child area', $this->city);
    Role::create(['id' => 'tenant_admin', 'label' => 'Tenant administration'])->save();
    $this->grantCityRole($child, 'tenant_admin');
    $this->createReport();
    $staff = User::load($this->staff->id());
    $this->assertInstanceOf(User::class, $staff);
    $this->assertTrue($staff->hasRole('tenant_admin'), 'Group mirrored the child role to the Drupal role.');
    $this->staff = $staff;
    $this->assertSame(Affiliation::Other, $this->capture([])->affiliation);
  }

  /**
   * Global editorial and administration roles apply to a sole root only.
   */
  public function testGlobalRolesRequireExactlyOneRoot(): void {
    $this->createJurisdiction('Child area', $this->city);
    $this->createReport();
    foreach (['editorial_board' => Affiliation::Editorial, 'tenant_admin' => Affiliation::CityAdministration] as $role => $affiliation) {
      Role::create(['id' => $role, 'label' => $role])->save();
      $this->staff->addRole($role);
      $this->assertSame($affiliation, $this->capture([])->affiliation);
      $this->staff->removeRole($role);
    }
    $requests = $this->container->get('request_stack');
    $requests->push(Request::create('/'));
    try {
      $this->createJurisdiction('Other root');
    }
    finally {
      $requests->pop();
    }
    $this->staff->addRole('editorial_board');
    $this->staff->addRole('tenant_admin');
    $this->assertSame(Affiliation::Other, $this->capture([])->affiliation);
  }

  /**
   * Rerouting and subsequent removal preserve the pre-save membership fact.
   */
  public function testReroutingAndMembershipRemovalPreserveOriginalOffice(): void {
    $this->pavingOffice->addMember($this->staff);
    $this->createReport(['field_organisation' => $this->pavingOffice->id()]);
    $this->withCookieAccount(function (): void {
      $this->report->set('field_category', $this->target->id())->save();
    }, $this->staff);
    $before = (int) $this->pavingOffice->id();
    $after = (int) $this->treeOffice->id();
    $stored = $this->assertStoredCategory($this->target);
    $this->assertSame($after, (int) $stored->get('field_organisation')->target_id);
    $event = $this->assertDecision('accepted', (int) $this->staff->id());
    $this->assertSame("[$before]", $event['offices_before']);
    $this->assertSame("[$after]", $event['offices_after']);
    $this->assertSame('office', $event['affiliation']);
    $this->assertSame($before, (int) $event['affiliation_office_id']);
    $this->assertSame('First by name', $event['affiliation_office_name']);
    $proposal = $this->proposalRow();
    $this->assertSame($event['affiliation'], $proposal['affiliation']);
    $this->assertSame($event['affiliation_office_id'], $proposal['affiliation_office_id']);
    $this->assertSame($event['affiliation_office_name'], $proposal['affiliation_office_name']);

    $this->pavingOffice->removeMember($this->staff);
    $this->assertFalse(GroupMembership::loadSingle($this->pavingOffice, $this->staff));
    $this->assertSame([$event], $this->decisionEvents());
    $this->assertSame($proposal, $this->proposalRow());
  }

  /**
   * Captures affiliation with the report's original state and city.
   *
   * @param list<int> $offices
   *   Report offices in field order.
   */
  private function capture(array $offices): EventActor {
    return $this->container->get(AgentAffiliation::class)->capture($this->staff, $this->report, (int) $this->city->id(), $offices);
  }

  /**
   * Creates a root city or a child jurisdiction.
   */
  private function createJurisdiction(string $label, ?Group $parent = NULL): Group {
    $group = Group::create([
      'type' => 'jur', 'label' => $label, 'uid' => 1, 'status' => TRUE,
      'field_parent_jurisdiction' => $parent?->id(),
    ]);
    $group->save();
    return $group;
  }

  /**
   * Gives the account a direct Group role used by the product's area check.
   */
  private function grantCityRole(Group $jurisdiction, string $role): void {
    $id = 'jur-' . $role;
    GroupRole::create(['id' => $id, 'label' => $role, 'group_type' => 'jur', 'scope' => 'individual'])->save();
    $jurisdiction->addMember($this->staff, ['group_roles' => [$id]]);
  }

}
