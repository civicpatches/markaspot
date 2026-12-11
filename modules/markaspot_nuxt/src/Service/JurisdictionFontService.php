<?php

declare(strict_types=1);

namespace Drupal\markaspot_nuxt\Service;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\file\FileInterface;
use Drupal\file\FileRepositoryInterface;
use Drupal\file\FileUsage\FileUsageInterface;
use Drupal\group\Entity\GroupInterface;
use Drupal\markaspot_nuxt\Exception\FontStorageUnavailableException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Validates, stores, and resolves jurisdiction-scoped WOFF2 fonts.
 */
class JurisdictionFontService {

  /**
   * Supported typography slots.
   */
  public const SLOTS = ['heading', 'body'];

  /**
   * Allowed font family pattern after trimming.
   */
  public const FAMILY_PATTERN = '/^[A-Za-z0-9 ]{1,64}$/';

  /**
   * Maximum number of font faces allowed per slot.
   */
  public const MAX_FACES_PER_SLOT = 4;

  /**
   * Maximum allowed WOFF2 file size in bytes (512 KB).
   */
  public const MAX_FILE_BYTES = 524288;

  /**
   * Minimum WOFF2 header size in bytes.
   */
  public const MIN_HEADER_BYTES = 48;

  /**
   * Allowed CSS font-weight values.
   */
  public const ALLOWED_WEIGHTS = [100, 200, 300, 400, 500, 600, 700, 800, 900];

  /**
   * Allowed CSS font-style values.
   */
  public const ALLOWED_STYLES = ['normal', 'italic'];

  /**
   * Lowercase SHA-256 hex digest pattern.
   */
  public const HASH_PATTERN = '/^[0-9a-f]{64}$/';

  /**
   * Lock prefix shared across all field_nuxt_config read-modify-write paths.
   */
  public const CONFIG_LOCK_PREFIX = 'markaspot_nuxt_config_';

  /**
   * Valid jurisdiction slug pattern matching delivery route requirements.
   */
  private const SLUG_PATTERN = '/^[a-z0-9_-]{1,64}$/';

  /**
   * Constructs a JurisdictionFontService.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected StreamWrapperManagerInterface $streamWrapperManager,
    protected FileSystemInterface $fileSystem,
    protected FileRepositoryInterface $fileRepository,
    protected FileUsageInterface $fileUsage,
    protected LoggerInterface $logger,
    protected ?LockBackendInterface $lock = NULL,
    protected ?Connection $database = NULL,
  ) {}

  /**
   * Validates raw WOFF2 binary bytes against strict header and size rules.
   *
   * @param string $bytes
   *   Raw uploaded or stored font bytes.
   *
   * @return string|null
   *   Validation error message, or NULL when valid.
   */
  public function validateWoff2Bytes(string $bytes): ?string {
    $len = strlen($bytes);
    if ($len === 0) {
      return 'Font file is empty.';
    }
    if ($len > self::MAX_FILE_BYTES) {
      return 'Font file exceeds the 512 KB limit.';
    }
    if ($len < self::MIN_HEADER_BYTES) {
      return 'Invalid WOFF2 header: file is too short.';
    }
    if (substr($bytes, 0, 4) !== 'wOF2') {
      return 'Invalid WOFF2 signature.';
    }

    $lengthHeader = unpack('N', substr($bytes, 8, 4));
    if (!is_array($lengthHeader) || (int) $lengthHeader[1] !== $len) {
      return 'Invalid WOFF2 length header.';
    }

    $numTablesHeader = unpack('n', substr($bytes, 12, 2));
    if (!is_array($numTablesHeader) || (int) $numTablesHeader[1] <= 0) {
      return 'Invalid WOFF2 numTables header.';
    }

    $reservedHeader = unpack('n', substr($bytes, 14, 2));
    if (!is_array($reservedHeader) || (int) $reservedHeader[1] !== 0) {
      return 'Invalid WOFF2 reserved header.';
    }

    return NULL;
  }

  /**
   * Validates a slot name.
   */
  public function validateSlot(string $slot): ?string {
    if (!in_array($slot, self::SLOTS, TRUE)) {
      return 'Slot must be either "heading" or "body".';
    }
    return NULL;
  }

