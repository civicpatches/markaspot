<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Session\AccountInterface;

/**
 * Resolves the open proposals a person can decide in an addressed city.
 */
final class ReportProposalEligibility {

  /**
   * Constructs the shared report eligibility checker.
   */
  public function __construct(
    private readonly AgentReportVisibility $visibility,
    private readonly ProposalStore $proposals,
    private readonly ProposalValidityInterface $validity,
    private readonly AgentDashboardAccess $access,
    private readonly AgentSettings $settings,
  ) {}

  /**
   * Checks enablement and the person's scope for reading open proposals.
   */
  public function canAddressRoot(int $root, AccountInterface $account): bool {
    return $this->settings->isEnabledRoot($root) && $this->access->hasAddressScope($root, $account);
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
   * @param list<int>|null $ids
   *   The requested report IDs, or NULL for all reports in the root.
   *
   * @return array<int, array{report: \Drupal\node\NodeInterface, target: int}>
   *   The eligible reports and their proposed category IDs.
   */
  public function eligibleProposals(int $root, string $capability, AccountInterface $account, ?array $ids = NULL): array {
    if (!$this->canAddressRoot($root, $account)) {
      return [];
    }
    $inputs = $this->proposals->openInputs($root, $capability, $ids);
    $eligible = [];
    foreach ($this->visibility->assessProposals(array_keys($inputs), $root) as $id => $decision) {
      $report = $decision['report'];
      $input = $inputs[$id];
      if ($report !== NULL && $decision['reason'] === NULL
        && $this->access->canReadCard($account, $report, $root)
        && $this->validity->invalidCause($report, $root, $input, $decision['reason']) === NULL) {
        $eligible[$id] = ['report' => $report, 'target' => $input['proposed_category']];
      }
    }
    return $eligible;
  }

}
