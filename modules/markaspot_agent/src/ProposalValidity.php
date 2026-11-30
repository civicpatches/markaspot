<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\node\NodeInterface;

/**
 * Rechecks the target of an open proposal against the current city catalog.
 */
final class ProposalValidity implements ProposalValidityInterface {

  /**
   * Constructs the proposal validity checker.
   */
  public function __construct(private readonly AgentCategoryCatalog $catalog) {}

  /**
   * {@inheritdoc}
   */
  public function isValid(NodeInterface $report, int $target, int $city): bool {
    if (!$report->isPublished()) {
      return FALSE;
    }
    $entry = $this->catalog->entries($report, $city, $target)[$target] ?? NULL;
    return $entry !== NULL && $this->catalog->isProposable($report, $target, $entry);
  }

}