  /**
   * Validates a font family name.
   */
  public function validateFamily(string $family, bool $allowEmpty = FALSE): ?string {
    $trimmed = trim($family);
    if ($trimmed === '') {
      return $allowEmpty ? NULL : 'Font family name is required.';
    }
    if (preg_match(self::FAMILY_PATTERN, $trimmed) !== 1) {
      return 'Font family must be 1 to 64 ASCII letters, digits, or spaces.';
    }
    return NULL;
  }

  /**
   * Normalizes and validates a font weight input.
   *
   * @return int|null
   *   Validated weight integer, or NULL when invalid.
   */
  public function normalizeWeight(mixed $weight): ?int {
    if (is_bool($weight) || is_array($weight) || is_object($weight)) {
      return NULL;
    }
    if (is_int($weight)) {
      return in_array($weight, self::ALLOWED_WEIGHTS, TRUE) ? $weight : NULL;
    }
    if (is_string($weight) && preg_match('/^[1-9]00$/', trim($weight)) === 1) {
      $intWeight = (int) trim($weight);
      return in_array($intWeight, self::ALLOWED_WEIGHTS, TRUE) ? $intWeight : NULL;
    }
    return NULL;
  }

  /**
   * Validates a font style string.
   */
  public function validateStyle(mixed $style): ?string {
    if (!is_string($style) || !in_array($style, self::ALLOWED_STYLES, TRUE)) {
      return 'Style must be "normal" or "italic".';
    }
    return NULL;
  }

  /**
   * Returns the normalized internal structured font configuration for a group.
   *
   * Legacy string values under theme.fonts are ignored and treated as empty.
   *
   * @return array{heading: array{family: string, faces: array<int, array{hash: string, fid: int, weight: int, style: string, size: int}>}, body: array{family: string, faces: array<int, array{hash: string, fid: int, weight: int, style: string, size: int}>}}
   *   Structured font slots keyed by heading and body.
   */
  public function getStructuredFonts(GroupInterface $group): array {
    $config = $this->readNuxtConfig($group);
    $rawFonts = $config['theme']['fonts'] ?? NULL;

    $result = [
      'heading' => ['family' => '', 'faces' => []],
      'body' => ['family' => '', 'faces' => []],
    ];

    if (!is_array($rawFonts)) {
      return $result;
    }

    foreach (self::SLOTS as $slot) {
      $slotData = $rawFonts[$slot] ?? NULL;
      if (!is_array($slotData)) {
        continue;
      }

      $family = is_string($slotData['family'] ?? NULL) ? trim($slotData['family']) : '';
      if ($family !== '' && preg_match(self::FAMILY_PATTERN, $family) !== 1) {
        $family = '';
      }

      $faces = [];
      $seenTuples = [];
      if (is_array($slotData['faces'] ?? NULL)) {
        foreach ($slotData['faces'] as $face) {
          if (!is_array($face)) {
            continue;
          }
          $hash = $face['hash'] ?? NULL;
          $fid = $face['fid'] ?? NULL;
          $weight = $this->normalizeWeight($face['weight'] ?? NULL);
          $style = $face['style'] ?? NULL;
          $size = $face['size'] ?? NULL;

          if (!is_string($hash) || preg_match(self::HASH_PATTERN, $hash) !== 1) {
            continue;
          }
          if (!(is_int($fid) || (is_string($fid) && ctype_digit($fid))) || (int) $fid <= 0) {
            continue;
          }
          if ($weight === NULL) {
            continue;
          }
          if (!is_string($style) || !in_array($style, self::ALLOWED_STYLES, TRUE)) {
            continue;
          }
          if (!(is_int($size) || (is_string($size) && ctype_digit($size)))) {
            continue;
          }
          $intSize = (int) $size;
          if ($intSize < self::MIN_HEADER_BYTES || $intSize > self::MAX_FILE_BYTES) {
            continue;
          }

          $tupleKey = $weight . '|' . $style;
          if (isset($seenTuples[$tupleKey])) {
            continue;
          }
          $seenTuples[$tupleKey] = TRUE;

          $faces[] = [
            'hash' => $hash,
            'fid' => (int) $fid,
            'weight' => $weight,
            'style' => $style,
            'size' => $intSize,
          ];
          if (count($faces) >= self::MAX_FACES_PER_SLOT) {
            break;
          }
        }
      }

      $result[$slot] = [
        'family' => $family,
        'faces' => $this->sortFaces($faces),
      ];
    }

    return $result;
  }

