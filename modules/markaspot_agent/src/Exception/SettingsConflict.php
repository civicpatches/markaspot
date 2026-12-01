<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Exception;

/**
 * A refused settings change with a fixed dashboard reason code.
 */
final class SettingsConflict extends \DomainException {

  public const NOT_ENABLED = 'not_enabled';
  public const INSTRUCTION_UNCHANGED = 'instruction_unchanged';

  /**
   * Constructs the conflict with an API code and a diagnostic message.
   */
  public function __construct(public readonly string $reason, string $message) {
    parent::__construct($message);
  }

}
