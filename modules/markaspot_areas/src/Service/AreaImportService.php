<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Service;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\markaspot_areas\Geometry\GeoJsonNormalizer;
use Drupal\markaspot_areas\Geometry\GeoLimits;
use Drupal\markaspot_areas\Geometry\GeometryException;
use Drupal\markaspot_areas\Model\AreaDefinition;
use Drupal\markaspot_areas\Model\AreaScope;
use Drupal\markaspot_areas\Model\AreaSetDocument;
use Drupal\markaspot_areas\Model\ImportMapping;
use Drupal\markaspot_areas\Model\ImportValidationResult;

/**
 * Validates and diffs GeoJSON uploads against an existing AreaSetDocument.
 *
 * Guarantees:
 * - Side-effect-free validation (never modifies active or draft revisions).
 * - Matches areas by stable source_key so repeated imports of the same file
 *   produce zero duplicates and preserve existing area UUIDs and rule links.
 * - Unknown GeoJSON properties outside the selected key/label columns are
 *   discarded and never persisted.
 * - Missing areas are reported explicitly and never silently deleted unless
 *   explicitly requested via ImportMapping::$removeMissing.
 */
final class AreaImportService {

  /**
   * Constructs an AreaImportService.
   *
   * @param \Drupal\markaspot_areas\Geometry\GeoJsonNormalizer $normalizer
   *   GeoJSON normalizer and topology validator.
   * @param \Drupal\markaspot_areas\Service\AreaAccessPolicy $accessPolicy
   *   Root-jurisdiction access policy.
   * @param \Drupal\markaspot_areas\Service\AreaSetManager $setManager
   *   Area set revision manager.
   * @param \Drupal\Component\Uuid\UuidInterface $uuidGenerator
   *   UUID generator for newly imported areas.
   */
  public function __construct(
    private readonly GeoJsonNormalizer $normalizer,
    private readonly AreaAccessPolicy $accessPolicy,
    private readonly AreaSetManager $setManager,
    private readonly UuidInterface $uuidGenerator,
  ) {}