  /**
   * Returns font metadata for management endpoints (never exposes fid or URI).
   *
   * @return array<string, array{family: string, faces: array<int, array{weight: int, style: string, hash: string, size: int, url: string}>}>
   *   Structured management payload for heading and body slots.
   */
  public function getManagementData(GroupInterface $group): array {
    $structured = $this->getStructuredFonts($group);
    $output = [];

    foreach (self::SLOTS as $slot) {
      $faces = [];
      foreach ($structured[$slot]['faces'] as $face) {
        $faces[] = [
          'weight' => $face['weight'],
          'style' => $face['style'],
          'hash' => $face['hash'],
          'size' => $face['size'],
          'url' => $this->getFontUrl($group, $face['hash']),
        ];
      }
      $output[$slot] = [
        'family' => $structured[$slot]['family'],
        'faces' => $faces,
      ];
    }

    return $output;
  }

  /**
   * Builds public theme.fonts metadata and attaches File cache dependencies.
   *
   * @return array<string, array{family: string, faces: array<int, array{weight: int, style: string, url: string}>}>|null
   *   Structured public theme.fonts object, or NULL when unconfigured.
   */
  public function buildPublicThemeFonts(GroupInterface $group, CacheableMetadata $cacheMetadata): ?array {
    $structured = $this->getStructuredFonts($group);
    $gid = (int) $group->id();
    $fileStorage = $this->entityTypeManager->getStorage('file');
    $resolved = [];

    foreach (self::SLOTS as $slot) {
      $family = $structured[$slot]['family'];
      $faces = [];
      if ($family !== '') {
        foreach ($structured[$slot]['faces'] as $face) {
          $file = $fileStorage->load($face['fid']);
          if (!$file instanceof FileInterface) {
            continue;
          }
          if ($file->getFileUri() !== $this->buildPrivateUri($gid, $face['hash'])) {
            continue;
          }
          $cacheMetadata->addCacheableDependency($file);
          $faces[] = [
            'weight' => $face['weight'],
            'style' => $face['style'],
            'url' => $this->getFontUrl($group, $face['hash']),
          ];
        }
      }
      $resolved[$slot] = [
        'family' => $family,
        'faces' => $faces,
      ];
    }

    $output = [];
    foreach (self::SLOTS as $slot) {
      $otherSlot = $slot === 'heading' ? 'body' : 'heading';
      $hasFaces = $resolved[$slot]['faces'] !== [];
      $sharesOtherFamily = $resolved[$slot]['family'] !== ''
        && $resolved[$slot]['family'] === $resolved[$otherSlot]['family']
        && $resolved[$otherSlot]['faces'] !== [];

      if ($hasFaces || $sharesOtherFamily) {
        $output[$slot] = $resolved[$slot];
      }
    }

    return $output === [] ? NULL : $output;
  }

  /**
   * Finds a registered face by SHA-256 hash on a specific group.
   *
   * @return array{hash: string, fid: int, weight: int, style: string, size: int}|null
   *   Matching face record, or NULL if not registered for this group.
   */
  public function findFaceByHash(GroupInterface $group, string $hash): ?array {
    if (preg_match(self::HASH_PATTERN, $hash) !== 1) {
      return NULL;
    }

    $structured = $this->getStructuredFonts($group);
    foreach (self::SLOTS as $slot) {
      foreach ($structured[$slot]['faces'] as $face) {
        if (hash_equals($face['hash'], $hash)) {
          return $face;
        }
      }
    }

    return NULL;
  }

