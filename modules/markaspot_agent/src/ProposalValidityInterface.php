<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\markaspot_agent\Enum\Cause;
use Drupal\node\NodeInterface;

/**
 * Checks the fresh basis of a proposal before delivery or reopening.
 *
 * @phpstan-import-type Basis from \Drupal\markaspot_agent\ProposalStore
 */
interface ProposalValidityInterface {

  /**
   * Returns the first invalidating cause, or NULL for a valid proposal.
   *
   * @param \Drupal\node\NodeInterface $report
   *   The same fresh report used for the anonymous visibility assessment.
   * @param int $city
   *   The proposal's original city.
   * @param Basis $proposal
   *   The proposal's recorded source and target.
   * @param \Drupal\markaspot_agent\Enum\Cause|null $visibility
   *   The visibility or status failure already found for the report.
   * @param bool $undo
   *   Whether to ignore the target block from this rejection alone.
   */
  public function invalidCause(NodeInterface $report, int $city, array $proposal, ?Cause $visibility, bool $undo = FALSE): ?Cause;

}
