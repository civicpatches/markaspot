<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Enum;

/**
 * The deciding person's affiliation at the time of the event.
 */
enum Affiliation: string {

  case Office = 'office';
  case Editorial = 'editorial';
  case CityAdministration = 'city_administration';
  case Other = 'other';

}