  /**
   * Validates and stores a WOFF2 font face for a jurisdiction slot.
   *
   * @throws \InvalidArgumentException
   *   On invalid slot, family, weight, style, bytes, or slot face limit.
   * @throws \Drupal\markaspot_nuxt\Exception\FontStorageUnavailableException
   *   When private:// storage is unavailable or directory preparation fails.
   */
  public function importFace(
    GroupInterface $group,
    string $slot,
    string $family,
    mixed $weight,
    mixed $style,
    string $bytes,
    ?callable $groupSaver = NULL,
  ): array {
    if ($error = $this->validateSlot($slot)) {
      throw new \InvalidArgumentException($error);
    }
    $trimmedFamily = trim($family);
    if ($error = $this->validateFamily($trimmedFamily, FALSE)) {
      throw new \InvalidArgumentException($error);
    }
    $normalizedWeight = $this->normalizeWeight($weight);
    if ($normalizedWeight === NULL) {
      throw new \InvalidArgumentException('Weight must be one of 100, 200, 300, 400, 500, 600, 700, 800, or 900.');
    }
    if ($error = $this->validateStyle($style)) {
      throw new \InvalidArgumentException($error);
    }
    if ($error = $this->validateWoff2Bytes($bytes)) {
      throw new \InvalidArgumentException($error);
    }

    if (!$this->streamWrapperManager->getViaScheme('private')) {
      throw new FontStorageUnavailableException('Private file storage is unavailable.');
    }

    return $this->withGroupConfigLock($group, function (GroupInterface $target) use ($slot, $trimmedFamily, $normalizedWeight, $style, $bytes, $groupSaver): array {
      $fonts = $this->getStructuredFonts($target);
      $existingIndex = $this->findFaceIndex($fonts[$slot]['faces'], $normalizedWeight, (string) $style);
      if ($existingIndex === NULL && count($fonts[$slot]['faces']) >= self::MAX_FACES_PER_SLOT) {
        throw new \InvalidArgumentException('Maximum of 4 font faces per slot exceeded.');
      }

      $gid = (int) $target->id();
      $hash = hash('sha256', $bytes);
      $size = strlen($bytes);
      $dir = 'private://jurisdictions/' . $gid . '/fonts';
      if (!$this->fileSystem->prepareDirectory($dir, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)) {
        throw new FontStorageUnavailableException('Font storage directory is not writable.');
      }

      $uri = $this->buildPrivateUri($gid, $hash);
      $file = $this->loadOrWriteFontFile($uri, $bytes, $hash);
      $newFid = (int) $file->id();

      $oldFace = $existingIndex !== NULL ? $fonts[$slot]['faces'][$existingIndex] : NULL;
      $oldFid = $oldFace !== NULL ? (int) $oldFace['fid'] : NULL;
      $oldFamily = $fonts[$slot]['family'];

      $newFace = [
        'hash' => $hash,
        'fid' => $newFid,
        'weight' => $normalizedWeight,
        'style' => (string) $style,
        'size' => $size,
      ];
      if ($existingIndex !== NULL) {
        $fonts[$slot]['faces'][$existingIndex] = $newFace;
      }
      else {
        $fonts[$slot]['faces'][] = $newFace;
      }
      $fonts[$slot]['faces'] = $this->sortFaces($fonts[$slot]['faces']);
      $fonts[$slot]['family'] = $trimmedFamily;

      // Preserve shared-family invariant on sibling slot when it has no faces.
      $otherSlot = $slot === 'heading' ? 'body' : 'heading';
      if ($fonts[$otherSlot]['faces'] === []
        && $fonts[$otherSlot]['family'] !== ''
        && $fonts[$otherSlot]['family'] === $oldFamily
        && $oldFamily !== $trimmedFamily) {
        $fonts[$otherSlot]['family'] = '';
      }

      $addedUsage = $oldFid !== $newFid;
      if ($addedUsage) {
        $this->fileUsage->add($file, 'markaspot_nuxt', 'group', (string) $gid, 1);
      }

      try {
        $this->persistFonts($target, $fonts, $groupSaver);
      }
      catch (\Throwable $e) {
        if ($addedUsage) {
          $this->fileUsage->delete($file, 'markaspot_nuxt', 'group', (string) $gid, 1);
          if ($this->fileUsage->listUsage($file) === [] && $this->isGroupFontUri((string) $file->getFileUri(), $gid)) {
            try {
              $file->delete();
            }
            catch (\Throwable $deleteError) {
              $this->logger->warning('Failed to roll back unused font file @fid: @message', [
                '@fid' => $file->id(),
                '@message' => $deleteError->getMessage(),
              ]);
            }
          }
        }
        throw $e;
      }

      if ($oldFid !== NULL && $oldFid !== $newFid) {
        $this->releaseFaceFile($oldFid, $gid, 1);
      }

      return $this->getManagementData($target);
    });
  }

