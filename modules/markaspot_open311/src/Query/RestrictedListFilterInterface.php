<?php

declare(strict_types=1);

namespace Drupal\markaspot_open311\Query;

/**
 * Defines a named equality filter for the GeoReport collection.
 */
interface RestrictedListFilterInterface {

  /**
   * Returns the request parameter this filter handles.
   */
  public function parameter(): string;

  /**
   * Returns the trusted entity field for this filter.
   */
  public function field(): string;

  /**
   * Validates and normalizes a parameter, returning NULL for invalid input.
   */
  public function normalize(mixed $value): string|int|bool|null;

}
