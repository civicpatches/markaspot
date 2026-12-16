<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Entity;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityHandlerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\markaspot_areas\Service\AreaAccessPolicy;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Enforces root-jurisdiction authorization on markaspot_area_set entities.
 */
final class AreaSetAccessControlHandler extends EntityAccessControlHandler implements EntityHandlerInterface {

  /**
   * Central area access policy.
   *
   * @var \Drupal\markaspot_areas\Service\AreaAccessPolicy
   */
  private AreaAccessPolicy $accessPolicy;

  /**
   * Constructs an AreaSetAccessControlHandler.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface $entity_type
   *   The entity type definition.
   * @param \Drupal\markaspot_areas\Service\AreaAccessPolicy $accessPolicy
   *   Area access policy service.
   */
  public function __construct(EntityTypeInterface $entity_type, AreaAccessPolicy $accessPolicy) {
    parent::__construct($entity_type);
    $this->accessPolicy = $accessPolicy;
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    return new static(
      $entity_type,
      $container->get('markaspot_areas.access_policy'),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    if (!$entity instanceof AreaSetInterface) {
      return AccessResult::forbidden()->addCacheContexts(['user.permissions', 'user']);
    }

    $rootId = $entity->getRootJurisdictionId();
    if ($operation === 'delete') {
      return AccessResult::forbidden('Versioned area sets cannot be deleted through generic entity access.')
        ->addCacheContexts(['user.permissions', 'user'])
        ->addCacheableDependency($entity);
    }
    $allowed = match ($operation) {
      'view' => $this->accessPolicy->canAccessAdminForRoot($account, $rootId),
      'update' => $this->accessPolicy->canEdit($account, $rootId),
      default => FALSE,
    };

    return AccessResult::allowedIf($allowed)
      ->addCacheContexts(['user.permissions', 'user'])
      ->addCacheableDependency($entity);
  }

  /**
   * {@inheritdoc}
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    // AreaSet entities are created only via AreaSetManager::saveDraft() after
    // verifying root-jurisdiction edit authorization.
    return AccessResult::forbidden('Area sets must be created through AreaSetManager for a verified root jurisdiction.')
      ->addCacheContexts(['user.permissions', 'user']);
  }

}