  /**
   * Updates the font family name for a slot while enforcing invariants.
   *
   * @throws \InvalidArgumentException
   *   When slot/family is invalid or violates the shared-family invariant.
   */
  public function setFamily(
    GroupInterface $group,
    string $slot,
    string $family,
    ?callable $groupSaver = NULL,
  ): array {
    if ($error = $this->validateSlot($slot)) {
      throw new \InvalidArgumentException($error);
    }

    $trimmedFamily = trim($family);
    if ($error = $this->validateFamily($trimmedFamily, TRUE)) {
      throw new \InvalidArgumentException($error);
    }

    return $this->withGroupConfigLock($group, function (GroupInterface $target) use ($slot, $trimmedFamily, $groupSaver): array {
      $fonts = $this->getStructuredFonts($target);
      $otherSlot = $slot === 'heading' ? 'body' : 'heading';

      if ($trimmedFamily === '') {
        if ($fonts[$slot]['faces'] !== []) {
          throw new \InvalidArgumentException('Cannot clear font family while faces are present.');
        }
        $fonts[$slot]['family'] = '';
      }
      elseif ($fonts[$slot]['faces'] === []) {
        if ($fonts[$otherSlot]['faces'] === [] || $fonts[$otherSlot]['family'] !== $trimmedFamily) {
          throw new \InvalidArgumentException('An empty slot may only reference the font family of the other configured slot.');
        }
        $fonts[$slot]['family'] = $trimmedFamily;
      }
      else {
        $oldFamily = $fonts[$slot]['family'];
        $fonts[$slot]['family'] = $trimmedFamily;
        if ($fonts[$otherSlot]['faces'] === []
          && $fonts[$otherSlot]['family'] !== ''
          && $fonts[$otherSlot]['family'] === $oldFamily
          && $oldFamily !== $trimmedFamily) {
          $fonts[$otherSlot]['family'] = '';
        }
      }

      $this->persistFonts($target, $fonts, $groupSaver);
      return $this->getManagementData($target);
    });
  }

  /**
   * Deletes one font face by (slot, weight, style) and cleans up usage.
   *
   * @return array|null
   *   Updated management payload, or NULL if no matching face existed.
   */
  public function deleteFace(
    GroupInterface $group,
    string $slot,
    int $weight,
    string $style,
    ?callable $groupSaver = NULL,
  ): ?array {
    if ($error = $this->validateSlot($slot)) {
      throw new \InvalidArgumentException($error);
    }
    if ($this->normalizeWeight($weight) === NULL) {
      throw new \InvalidArgumentException('Invalid font weight.');
    }
    if ($error = $this->validateStyle($style)) {
      throw new \InvalidArgumentException($error);
    }

    return $this->withGroupConfigLock($group, function (GroupInterface $target) use ($slot, $weight, $style, $groupSaver): ?array {
      $fonts = $this->getStructuredFonts($target);
      $index = $this->findFaceIndex($fonts[$slot]['faces'], $weight, $style);
      if ($index === NULL) {
        return NULL;
      }

      $removedFid = (int) $fonts[$slot]['faces'][$index]['fid'];
      $oldFamily = $fonts[$slot]['family'];
      array_splice($fonts[$slot]['faces'], $index, 1);

      $otherSlot = $slot === 'heading' ? 'body' : 'heading';
      if ($fonts[$slot]['faces'] === []) {
        $fonts[$slot]['family'] = '';
        if ($fonts[$otherSlot]['faces'] === [] && $fonts[$otherSlot]['family'] === $oldFamily) {
          $fonts[$otherSlot]['family'] = '';
        }
      }

      $this->persistFonts($target, $fonts, $groupSaver);
      $this->releaseFaceFile($removedFid, (int) $target->id(), 1);

      return $this->getManagementData($target);
    });
  }

  /**
   * Clears all faces and family configuration for one slot.
   */
  public function clearSlot(
    GroupInterface $group,
    string $slot,
    ?callable $groupSaver = NULL,
  ): array {
    if ($error = $this->validateSlot($slot)) {
      throw new \InvalidArgumentException($error);
    }

    return $this->withGroupConfigLock($group, function (GroupInterface $target) use ($slot, $groupSaver): array {
      $fonts = $this->getStructuredFonts($target);
      $removedFids = array_map(
        static fn(array $face): int => (int) $face['fid'],
        $fonts[$slot]['faces']
      );

      $fonts[$slot] = ['family' => '', 'faces' => []];
      $otherSlot = $slot === 'heading' ? 'body' : 'heading';
      if ($fonts[$otherSlot]['faces'] === []) {
        $fonts[$otherSlot]['family'] = '';
      }

      $this->persistFonts($target, $fonts, $groupSaver);
      $gid = (int) $target->id();
      foreach ($removedFids as $fid) {
        $this->releaseFaceFile($fid, $gid, 1);
      }

      return $this->getManagementData($target);
    });
  }

