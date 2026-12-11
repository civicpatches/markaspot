<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_nuxt\Kernel;

use Consolidation\AnnotatedCommand\AnnotatedCommandFactory;
use Consolidation\OutputFormatters\FormatterManager;
use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\StreamWrapper\PrivateStream;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupInterface;
use Drupal\group\Entity\GroupRole;
use Drupal\group\Entity\GroupType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\markaspot_nuxt\Drush\Commands\FontCommands;
use Drupal\markaspot_nuxt\Service\JurisdictionFontService;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Verifies WOFF2 font delivery, management access/CSRF, cleanup, and Drush.
 */
#[PhpUnitGroup('markaspot_nuxt')]
#[RunTestsInSeparateProcesses]
final class JurisdictionFontKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'options',
    'node',
    'taxonomy',
    'file',
    'language',
    'entity',
    'flexible_permissions',
    'group',
    'gnode',
    'markaspot_group',
    'markaspot_nuxt',
  ];

  /**
   * First jurisdiction group.
   */
  private GroupInterface $groupA;

  /**
   * Second jurisdiction group.
   */
  private GroupInterface $groupB;

  /**
   * Unpublished jurisdiction group.
   */
  private GroupInterface $unpublishedGroup;

  /**
   * Non-jurisdiction organisation group.
   */
  private GroupInterface $orgGroup;

  /**
   * Tenant admin for group A.
   */
  private UserInterface $tenantAdminA;

  /**
   * Tenant admin for group B (outsider to group A).
   */
  private UserInterface $outsider;

  /**
   * The jurisdiction font service under test.
   */
  private JurisdictionFontService $fontService;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->setParameter('install_profile', NULL);
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
    $container->register('stream_wrapper.private', PrivateStream::class)
      ->addTag('stream_wrapper', ['scheme' => 'private']);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    foreach (['user', 'node', 'file', 'taxonomy_term', 'group', 'group_relationship', 'group_config_wrapper'] as $entityType) {
      $this->installEntitySchema($entityType);
    }
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('node', ['node_access']);
    $this->installConfig([
      'system',
      'user',
      'field',
      'filter',
      'node',
      'file',
      'group',
      'language',
    ]);

    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
    if (!is_dir($this->siteDirectory . '/private')) {
      mkdir($this->siteDirectory . '/private', 0777, TRUE);
    }
    $this->container->get('stream_wrapper_manager')->register();

    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    User::create([
      'uid' => 1,
      'name' => 'superadmin',
      'mail' => 'admin@example.test',
      'status' => 1,
    ])->save();

    NodeType::create(['type' => 'service_request', 'name' => 'Service Request'])->save();
    Vocabulary::create(['vid' => 'service_category', 'name' => 'Service Category'])->save();
    Vocabulary::create(['vid' => 'service_status', 'name' => 'Service Status'])->save();
    Vocabulary::create(['vid' => 'district', 'name' => 'District'])->save();
    Vocabulary::create(['vid' => 'sublocality', 'name' => 'Sublocality'])->save();

    GroupType::create(['id' => 'jur', 'label' => 'Jurisdiction'])->save();
    GroupType::create(['id' => 'org', 'label' => 'Organisation'])->save();

    GroupRole::create([
      'id' => 'jur-tenant_admin',
      'label' => 'Tenant Admin',
      'group_type' => 'jur',
      'scope' => 'individual',
    ])->save();

    $relationshipStorage = $this->container->get('entity_type.manager')->getStorage('group_relationship_type');
    foreach (['group_membership'] as $pluginId) {
      if (!$relationshipStorage->load('jur-' . $pluginId)) {
        $relationshipStorage->createFromPlugin(GroupType::load('jur'), $pluginId)->save();
      }
    }

    $this->createField('user', 'user', 'field_all_groups_member', 'boolean');
    $this->createField('group', 'jur', 'field_slug', 'string');
    $this->createField('group', 'jur', 'field_nuxt_config', 'text_long');
    $this->createField('group', 'jur', 'field_custom_css', 'text_long');
    $this->createField('group', 'jur', 'field_parent_jurisdiction', 'entity_reference', ['target_type' => 'group']);
    $this->createField('group', 'org', 'field_slug', 'string');
    $this->createField('group', 'org', 'field_nuxt_config', 'text_long');
    $this->createField('taxonomy_term', 'service_category', 'field_jurisdiction', 'entity_reference', ['target_type' => 'group']);
    $this->createField('taxonomy_term', 'service_status', 'field_jurisdiction', 'entity_reference', ['target_type' => 'group']);
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();

    $anonymousRole = Role::load('anonymous') ?: Role::create(['id' => 'anonymous', 'label' => 'Anonymous']);
    $anonymousRole->grantPermission('access content')->save();

    $authenticatedRole = Role::load('authenticated') ?: Role::create([
      'id' => 'authenticated',
      'label' => 'Authenticated',
    ]);
    $authenticatedRole->grantPermission('access content')->save();

    $tenantAdminRole = Role::create(['id' => 'tenant_admin', 'label' => 'Tenant Admin']);
    $tenantAdminRole->grantPermission('access content')->save();

    $this->groupA = Group::create([
      'type' => 'jur',
      'label' => 'Alpha City',
      'field_slug' => 'alpha-city',
      'status' => 1,
    ]);
    $this->groupA->save();

    $this->groupB = Group::create([
      'type' => 'jur',
      'label' => 'Beta Town',
      'field_slug' => 'beta-town',
      'status' => 1,
    ]);
    $this->groupB->save();

    $this->unpublishedGroup = Group::create([
      'type' => 'jur',
      'label' => 'Hidden Town',
      'field_slug' => 'hidden-town',
      'status' => 0,
    ]);
    $this->unpublishedGroup->save();

    $this->orgGroup = Group::create([
      'type' => 'org',
      'label' => 'Internal Org',
      'field_slug' => 'internal-org',
      'status' => 1,
    ]);
    $this->orgGroup->save();

    $this->tenantAdminA = User::create([
      'name' => 'tenant_alpha',
      'mail' => 'alpha@example.test',
      'status' => 1,
      'roles' => ['tenant_admin'],
    ]);
    $this->tenantAdminA->save();
    $this->groupA->addMember($this->tenantAdminA, ['group_roles' => ['jur-tenant_admin']]);

    $this->outsider = User::create([
      'name' => 'outsider_user',
      'mail' => 'outsider@example.test',
      'status' => 1,
      'roles' => ['tenant_admin'],
    ]);
    $this->outsider->save();
    $this->groupB->addMember($this->outsider, ['group_roles' => ['jur-tenant_admin']]);

    $this->config('markaspot_nuxt.settings')->set('pro_enabled', TRUE)->save();

    $this->fontService = $this->container->get('markaspot_nuxt.jurisdiction_font_service');
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Tests public WOFF2 delivery 200/404, tampered fid, and /system/files 403.
   */
  public function testPublicFontDeliveryAndSecurityBoundaries(): void {
    $bytesA = $this->buildWoff2(128, "\x11");
    $hashA = hash('sha256', $bytesA);
    $bytesB = $this->buildWoff2(160, "\x22");
    $hashB = hash('sha256', $bytesB);

    $this->fontService->importFace($this->groupA, 'heading', 'Alpha Sans', 600, 'normal', $bytesA);
    $this->fontService->importFace($this->groupB, 'body', 'Beta Serif', 400, 'normal', $bytesB);

    $this->groupA = $this->reloadGroup($this->groupA);
    $this->groupB = $this->reloadGroup($this->groupB);

    // 1. Valid delivery via slug and numeric ID.
    foreach (['alpha-city', (string) $this->groupA->id()] as $jurParam) {
      $response = $this->handleHttp(Request::create("/api/jurisdictions/{$jurParam}/fonts/{$hashA}.woff2", 'GET'));
      $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
      $this->assertSame($bytesA, $response->getContent());
      $this->assertSame('font/woff2', $response->headers->get('Content-Type'));
      $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
      $cacheControl = (string) $response->headers->get('Cache-Control');
      $this->assertStringContainsString('public', $cacheControl);
      $this->assertStringContainsString('max-age=31536000', $cacheControl);
      $this->assertStringContainsString('immutable', $cacheControl);
      $this->assertSame('0', $response->headers->get('X-Accel-Expires'));
      $this->assertNull($response->headers->get('Access-Control-Allow-Origin'));
      $this->assertSame([], $response->headers->getCookies());
    }

    // 2. Fail-closed 404 cases.
    $unknownHash = str_repeat('f', 64);
    $failCases = [
      'unknown jurisdiction' => "/api/jurisdictions/does-not-exist/fonts/{$hashA}.woff2",
      'unpublished jurisdiction' => "/api/jurisdictions/hidden-town/fonts/{$hashA}.woff2",
      'wrong bundle org' => "/api/jurisdictions/internal-org/fonts/{$hashA}.woff2",
      'unregistered hash' => "/api/jurisdictions/alpha-city/fonts/{$unknownHash}.woff2",
      'cross-tenant hash on wrong group' => "/api/jurisdictions/alpha-city/fonts/{$hashB}.woff2",
    ];
    foreach ($failCases as $label => $uri) {
      $failResponse = $this->handleHttp(Request::create($uri, 'GET'));
      $this->assertSame(404, $failResponse->getStatusCode(), $label);
      $this->assertStringContainsString('no-store', (string) $failResponse->headers->get('Cache-Control'), $label);
      $this->assertSame('0', $failResponse->headers->get('X-Accel-Expires'), $label);
      $this->assertSame('Not Found', $failResponse->getContent(), $label);
    }

    // 2b. On-disk WOFF2 content modified after registration (hash mismatch)
    // must fail closed with 404.
    $diskPathA = $this->siteDirectory . '/private/jurisdictions/' . $this->groupA->id() . '/fonts/' . $hashA . '.woff2';
    file_put_contents($diskPathA, $this->buildWoff2(128, "\x99"));
    $mismatchResponse = $this->handleHttp(Request::create("/api/jurisdictions/alpha-city/fonts/{$hashA}.woff2", 'GET'));
    $this->assertSame(404, $mismatchResponse->getStatusCode());
    $this->assertStringContainsString('no-store', (string) $mismatchResponse->headers->get('Cache-Control'));
    file_put_contents($diskPathA, $bytesA);

    // 3. Tampered fid in Group A pointing to Group B's File must still 404.
    $configA = json_decode((string) $this->groupA->get('field_nuxt_config')->value, TRUE);
    $configB = json_decode((string) $this->groupB->get('field_nuxt_config')->value, TRUE);
    $fidB = $configB['theme']['fonts']['body']['faces'][0]['fid'];
    $configA['theme']['fonts']['heading']['faces'][0] = [
      'hash' => $hashB,
      'fid' => $fidB,
      'weight' => 400,
      'style' => 'normal',
      'size' => strlen($bytesB),
    ];
    $this->groupA->set('field_nuxt_config', json_encode($configA));
    $this->groupA->save();

    $tamperedResponse = $this->handleHttp(Request::create("/api/jurisdictions/alpha-city/fonts/{$hashB}.woff2", 'GET'));
    $this->assertSame(404, $tamperedResponse->getStatusCode());
    $this->assertStringContainsString('no-store', (string) $tamperedResponse->headers->get('Cache-Control'));

    // 4. Direct /system/files/ request must return 403 (no hook_file_download).
    $privateFileResponse = $this->handleHttp(Request::create(
      '/system/files/jurisdictions/' . $this->groupB->id() . '/fonts/' . $hashB . '.woff2',
      'GET',
    ));
    $this->assertSame(403, $privateFileResponse->getStatusCode());

    // 5. Legacy /api/fonts.css route is removed (404).
    $legacyCssResponse = $this->handleHttp(Request::create('/api/fonts.css', 'GET'));
    $this->assertSame(404, $legacyCssResponse->getStatusCode());

    // 6. Public /api/mark-a-spot-settings emits structured theme.fonts.
    $settingsResponse = $this->handleHttp(Request::create('/api/mark-a-spot-settings?jurisdiction=beta-town', 'GET'));
    $this->assertSame(200, $settingsResponse->getStatusCode());
    $settingsBody = (string) $settingsResponse->getContent();
    $settingsData = json_decode($settingsBody, TRUE);
    $this->assertSame('Beta Serif', $settingsData['theme']['fonts']['body']['family'] ?? NULL);
    $this->assertSame("/api/jurisdictions/beta-town/fonts/{$hashB}.woff2", $settingsData['theme']['fonts']['body']['faces'][0]['url'] ?? NULL);
    $this->assertArrayNotHasKey('fid', $settingsData['theme']['fonts']['body']['faces'][0]);
    $this->assertArrayNotHasKey('size', $settingsData['theme']['fonts']['body']['faces'][0]);
    $this->assertStringNotContainsString('private://', $settingsBody);
  }

  /**
   * Tests management API accessCheck, CSRF header, and font CRUD lifecycle.
   */
  public function testManagementApiAccessCsrfAndLifecycle(): void {
    $this->container->get('session_manager.metadata_bag')->setCsrfTokenSeed('font-csrf-seed');

    $basePath = '/api/tenant-settings/' . $this->groupA->id() . '/fonts';

    // 1. Anonymous user gets 403 on GET.
    $anonGet = $this->handleHttp(Request::create($basePath, 'GET'), new AnonymousUserSession());
    $this->assertSame(403, $anonGet->getStatusCode());

    // 2. Outsider (tenant_admin of Group B) gets 403 on Group A.
    $outsiderGet = $this->handleHttp($this->createSessionRequest($basePath, 'GET', $this->outsider), $this->outsider);
    $this->assertSame(403, $outsiderGet->getStatusCode());

    // 3. Scoped tenant_admin gets 200 on GET with fonts_editable = true.
    $scopedGet = $this->handleHttp($this->createSessionRequest($basePath, 'GET', $this->tenantAdminA), $this->tenantAdminA);
    $this->assertSame(200, $scopedGet->getStatusCode());
    $scopedGetData = json_decode((string) $scopedGet->getContent(), TRUE);
    $this->assertTrue($scopedGetData['fonts_editable']);

    // 4. Cookie POST without CSRF token returns 403.
    $bytes = $this->buildWoff2(96, "\x33");
    $hash = hash('sha256', $bytes);
    $tmp = tempnam(sys_get_temp_dir(), 'woff2-test-');
    $this->assertIsString($tmp);
    file_put_contents($tmp, $bytes);
    $uploaded = new UploadedFile($tmp, 'font.woff2', 'font/woff2', NULL, TRUE);

    $noCsrfPost = $this->createSessionRequest($basePath, 'POST', $this->tenantAdminA, [
      'slot' => 'body',
      'family' => 'Alpha Sans',
      'weight' => '400',
      'style' => 'normal',
    ], ['font' => $uploaded]);
    $noCsrfResponse = $this->handleHttp($noCsrfPost, $this->tenantAdminA);
    $this->assertSame(
      403,
      $noCsrfResponse->getStatusCode(),
      'Allow=' . ($noCsrfResponse->headers->get('Allow') ?? '') . ' Body=' . $noCsrfResponse->getContent(),
    );

    // 5. Cookie POST with valid CSRF token succeeds and stores in private://.
    $validCsrf = $this->container->get('csrf_token')->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY);
    $validPost = $this->createSessionRequest($basePath, 'POST', $this->tenantAdminA, [
      'slot' => 'body',
      'family' => 'Alpha Sans',
      'weight' => '400',
      'style' => 'normal',
    ], ['font' => $uploaded], ['HTTP_X_CSRF_TOKEN' => $validCsrf]);
    $postResponse = $this->handleHttp($validPost, $this->tenantAdminA);
    $this->assertSame(200, $postResponse->getStatusCode(), $postResponse->getContent());
    $postData = json_decode((string) $postResponse->getContent(), TRUE);
    $this->assertSame('Alpha Sans', $postData['fonts']['body']['family']);
    $this->assertSame($hash, $postData['fonts']['body']['faces'][0]['hash']);
    $this->assertArrayNotHasKey('fid', $postData['fonts']['body']['faces'][0]);
    $this->assertStringNotContainsString('private://', (string) $postResponse->getContent());
    @unlink($tmp);

    // 6. Cookie PATCH without CSRF returns 403; with CSRF sets family.
    $patchPayload = json_encode(['slot' => 'heading', 'family' => 'Alpha Sans'], JSON_THROW_ON_ERROR);
    $noCsrfPatch = $this->createSessionRequest($basePath, 'PATCH', $this->tenantAdminA, [], [], [
      'CONTENT_TYPE' => 'application/json',
    ], $patchPayload);
    $this->assertSame(403, $this->handleHttp($noCsrfPatch, $this->tenantAdminA)->getStatusCode());

    $validPatch = $this->createSessionRequest($basePath, 'PATCH', $this->tenantAdminA, [], [], [
      'CONTENT_TYPE' => 'application/json',
      'HTTP_X_CSRF_TOKEN' => $validCsrf,
    ], $patchPayload);
    $patchResponse = $this->handleHttp($validPatch, $this->tenantAdminA);
    $this->assertSame(200, $patchResponse->getStatusCode());
    $patchData = json_decode((string) $patchResponse->getContent(), TRUE);
    $this->assertSame('Alpha Sans', $patchData['fonts']['heading']['family']);

    // 7. Cookie DELETE without CSRF returns 403; with CSRF deletes face.
    $deleteFacePath = "{$basePath}/body/400/normal";
    $noCsrfDelete = $this->createSessionRequest($deleteFacePath, 'DELETE', $this->tenantAdminA);
    $this->assertSame(403, $this->handleHttp($noCsrfDelete, $this->tenantAdminA)->getStatusCode());

    $validDelete = $this->createSessionRequest($deleteFacePath, 'DELETE', $this->tenantAdminA, [], [], [
      'HTTP_X_CSRF_TOKEN' => $validCsrf,
    ]);
    $deleteResponse = $this->handleHttp($validDelete, $this->tenantAdminA);
    $this->assertSame(200, $deleteResponse->getStatusCode());
    $deleteData = json_decode((string) $deleteResponse->getContent(), TRUE);
    $this->assertSame('', $deleteData['fonts']['body']['family']);
    $this->assertSame([], $deleteData['fonts']['body']['faces']);
    $this->assertSame('', $deleteData['fonts']['heading']['family']);
    $this->assertFileDoesNotExist($this->siteDirectory . '/private/jurisdictions/' . $this->groupA->id() . '/fonts/' . $hash . '.woff2');
  }

  /**
   * Tests group deletion hook removes file_usage, File entities, and files.
   */
  public function testGroupDeleteHookCleansUpFontFiles(): void {
    $bytes = $this->buildWoff2(112, "\x44");
    $hash = hash('sha256', $bytes);
    $this->fontService->importFace($this->groupA, 'heading', 'Alpha Sans', 700, 'normal', $bytes);

    $this->groupA = $this->reloadGroup($this->groupA);
    $config = json_decode((string) $this->groupA->get('field_nuxt_config')->value, TRUE);
    $fid = (int) $config['theme']['fonts']['heading']['faces'][0]['fid'];
    $privateFilePath = $this->siteDirectory . '/private/jurisdictions/' . $this->groupA->id() . '/fonts/' . $hash . '.woff2';

    $this->assertFileExists($privateFilePath);
    $this->assertNotNull(File::load($fid));

    // Also register an orphaned font file tracked only via file_usage (absent
    // from field_nuxt_config) to verify cleanupGroupFonts() removes it too.
    $orphanBytes = $this->buildWoff2(112, "\x77");
    $orphanHash = hash('sha256', $orphanBytes);
    $orphanUri = 'private://jurisdictions/' . $this->groupA->id() . '/fonts/' . $orphanHash . '.woff2';
    $orphanPath = $this->siteDirectory . '/private/jurisdictions/' . $this->groupA->id() . '/fonts/' . $orphanHash . '.woff2';
    $orphanFile = $this->container->get('file.repository')->writeData($orphanBytes, $orphanUri);
    $orphanFile->setMimeType('font/woff2');
    $orphanFile->setPermanent();
    $orphanFile->save();
    $orphanFid = (int) $orphanFile->id();
    $this->container->get('file.usage')->add($orphanFile, 'markaspot_nuxt', 'group', (string) $this->groupA->id(), 1);
    $this->assertFileExists($orphanPath);

    $gid = (string) $this->groupA->id();
    $this->groupA->delete();

    $this->container->get('entity_type.manager')->getStorage('file')->resetCache([$fid, $orphanFid]);
    $this->assertNull(File::load($fid), 'Font File entity must be deleted on group deletion.');
    $this->assertFileDoesNotExist($privateFilePath, 'Private WOFF2 file must be removed on group deletion.');
    $this->assertNull(File::load($orphanFid), 'Orphaned font File entity tracked in file_usage must be deleted on group deletion.');
    $this->assertFileDoesNotExist($orphanPath, 'Orphaned WOFF2 file bytes must be removed on group deletion.');

    $usageCount = (int) $this->container->get('database')
      ->select('file_usage', 'fu')
      ->condition('module', 'markaspot_nuxt')
      ->condition('type', 'group')
      ->condition('id', $gid)
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertSame(0, $usageCount);
  }

  /**
   * Tests Drush markaspot:fonts:import and markaspot:fonts:clear.
   */
  public function testDrushImportAndClearCommands(): void {
    $bytes = $this->buildWoff2(144, "\x55");
    $hash = hash('sha256', $bytes);
    $tmp = tempnam(sys_get_temp_dir(), 'drush-woff2-');
    $this->assertIsString($tmp);
    file_put_contents($tmp, $bytes);

    $tester = $this->drushApplication();

    // 1. Import face into body slot by jurisdiction slug.
    $exit = $tester->run([
      'command' => 'markaspot:fonts:import',
      'jurisdiction' => 'alpha-city',
      '--slot' => 'body',
      '--family' => 'Brand Sans',
      '--weight' => '400',
      '--style' => 'normal',
      '--file' => $tmp,
    ]);
    @unlink($tmp);
    $this->assertSame(0, $exit, $tester->getDisplay());

    // 2. Assign shared family to heading slot without --file.
    $exitShare = $tester->run([
      'command' => 'markaspot:fonts:import',
      'jurisdiction' => 'alpha-city',
      '--slot' => 'heading',
      '--family' => 'Brand Sans',
    ]);
    $this->assertSame(0, $exitShare, $tester->getDisplay());

    $this->groupA = $this->reloadGroup($this->groupA);
    $mgmt = $this->fontService->getManagementData($this->groupA);
    $this->assertSame('Brand Sans', $mgmt['heading']['family']);
    $this->assertSame([], $mgmt['heading']['faces']);
    $this->assertSame($hash, $mgmt['body']['faces'][0]['hash']);

    // 3. Clear all slots via markaspot:fonts:clear.
    $exitClear = $tester->run([
      'command' => 'markaspot:fonts:clear',
      'jurisdiction' => 'alpha-city',
    ]);
    $this->assertSame(0, $exitClear, $tester->getDisplay());

    $this->groupA = $this->reloadGroup($this->groupA);
    $cleared = $this->fontService->getManagementData($this->groupA);
    $this->assertSame('', $cleared['heading']['family']);
    $this->assertSame('', $cleared['body']['family']);
    $this->assertSame([], $cleared['body']['faces']);
    $this->assertFileDoesNotExist($this->siteDirectory . '/private/jurisdictions/' . $this->groupA->id() . '/fonts/' . $hash . '.woff2');
  }

  /**
   * Builds valid synthetic WOFF2 bytes.
   */
  private function buildWoff2(int $length = 64, string $fill = "\x00"): string {
    $header = 'wOF2'
      . pack('N', 0x00010000)
      . pack('N', $length)
      . pack('n', 1)
      . pack('n', 0);
    return $header . str_repeat($fill, $length - strlen($header));
  }

  /**
   * Creates a field storage and field config if missing.
   */
  private function createField(
    string $entityType,
    string $bundle,
    string $fieldName,
    string $type,
    array $storageSettings = [],
  ): void {
    if (!FieldStorageConfig::loadByName($entityType, $fieldName)) {
      FieldStorageConfig::create([
        'field_name' => $fieldName,
        'entity_type' => $entityType,
        'type' => $type,
        'settings' => $storageSettings,
      ])->save();
    }
    if (!FieldConfig::loadByName($entityType, $bundle, $fieldName)) {
      FieldConfig::create([
        'field_name' => $fieldName,
        'entity_type' => $entityType,
        'bundle' => $bundle,
        'label' => $fieldName,
      ])->save();
    }
  }

  /**
   * Reloads a group entity uncached.
   */
  private function reloadGroup(GroupInterface $group): GroupInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('group');
    $storage->resetCache([(int) $group->id()]);
    $reloaded = $storage->load($group->id());
    $this->assertInstanceOf(GroupInterface::class, $reloaded);
    return $reloaded;
  }

  /**
   * Builds a cookie-session HTTP request for a given user.
   */
  private function createSessionRequest(
    string $uri,
    string $method,
    UserInterface $user,
    array $post = [],
    array $files = [],
    array $server = [],
    ?string $content = NULL,
  ): Request {
    $request = Request::create($uri, $method, $post, [], $files, $server + [
      'HTTP_ACCEPT' => 'application/json',
    ], $content);
    $sessionConfig = $this->container->get('session_configuration');
    $cookieName = $sessionConfig->getOptions($request)['name'];
    $request->cookies->set($cookieName, 'synthetic-session-' . $user->id());
    $session = new Session(new MockArraySessionStorage());
    $session->set('uid', (int) $user->id());
    $request->setSession($session);
    return $request;
  }

  /**
   * Dispatches a request through the Drupal HTTP kernel.
   */
  private function handleHttp(Request $request, ?AccountInterface $account = NULL): Response {
    if (str_starts_with($request->getPathInfo(), '/api/tenant-settings')
      || str_starts_with($request->getPathInfo(), '/api/mark-a-spot-settings')) {
      $request->setRequestFormat('json');
    }
    $account ??= new AnonymousUserSession();
    $this->container->get('current_user')->setAccount($account);
    $this->container->get('router.request_context')->fromRequest($request);
    $this->container->get('current_route_match')->resetRouteMatch();
    $this->container->get('entity.memory_cache')->deleteAll();
    $kernel = $this->container->get('http_kernel');
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    return $response;
  }

  /**
   * Builds an ApplicationTester with FontCommands registered.
   */
  private function drushApplication(): ApplicationTester {
    $factory = new AnnotatedCommandFactory();
    $formatters = new FormatterManager();
    $formatters->addDefaultFormatters();
    $factory->commandProcessor()->setFormatterManager($formatters);
    $application = new Application();
    $application->setAutoExit(FALSE);
    $commandFile = FontCommands::create($this->container);
    $commandFile->setInput(new ArrayInput([]));
    $commandFile->setOutput(new BufferedOutput());
    foreach ($factory->createCommandsFromClass($commandFile, FALSE) as $command) {
      $application->addCommand($command);
    }
    return new ApplicationTester($application);
  }

}
