<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Session\AccountInterface;
use Drupal\markaspot_agent\Enum\Affiliation;
use Drupal\markaspot_group\Service\JurisdictionScopeValidator;
use Drupal\node\NodeInterface;

/**
 * Applies city affiliation and the product's report access to dashboard reads.
 */
final class AgentDashboardAccess {

  public const VIEW_WORK = 'view agent work';
  public const CONFIGURE = 'configure agent';

  /**
   * Constructs the access checker.
   */
  public function __construct(
    private readonly AgentAffiliation $affiliation,
    private readonly JurisdictionScopeValidator $scope,
    private readonly AgentReportVisibility $visibility,
  ) {}

  /**
   * Checks access to the city's activity page.
   */
  public function canViewWork(AccountInterface $account, int $city): bool {
    return $account->hasPermission(self::VIEW_WORK)
      && $this->affiliation->cityRole($account, $city) !== Affiliation::Other;
  }

  /**
   * Checks access to the city's agent settings.
   */
  public function canConfigure(AccountInterface $account, int $city): bool {
    return $account->hasPermission(self::CONFIGURE)
      && $this->affiliation->cityRole($account, $city) === Affiliation::CityAdministration;
  }

  /**
   * Requires city scope as well as the product's report and field edit access.
   */
  public function canReadCard(AccountInterface $account, NodeInterface $report, int $city): bool {
    // Global editorial node grants can permit updates across city boundaries.
    return self::canEditCategory($report, $account) && $this->hasAddressScope($city, $account);
  }

  /**
   * Checks access to view and decide an open duplicate proposal card.
   */
  public function canReadDuplicateCard(AccountInterface $account, NodeInterface $report, NodeInterface $target, int $city): bool {
    return !$this->isRestrictedContractor($account)
      && $this->canReadCard($account, $report, $city)
      && $target->access('view', $account);
  }

  /**
   * Checks whether the account may confirm a duplicate and close the newer one.
   */
  public function canConfirmDuplicate(AccountInterface $account, NodeInterface $closeNode, NodeInterface $keepNode, int $city): bool {
    return !$this->isRestrictedContractor($account)
      && $this->canReadCard($account, $closeNode, $city)
      && $closeNode->access('view', $account)
      && $closeNode->hasField('field_status')
      && $closeNode->get('field_status')->access('edit', $account)
      && $closeNode->hasField('field_status_notes')
      && $closeNode->get('field_status_notes')->access('edit', $account)
      && $keepNode->access('view', $account);
  }

  /**
   * Checks whether the account is limited to contractor status/media edits.
   */
  public function isRestrictedContractor(AccountInterface $account): bool {
    return function_exists('_markaspot_group_account_has_restricted_contractor_access')
      && _markaspot_group_account_has_restricted_contractor_access($account);
  }

  /**
   * Applies the product's report and category field update access.
   */
  public static function canEditCategory(NodeInterface $report, AccountInterface $account): bool {
    return $report->access('update', $account)
      && $report->hasField('field_category')
      && $report->get('field_category')->access('edit', $account);
  }

  /**
   * Checks the person's report scope independently of agent enablement.
   */
  public function hasAddressScope(int $city, AccountInterface $account): bool {
    if (!$account->isAuthenticated()) {
      return FALSE;
    }
    if ($this->affiliation->cityRole($account, $city) !== Affiliation::Other) {
      return TRUE;
    }
    $jurisdictions = $this->scope->getAllowedJurisdictionIds($account);
    $officeScope = _markaspot_group_private_field_scope_jurisdiction_ids($account);
    foreach (array_unique(array_merge($jurisdictions, $officeScope)) as $jurisdiction) {
      if ($this->visibility->rootOfArea($jurisdiction) === $city) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Checks view access and a city relationship for this report.
   */
  public function canReadLine(AccountInterface $account, NodeInterface $report, int $city, bool $canEditCategory): bool {
    return $account->isAuthenticated() && $report->access('view', $account)
      && ($canEditCategory || $this->affiliation->cityRole($account, $city) !== Affiliation::Other
        || $this->hasStaffView($account, $report));
  }

  /**
   * Requires direct area membership for the GeoReport staff alternative.
   */
  private function hasStaffView(AccountInterface $account, NodeInterface $report): bool {
    if (!$report->hasField('field_jurisdiction')
      || !$account->hasPermission('access open311 advanced properties')
      || array_intersect(['api_editor', 'api_user'], $account->getRoles())) {
      return FALSE;
    }
    // The report context has already verified the jurisdiction field. Its
    // first reference is the primary area used by GeoReport for staff views.
    $area = (int) $report->get('field_jurisdiction')->target_id;
    return in_array($area, $this->scope->getAllowedJurisdictionIds($account), TRUE);
  }

}