  /**
   * Clears all font slots and faces for a jurisdiction group.
   */
  public function clearAll(GroupInterface $group, ?callable $groupSaver = NULL): array {
    return $this->withGroupConfigLock($group, function (GroupInterface $target) use ($groupSaver): array {
      $fonts = $this->getStructuredFonts($target);
      $removedFids = [];
      foreach (self::SLOTS as $slot) {
        foreach ($fonts[$slot]['faces'] as $face) {
          $removedFids[] = (int) $face['fid'];
        }
        $fonts[$slot] = ['family' => '', 'faces' => []];
      }

      $this->persistFonts($target, $fonts, $groupSaver);
      $gid = (int) $target->id();
      foreach ($removedFids as $fid) {
        $this->releaseFaceFile($fid, $gid, 1);
      }

      return $this->getManagementData($target);
    });
  }

  /**
   * Collects verified private font File entities belonging to a group.
   *
   * Reads both structured theme.fonts entries and file_usage rows for this
   * group so any orphaned font file still owned by the group is also cleaned.
   *
   * @return array<int, \Drupal\file\FileInterface>
   *   Managed font File entities keyed by fid.
   */
  public function collectGroupFontFiles(GroupInterface $group): array {
    $gid = (int) $group->id();
    $fids = [];

    $fonts = $this->getStructuredFonts($group);
    foreach (self::SLOTS as $slot) {
      foreach ($fonts[$slot]['faces'] as $face) {
        $fids[(int) $face['fid']] = TRUE;
      }
    }

    if ($this->database !== NULL && $this->database->schema()->tableExists('file_usage')) {
      $usageFids = $this->database->select('file_usage', 'fu')
        ->fields('fu', ['fid'])
        ->condition('module', 'markaspot_nuxt')
        ->condition('type', 'group')
        ->condition('id', (string) $gid)
        ->execute()
        ->fetchCol();
      foreach ($usageFids as $usageFid) {
        $intFid = (int) $usageFid;
        if ($intFid > 0) {
          $fids[$intFid] = TRUE;
        }
      }
    }

    $files = [];
    $fileStorage = $this->entityTypeManager->getStorage('file');
    foreach (array_keys($fids) as $fid) {
      $file = $fileStorage->load($fid);
      if (!$file instanceof FileInterface) {
        continue;
      }
      if (!$this->isGroupFontUri((string) $file->getFileUri(), $gid)) {
        $this->logger->warning('Skipped non-font file @fid (@uri) while collecting fonts for group @gid.', [
          '@fid' => $fid,
          '@uri' => $file->getFileUri(),
          '@gid' => $gid,
        ]);
        continue;
      }
      $files[$fid] = $file;
    }

    return $files;
  }

  /**
   * Releases file_usage records for a group's fonts without deleting bytes.
   *
   * Safe to invoke inside a database transaction: if the transaction rolls
   * back, the usage rows are restored and the underlying font bytes remain.
   */
  public function releaseGroupFontUsage(GroupInterface $group): void {
    $gid = (int) $group->id();
    foreach ($this->collectGroupFontFiles($group) as $file) {
      $this->fileUsage->delete($file, 'markaspot_nuxt', 'group', (string) $gid, 0);
    }
  }

