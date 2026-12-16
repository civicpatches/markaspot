<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Model;

use Drupal\markaspot_areas\Geometry\NormalizedGeometry;

/**
 * Immutable definition of one geographic area inside an AreaSetDocument.
 */
final class AreaDefinition {

  /**
   * Maximum area UUID length.
   */
  public const MAX_UUID_LENGTH = 64;

  /**
   * Maximum label and source key length in bytes.
   */
  public const MAX_SOURCE_KEY_LENGTH = 255;

  /**
   * Constructs an AreaDefinition.
   *
   * @param string $uuid
   *   Stable area UUID preserved across imports and revisions.
   * @param string $label
   *   Human-readable area name.
   * @param \Drupal\markaspot_areas\Geometry\NormalizedGeometry $geometry
   *   Validated, normalized integer-grid geometry.
   * @param string|null $sourceKey
   *   Optional stable external key used to match repeated GeoJSON imports.
   */
  public function __construct(
    public readonly string $uuid,
    public readonly string $label,
    public readonly NormalizedGeometry $geometry,
    public readonly ?string $sourceKey = NULL,
  ) {
    if (trim($uuid) === '' || strlen($uuid) > self::MAX_UUID_LENGTH) {
      throw new \InvalidArgumentException(sprintf('Area definition uuid must be 1..%d bytes.', self::MAX_UUID_LENGTH));
    }
    if (trim($label) === '') {
      throw new \InvalidArgumentException('Area definition requires a non-empty label.');
    }
    if ($sourceKey !== NULL && (trim($sourceKey) === '' || strlen($sourceKey) > self::MAX_SOURCE_KEY_LENGTH)) {
      throw new \InvalidArgumentException(sprintf('Area source key must be 1..%d bytes when set.', self::MAX_SOURCE_KEY_LENGTH));
    }
  }

  /**
   * Serializes this area definition for revision payload storage.
   *
   * @return array<string, mixed>
   *   Canonical array representation.
   */
  public function toArray(): array {
    return [
      'uuid' => $this->uuid,
      'source_key' => $this->sourceKey,
      'label' => $this->label,
      'geometry' => $this->geometry->toStorageArray(),
      'bbox' => $this->geometry->bbox,
      'geometry_hash' => $this->geometry->hash,
    ];
  }

  /**
   * Reconstructs an AreaDefinition from a stored payload array.
   *
   * @param array<string, mixed> $data
   *   Stored array.
   *
   * @return self
   *   Area definition.
   */
  public static function fromArray(array $data): self {
    $uuid = isset($data['uuid']) && is_string($data['uuid']) ? trim($data['uuid']) : '';
    $label = isset($data['label']) && is_string($data['label']) ? trim($data['label']) : '';
    $sourceKey = isset($data['source_key']) && is_string($data['source_key']) && trim($data['source_key']) !== ''
      ? trim($data['source_key'])
      : NULL;
    $geometryData = isset($data['geometry']) && is_array($data['geometry']) ? $data['geometry'] : [];

    if ($uuid === '' || $label === '') {
      throw new \InvalidArgumentException('Area definition requires non-empty uuid and label.');
    }

    return new self(
      $uuid,
      $label,
      NormalizedGeometry::fromStorageArray($geometryData),
      $sourceKey,
    );
  }

}
