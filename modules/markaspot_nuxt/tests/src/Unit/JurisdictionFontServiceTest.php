<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_nuxt\Unit;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\StreamWrapper\StreamWrapperInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\file\FileInterface;
use Drupal\file\FileRepositoryInterface;
use Drupal\file\FileUsage\FileUsageInterface;
use Drupal\group\Entity\GroupInterface;
use Drupal\markaspot_nuxt\Exception\FontStorageUnavailableException;
use Drupal\markaspot_nuxt\Service\JurisdictionFontService;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

require_once dirname(__DIR__, 3) . '/src/Exception/FontStorageUnavailableException.php';
require_once dirname(__DIR__, 3) . '/src/Service/JurisdictionFontService.php';

/**
 * Unit tests for JurisdictionFontService.
 */
#[CoversClass(JurisdictionFontService::class)]
#[Group('markaspot_nuxt')]
final class JurisdictionFontServiceTest extends UnitTestCase {

  /**
   * The mocked entity type manager.
   */
  private EntityTypeManagerInterface $entityTypeManager;

  /**
   * The mocked file storage.
   */
  private EntityStorageInterface $fileStorage;

  /**
   * The mocked stream wrapper manager.
   */
  private StreamWrapperManagerInterface $streamWrapperManager;

  /**
   * The mocked file system.
   */
  private FileSystemInterface $fileSystem;

  /**
   * The mocked file repository.
   */
  private FileRepositoryInterface $fileRepository;

  /**
   * The mocked file usage service.
   */
  private FileUsageInterface $fileUsage;

  /**
   * The mocked logger.
   */
  private LoggerInterface $logger;

  /**
   * The service under test.
   */
  private JurisdictionFontService $service;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->fileStorage = $this->createMock(EntityStorageInterface::class);
    $this->entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $this->entityTypeManager->method('getStorage')
      ->with('file')
      ->willReturn($this->fileStorage);

    $this->streamWrapperManager = $this->createMock(StreamWrapperManagerInterface::class);
    $this->fileSystem = $this->createMock(FileSystemInterface::class);
    $this->fileRepository = $this->createMock(FileRepositoryInterface::class);
    $this->fileUsage = $this->createMock(FileUsageInterface::class);
    $this->logger = $this->createMock(LoggerInterface::class);