  /**
   * Validates and diffs a raw GeoJSON upload against an optional base revision.
   *
   * @param \Drupal\markaspot_areas\Model\AreaScope $scope
   *   Target root jurisdiction scope.
   * @param string $rawGeoJson
   *   Raw GeoJSON string (from temporary private upload).
   * @param \Drupal\markaspot_areas\Model\ImportMapping $mapping
   *   Property mapping for sourceKey and label.
   * @param int|null $baseRevisionId
   *   Optional revision ID to diff against; NULL starts from an empty document.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Acting account (must have edit access for $scope).
   *
   * @return \Drupal\markaspot_areas\Model\ImportValidationResult
   *   Structured validation and diff result.
   */
  public function validateImport(
    AreaScope $scope,
    string $rawGeoJson,
    ImportMapping $mapping,
    ?int $baseRevisionId,
    AccountInterface $account,
  ): ImportValidationResult {
    $this->accessPolicy->assertCanEdit($account, $scope->rootJurisdictionId);

    $baseDoc = $baseRevisionId !== NULL
      ? $this->setManager->loadRevisionDocument($scope->rootJurisdictionId, $baseRevisionId, $account)
      : AreaSetDocument::empty();

    $sourceKeyProp = trim($mapping->sourceKeyProperty);
    if ($sourceKeyProp === '') {
      return new ImportValidationResult(
        '',
        [],
        [],
        [],
        $baseDoc->areas,
        [],
        [],
        [
          [
            'code' => 'missing_key_mapping',
            'message' => 'A source key property must be selected for import.',
            'feature_index' => NULL,
          ],
        ],
      );
    }

    try {
      $parsed = $this->normalizer->normalizeFeatureCollection($rawGeoJson);
    }
    catch (GeometryException $e) {
      return new ImportValidationResult(
        '',
        [],
        [],
        [],
        $baseDoc->areas,
        [],
        [],
        [['code' => $e->getErrorCode(), 'message' => $e->getMessage(), 'feature_index' => $e->getFeatureIndex()]],
      );
    }

    $errors = $parsed['errors'];
    $warnings = $parsed['warnings'];
    $seenKeys = [];
    $newAreas = [];
    $changedAreas = [];
    $unchangedAreas = [];
    $changedOrMissingUuids = [];

    foreach ($parsed['features'] as $item) {
      $idx = $item['index'];
      $props = $item['properties'];
      $rawKey = $props[$sourceKeyProp] ?? NULL;
      if ((!is_string($rawKey) && !is_int($rawKey) && !is_float($rawKey)) || trim((string) $rawKey) === '') {
        $errors[] = [
          'code' => 'missing_source_key',
          'message' => sprintf('Feature %d is missing required source key property "%s".', $idx, $sourceKeyProp),
          'feature_index' => $idx,
        ];
        continue;
      }

      $sourceKey = trim((string) $rawKey);
      if (strlen($sourceKey) > AreaDefinition::MAX_SOURCE_KEY_LENGTH) {
        $errors[] = [
          'code' => 'source_key_too_long',
          'message' => sprintf('Feature %d source key exceeds maximum length of %d bytes.', $idx, AreaDefinition::MAX_SOURCE_KEY_LENGTH),
          'feature_index' => $idx,
        ];
        continue;
      }
      if (isset($seenKeys[$sourceKey])) {
        $errors[] = [
          'code' => 'duplicate_source_key',
          'message' => sprintf('Feature %d duplicates source key "%s" already used by feature %d.', $idx, $sourceKey, $seenKeys[$sourceKey]),
          'feature_index' => $idx,
        ];
        continue;
      }
      $seenKeys[$sourceKey] = $idx;

      $label = $sourceKey;
      if ($mapping->labelProperty !== NULL && trim($mapping->labelProperty) !== '') {
        $rawLabel = $props[trim($mapping->labelProperty)] ?? NULL;
        if ((is_string($rawLabel) || is_int($rawLabel) || is_float($rawLabel)) && trim((string) $rawLabel) !== '') {
          $label = trim((string) $rawLabel);
        }
      }
      // Guard label length to prevent bloated or untrusted UI payloads.
      $label = mb_substr($label, 0, 255);

      $existing = $baseDoc->getAreaBySourceKey($sourceKey);
      if ($existing === NULL) {
        $newAreas[] = new AreaDefinition(
          $this->uuidGenerator->generate(),
          $label,
          $item['geometry'],
          $sourceKey,
        );
      }
      else {
        $candidate = new AreaDefinition(
          $existing->uuid,
          $label,
          $item['geometry'],
          $sourceKey,
        );
        if ($existing->geometry->hash === $candidate->geometry->hash && $existing->label === $candidate->label) {
          $unchangedAreas[] = $candidate;
        }
        else {
          $changedAreas[] = $candidate;
          $changedOrMissingUuids[$existing->uuid] = TRUE;
        }
      }
    }

    $missingAreas = [];
    foreach ($baseDoc->areas as $existing) {
      if ($existing->sourceKey === NULL || !isset($seenKeys[$existing->sourceKey])) {
        $missingAreas[] = $existing;
        $changedOrMissingUuids[$existing->uuid] = TRUE;
      }
    }

    $affectedRules = [];
    foreach ($baseDoc->rules as $rule) {
      if ($rule->areaUuid !== NULL && isset($changedOrMissingUuids[$rule->areaUuid])) {
        $affectedRules[] = $rule;
      }
    }

    $result = new ImportValidationResult(
      $parsed['crs'],
      $newAreas,
      $changedAreas,
      $unchangedAreas,
      $missingAreas,
      $affectedRules,
      $warnings,
      $errors,
    );

    if ($result->isValid()) {
      $limits = new GeoLimits();
      $candidate = $this->applyValidatedImport($baseDoc, $result, $mapping);
      $candidateBytes = strlen($candidate->toJson());
      if ($candidateBytes > $limits->maxBytes) {
        $errors[] = [
          'code' => 'cumulative_payload_too_large',
          'message' => sprintf('Merged area set size (%d bytes) exceeds maximum of %d bytes.', $candidateBytes, $limits->maxBytes),
          'feature_index' => NULL,
        ];
        return new ImportValidationResult(
          $parsed['crs'],
          $newAreas,
          $changedAreas,
          $unchangedAreas,
          $missingAreas,
          $affectedRules,
          $warnings,
          $errors,
        );
      }
    }

    return $result;
  }

  /**
   * Builds a merged AreaSetDocument from a valid ImportValidationResult.
   *
   * Preserves existing rules and retains missing areas unless
   * $mapping->removeMissing is explicitly TRUE.
   *
   * @param \Drupal\markaspot_areas\Model\AreaSetDocument $baseDoc
   *   Existing base document.
   * @param \Drupal\markaspot_areas\Model\ImportValidationResult $validation
   *   A valid ImportValidationResult.
   * @param \Drupal\markaspot_areas\Model\ImportMapping $mapping
   *   Import options.
   *
   * @return \Drupal\markaspot_areas\Model\AreaSetDocument
   *   New merged document ready for saveDraft().
   */
  public function applyValidatedImport(
    AreaSetDocument $baseDoc,
    ImportValidationResult $validation,
    ImportMapping $mapping,
  ): AreaSetDocument {
    if (!$validation->isValid()) {
      throw new \InvalidArgumentException('Cannot apply an ImportValidationResult containing errors.');
    }

    $merged = [];
    foreach ($validation->unchangedAreas as $area) {
      $merged[$area->uuid] = $area;
    }
    foreach ($validation->changedAreas as $area) {
      $merged[$area->uuid] = $area;
    }
    if (!$mapping->removeMissing) {
      foreach ($validation->missingAreas as $area) {
        $merged[$area->uuid] = $area;
      }
    }
    foreach ($validation->newAreas as $area) {
      $merged[$area->uuid] = $area;
    }

    return new AreaSetDocument(array_values($merged), $baseDoc->rules);
  }

}
