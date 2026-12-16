<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Model;

/**
 * Immutable routing rule inside an AreaSetDocument.
 *
 * Supports effect = 'assign_org'. A rule with areaUuid === NULL defines
 * an explicit fallback organisation (category-specific when categoryTids is
 * non-empty, or general when categoryTids is empty).
 *
 * Lower rank values have higher priority (rank 1 beats rank 2).
 */
final class AreaRule {

  /**
   * Rule effect: assign responsible organisation on new report intake.
   */
  public const EFFECT_ASSIGN_ORG = 'assign_org';

  /**
   * Maximum UUID length matching decision audit storage columns.
   */
  public const MAX_UUID_LENGTH = 64;

  /**
   * Sorted unique taxonomy term IDs restricting this rule (empty = general).
   *
   * @var int[]
   */
  public readonly array $categoryTids;

  /**
   * Constructs an AreaRule.
   *
   * @param string $uuid
   *   Stable rule UUID.
   * @param string $effect
   *   Rule effect (AreaRule::EFFECT_ASSIGN_ORG).
   * @param string|null $areaUuid
   *   Target area UUID, or NULL for an explicit fallback rule without geometry.
   * @param string $targetOrgUuid
   *   Target organisation group UUID.
   * @param int $targetOrgGid
   *   Target organisation group ID.
   * @param int[] $categoryTids
   *   Optional category term IDs (empty array = applies to any category).
   * @param int $rank
   *   Positive priority rank (1 wins over 2).
   */
  public function __construct(
    public readonly string $uuid,
    public readonly string $effect,
    public readonly ?string $areaUuid,
    public readonly string $targetOrgUuid,
    public readonly int $targetOrgGid,
    array $categoryTids = [],
    public readonly int $rank = 1,
  ) {
    $trimmedUuid = trim($uuid);
    if ($trimmedUuid === '' || $trimmedUuid !== $uuid || strlen($uuid) > self::MAX_UUID_LENGTH) {
      throw new \InvalidArgumentException(sprintf('Area rule uuid must be 1..%d bytes without surrounding whitespace.', self::MAX_UUID_LENGTH));
    }
    if ($areaUuid !== NULL) {
      $trimmedAreaUuid = trim($areaUuid);
      if ($trimmedAreaUuid === '' || $trimmedAreaUuid !== $areaUuid || strlen($areaUuid) > self::MAX_UUID_LENGTH) {
        throw new \InvalidArgumentException(sprintf('Area rule areaUuid must be NULL or 1..%d bytes without surrounding whitespace.', self::MAX_UUID_LENGTH));
      }
    }

    $cleanTids = [];
    foreach ($categoryTids as $rawTid) {
      if (!is_int($rawTid) || $rawTid <= 0) {
        throw new \InvalidArgumentException('Rule category TIDs must be positive integers.');
      }
      $cleanTids[$rawTid] = $rawTid;
    }
    $cleanTids = array_values($cleanTids);
    sort($cleanTids);
    $this->categoryTids = $cleanTids;
  }

  /**
   * Whether this rule defines a fallback organisation (no area geometry).
   *
   * @return bool
   *   TRUE if areaUuid is NULL.
   */
  public function isFallback(): bool {
    return $this->areaUuid === NULL;
  }

  /**
   * Whether this rule is restricted to specific category term IDs.
   *
   * @return bool
   *   TRUE when categoryTids is non-empty.
   */
  public function isCategorySpecific(): bool {
    return $this->categoryTids !== [];
  }

  /**
   * Whether this rule applies to a given category term ID.
   *
   * @param int|null $categoryTid
   *   Report category term ID.
   *
   * @return bool
   *   TRUE when general (empty categoryTids) or matching $categoryTid.
   */
  public function matchesCategory(?int $categoryTid): bool {
    if ($this->categoryTids === []) {
      return TRUE;
    }
    return $categoryTid !== NULL && in_array($categoryTid, $this->categoryTids, TRUE);
  }

  /**
   * Serializes this rule for revision payload storage.
   *
   * @return array<string, mixed>
   *   Canonical array representation.
   */
  public function toArray(): array {
    return [
      'uuid' => $this->uuid,
      'effect' => $this->effect,
      'area_uuid' => $this->areaUuid,
      'target_org_uuid' => $this->targetOrgUuid,
      'target_org_gid' => $this->targetOrgGid,
      'category_tids' => $this->categoryTids,
      'rank' => $this->rank,
    ];
  }

  /**
   * Reconstructs an AreaRule from a stored payload array.
   *
   * @param array<string, mixed> $data
   *   Stored array.
   *
   * @return self
   *   The reconstructed rule.
   */
  public static function fromArray(array $data): self {
    $uuid = isset($data['uuid']) && is_string($data['uuid']) ? $data['uuid'] : '';
    $effect = isset($data['effect']) && is_string($data['effect']) ? trim($data['effect']) : '';
    if (!array_key_exists('area_uuid', $data)) {
      throw new \InvalidArgumentException('Area rule requires an explicit area_uuid (string or null).');
    }
    $rawAreaUuid = $data['area_uuid'];
    if ($rawAreaUuid === NULL) {
      $areaUuid = NULL;
    }
    elseif (is_string($rawAreaUuid)) {
      $areaUuid = $rawAreaUuid;
    }
    else {
      throw new \InvalidArgumentException('Area rule area_uuid must be a non-empty string or null.');
    }
    $targetOrgUuid = isset($data['target_org_uuid']) && is_string($data['target_org_uuid']) ? trim($data['target_org_uuid']) : '';
    if (!array_key_exists('target_org_gid', $data) || !is_int($data['target_org_gid'])) {
      throw new \InvalidArgumentException('Area rule target_org_gid must be a positive integer.');
    }
    $targetOrgGid = $data['target_org_gid'];
    $rawCategories = $data['category_tids'] ?? [];
    if (!is_array($rawCategories) || !array_is_list($rawCategories)) {
      throw new \InvalidArgumentException('Area rule category_tids must be a list of positive integers.');
    }
    $categoryTids = [];
    foreach ($rawCategories as $rawTid) {
      if (!is_int($rawTid) || $rawTid <= 0) {
        throw new \InvalidArgumentException('Area rule category_tids entries must be positive integers.');
      }
      $categoryTids[] = $rawTid;
    }
    if (!array_key_exists('rank', $data) || !is_int($data['rank'])) {
      throw new \InvalidArgumentException('Area rule rank must be a positive integer.');
    }
    $rank = $data['rank'];

    if ($uuid === '') {
      throw new \InvalidArgumentException('Area rule requires a non-empty uuid.');
    }

    return new self(
      $uuid,
      $effect,
      $areaUuid,
      $targetOrgUuid,
      $targetOrgGid,
      $categoryTids,
      $rank,
    );
  }

}
