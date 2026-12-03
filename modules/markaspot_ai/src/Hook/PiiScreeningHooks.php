<?php

declare(strict_types=1);

namespace Drupal\markaspot_ai\Hook;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Attribute\ReorderHook;
use Drupal\Core\Hook\Order\Order;
use Drupal\markaspot_ai\Service\PendingNameScreening;
use Drupal\node\NodeInterface;

/**
 * Records final creation intent for reports awaiting name screening.
 */
final class PiiScreeningHooks {

  /**
   * Constructs the hook handler.
   */
  public function __construct(
    private readonly PendingNameScreening $screening,
  ) {}

  /**
   * Holds new reports after the other creation and moderation decisions.
   */
  #[Hook('entity_presave')]
  #[ReorderHook('entity_presave', self::class, 'entityPresave', Order::Last)]
  public function entityPresave(EntityInterface $entity): void {
    if ($entity instanceof NodeInterface && $entity->isNew()) {
      $this->screening->holdOnCreate($entity);
    }
  }

}
