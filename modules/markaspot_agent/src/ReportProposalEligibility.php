<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Session\AccountInterface;

/**
 * Resolves the open proposals a person can decide in an addressed city.
 *
 * @phpstan-type OpenProposal array{report: \Drupal\node\NodeInterface, target: int, source_name: ?string, target_name: ?string, reason: ?string, proposed_at: int}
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
   * @return array<int, OpenProposal>
   *   The eligible reports and their proposed category IDs.
   */
  public function eligibleProposals(int $root, string $capability, AccountInterface $account, ?array $ids = NULL): array {
    if (!$this->canAddressRoot($root, $account)) {
      return [];
    }
    return $this->freshProposals($root, $capability, $ids, $account);
  }

  /**
   * Finds valid open work visible under the city activity right.
   *
   * @return array<int, OpenProposal>
   *   The open work and its retained proposal data, keyed by report ID.
   */
  public function forActivity(int $root, string $capability, AccountInterface $account): array {
    if (!$this->access->canViewWork($account, $root) || !$this->settings->isEnabledRoot($root)) {
      return [];
    }
    return array_filter(
      $this->freshProposals($root, $capability, NULL, NULL),
      static fn (array $proposal): bool => $proposal['report']->access('view', $account),
    );
  }

  /**
   * Revalidates the open rows and optionally applies report edit rights.
   *
   * @param int $root
   *   The addressed root jurisdiction ID.
   * @param string $capability
   *   The capability being read.
   * @param list<int>|null $ids
   *   The requested report IDs, or NULL for all reports in the root.
   * @param \Drupal\Core\Session\AccountInterface|null $editor
   *   The account whose product edit rights the list requires, if any.
   *
   * @return array<int, OpenProposal>
   *   The eligible reports and their proposed category snapshots.
   */
  private function freshProposals(int $root, string $capability, ?array $ids, ?AccountInterface $editor): array {
    $inputs = $this->proposals->openInputs($root, $capability, $ids);
    $eligible = [];
    foreach ($this->visibility->assessProposals(array_keys($inputs), $root) as $id => $decision) {
      $report = $decision['report'];
      $input = $inputs[$id];
      if ($report !== NULL && $decision['reason'] === NULL
        && ($editor === NULL || $this->access->canReadCard($editor, $report, $root))
        && $this->validity->invalidCause($report, $root, $input, $decision['reason']) === NULL) {
        $eligible[$id] = [
          'report' => $report,
          'target' => $input['proposed_category'],
          'source_name' => $input['source_name'],
          'target_name' => $input['target_name'],
          'reason' => $input['reason'],
          'proposed_at' => $input['proposed_at'],
        ];
      }
    }
    return $eligible;
  }

}
