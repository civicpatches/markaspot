<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\markaspot_agent\Exception\RunLockRefusedException;
use Drupal\markaspot_agent\RunLock;

/**
 * Stops entity changes and mail through the guarded Drupal hooks.
 */
final class RunLockHooks {

  /**
   * Constructs the guard hooks.
   */
  public function __construct(private readonly RunLock $lock) {}

  /**
   * Refuses before product hooks and the storage write.
   *
   * Core invokes type-specific hooks before the generic hooks. Register both
   * for types with product hooks that can have side effects. The agent's own
   * log, proposals and usage are stored in plain tables.
   */
  #[Hook('node_presave', order: Order::First)]
  #[Hook('node_predelete', order: Order::First)]
  #[Hook('node_type_presave', order: Order::First)]
  #[Hook('node_type_predelete', order: Order::First)]
  #[Hook('group_presave', order: Order::First)]
  #[Hook('group_predelete', order: Order::First)]
  #[Hook('group_relationship_presave', order: Order::First)]
  #[Hook('group_relationship_predelete', order: Order::First)]
  #[Hook('taxonomy_term_presave', order: Order::First)]
  #[Hook('taxonomy_term_predelete', order: Order::First)]
  #[Hook('paragraph_presave', order: Order::First)]
  #[Hook('paragraph_predelete', order: Order::First)]
  #[Hook('media_presave', order: Order::First)]
  #[Hook('media_predelete', order: Order::First)]
  #[Hook('file_presave', order: Order::First)]
  #[Hook('file_predelete', order: Order::First)]
  #[Hook('user_presave', order: Order::First)]
  #[Hook('user_predelete', order: Order::First)]
  #[Hook('user_role_presave', order: Order::First)]
  #[Hook('user_role_predelete', order: Order::First)]
  #[Hook('entity_presave', order: Order::First)]
  #[Hook('entity_predelete', order: Order::First)]
  public function entityChange(): void {
    if ($this->lock->refuseIfHeld()) {
      throw new RunLockRefusedException();
    }
  }

  /**
   * Cancels delivery after the other mail alters have run.
   *
   * @param array<string, mixed> $message
   *   The message that Drupal prepared.
   */
  #[Hook('mail_alter', order: Order::Last)]
  public function mailAlter(array &$message): void {
    if ($this->lock->refuseIfHeld()) {
      $message['send'] = FALSE;
    }
  }

}
