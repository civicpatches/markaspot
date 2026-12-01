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
    private readonly ReportProposalEligibility $eligibility,
    private readonly JurisdictionScopeValidator $scope,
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
    return $account->isAuthenticated() && ReportProposalEligibility::canDecide($report, $account)
      && ($this->affiliation->cityRole($account, $city) !== Affiliation::Other
        || $this->eligibility->hasAddressScope($city, $account));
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
