<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;

/**
 * Applies the report and target checks available before full proposal capture.
 */
final class ProposalValidity implements ProposalValidityInterface {

  /**
   * Constructs the proposal validity checker.
   */
  public function __construct(private readonly EntityTypeManagerInterface $entityTypeManager) {}

  /**
   * {@inheritdoc}
   */
  public function isValid(NodeInterface $report, int $target): bool {
    if (!$report->isPublished() || (int) $report->get('field_category')->target_id === $target) {
      return FALSE;
    }
    $category = $this->entityTypeManager->getStorage('taxonomy_term')->load($target);
    return $category instanceof TermInterface && $category->bundle() === 'service_category' && $category->isPublished();
  }

}
