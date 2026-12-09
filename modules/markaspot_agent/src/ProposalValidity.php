<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\node\NodeInterface;
use Drupal\node\NodeStorageInterface;

/**
 * Rechecks the report's basis and target before an open proposal is shown.
 *
 * @phpstan-import-type Basis from \Drupal\markaspot_agent\ProposalStore
 */
final class ProposalValidity implements ProposalValidityInterface {

  /**
   * Constructs the proposal validity checker.
   */
  public function __construct(
    private readonly AgentCategoryCatalog $catalog,
    private readonly AgentReportVisibility $visibility,
    private readonly EntityTypeManagerInterface $entities,
    private readonly ProposalCategoryRecovery $recovery,
    private readonly AgentDuplicateCandidates $candidates,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function invalidCause(NodeInterface $report, int $city, array $proposal, ?Cause $visibility, bool $undo = FALSE): ?Cause {
    if ($proposal['capability'] === ProposalStore::DUPLICATE_CAPABILITY) {
      if ($visibility !== NULL && $visibility !== Cause::ReportClosed) {
        return $visibility;
      }
      if (!$this->visibility->canViewBody($report)) {
        return Cause::NoLongerVisible;
      }
      if ($visibility === Cause::ReportClosed) {
        return $visibility;
      }
      if ($proposal['text_fingerprint'] !== hash('sha256', AgentReportVisibility::bodyText($report))) {
        return Cause::TextChanged;
      }
      $targetNid = $proposal['target_nid'];
      if ($targetNid === NULL || $this->candidates->eligibleTarget($report, $city, $targetNid, $undo ? $proposal['id'] : NULL) === NULL) {
        return Cause::TargetUnavailable;
      }
      return NULL;
    }

    /** @var \Drupal\node\NodeStorageInterface $storage */
    $storage = $this->entities->getStorage('node');
    // Rejection has already validated the open proposal's history. Undo
    // separately requires the persisted report save state to be unchanged.
    if ($proposal['source_category'] !== AgentCategoryCatalog::current($report)
      || (!$undo && $this->hasCategoryDeparture($storage, $report, $proposal))) {
      return Cause::LateCategoryChange;
    }
    if ($visibility !== NULL && $visibility !== Cause::ReportClosed) {
      return $visibility;
    }
    if (!$this->visibility->canViewBody($report)) {
      return Cause::NoLongerVisible;
    }
    if ($visibility === Cause::ReportClosed) {
      return $visibility;
    }
    if ($proposal['text_fingerprint'] !== hash('sha256', AgentReportVisibility::bodyText($report))) {
      return Cause::TextChanged;
    }

    $target = $proposal['proposed_category'];
    if ($target === NULL) {
      return Cause::TargetUnavailable;
    }
    $entry = $this->catalog->entries($report, $city, $target)[$target] ?? NULL;
    if ($entry === NULL || !$this->catalog->isSelectable($report, $target, $entry, $undo ? $proposal['id'] : NULL)) {
      return Cause::TargetUnavailable;
    }
    return $entry['office'] !== NULL ? NULL : Cause::TargetWithoutOffice;
  }

  /**
   * Checks retained defaults after a missed category decision.
   *
   * @param \Drupal\node\NodeStorageInterface $storage
   *   The storage holding the retained revisions.
   * @param \Drupal\node\NodeInterface $report
   *   The current default report.
   * @param Basis $proposal
   *   The proposal's recorded source and target.
   */
  private function hasCategoryDeparture(NodeStorageInterface $storage, NodeInterface $report, array $proposal): bool {
    if ($proposal['source_revision'] === NULL) {
      return FALSE;
    }
    [, $after] = $this->recovery->retainedCategoryChange($storage, $report, $proposal);
    return $after !== NULL;
  }

}
