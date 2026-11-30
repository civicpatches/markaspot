<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Event;

use Drupal\markaspot_agent\Enum\AttemptError;
use Drupal\markaspot_agent\Enum\EventKind;

/**
 * Announces a committed installation transition to monitoring subscribers.
 */
final readonly class AgentInstallationSignal {

  /**
   * Constructs a signal using only fixed codes and the city ID.
   */
  public function __construct(
    public int $city,
    public EventKind $kind,
    public AttemptError $error,
  ) {}

}
