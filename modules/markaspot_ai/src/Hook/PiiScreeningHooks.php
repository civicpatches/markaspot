<?php

declare(strict_types=1);

namespace Drupal\markaspot_ai\Hook;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Attribute\ReorderHook;
use Drupal\Core\Hook\Order\Order;
use Drupal\markaspot_ai\Privacy\PiiScreeningHold;
use Drupal\markaspot_ai\Service\PendingNameScreening;
use Drupal\node\NodeInterface;

/**
 * Enforces name-screening holds during report saves.
 */
final class PiiScreeningHooks {

  /**
   * Constructs the hook handler.
   */
  public function __construct(
    private readonly PendingNameScreening $screening,
  ) {}

  /**
   * Holds new reports and keeps new translations of held reports unpublished.
   */
  #[Hook('entity_presave')]
  #[ReorderHook('entity_presave', self::class, 'entityPresave', Order::Last)]
  public function entityPresave(EntityInterface $entity): void {
    if (!$entity instanceof NodeInterface || $entity->bundle() !== 'service_request') {
      return;
    }
    if ($entity->isNew()) {
      $this->screening->holdOnCreate($entity);
      return;
    }

    $original = $entity->getOriginal();
    if (!$original instanceof NodeInterface || !PiiScreeningHold::isHeld($entity)) {
      return;
    }
    foreach (array_keys($entity->getTranslationLanguages()) as $langcode) {
      if (!$original->hasTranslation($langcode)) {
        $translation = $entity->getTranslation($langcode);
        $translation->setUnpublished();
        _markaspot_ai_set_unpublished_moderation_state($translation);
      }
    }
  }

}