  /**
   * Deletes previously collected font files that no longer have any usage.
   *
   * Call after a workspace teardown transaction commits so a rollback cannot
   * lose font bytes on disk or object storage.
   *
   * @param \Drupal\file\FileInterface[] $files
   *   Candidate font files previously collected for the group.
   * @param int $gid
   *   The jurisdiction group ID.
   *
   * @return int
   *   Number of font files deleted.
   */
  public function deleteUnreferencedGroupFontFiles(array $files, int $gid): int {
    $deleted = 0;
    foreach ($files as $file) {
      if (!$file instanceof FileInterface) {
        continue;
      }
      if (!$this->isGroupFontUri((string) $file->getFileUri(), $gid)) {
        $this->logger->warning('Refused to delete non-font file @fid (@uri) for group @gid.', [
          '@fid' => $file->id(),
          '@uri' => $file->getFileUri(),
          '@gid' => $gid,
        ]);
        continue;
      }
      if ($this->fileUsage->listUsage($file) !== []) {
        continue;
      }
      try {
        $file->delete();
        $deleted++;
      }
      catch (\Throwable $e) {
        $this->logger->warning('Could not delete unreferenced font file @fid for group @gid: @message', [
          '@fid' => $file->id(),
          '@gid' => $gid,
          '@message' => $e->getMessage(),
        ]);
      }
    }

    return $deleted;
  }

  /**
   * Releases file usage and deletes unreferenced font files on group deletion.
   */
  public function cleanupGroupFonts(GroupInterface $group): void {
    $gid = (int) $group->id();
    $files = $this->collectGroupFontFiles($group);
    foreach ($files as $file) {
      $this->fileUsage->delete($file, 'markaspot_nuxt', 'group', (string) $gid, 0);
    }
    $this->deleteUnreferencedGroupFontFiles($files, $gid);
  }

  /**
   * Builds the public font delivery URL for a group and SHA-256 hash.
   */
  public function getFontUrl(GroupInterface $group, string $hash): string {
    return '/api/jurisdictions/' . $this->getJurisdictionIdentifier($group) . '/fonts/' . $hash . '.woff2';
  }

  /**
   * Builds the private:// stream URI for a group and SHA-256 hash.
   */
  public function buildPrivateUri(int $gid, string $hash): string {
    return 'private://jurisdictions/' . $gid . '/fonts/' . $hash . '.woff2';
  }

  /**
   * Returns canonical jurisdiction slug, falling back to numeric group ID.
   */
  public function getJurisdictionIdentifier(GroupInterface $group): string {
    $source = $group->isDefaultTranslation() ? $group : $group->getUntranslated();
    if ($source->hasField('field_slug') && !$source->get('field_slug')->isEmpty()) {
      $slug = trim((string) $source->get('field_slug')->value);
      if ($slug !== '' && preg_match(self::SLUG_PATTERN, $slug) === 1) {
        return $slug;
      }
    }
    return (string) $group->id();
  }

  /**
   * Loads an existing matching File entity or writes a new WOFF2 File entity.
   */
  private function loadOrWriteFontFile(string $uri, string $bytes, string $hash): FileInterface {
    $existing = $this->fileRepository->loadByUri($uri);
    if ($existing instanceof FileInterface) {
      $existingBytes = @file_get_contents($uri);
      if (is_string($existingBytes) && hash('sha256', $existingBytes) === $hash) {
        $changed = FALSE;
        if ($existing->getMimeType() !== 'font/woff2') {
          $existing->setMimeType('font/woff2');
          $changed = TRUE;
        }
        if (!$existing->isPermanent()) {
          $existing->setPermanent();
          $changed = TRUE;
        }
        if ($changed) {
          $existing->save();
        }
        return $existing;
      }
    }

    $file = $this->fileRepository->writeData($bytes, $uri, FileExists::Replace);
    $changed = FALSE;
    if ($file->getMimeType() !== 'font/woff2') {
      $file->setMimeType('font/woff2');
      $changed = TRUE;
    }
    if (!$file->isPermanent()) {
      $file->setPermanent();
      $changed = TRUE;
    }
    if ($changed) {
      $file->save();
    }
    return $file;
  }

  /**
   * Checks whether a file URI belongs strictly to a group's private font dir.
   */
  public function isGroupFontUri(string $uri, int $gid): bool {
    return $gid > 0 && str_starts_with($uri, 'private://jurisdictions/' . $gid . '/fonts/');
  }

