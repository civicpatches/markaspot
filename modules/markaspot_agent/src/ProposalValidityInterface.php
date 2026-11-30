<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\node\NodeInterface;

/**
 * Checks whether an open proposal can still be shown for a report.
 */
interface ProposalValidityInterface {

  /**
   * Returns whether the proposed category is still valid for the report.
   */
  public function isValid(NodeInterface $report, int $target, int $city): bool;

}
