<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\markaspot_group\Service\JurisdictionHierarchyResolverInterface;
use Drupal\markaspot_group\Service\JurisdictionScopeValidator;
use Drupal\markaspot_group\Service\OrganisationManagementAccess;
use Drupal\node\NodeInterface;

/**
 * Resolves the open proposals a person can decide in an addressed city.
 */
final class ReportProposalEligibility {

  /**
   * Constructs the shared report eligibility checker.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly JurisdictionHierarchyResolverInterface $hierarchy,
    private readonly ProposalStore $proposals,
    private readonly ProposalValidityInterface $validity,
    private readonly JurisdictionScopeValidator $scope,
    private readonly OrganisationManagementAccess $management,
  ) {}

  /**
   * Checks whether the addressed city belongs to the person's product scope.
   */
  public function canAddressRoot(int $root, AccountInterface $account): bool {
    if (!$this->isRoot($root)) {
      return FALSE;
    }
    if ($this->management->hasBypass($account) || $this->management->canManageJurisdiction($account, $root)) {
      return TRUE;
    }
    foreach ($this->scope->getAllowedJurisdictionIds($account) as $jurisdiction) {
      if ($this->hierarchy->getRootJurisdictionId($jurisdiction) === $root) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Finds currently decidable open proposals.
   *
   * @param int $root
   *   The addressed root jurisdiction ID.
   * @param string $capability
   *   The capability being read.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The acting account.
   * @param array<int|string, \Drupal\Core\Entity\EntityInterface>|null $reports
   *   The requested reports keyed by ID, or NULL for all reports in the root.
   *
   * @return array<int, int>
   *   Proposed category IDs keyed by eligible report ID.
   */
  public function targets(int $root, string $capability, AccountInterface $account, ?array $reports = NULL): array {
    if (!$this->isRoot($root)) {
      return [];
    }
    $targets = $this->proposals->openTargets($root, $capability, $reports === NULL ? NULL : array_keys($reports));
    if ($targets === []) {
      return [];
    }
    $reports ??= $this->entityTypeManager->getStorage('node')->loadMultiple(array_keys($targets));
    $eligible = [];
    foreach ($targets as $id => $target) {
      $report = $reports[$id] ?? NULL;
      if ($report instanceof NodeInterface
        && $report->bundle() === 'service_request'
        && $this->hasRoot($report, $root)
        && $report->access('update', $account)
        && $report->hasField('field_category')
        && $report->get('field_category')->access('edit', $account)
        && $this->validity->isValid($report, $target)) {
        $eligible[$id] = $target;
      }
    }
    return $eligible;
  }

  /**
   * Checks that the addressed city exists and is a root.
   */
  private function isRoot(int $root): bool {
    return $root > 0 && $this->hierarchy->getRootJurisdictionId($root) === $root;
  }

  /**
   * Requires all of the report's current jurisdictions to resolve to the root.
   */
  private function hasRoot(NodeInterface $report, int $root): bool {
    if (!$report->hasField('field_jurisdiction') || $report->get('field_jurisdiction')->isEmpty()) {
      return FALSE;
    }
    foreach ($report->get('field_jurisdiction')->getValue() as $reference) {
      if ($this->hierarchy->getRootJurisdictionId((int) $reference['target_id']) !== $root) {
        return FALSE;
      }
    }
    return TRUE;
  }

}
