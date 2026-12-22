<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_open311\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\markaspot_open311\Service\GeoreportProcessorService;
use Drupal\markaspot_open311\Service\StatusClassifier;
use Drupal\node\Entity\Node;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\node\Traits\ContentTypeCreationTrait;
use Drupal\user\Entity\User;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests multilingual unpublished translation handling in GeoReport responses.
 */
#[Group('markaspot_open311')]
#[RunTestsInSeparateProcesses]
final class CategoryTranslationVisibilityKernelTest extends KernelTestBase {

  use ContentTypeCreationTrait {
    createContentType as drupalCreateContentType;
  }

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
    'taxonomy',
    'language',
    'color_field',
    'serialization',
    'rest',
    'markaspot_request_id',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installSchema('node', 'node_access');
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installConfig(['system', 'filter', 'node', 'user', 'taxonomy', 'language']);

    ConfigurableLanguage::createFromLangcode('de')->save();
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->config('system.site')->set('default_langcode', 'de')->save();

    $this->config('user.role.' . RoleInterface::ANONYMOUS_ID)
      ->set('permissions', ['access content'])
      ->save();
    $this->config('user.role.' . RoleInterface::AUTHENTICATED_ID)
      ->set('permissions', ['access content'])
      ->save();

    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    User::create(['uid' => 1, 'name' => 'admin', 'status' => 1])->save();

