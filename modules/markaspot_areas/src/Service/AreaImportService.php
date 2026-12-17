<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Service;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\markaspot_areas\Geometry\GeoJsonNormalizer;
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
   * Maximum area label length in Unicode characters.
   */
  public const MAX_LABEL_CHARS = 255;

  /**
   * Maximum area label length in UTF-8 bytes.
   */
  public const MAX_LABEL_BYTES = 1024;

  /**
   * Validates an area label for UTF-8, control characters, and length.
   *
   * @param string $raw
   *   Raw candidate label string.
   *
   * @return string|null
   *   Machine-readable error code, or NULL when valid.
   */
  public static function validateLabel(string $raw): ?string {
    if (!mb_check_encoding($raw, 'UTF-8')) {
      return 'invalid_label_encoding';
    }
    if (preg_match('/[\x00-\x1F\x7F]/', $raw) === 1) {
      return 'invalid_label_control_chars';
    }
    $trimmed = trim($raw);
    if ($trimmed === '') {
      return 'empty_label';
    }
    if (mb_strlen($trimmed, 'UTF-8') > self::MAX_LABEL_CHARS || strlen($trimmed) > self::MAX_LABEL_BYTES) {
      return 'label_too_long';
    }
    return NULL;
  }

  /**
   * Validates an imported area source_key for UTF-8, control chars, and length.
   *
   * @param string $raw
   *   Raw candidate source_key string.
   *
   * @return string|null
   *   Machine-readable error code, or NULL when valid.
   */
  public static function validateSourceKey(string $raw): ?string {
    if (!mb_check_encoding($raw, 'UTF-8')) {
      return 'invalid_source_key_encoding';
    }
    if (preg_match('/[\x00-\x1F\x7F]/', $raw) === 1) {
      return 'invalid_source_key_control_chars';
    }
    $trimmed = trim($raw);
    if ($trimmed === '') {
      return 'empty_source_key';
    }
    if (strlen($trimmed) > AreaDefinition::MAX_SOURCE_KEY_LENGTH) {
      return 'source_key_too_long';
    }
    return NULL;
  }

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
      if ((!is_string($rawKey) && !is_int($rawKey) && !is_float($rawKey))
        || (is_float($rawKey) && !is_finite($rawKey))) {
        $errors[] = [
          'code' => 'missing_source_key',
          'message' => sprintf('Feature %d is missing required source key property "%s".', $idx, $sourceKeyProp),
          'feature_index' => $idx,
        ];
        continue;
      }

      $rawKeyStr = (string) $rawKey;
      $keyError = self::validateSourceKey($rawKeyStr);
      if ($keyError !== NULL) {
        $mappedCode = $keyError === 'empty_source_key' ? 'missing_source_key' : $keyError;
        $errors[] = [
          'code' => $mappedCode,
          'message' => match ($keyError) {
            'empty_source_key' => sprintf('Feature %d is missing required source key property "%s".', $idx, $sourceKeyProp),
            'source_key_too_long' => sprintf('Feature %d source key exceeds maximum length of %d bytes.', $idx, AreaDefinition::MAX_SOURCE_KEY_LENGTH),
            default => sprintf('Feature %d source key contains invalid UTF-8 or control characters.', $idx),
          },
          'feature_index' => $idx,
        ];
        continue;
      }

      $sourceKey = trim($rawKeyStr);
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
        if ((is_string($rawLabel) || is_int($rawLabel) || is_float($rawLabel))
          && (!is_float($rawLabel) || is_finite($rawLabel))) {
          $rawLabelStr = (string) $rawLabel;
          $labelError = self::validateLabel($rawLabelStr);
          if ($labelError === NULL) {
            $label = trim($rawLabelStr);
          }
          elseif ($labelError !== 'empty_label') {
            $errors[] = [
              'code' => $labelError,
              'message' => match ($labelError) {
                'label_too_long' => sprintf('Feature %d label exceeds maximum length of %d characters.', $idx, self::MAX_LABEL_CHARS),
                default => sprintf('Feature %d label contains invalid UTF-8 or control characters.', $idx),
              },
              'feature_index' => $idx,
            ];
            continue;
          }
        }
      }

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
      $candidate = $this->applyValidatedImport($baseDoc, $result, $mapping);
      $structuralErrors = $this->setManager->collectStructuralLimitErrors($candidate);
      if ($structuralErrors !== []) {
        foreach ($structuralErrors as $structuralError) {
          $errors[] = [
            'code' => $structuralError['code'],
            'message' => $structuralError['message'],
            'feature_index' => NULL,
          ];
        }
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