    $this->service = new JurisdictionFontService(
      $this->entityTypeManager,
      $this->streamWrapperManager,
      $this->fileSystem,
      $this->fileRepository,
      $this->fileUsage,
      $this->logger,
    );
  }

  /**
   * Builds synthetic WOFF2 bytes for testing header and size rules.
   */
  private function buildWoff2(
    int $actualLength = 48,
    ?int $declaredLength = NULL,
    int $numTables = 1,
    int $reserved = 0,
    string $signature = 'wOF2',
    string $fillByte = "\x00",
  ): string {
    $declaredLength ??= $actualLength;
    $header = $signature
      . pack('N', 0x00010000)
      . pack('N', $declaredLength)
      . pack('n', $numTables)
      . pack('n', $reserved);
    if ($actualLength <= strlen($header)) {
      return substr($header, 0, $actualLength);
    }
    return $header . str_repeat($fillByte, $actualLength - strlen($header));
  }

  /**
   * Creates a mutable group mock backed by an array of field values.
   */
  private function createMutableGroup(array &$fields, int $id = 14, bool $throwOnSave = FALSE): GroupInterface {
    $group = $this->createMock(GroupInterface::class);
    $group->method('id')->willReturn((string) $id);
    $group->method('bundle')->willReturn('jur');
    $group->method('isPublished')->willReturn(TRUE);
    $group->method('isDefaultTranslation')->willReturn(TRUE);
    $group->method('hasField')
      ->willReturnCallback(static fn(string $name): bool => array_key_exists($name, $fields));
    $group->method('get')
      ->willReturnCallback(static function (string $name) use (&$fields) {
        $value = $fields[$name] ?? NULL;
        return new class ($value) {

          /**
           * The field value.
           */
          public mixed $value;

          /**
           * Constructs a field item stub.
           */
          public function __construct(mixed $value) {
            $this->value = $value;
          }

          /**
           * Returns whether the field is empty.
           */
          public function isEmpty(): bool {
            return $this->value === NULL || $this->value === '';
          }

        };
      });
    $group->method('set')
      ->willReturnCallback(static function (string $name, mixed $value) use (&$fields, $group): GroupInterface {
        $fields[$name] = $value;
        return $group;
      });
    if ($throwOnSave) {
      $group->method('save')->willThrowException(new \RuntimeException('DB failure'));
    }
    else {
      $group->method('save')->willReturn(2);
    }
    return $group;
  }

  /**
   * Creates a mock File entity.
   */
  private function createMockFile(int $fid, string $uri, string $mime = 'font/woff2', bool $permanent = TRUE): FileInterface {
    $file = $this->createMock(FileInterface::class);
    $file->method('id')->willReturn((string) $fid);
    $file->method('getFileUri')->willReturn($uri);
    $file->method('getMimeType')->willReturn($mime);
    $file->method('isPermanent')->willReturn($permanent);
    $file->method('getCacheContexts')->willReturn([]);
    $file->method('getCacheTags')->willReturn(['file:' . $fid]);
    $file->method('getCacheMaxAge')->willReturn(-1);
    return $file;
  }

  /**
   * Tests validateWoff2Bytes() binary checks.
   */
  #[DataProvider('woff2BytesProvider')]
  public function testValidateWoff2Bytes(string $bytes, ?string $expectedSubstring): void {
    $result = $this->service->validateWoff2Bytes($bytes);
    if ($expectedSubstring === NULL) {
      $this->assertNull($result);
    }
    else {
      $this->assertNotNull($result);
      $this->assertStringContainsString($expectedSubstring, $result);
    }
  }

  /**
   * Data provider for WOFF2 binary validation.
   */
  public static function woff2BytesProvider(): array {
    $make = static function (
      int $actualLength = 48,
      ?int $declaredLength = NULL,
      int $numTables = 1,
      int $reserved = 0,
      string $signature = 'wOF2',
    ): string {
      $declaredLength ??= $actualLength;
      $header = $signature
        . pack('N', 0x00010000)
        . pack('N', $declaredLength)
        . pack('n', $numTables)
        . pack('n', $reserved);
      if ($actualLength <= strlen($header)) {
        return substr($header, 0, $actualLength);
      }
      return $header . str_repeat("\x00", $actualLength - strlen($header));
    };

    return [
      'valid minimal 48 bytes' => [$make(48), NULL],
      'valid max 512 KB' => [$make(524288), NULL],
      'empty bytes' => ['', 'empty'],
      '47 bytes too short' => [$make(47), 'too short'],
      '524289 bytes oversized' => [$make(524289), '512 KB'],
      'woff1 rejected' => [$make(48, 48, 1, 0, 'wOFF'), 'signature'],
      'otf rejected' => [$make(48, 48, 1, 0, 'OTTO'), 'signature'],
      'ttf rejected' => [$make(48, 48, 1, 0, "\x00\x01\x00\x00"), 'signature'],
      'truncated length mismatch' => [$make(48, 100), 'length header'],
      'trailing polyglot payload' => [$make(64, 48), 'length header'],
      'zero numTables' => [$make(48, 48, 0), 'numTables'],
      'nonzero reserved' => [$make(48, 48, 1, 1), 'reserved'],
    ];
  }

  /**
   * Tests family, weight, style, and slot validation helpers.
   */
  public function testFieldValidators(): void {
    $this->assertNull($this->service->validateSlot('heading'));
    $this->assertNull($this->service->validateSlot('body'));
    $this->assertNotNull($this->service->validateSlot('footer'));

    $this->assertNull($this->service->validateFamily('Overpass'));
    $this->assertNull($this->service->validateFamily('  Civic Sans 01  '));
    $this->assertNull($this->service->validateFamily(str_repeat('A', 64)));
    $this->assertNotNull($this->service->validateFamily(''));
    $this->assertNull($this->service->validateFamily('', TRUE));
    $this->assertNotNull($this->service->validateFamily('Overpass, sans-serif'));
    $this->assertNotNull($this->service->validateFamily('Font-Name'));
    $this->assertNotNull($this->service->validateFamily(str_repeat('A', 65)));

    $this->assertSame(400, $this->service->normalizeWeight(400));
    $this->assertSame(700, $this->service->normalizeWeight('700'));
    $this->assertNull($this->service->normalizeWeight(450));
    $this->assertNull($this->service->normalizeWeight(1000));
    $this->assertNull($this->service->normalizeWeight(TRUE));
    $this->assertNull($this->service->normalizeWeight('bold'));

    $this->assertNull($this->service->validateStyle('normal'));
    $this->assertNull($this->service->validateStyle('italic'));
    $this->assertNotNull($this->service->validateStyle('oblique'));
  }

  /**
   * Tests importFace() fails closed with 503 exception if private:// missing.
   */
  public function testImportFaceFailsClosedWithoutPrivateScheme(): void {
    $fields = ['field_nuxt_config' => '{}', 'field_slug' => 'demo-city'];
    $group = $this->createMutableGroup($fields);

    $this->streamWrapperManager->method('getViaScheme')->with('private')->willReturn(FALSE);
    $this->fileSystem->expects($this->never())->method('realpath');
    $this->fileRepository->expects($this->never())->method('writeData');

    $this->expectException(FontStorageUnavailableException::class);
    $this->service->importFace($group, 'heading', 'Overpass', 400, 'normal', $this->buildWoff2(48));
  }

  /**
   * Tests max 4 faces per slot and atomic replacement of an existing tuple.
   */
  public function testImportFaceSlotLimitAndAtomicReplacement(): void {
    $wrapper = $this->createMock(StreamWrapperInterface::class);
    $this->streamWrapperManager->method('getViaScheme')->with('private')->willReturn($wrapper);
    $this->fileSystem->method('prepareDirectory')->willReturn(TRUE);
    $this->fileSystem->expects($this->never())->method('realpath');

    $bytes1 = $this->buildWoff2(48, NULL, 1, 0, 'wOF2', "\x01");
    $bytes2 = $this->buildWoff2(48, NULL, 1, 0, 'wOF2', "\x02");
    $bytes3 = $this->buildWoff2(48, NULL, 1, 0, 'wOF2', "\x03");
    $bytes4 = $this->buildWoff2(48, NULL, 1, 0, 'wOF2', "\x04");
    $bytes5 = $this->buildWoff2(48, NULL, 1, 0, 'wOF2', "\x05");
    $bytesReplace = $this->buildWoff2(48, NULL, 1, 0, 'wOF2', "\x06");

    $hash1 = hash('sha256', $bytes1);
    $hashReplace = hash('sha256', $bytesReplace);

    $oldFile = $this->createMockFile(101, "private://jurisdictions/14/fonts/{$hash1}.woff2");
    $oldFile->expects($this->once())->method('delete');

    $fileMap = [
      $bytes1 => $oldFile,
      $bytes2 => $this->createMockFile(102, 'private://jurisdictions/14/fonts/' . hash('sha256', $bytes2) . '.woff2'),
      $bytes3 => $this->createMockFile(103, 'private://jurisdictions/14/fonts/' . hash('sha256', $bytes3) . '.woff2'),
      $bytes4 => $this->createMockFile(104, 'private://jurisdictions/14/fonts/' . hash('sha256', $bytes4) . '.woff2'),
      $bytesReplace => $this->createMockFile(106, "private://jurisdictions/14/fonts/{$hashReplace}.woff2"),
    ];

    $this->fileRepository->method('loadByUri')->willReturn(NULL);
    $this->fileRepository->method('writeData')
      ->willReturnCallback(static fn(string $data, string $uri, FileExists $exists): FileInterface => $fileMap[$data]);

    $this->fileStorage->method('load')->willReturnCallback(static fn($fid) => (int) $fid === 101 ? $oldFile : NULL);
    $this->fileUsage->method('listUsage')->with($oldFile)->willReturn([]);
    $this->fileUsage->expects($this->once())->method('delete')->with($oldFile, 'markaspot_nuxt', 'group', '14', 1);

    $fields = ['field_nuxt_config' => '{}', 'field_slug' => 'demo-city'];
    $group = $this->createMutableGroup($fields);

    $this->service->importFace($group, 'heading', 'Overpass', 300, 'normal', $bytes1);
    $this->service->importFace($group, 'heading', 'Overpass', 400, 'normal', $bytes2);
    $this->service->importFace($group, 'heading', 'Overpass', 600, 'normal', $bytes3);
    $this->service->importFace($group, 'heading', 'Overpass', 700, 'normal', $bytes4);

    // 5th distinct weight must fail.
    try {
      $this->service->importFace($group, 'heading', 'Overpass', 800, 'normal', $bytes5);
      $this->fail('Expected InvalidArgumentException on 5th face.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertStringContainsString('Maximum of 4', $e->getMessage());
    }

    // Replacing existing (300, normal) succeeds and cleans up old file 101.
    $result = $this->service->importFace($group, 'heading', 'Overpass', 300, 'normal', $bytesReplace);
    $this->assertCount(4, $result['heading']['faces']);
    $this->assertSame($hashReplace, $result['heading']['faces'][0]['hash']);
    $this->assertArrayNotHasKey('fid', $result['heading']['faces'][0]);
  }

  /**
   * Tests importFace() rolls back file usage and entity when group save fails.
   */
  public function testImportFaceRollsBackOnGroupSaveFailure(): void {
    $wrapper = $this->createMock(StreamWrapperInterface::class);
    $this->streamWrapperManager->method('getViaScheme')->with('private')->willReturn($wrapper);
    $this->fileSystem->method('prepareDirectory')->willReturn(TRUE);

    $bytes = $this->buildWoff2(48);
    $hash = hash('sha256', $bytes);
    $newFile = $this->createMockFile(201, "private://jurisdictions/14/fonts/{$hash}.woff2");
    $newFile->expects($this->once())->method('delete');

    $this->fileRepository->method('loadByUri')->willReturn(NULL);
    $this->fileRepository->method('writeData')->willReturn($newFile);
    $this->fileUsage->expects($this->once())->method('add')->with($newFile, 'markaspot_nuxt', 'group', '14', 1);
    $this->fileUsage->expects($this->once())->method('delete')->with($newFile, 'markaspot_nuxt', 'group', '14', 1);
    $this->fileUsage->method('listUsage')->with($newFile)->willReturn([]);

    $fields = ['field_nuxt_config' => '{}'];
    $group = $this->createMutableGroup($fields, 14, TRUE);

    $this->expectException(\RuntimeException::class);
    $this->service->importFace($group, 'heading', 'Overpass', 400, 'normal', $bytes);
  }

  /**
   * Tests shared-family invariant across setFamily, deleteFace, and clearSlot.
   */
  public function testSharedFamilyEmptyFacesInvariant(): void {
    $wrapper = $this->createMock(StreamWrapperInterface::class);
    $this->streamWrapperManager->method('getViaScheme')->with('private')->willReturn($wrapper);
    $this->fileSystem->method('prepareDirectory')->willReturn(TRUE);

    $bytes = $this->buildWoff2(48);
    $hash = hash('sha256', $bytes);
    $file = $this->createMockFile(301, "private://jurisdictions/14/fonts/{$hash}.woff2");
    $file->expects($this->once())->method('delete');

    $this->fileRepository->method('loadByUri')->willReturn(NULL);
    $this->fileRepository->method('writeData')->willReturn($file);
    $this->fileStorage->method('load')->with(301)->willReturn($file);
    $this->fileUsage->method('listUsage')->with($file)->willReturn([]);

    $fields = ['field_nuxt_config' => '{}', 'field_slug' => 'shared-city'];
    $group = $this->createMutableGroup($fields);

    // Setting empty heading family before body has faces must fail.
    try {
      $this->service->setFamily($group, 'heading', 'Brand Sans');
      $this->fail('Expected InvalidArgumentException.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertStringContainsString('only reference', $e->getMessage());
    }

    // Import body face, then share family onto heading.
    $this->service->importFace($group, 'body', 'Brand Sans', 400, 'normal', $bytes);
    $mgmt = $this->service->setFamily($group, 'heading', 'Brand Sans');
    $this->assertSame('Brand Sans', $mgmt['heading']['family']);
    $this->assertSame([], $mgmt['heading']['faces']);

    // Cannot clear body family while body has faces.
    try {
      $this->service->setFamily($group, 'body', '');
      $this->fail('Expected InvalidArgumentException.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertStringContainsString('Cannot clear', $e->getMessage());
    }

    // Deleting the last face on body must also clear shared empty
    // heading.family.
    $afterDelete = $this->service->deleteFace($group, 'body', 400, 'normal');
    $this->assertNotNull($afterDelete);
    $this->assertSame('', $afterDelete['body']['family']);
    $this->assertSame([], $afterDelete['body']['faces']);
    $this->assertSame('', $afterDelete['heading']['family']);
  }

  /**
   * Tests buildPublicThemeFonts() omits internal fields and uses slug fallback.
   */
  public function testBuildPublicThemeFontsContract(): void {
    $hash = str_repeat('a', 64);
    $file = $this->createMockFile(55, "private://jurisdictions/14/fonts/{$hash}.woff2");
    $this->fileStorage->method('load')->with(55)->willReturn($file);

    $config = [
      'theme' => [
        'fonts' => [
          'heading' => [
            'family' => 'Brand Sans',
            'faces' => [],
          ],
          'body' => [
            'family' => 'Brand Sans',
            'faces' => [
              [
                'hash' => $hash,
                'fid' => 55,
                'weight' => 400,
                'style' => 'normal',
                'size' => 1234,
              ],
            ],
          ],
        ],
      ],
    ];

    // 1. Canonical field_slug used when non-empty.
    $fieldsWithSlug = [
      'field_slug' => 'my-city',
      'field_nuxt_config' => json_encode($config),
    ];
    $groupWithSlug = $this->createMutableGroup($fieldsWithSlug, 14);
    $cacheMetadata = new CacheableMetadata();
    $public = $this->service->buildPublicThemeFonts($groupWithSlug, $cacheMetadata);

    $this->assertIsArray($public);
    $this->assertSame('Brand Sans', $public['heading']['family']);
    $this->assertSame([], $public['heading']['faces']);
    $this->assertSame('/api/jurisdictions/my-city/fonts/' . $hash . '.woff2', $public['body']['faces'][0]['url']);
    $this->assertArrayNotHasKey('fid', $public['body']['faces'][0]);
    $this->assertArrayNotHasKey('size', $public['body']['faces'][0]);
    $this->assertContains('file:55', $cacheMetadata->getCacheTags());

    // 2. Fallback to numeric ID when field_slug is empty.
    $fieldsWithoutSlug = [
      'field_slug' => '',
      'field_nuxt_config' => json_encode($config),
    ];
    $groupWithoutSlug = $this->createMutableGroup($fieldsWithoutSlug, 14);
    $cacheMetadata2 = new CacheableMetadata();
    $publicFallback = $this->service->buildPublicThemeFonts($groupWithoutSlug, $cacheMetadata2);
    $this->assertSame('/api/jurisdictions/14/fonts/' . $hash . '.woff2', $publicFallback['body']['faces'][0]['url']);

    // 3. Legacy string theme.fonts is ignored.
    $legacyFields = [
      'field_slug' => 'legacy-city',
      'field_nuxt_config' => json_encode([
        'theme' => ['fonts' => ['heading' => 'Overpass', 'body' => 'PT Serif']],
      ]),
    ];
    $legacyGroup = $this->createMutableGroup($legacyFields, 14);
    $this->assertNull($this->service->buildPublicThemeFonts($legacyGroup, new CacheableMetadata()));
  }

  /**
   * Tests releaseFaceFile() refuses files outside the group's private font dir.
   */
  public function testReleaseFaceFileRefusesForeignUri(): void {
    $hash = str_repeat('b', 64);
    $foreignFile = $this->createMockFile(777, 'private://service_requests/citizen-photo.jpg', 'image/jpeg');
    $foreignFile->expects($this->never())->method('delete');
    $otherGroupFile = $this->createMockFile(778, "private://jurisdictions/99/fonts/{$hash}.woff2");
    $otherGroupFile->expects($this->never())->method('delete');

    $this->fileStorage->method('load')
      ->willReturnCallback(static fn($fid) => match ((int) $fid) {
        777 => $foreignFile,
        778 => $otherGroupFile,
        default => NULL,
      });
    $this->fileUsage->expects($this->never())->method('delete');

    $fields = [
      'field_slug' => 'demo-city',
      'field_nuxt_config' => json_encode([
        'theme' => [
          'fonts' => [
            'heading' => [
              'family' => 'Civic Sans',
              'faces' => [
                ['hash' => $hash, 'fid' => 777, 'weight' => 400, 'style' => 'normal', 'size' => 128],
                ['hash' => $hash, 'fid' => 778, 'weight' => 700, 'style' => 'normal', 'size' => 128],
              ],
            ],
          ],
        ],
      ]),
    ];
    $group = $this->createMutableGroup($fields, 14);

    $this->service->clearSlot($group, 'heading');
    $this->service->cleanupGroupFonts($group);
  }

  /**
   * Tests per-group lock acquisition, loadUnchanged() refresh, and 409.
   */
  public function testGroupConfigLockRefreshesAndThrowsOnContention(): void {
    $wrapper = $this->createMock(StreamWrapperInterface::class);
    $this->streamWrapperManager->method('getViaScheme')->with('private')->willReturn($wrapper);
    $this->fileSystem->method('prepareDirectory')->willReturn(TRUE);

    $bytesHeading = $this->buildWoff2(48, NULL, 1, 0, 'wOF2', "\x11");
    $hashHeading = hash('sha256', $bytesHeading);
    $bytesBody = $this->buildWoff2(48, NULL, 1, 0, 'wOF2', "\x22");
    $hashBody = hash('sha256', $bytesBody);

    $bodyFile = $this->createMockFile(402, "private://jurisdictions/14/fonts/{$hashBody}.woff2");
    $this->fileRepository->method('loadByUri')->willReturn(NULL);
    $this->fileRepository->method('writeData')->willReturn($bodyFile);

    // Caller holds a stale group without the heading face, while storage
    // already contains a concurrently uploaded heading face.
    $staleFields = ['field_nuxt_config' => '{}', 'field_slug' => 'demo-city'];
    $staleGroup = $this->createMutableGroup($staleFields, 14);

    $freshFields = [
      'field_slug' => 'demo-city',
      'field_nuxt_config' => json_encode([
        'theme' => [
          'primary' => 'emerald',
          'fonts' => [
            'heading' => [
              'family' => 'Civic Heading',
              'faces' => [
                ['hash' => $hashHeading, 'fid' => 401, 'weight' => 700, 'style' => 'normal', 'size' => 48],
              ],
            ],
          ],
        ],
      ]),
    ];
    $freshGroup = $this->createMutableGroup($freshFields, 14);

    $groupStorage = $this->createMock(EntityStorageInterface::class);
    $groupStorage->expects($this->once())->method('loadUnchanged')->with(14)->willReturn($freshGroup);

    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')->willReturnCallback(
      fn(string $type) => $type === 'group' ? $groupStorage : $this->fileStorage
    );

    $lock = $this->createMock(LockBackendInterface::class);
    $lock->expects($this->once())->method('acquire')->with('markaspot_nuxt_config_14', 15.0)->willReturn(TRUE);
    $lock->expects($this->once())->method('release')->with('markaspot_nuxt_config_14');

    $lockedService = new JurisdictionFontService(
      $entityTypeManager,
      $this->streamWrapperManager,
      $this->fileSystem,
      $this->fileRepository,
      $this->fileUsage,
      $this->logger,
      $lock,
    );

    $result = $lockedService->importFace($staleGroup, 'body', 'Civic Body', 400, 'normal', $bytesBody);
    $this->assertSame('Civic Heading', $result['heading']['family']);
    $this->assertCount(1, $result['heading']['faces']);
    $this->assertSame('Civic Body', $result['body']['family']);
    $this->assertCount(1, $result['body']['faces']);

    // Verify lock contention fails with ConflictHttpException (409).
    $busyLock = $this->createMock(LockBackendInterface::class);
    $busyLock->method('acquire')->willReturn(FALSE);
    $busyLock->expects($this->once())->method('wait')->with('markaspot_nuxt_config_14', 5);
    $busyLock->expects($this->never())->method('release');

    $busyService = new JurisdictionFontService(
      $entityTypeManager,
      $this->streamWrapperManager,
      $this->fileSystem,
      $this->fileRepository,
      $this->fileUsage,
      $this->logger,
      $busyLock,
    );

    $this->expectException(ConflictHttpException::class);
    $busyService->importFace($staleGroup, 'body', 'Civic Body', 400, 'normal', $bytesBody);
  }

}
