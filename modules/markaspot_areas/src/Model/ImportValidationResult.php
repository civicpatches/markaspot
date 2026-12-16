<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Model;

/**
 * Result of side-effect-free GeoJSON import validation and diffing.
 */
final class ImportValidationResult {

  /**
   * Constructs an ImportValidationResult.
   *
   * @param string $crs
   *   Detected canonical CRS ('EPSG:4326', 'EPSG:25832', or 'EPSG:25833').
   * @param \Drupal\markaspot_areas\Model\AreaDefinition[] $newAreas
   *   Areas not present in the base revision.
   * @param \Drupal\markaspot_areas\Model\AreaDefinition[] $changedAreas
   *   Existing areas whose label or normalized geometry changed.
   * @param \Drupal\markaspot_areas\Model\AreaDefinition[] $unchangedAreas
   *   Existing areas identical to the base revision.
   * @param \Drupal\markaspot_areas\Model\AreaDefinition[] $missingAreas
   *   Base-revision areas absent from the uploaded file (never silently lost).
   * @param \Drupal\markaspot_areas\Model\AreaRule[] $affectedRules
   *   Existing rules referencing changed or missing areas.
   * @param array<int, array{code: string, message: string, feature_indices?: int[]}> $warnings
   *   Non-blocking warnings (e.g. UTM shared-edge segmentation mismatch).
   * @param array<int, array{code: string, message: string, feature_index: ?int}> $errors
   *   Blocking validation errors.
   */
  public function __construct(
    public readonly string $crs,
    public readonly array $newAreas,
    public readonly array $changedAreas,
    public readonly array $unchangedAreas,
    public readonly array $missingAreas,
    public readonly array $affectedRules,
    public readonly array $warnings,
    public readonly array $errors,
  ) {}

  /**
   * Whether the import passed with zero blocking errors.
   *
   * @return bool
   *   TRUE when $errors is empty.
   */
  public function isValid(): bool {
    return $this->errors === [];
  }

}