    $this->drupalCreateContentType(['type' => 'service_request']);
    $this->createVocabulariesAndFields();
    node_access_rebuild();
  }

  /**
   * Verifies the translation matrix across services.json and existing reports.
   */
  public function testTranslationMatrixInServicesAndExistingPublicReports(): void {
    // 1. DE published, EN published -> EN everywhere for ?lang=en.
    $bothPublished = $this->createMultilingualCategory(
      code: 'CAT-BOTH-PUB',
      deName: 'Beleuchtung DE',
      deStatus: 1,
      deIcon: 'i-lucide-sun',
      deColor: '#111111',
      enName: 'Streetlight EN',
      enStatus: 1,
      enIcon: 'i-lucide-lamp',
      enColor: '#222222',
      deDesc: 'Beschreibung DE',
      enDesc: 'Description EN',
      deKeywords: 'licht',
      enKeywords: 'light',
    );

    // 2. DE published, EN draft/unpublished -> DE fallback everywhere.
    $enDraft = $this->createMultilingualCategory(
      code: 'CAT-EN-DRAFT',
      deName: 'Strassenschaden DE',
      deStatus: 1,
      deIcon: 'i-lucide-road',
      deColor: '#333333',
      enName: 'Secret Draft EN',
      enStatus: 0,
      enIcon: 'i-lucide-lock',
      enColor: '#444444',
      deDesc: 'Oeffentliche Beschreibung DE',
      enDesc: 'Unpublished Draft Description EN',
      deKeywords: 'strasse',
      enKeywords: 'draft-keyword',
    );

    // 3. DE published, EN missing -> DE fallback everywhere.
    $enMissing = $this->createMultilingualCategory(
      code: 'CAT-EN-MISSING',
      deName: 'Gruenflaeche DE',
      deStatus: 1,
      deIcon: 'i-lucide-tree',
      deColor: '#555555',
    );

    // 4. DE draft/unpublished, EN published -> absent from services.json for
    // both languages; existing public report uses published EN when lang=en
    // and falls back to default DE for lang=de or missing lang=fr.
    $deDraftEnPub = $this->createMultilingualCategory(
      code: 'CAT-DE-DRAFT',
      deName: 'Entwurf DE',
      deStatus: 0,
      deIcon: 'i-lucide-eye-off',
      deColor: '#666666',
      enName: 'Published Translation EN',
      enStatus: 1,
      enIcon: 'i-lucide-eye',
      enColor: '#777777',
    );

    // 5. All translations unpublished (e.g. seasonal disabled) -> absent from
    // services.json, existing public report retains default DE name and code
    // rather than returning an arbitrary unpublished EN translation.
    $allDisabled = $this->createMultilingualCategory(
      code: 'CAT-SEASONAL',
      deName: 'Winterdienst DE',
      deStatus: 0,
      deIcon: 'i-lucide-snowflake',
      deColor: '#888888',
      enName: 'Unpublished Winter EN',
      enStatus: 0,
      enIcon: 'i-lucide-cloud-snow',
      enColor: '#999999',
    );

    $processor = $this->createProcessor();

    // Verify services.json (?lang=en) excludes default-unpublished terms and
    // never leaks EN draft names, descriptions, keywords, or icons.
    $servicesEn = $processor->getTaxonomyTree('service_category', 'en');
    $servicesEnByCode = [];
    foreach ($servicesEn as $service) {
      $this->assertIsArray($service);
      $this->assertIsString($service['service_name']);
      $this->assertSame(
        ['service_code', 'service_name', 'metadata', 'type', 'description', 'keywords', 'extended_attributes'],
        array_keys($service),
        'GeoReport v2 service definition keys must stay stable without extra public keys.',
      );
      $servicesEnByCode[$service['service_code']] = $service;
    }

    $this->assertEqualsCanonicalizing(
      ['CAT-BOTH-PUB', 'CAT-EN-DRAFT', 'CAT-EN-MISSING'],
      array_keys($servicesEnByCode),
      'Default-unpublished categories must be absent from public services.json.',
    );
    $this->assertSame('Streetlight EN', $servicesEnByCode['CAT-BOTH-PUB']['service_name']);
    $this->assertSame('Description EN', $servicesEnByCode['CAT-BOTH-PUB']['description']);
    $this->assertSame('light', $servicesEnByCode['CAT-BOTH-PUB']['keywords']);

    $this->assertSame('Strassenschaden DE', $servicesEnByCode['CAT-EN-DRAFT']['service_name']);
    $this->assertSame('Oeffentliche Beschreibung DE', $servicesEnByCode['CAT-EN-DRAFT']['description']);
    $this->assertSame('strasse', $servicesEnByCode['CAT-EN-DRAFT']['keywords']);
    $this->assertSame('i-lucide-road', $servicesEnByCode['CAT-EN-DRAFT']['extended_attributes']['field_category_icon']);
    $this->assertSame('#333333', $servicesEnByCode['CAT-EN-DRAFT']['extended_attributes']['field_category_hex']);

    $this->assertSame('Gruenflaeche DE', $servicesEnByCode['CAT-EN-MISSING']['service_name']);

    $servicesEnJson = json_encode($servicesEn, JSON_THROW_ON_ERROR);
    $this->assertStringNotContainsString('Secret Draft EN', $servicesEnJson);
    $this->assertStringNotContainsString('Unpublished Draft Description EN', $servicesEnJson);
    $this->assertStringNotContainsString('draft-keyword', $servicesEnJson);
    $this->assertStringNotContainsString('Unpublished Winter EN', $servicesEnJson);
    $this->assertStringNotContainsString('Entwurf DE', $servicesEnJson);
    $this->assertStringNotContainsString('Published Translation EN', $servicesEnJson);

    // Verify services.json (?lang=de) also excludes DE-draft and all-disabled.
    $servicesDe = $processor->getTaxonomyTree('service_category', 'de');
    $this->assertEqualsCanonicalizing(
      ['CAT-BOTH-PUB', 'CAT-EN-DRAFT', 'CAT-EN-MISSING'],
      array_column($servicesDe, 'service_code'),
    );

    // Create existing public reports for each category plus a multilingual
    // district term to verify getTranslatedTaxonomyTermField() stays intact.
    $district = Term::create([
      'vid' => 'district',
      'langcode' => 'de',
      'name' => 'Innenstadt DE',
      'status' => 1,
    ]);
    $district->addTranslation('en', [
      'name' => 'Downtown EN',
      'status' => 0,
    ]);
    $district->save();

    $reports = [
      'both' => $this->createReport('REQ-BOTH', (int) $bothPublished->id(), (int) $district->id()),
      'en_draft' => $this->createReport('REQ-EN-DRAFT', (int) $enDraft->id()),
      'en_missing' => $this->createReport('REQ-EN-MISSING', (int) $enMissing->id()),
      'de_draft' => $this->createReport('REQ-DE-DRAFT', (int) $deDraftEnPub->id()),
      'disabled' => $this->createReport('REQ-SEASONAL', (int) $allDisabled->id()),
    ];

    $anonymous = User::getAnonymousUser();
    $resultsEn = $this->fetchResults($processor, $reports, $anonymous, 'en');

    // 1. Both published -> EN.
    $this->assertSame('Streetlight EN', $resultsEn['REQ-BOTH']['service_name']);
    $this->assertSame('CAT-BOTH-PUB', $resultsEn['REQ-BOTH']['service_code']);
    // District uses generic getTranslatedTaxonomyTermField() unchanged.
    $this->assertSame(
      'Downtown EN',
      $processor->getTranslatedTaxonomyTermField((int) $district->id(), 'name', 'en'),
    );

    // 2. DE published, EN draft -> DE fallback (no EN draft leak).
    $this->assertSame('Strassenschaden DE', $resultsEn['REQ-EN-DRAFT']['service_name']);
    $this->assertSame('CAT-EN-DRAFT', $resultsEn['REQ-EN-DRAFT']['service_code']);

    // 3. DE published, EN missing -> DE fallback.
    $this->assertSame('Gruenflaeche DE', $resultsEn['REQ-EN-MISSING']['service_name']);
    $this->assertSame('CAT-EN-MISSING', $resultsEn['REQ-EN-MISSING']['service_code']);

    // 4. DE draft, EN published -> EN when lang=en; DE default when lang=fr.
    $this->assertSame('Published Translation EN', $resultsEn['REQ-DE-DRAFT']['service_name']);
    $this->assertSame('CAT-DE-DRAFT', $resultsEn['REQ-DE-DRAFT']['service_code']);

    // 5. All disabled -> retains default DE service_name and service_code.
    $this->assertSame('Winterdienst DE', $resultsEn['REQ-SEASONAL']['service_name']);
    $this->assertSame('CAT-SEASONAL', $resultsEn['REQ-SEASONAL']['service_code']);

    $resultsEnJson = json_encode($resultsEn, JSON_THROW_ON_ERROR);
    $this->assertStringNotContainsString('Secret Draft EN', $resultsEnJson);
    $this->assertStringNotContainsString('Unpublished Winter EN', $resultsEnJson);

    // Verify extended_attributes.markaspot category_icon and category_hex for
    // an extension-enabled user also follow published-only translation rules.
    $this->config('user.role.' . RoleInterface::AUTHENTICATED_ID)
      ->set('permissions', ['access content', 'access open311 extension'])
      ->save();
    $extUser = User::create([
      'name' => 'extension_reader',
      'status' => 1,
    ]);
    $extUser->save();
    $extResultsEn = $this->fetchResults($processor, $reports, $extUser, 'en');

    $this->assertSame('i-lucide-lamp', $extResultsEn['REQ-BOTH']['extended_attributes']['markaspot']['category_icon']);
    $this->assertSame('#222222', $extResultsEn['REQ-BOTH']['extended_attributes']['markaspot']['category_hex']);
    $this->assertSame('i-lucide-road', $extResultsEn['REQ-EN-DRAFT']['extended_attributes']['markaspot']['category_icon']);
    $this->assertSame('#333333', $extResultsEn['REQ-EN-DRAFT']['extended_attributes']['markaspot']['category_hex']);
    $this->assertSame('i-lucide-eye', $extResultsEn['REQ-DE-DRAFT']['extended_attributes']['markaspot']['category_icon']);
    $this->assertSame('#777777', $extResultsEn['REQ-DE-DRAFT']['extended_attributes']['markaspot']['category_hex']);
    $this->assertSame('i-lucide-snowflake', $extResultsEn['REQ-SEASONAL']['extended_attributes']['markaspot']['category_icon']);
    $this->assertSame('#888888', $extResultsEn['REQ-SEASONAL']['extended_attributes']['markaspot']['category_hex']);

    $extJson = json_encode($extResultsEn, JSON_THROW_ON_ERROR);
    $this->assertStringNotContainsString('i-lucide-lock', $extJson);
    $this->assertStringNotContainsString('#444444', $extJson);
    $this->assertStringNotContainsString('i-lucide-cloud-snow', $extJson);
    $this->assertStringNotContainsString('#999999', $extJson);

    // Check French fallback on DE-draft and all-disabled reports.
    $resultsFr = $this->fetchResults($processor, $reports, $anonymous, 'fr');
    $this->assertSame('Entwurf DE', $resultsFr['REQ-DE-DRAFT']['service_name']);
    $this->assertSame('Winterdienst DE', $resultsFr['REQ-SEASONAL']['service_name']);

    // Verify exact GeoReport v2 response key parity between published and
    // disabled-category reports.
    $this->assertSame(
      array_keys($resultsEn['REQ-EN-MISSING']),
      array_keys($resultsEn['REQ-SEASONAL']),
      'Disabled-category report must preserve identical GeoReport v2 response keys.',
    );
    foreach ($resultsEn as $row) {
      $this->assertIsString($row['service_name']);
      $this->assertNotSame('', $row['service_name']);
      $this->assertIsString($row['service_code']);
      $this->assertNotSame('', $row['service_code']);
    }
  }

  /**
   * Creates vocabularies and fields needed by GeoReport serialization.
   */
  private function createVocabulariesAndFields(): void {
    Vocabulary::create(['vid' => 'service_category', 'name' => 'Service Category'])->save();
    Vocabulary::create(['vid' => 'service_status', 'name' => 'Service Status'])->save();
    Vocabulary::create(['vid' => 'district', 'name' => 'District'])->save();

    $termFields = [
      'field_service_code' => ['type' => 'string', 'translatable' => FALSE],
      'field_keywords' => ['type' => 'string', 'translatable' => TRUE],
      'field_category_icon' => ['type' => 'string', 'translatable' => TRUE],
      'field_category_hex' => ['type' => 'color_field_type', 'translatable' => TRUE],
    ];
    foreach ($termFields as $name => $spec) {
      FieldStorageConfig::create([
        'field_name' => $name,
        'entity_type' => 'taxonomy_term',
        'type' => $spec['type'],
        'settings' => $spec['type'] === 'color_field_type' ? ['format' => '#hexhex'] : [],
      ])->save();
      FieldConfig::create([
        'field_name' => $name,
        'entity_type' => 'taxonomy_term',
        'bundle' => 'service_category',
        'label' => $name,
        'translatable' => $spec['translatable'],
      ])->save();
    }

    foreach ([
      'field_category' => 'service_category',
      'field_status' => 'service_status',
      'field_district' => 'district',
    ] as $fieldName => $bundle) {
      FieldStorageConfig::create([
        'field_name' => $fieldName,
        'entity_type' => 'node',
        'type' => 'entity_reference',
        'settings' => ['target_type' => 'taxonomy_term'],
      ])->save();
      FieldConfig::create([
        'field_name' => $fieldName,
        'entity_type' => 'node',
        'bundle' => 'service_request',
        'label' => $fieldName,
        'settings' => [
          'handler' => 'default:taxonomy_term',
          'handler_settings' => ['target_bundles' => [$bundle => $bundle]],
        ],
      ])->save();
    }
  }

  /**
   * Creates a multilingual service_category term with optional EN translation.
   */
  private function createMultilingualCategory(
    string $code,
    string $deName,
    int $deStatus,
    string $deIcon,
    string $deColor,
    ?string $enName = NULL,
    ?int $enStatus = NULL,
    ?string $enIcon = NULL,
    ?string $enColor = NULL,
    string $deDesc = '',
    ?string $enDesc = NULL,
    string $deKeywords = '',
    ?string $enKeywords = NULL,
  ): Term {
    $term = Term::create([
      'vid' => 'service_category',
      'langcode' => 'de',
      'name' => $deName,
      'description' => $deDesc,
      'status' => $deStatus,
      'field_service_code' => $code,
      'field_keywords' => $deKeywords,
      'field_category_icon' => $deIcon,
      'field_category_hex' => ['color' => $deColor, 'opacity' => NULL],
    ]);
    if ($enName !== NULL && $enStatus !== NULL) {
      $term->addTranslation('en', [
        'name' => $enName,
        'description' => $enDesc ?? $deDesc,
        'status' => $enStatus,
        'field_service_code' => $code,
        'field_keywords' => $enKeywords ?? $deKeywords,
        'field_category_icon' => $enIcon ?? $deIcon,
        'field_category_hex' => ['color' => $enColor ?? $deColor, 'opacity' => NULL],
      ]);
    }
    $term->save();
    return $term;
  }

  /**
   * Creates a published service_request node referencing a category.
   */
  private function createReport(string $requestId, int $categoryTid, ?int $districtTid = NULL): int {
    $values = [
      'type' => 'service_request',
      'langcode' => 'de',
      'title' => 'Report ' . $requestId,
      'status' => 1,
      'uid' => 1,
      'request_id' => $requestId,
      'field_category' => $categoryTid,
      'created' => 1700000000,
      'changed' => 1700000100,
    ];
    if ($districtTid !== NULL) {
      $values['field_district'] = $districtTid;
    }
    $node = Node::create($values);
    $node->save();
    return (int) $node->id();
  }

  /**
   * Runs GeoreportProcessorService::getResults() and indexes by request ID.
   *
   * @param \Drupal\markaspot_open311\Service\GeoreportProcessorService $processor
   *   The processor service.
   * @param array<string, int> $nids
   *   Node IDs to query.
   * @param \Drupal\user\Entity\User $account
   *   The acting user account.
   * @param string $langcode
   *   Requested language code.
   *
   * @return array<string, array<string, mixed>>
   *   Serialized results keyed by service_request_id.
   */
  private function fetchResults(
    GeoreportProcessorService $processor,
    array $nids,
    User $account,
    string $langcode,
  ): array {
    $query = $this->container->get('entity_type.manager')
      ->getStorage('node')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('nid', array_values($nids), 'IN');

    $rows = $processor->getResults($query, $account, [
      'langcode' => $langcode,
      'extensions' => 'true',
    ]);

    $byId = [];
    foreach ($rows as $row) {
      $byId[$row['service_request_id']] = $row;
    }
    return $byId;
  }

  /**
   * Instantiates GeoreportProcessorService against the real kernel container.
   */
  private function createProcessor(): GeoreportProcessorService {
    return new class(
      $this->container->get('config.factory'),
      $this->container->get('current_user'),
      $this->container->get('datetime.time'),
      $this->container->get('request_stack'),
      $this->container->get('entity_type.manager'),
      $this->container->get('file_url_generator'),
      $this->container->get('module_handler'),
      $this->container->get('entity_field.manager'),
      $this->container->get('stream_wrapper_manager'),
      $this->container->get('token'),
      $this->container->get('language_manager'),
      $this->container->get('database'),
      $this->container->get('file_system'),
      $this->container->get('http_client'),
      $this->container->get('messenger'),
      $this->container->get('account_switcher'),
      new StatusClassifier(
        $this->container->get('config.factory'),
        $this->container->get('entity_type.manager'),
        $this->container->get('cache.default'),
      ),
      NULL,
      $this->container->get('logger.factory')->get('markaspot_open311'),
    ) extends GeoreportProcessorService {

      /**
       * {@inheritdoc}
       */
      protected function getNodePermissions(object $node, $user): array {
        return [
          'view' => TRUE,
          'update' => FALSE,
          'delete' => FALSE,
        ];
      }

    };
  }

}
