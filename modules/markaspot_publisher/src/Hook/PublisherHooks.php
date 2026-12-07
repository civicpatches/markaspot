<?php

declare(strict_types=1);

namespace Drupal\markaspot_publisher\Hook;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\markaspot_publisher\Exception\PublicationVetoedException;
use Drupal\node\NodeInterface;

/**
 * Aborts automatic publication saves when another presave hook unpublishes.
 */
final class PublisherHooks {

  /**
   * Prevents saving an unpublished revision carrying publication prose.
   */
  #[Hook('entity_presave', order: Order::Last)]
  public function entityPresave(EntityInterface $entity): void {
    if ($entity instanceof NodeInterface && !empty($entity->markaspotPublisherSave) && !$entity->isPublished()) {
      throw new PublicationVetoedException('Automatic publication was prevented during presave.');
    }
  }

}
