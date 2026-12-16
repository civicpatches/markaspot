<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Model;

/**
 * Configures how GeoJSON feature properties map to area source keys and labels.
 *
 * Unknown GeoJSON properties outside the selected key/label columns are never
 * persisted.
 */
final class ImportMapping {

  /**
   * Constructs an ImportMapping.
   *
   * @param string $sourceKeyProperty
   *   Feature property name supplying the stable external identifier.
   * @param string|null $labelProperty
   *   Optional property name supplying the display label (falls back to key).
   * @param bool $removeMissing
   *   When FALSE (default), areas absent from the uploaded file are kept and
   *   reported as missing instead of being silently deleted.
   */
  public function __construct(
    public readonly string $sourceKeyProperty,
    public readonly ?string $labelProperty = NULL,
    public readonly bool $removeMissing = FALSE,
  ) {}

}