  /**
   * Acquires per-group config lock, reloads fresh entity, and runs callback.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\ConflictHttpException
   *   When the per-group lock cannot be acquired.
   */
  private function withGroupConfigLock(GroupInterface $group, callable $callback): mixed {
    $gid = (int) $group->id();
    $lockName = self::CONFIG_LOCK_PREFIX . $gid;
    $locked = FALSE;

    if ($this->lock !== NULL) {
      $locked = $this->lock->acquire($lockName, 15.0);
      if (!$locked) {
        $this->lock->wait($lockName, 5);
        $locked = $this->lock->acquire($lockName, 15.0);
      }
      if (!$locked) {
        throw new ConflictHttpException('Concurrent settings update in progress. Please retry.');
      }
    }

    try {
      $target = $group;
      if ($this->lock !== NULL && $gid > 0) {
        $fresh = $this->entityTypeManager->getStorage('group')->loadUnchanged($gid);
        if ($fresh instanceof GroupInterface) {
          $target = $fresh;
        }
      }

      $result = $callback($target);

      if ($target !== $group
        && $target->hasField('field_nuxt_config')
        && $group->hasField('field_nuxt_config')) {
        $group->set('field_nuxt_config', $target->get('field_nuxt_config')->value);
      }

      return $result;
    }
    finally {
      if ($locked && $this->lock !== NULL) {
        $this->lock->release($lockName);
      }
    }
  }

  /**
   * Decrements file usage for a group and deletes the File when unreferenced.
   */
  private function releaseFaceFile(int $fid, int $gid, int $count): void {
    $file = $this->entityTypeManager->getStorage('file')->load($fid);
    if (!$file instanceof FileInterface) {
      return;
    }

    if (!$this->isGroupFontUri((string) $file->getFileUri(), $gid)) {
      $this->logger->warning('Refused to release or delete non-font file @fid (@uri) for group @gid.', [
        '@fid' => $fid,
        '@uri' => $file->getFileUri(),
        '@gid' => $gid,
      ]);
      return;
    }

    $this->fileUsage->delete($file, 'markaspot_nuxt', 'group', (string) $gid, $count);
    if ($this->fileUsage->listUsage($file) === []) {
      try {
        $file->delete();
      }
      catch (\Throwable $e) {
        $this->logger->warning('Could not delete unreferenced font file @fid for group @gid: @message', [
          '@fid' => $fid,
          '@gid' => $gid,
          '@message' => $e->getMessage(),
        ]);
      }
    }
  }

  /**
   * Writes structured theme.fonts into field_nuxt_config and saves the group.
   */
  private function persistFonts(GroupInterface $group, array $fonts, ?callable $groupSaver = NULL): void {
    $target = $group->isDefaultTranslation() ? $group : $group->getUntranslated();
    $config = $this->readNuxtConfig($target);

    $isEmpty = $fonts['heading']['family'] === ''
      && $fonts['heading']['faces'] === []
      && $fonts['body']['family'] === ''
      && $fonts['body']['faces'] === [];

    if ($isEmpty) {
      if (isset($config['theme']) && is_array($config['theme'])) {
        unset($config['theme']['fonts']);
        if ($config['theme'] === []) {
          unset($config['theme']);
        }
      }
    }
    else {
      if (!isset($config['theme']) || !is_array($config['theme'])) {
        $config['theme'] = [];
      }
      $config['theme']['fonts'] = $fonts;
    }

    $target->set('field_nuxt_config', json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    if ($groupSaver !== NULL) {
      $groupSaver($target);
    }
    else {
      $target->save();
    }
  }

  /**
   * Reads decoded field_nuxt_config from the untranslated group.
   */
  private function readNuxtConfig(GroupInterface $group): array {
    $source = $group->isDefaultTranslation() ? $group : $group->getUntranslated();
    if ($source->hasField('field_nuxt_config') && !$source->get('field_nuxt_config')->isEmpty()) {
      $decoded = json_decode((string) $source->get('field_nuxt_config')->value, TRUE);
      if (is_array($decoded)) {
        return $decoded;
      }
    }
    return [];
  }

  /**
   * Finds the index of a face matching weight and style.
   */
  private function findFaceIndex(array $faces, int $weight, string $style): ?int {
    foreach ($faces as $index => $face) {
      if ((int) $face['weight'] === $weight && $face['style'] === $style) {
        return $index;
      }
    }
    return NULL;
  }

  /**
   * Sorts faces deterministically by weight ascending, then style ascending.
   */
  private function sortFaces(array $faces): array {
    usort($faces, static function (array $a, array $b): int {
      $weightCmp = (int) $a['weight'] <=> (int) $b['weight'];
      if ($weightCmp !== 0) {
        return $weightCmp;
      }
      return strcmp((string) $a['style'], (string) $b['style']);
    });
    return array_values($faces);
  }

}
