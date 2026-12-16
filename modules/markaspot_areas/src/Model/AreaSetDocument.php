<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Model;

/**
 * Immutable, schema-versioned document stored per markaspot_area_set revision.
 *
 * Binds areas (including their exact normalized geometries) and routing rules
 * together in one revision so historical restores reproduce prior routing
 * faithfully.
 */
final class AreaSetDocument {

  /**
   * Current document schema version.
   */
  public const SCHEMA_VERSION = 1;

  /**
   * Areas indexed by UUID.
   *
   * @var array<string, \Drupal\markaspot_areas\Model\AreaDefinition>
   */
  private array $areasByUuid = [];

  /**
   * Ordered list of area definitions.
   *
   * @var \Drupal\markaspot_areas\Model\AreaDefinition[]
   */
  public readonly array $areas;

  /**
   * Ordered list of rules.
   *
   * @var \Drupal\markaspot_areas\Model\AreaRule[]
   */
  public readonly array $rules;

  /**
   * Constructs an AreaSetDocument.
   *
   * @param \Drupal\markaspot_areas\Model\AreaDefinition[] $areas
   *   Area definitions.
   * @param \Drupal\markaspot_areas\Model\AreaRule[] $rules
   *   Routing rules.
   */
  public function __construct(array $areas = [], array $rules = []) {
    $this->areas = array_values($areas);
    $this->rules = array_values($rules);
    foreach ($this->areas as $area) {
      $this->areasByUuid[$area->uuid] = $area;
    }
  }

  /**
   * Creates an empty document.
   *
   * @return self
   *   Empty document.
   */
  public static function empty(): self {
    return new self([], []);
  }

  /**
   * Looks up an area definition by UUID.
   *
   * @param string $uuid
   *   Area UUID.
   *
   * @return \Drupal\markaspot_areas\Model\AreaDefinition|null
   *   Matching area or NULL.
   */
  public function getArea(string $uuid): ?AreaDefinition {
    return $this->areasByUuid[$uuid] ?? NULL;
  }

  /**
   * Looks up an area definition by its stable sourceKey.
   *
   * @param string $sourceKey
   *   External import key.
   *
   * @return \Drupal\markaspot_areas\Model\AreaDefinition|null
   *   Matching area or NULL.
   */
  public function getAreaBySourceKey(string $sourceKey): ?AreaDefinition {
    foreach ($this->areas as $area) {
      if ($area->sourceKey === $sourceKey) {
        return $area;
      }
    }
    return NULL;
  }

  /**
   * Serializes to canonical JSON string.
   *
   * @return string
   *   JSON payload.
   */
  public function toJson(): string {
    return json_encode([
      'schema_version' => self::SCHEMA_VERSION,
      'areas' => array_map(static fn(AreaDefinition $a): array => $a->toArray(), $this->areas),
      'rules' => array_map(static fn(AreaRule $r): array => $r->toArray(), $this->rules),
    ], JSON_THROW_ON_ERROR);
  }

  /**
   * Computes deterministic SHA-256 hash of this document's canonical JSON.
   *
   * @return string
   *   Hex SHA-256 digest.
   */
  public function computeHash(): string {
    return hash('sha256', $this->toJson());
  }

  /**
   * Deserializes an AreaSetDocument from stored revision JSON.
   *
   * @param string $json
   *   Stored JSON string.
   *
   * @return self
   *   The reconstructed document.
   */
  public static function fromJson(string $json): self {
    $raw = json_decode($json, FALSE, 32, JSON_THROW_ON_ERROR);
    if (!$raw instanceof \stdClass
      || !property_exists($raw, 'schema_version')
      || $raw->schema_version !== self::SCHEMA_VERSION
      || !property_exists($raw, 'areas')
      || !is_array($raw->areas)
      || !property_exists($raw, 'rules')
      || !is_array($raw->rules)) {
      throw new \InvalidArgumentException('Unsupported or malformed AreaSetDocument JSON payload.');
    }

    // Validate nested JSON list vs object types strictly on the object graph
    // BEFORE associative decoding (which collapses JSON {} into PHP []).
    foreach ($raw->areas as $rawArea) {
      if (!$rawArea instanceof \stdClass
        || !property_exists($rawArea, 'geometry')
        || !$rawArea->geometry instanceof \stdClass
        || !property_exists($rawArea->geometry, 'polygons')
        || !is_array($rawArea->geometry->polygons)) {
        throw new \InvalidArgumentException('Invalid area geometry structure in AreaSetDocument JSON.');
      }
      foreach ($rawArea->geometry->polygons as $rawPoly) {
        if (!is_array($rawPoly)) {
          throw new \InvalidArgumentException('Area polygon must be a JSON array.');
        }
        foreach ($rawPoly as $rawRing) {
          if (!is_array($rawRing)) {
            throw new \InvalidArgumentException('Area ring must be a JSON array.');
          }
          foreach ($rawRing as $rawPoint) {
            if (!is_array($rawPoint)) {
              throw new \InvalidArgumentException('Area ring point must be a JSON array.');
            }
          }
        }
      }
    }

    foreach ($raw->rules as $rawRule) {
      if (!$rawRule instanceof \stdClass
        || !property_exists($rawRule, 'area_uuid')
        || ($rawRule->area_uuid !== NULL && (!is_string($rawRule->area_uuid) || trim($rawRule->area_uuid) === ''))
        || !property_exists($rawRule, 'target_org_gid')
        || !is_int($rawRule->target_org_gid)
        || !property_exists($rawRule, 'rank')
        || !is_int($rawRule->rank)
        || (property_exists($rawRule, 'category_tids') && !is_array($rawRule->category_tids))) {
        throw new \InvalidArgumentException('Invalid rule schema in AreaSetDocument JSON.');
      }
    }

    $decoded = json_decode($json, TRUE, 32, JSON_THROW_ON_ERROR);
    if (!is_array($decoded)
      || !isset($decoded['areas'])
      || !is_array($decoded['areas'])
      || !array_is_list($decoded['areas'])
      || !isset($decoded['rules'])
      || !is_array($decoded['rules'])
      || !array_is_list($decoded['rules'])) {
      throw new \InvalidArgumentException('Unsupported or malformed AreaSetDocument JSON payload.');
    }

    $areas = [];
    foreach ($decoded['areas'] as $item) {
      if (!is_array($item)) {
        throw new \InvalidArgumentException('Invalid area item in AreaSetDocument.');
      }
      $areas[] = AreaDefinition::fromArray($item);
    }

    $rules = [];
    foreach ($decoded['rules'] as $item) {
      if (!is_array($item)) {
        throw new \InvalidArgumentException('Invalid rule item in AreaSetDocument.');
      }
      $rules[] = AreaRule::fromArray($item);
    }

    return new self($areas, $rules);
  }

}
