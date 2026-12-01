<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Session\AccountInterface;
use Drupal\markaspot_agent\Enum\ActorKind;
use Drupal\markaspot_agent\Enum\Affiliation;
use Drupal\markaspot_agent\Record\EventActor;
use Drupal\markaspot_agent\Record\ValueSnapshot;
use Drupal\markaspot_group\Service\EditorialOrgMembership;
use Drupal\markaspot_group\Service\JurisdictionHierarchyResolverInterface;
use Drupal\markaspot_group\Service\OrganisationManagementAccess;
use Drupal\markaspot_group\Service\TenantAdminHelper;
use Drupal\node\NodeInterface;

/**
 * Snapshots a person's affiliation with the report before the save.
 */
final class AgentAffiliation {

  /**
   * Constructs the affiliation resolver.
   */
  public function __construct(
    private readonly JurisdictionHierarchyResolverInterface $hierarchy,
    private readonly OrganisationManagementAccess $management,
  ) {}

  /**
   * Identifies the first matching office or the person's city-wide role.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The authenticated deciding person.
   * @param \Drupal\node\NodeInterface $report
   *   The report as stored before the decision.
   * @param int $city
   *   The proposal's root jurisdiction C.
   * @param list<int> $offices
   *   The stored report offices in field order.
   */
  public function capture(AccountInterface $account, NodeInterface $report, int $city, array $offices): EventActor {
    $uid = (int) $account->id();
    if ($offices !== []) {
      $memberships = _markaspot_group_user_organisation_groups_in_request_jurisdiction($report, $account);
      foreach ($offices as $office) {
        if (isset($memberships[$office])) {
          return new EventActor(ActorKind::Person, $uid, Affiliation::Office, new ValueSnapshot($office, (string) $memberships[$office]->label()));
        }
      }
    }
    return new EventActor(ActorKind::Person, $uid, $this->cityRole($account, $city));
  }

  /**
   * Returns the report's office IDs in field order.
   *
   * @return list<int>
   *   The office IDs.
   */
  public static function offices(NodeInterface $report): array {
    return $report->hasField('field_organisation')
      ? array_values(array_map('intval', array_column($report->get('field_organisation')->getValue(), 'target_id')))
      : [];
  }

  /**
   * Classifies a direct city role, then the single-city global fallback.
   */
  public function cityRole(AccountInterface $account, int $city): Affiliation {
    if ($account->isAnonymous() || $city <= 0 || $this->hierarchy->getRootJurisdictionId($city) !== $city) {
      return Affiliation::Other;
    }
    $administration = TenantAdminHelper::getUserJurisdictionIds($account);
    $managesRoot = _markaspot_group_user_can_manage_jurisdiction($account, $city);
    if ($managesRoot && ($this->management->hasBypass($account) || in_array($city, $administration, TRUE))) {
      return Affiliation::CityAdministration;
    }
    if ($this->hierarchy->getAllRootJurisdictionIds() === [$city]) {
      $roles = $account->getRoles();
      // Group mirrors child administration into the global role. A direct
      // root role was already handled above, so any other administration
      // membership makes the global role insufficient.
      if (in_array('tenant_admin', $roles, TRUE) && $administration === []) {
        return Affiliation::CityAdministration;
      }
      if (in_array(EditorialOrgMembership::EDITORIAL_ROLE, $roles, TRUE)) {
        return Affiliation::Editorial;
      }
    }
    return $managesRoot ? Affiliation::Editorial : Affiliation::Other;
  }

}
