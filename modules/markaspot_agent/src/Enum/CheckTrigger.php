<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Enum;

/**
 * The report changes that can trigger a check.
 */
enum CheckTrigger: string {

  case Published = 'published';
  case TextChanged = 'text_changed';

  /**
   * Returns the word or phrase used in the contract.
   */
  public function label(): string {
    return match ($this) {
      self::Published => 'neu veröffentlicht',
      self::TextChanged => 'Text geändert',
    };
  }

}
