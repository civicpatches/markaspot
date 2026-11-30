<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Enum;

/**
 * Kinds of actors that can issue an event.
 */
enum ActorKind: string {

  case Agent = 'agent';
  case Person = 'person';
  case System = 'system';
  case Operator = 'operator';

}
