<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Exception;

use Drupal\markaspot_agent\Enum\ToolRefusal;

/**
 * Reports a guarded entity operation without any entity data.
 */
final class RunLockRefusedException extends \RuntimeException {

  /**
   * Constructs the fixed guard refusal.
   */
  public function __construct() {
    parent::__construct(ToolRefusal::RunLock->value);
  }

}
