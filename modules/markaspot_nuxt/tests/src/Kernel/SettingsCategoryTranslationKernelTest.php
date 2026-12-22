<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_nuxt\Kernel;

use Drupal\Core\Extension\ProfileExtensionList;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\markaspot_group\Service\JurisdictionHierarchyResolver;
use Drupal\markaspot_group\Service\OrganisationMetadataBuilder;
use Drupal\markaspot_group\Service\StatusTermScope;
use Drupal\markaspot_nuxt\Controller\MarkASpotSettingsController;
use Drupal\markaspot_nuxt\Image\LogoDimensionResolver;
use Drupal\markaspot_nuxt\Service\EnterpriseFeatureGate;
use Drupal\markaspot_nuxt\Service\FeatureScopeResolver;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests unpublished category translation and parent_name filtering in settings.
 */
#[PhpUnitGroup('markaspot_nuxt')]
#[RunTestsInSeparateProcesses]
final class SettingsCategoryTranslationKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'taxonomy',
    'language',
    'color_field',
    'entity',
    'flexible_permissions',
    'group',
  ];

  /**
   * Root jurisdiction group.
   */
  private Group $rootJur;

  /**
   * Child jurisdiction group with explicit category restrictions.
   */
  private Group $childJur;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    foreach (['user', 'taxonomy_term', 'group', 'group_relationship', 'group_config_wrapper'] as $entityType) {
      $this->installEntitySchema($entityType);
    }
    $this->installConfig(['system', 'user', 'field', 'filter', 'taxonomy', 'language', 'group']);

    ConfigurableLanguage::createFromLangcode('de')->save();
    $this->config('system.site')->set('default_langcode', 'de')->save();

    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    User::create(['uid' => 1, 'name' => 'admin', 'status' => 1])->save();

    GroupType::create(['id' => 'jur', 'label' => 'Jurisdiction'])->save();
    Vocabulary::create(['vid' => 'service_category', 'name' => 'Service Category'])->save();

    $this->createFields();

    $this->rootJur = Group::create([
      'type' => 'jur',
      'label' => 'Root Jurisdiction',
      'status' => 1,
    ]);
    $this->rootJur->save();

    $this->childJur = Group::create([
      'type' => 'jur',
      'label' => 'Child Jurisdiction',
      'status' => 1,
      'field_parent_jurisdiction' => ['target_id' => $this->rootJur->id()],
    ]);
    $this->childJur->save();
  }

  /**
   * Verifies translation fallback and parent_name filtering in loadServices().
   */
  public function testLoadServicesFiltersUnpublishedTranslationsAndParents(): void {
    // 1. Published parent (DE pub, EN pub) + published child (DE pub, EN pub).
    $pubParent = $this->createCategory(
      code: 'P-PUB',
      deName: 'Public Parent [de]',
      deStatus: 1,
      enName: 'Public Parent [en]',
      enStatus: 1,
      weight: 1,
    );
    $childUnderPubParent = $this->createCategory(
      code: 'C-PUB',
      deName: 'Public Child [de]',
      deStatus: 1,
      enName: 'Public Child [en]',
      enStatus: 1,
      parentTid: (int) $pubParent->id(),
      weight: 2,
    );

    // 2. Published parent with EN draft (DE pub, EN 0) + published child with
    // EN draft (DE pub, EN 0) -> both fall back to DE.
    $draftTransParent = $this->createCategory(
      code: 'P-EN-DRAFT',
      deName: 'Fallback Parent [de]',
      deStatus: 1,
      enName: 'Secret Parent Draft [en]',
      enStatus: 0,
      weight: 3,
    );
    $childUnderDraftTransParent = $this->createCategory(
      code: 'C-EN-DRAFT',
      deName: 'Fallback Child [de]',
      deStatus: 1,
      enName: 'Secret Child Draft [en]',
      enStatus: 0,
      parentTid: (int) $draftTransParent->id(),
      weight: 4,
    );

    // 3. Unpublished parent (DE 0, EN 1) + published child (DE 1, EN 1) ->
    // parent absent from catalog, published child preserved WITHOUT parent_name
    // or parent_tid so unpublished parent never leaks.
    $unpubDePubEnParent = $this->createCategory(
      code: 'P-DE-DRAFT',
      deName: 'Hidden Parent [de]',
      deStatus: 0,
      enName: 'Leaked Parent [en]',
      enStatus: 1,
      weight: 5,
    );
    $childUnderUnpubDeParent = $this->createCategory(
      code: 'C-UNDER-DE-DRAFT',
      deName: 'Visible Child One [de]',
      deStatus: 1,
      enName: 'Visible Child One [en]',
      enStatus: 1,
      parentTid: (int) $unpubDePubEnParent->id(),
      weight: 6,
    );

    // 4. Fully unpublished parent (DE 0, EN 0) + published child ->
    // published child preserved WITHOUT parent_name or parent_tid.
    $fullyUnpubParent = $this->createCategory(
      code: 'P-DISABLED',
      deName: 'Disabled Parent [de]',
      deStatus: 0,
      enName: 'Disabled Parent [en]',
      enStatus: 0,
      weight: 7,
    );
    $childUnderFullyUnpubParent = $this->createCategory(
      code: 'C-UNDER-DISABLED',
      deName: 'Visible Child Two [de]',
      deStatus: 1,
      enName: 'Visible Child Two [en]',
      enStatus: 1,
      parentTid: (int) $fullyUnpubParent->id(),
      weight: 8,
    );

    // 5. Standalone category with DE unpublished, EN published -> excluded.
    $this->createCategory(
      code: 'CAT-DE-DRAFT-ONLY',
      deName: 'Internal Draft [de]',
      deStatus: 0,
      enName: 'Published Only [en]',
      enStatus: 1,
      weight: 9,
    );

    // Invoke loadServices() with current language = 'en'.
    $servicesEn = $this->invokeLoadServices('en', (int) $this->rootJur->id(), $this->rootJur);
    $byCode = [];
    foreach ($servicesEn as $service) {
      $byCode[$service['service_code']] = $service;
    }

    $this->assertEqualsCanonicalizing(
      ['P-PUB', 'C-PUB', 'P-EN-DRAFT', 'C-EN-DRAFT', 'C-UNDER-DE-DRAFT', 'C-UNDER-DISABLED'],
      array_keys($byCode),
      'Default-unpublished categories and parents must be excluded from public settings.services.',
    );

    // Published parent + child use EN.
    $this->assertSame('Public Parent [en]', $byCode['P-PUB']['service_name']);
    $this->assertSame('Public Child [en]', $byCode['C-PUB']['service_name']);
    $this->assertSame((int) $pubParent->id(), $byCode['C-PUB']['parent_tid']);
    $this->assertSame('Public Parent [en]', $byCode['C-PUB']['parent_name']);

    // EN drafts on both parent and child fall back to published DE.
    $this->assertSame('Fallback Parent [de]', $byCode['P-EN-DRAFT']['service_name']);
    $this->assertSame('Fallback Child [de]', $byCode['C-EN-DRAFT']['service_name']);
    $this->assertSame((int) $draftTransParent->id(), $byCode['C-EN-DRAFT']['parent_tid']);
    $this->assertSame('Fallback Parent [de]', $byCode['C-EN-DRAFT']['parent_name']);

    // Published children under unpublished parents remain present without
    // exposing parent_tid or parent_name.
    $this->assertSame('Visible Child One [en]', $byCode['C-UNDER-DE-DRAFT']['service_name']);
    $this->assertArrayNotHasKey('parent_tid', $byCode['C-UNDER-DE-DRAFT']);
    $this->assertArrayNotHasKey('parent_name', $byCode['C-UNDER-DE-DRAFT']);

    $this->assertSame('Visible Child Two [en]', $byCode['C-UNDER-DISABLED']['service_name']);
    $this->assertArrayNotHasKey('parent_tid', $byCode['C-UNDER-DISABLED']);
    $this->assertArrayNotHasKey('parent_name', $byCode['C-UNDER-DISABLED']);

    $encoded = json_encode($servicesEn, JSON_THROW_ON_ERROR);
    $this->assertStringNotContainsString('Secret Parent Draft [en]', $encoded);
    $this->assertStringNotContainsString('Secret Child Draft [en]', $encoded);
    $this->assertStringNotContainsString('Hidden Parent [de]', $encoded);
    $this->assertStringNotContainsString('Leaked Parent [en]', $encoded);
    $this->assertStringNotContainsString('Disabled Parent [de]', $encoded);
    $this->assertStringNotContainsString('Disabled Parent [en]', $encoded);
    $this->assertStringNotContainsString('Internal Draft [de]', $encoded);
    $this->assertStringNotContainsString('Published Only [en]', $encoded);

    // Child jurisdiction with explicit allow-list keeps allowed published
    // children + published parents while still omitting unpublished parents.
    $this->childJur->set('field_service_categories', [
      ['target_id' => $childUnderPubParent->id()],
      ['target_id' => $childUnderUnpubDeParent->id()],
    ]);
    $this->childJur->save();

    $childServicesEn = $this->invokeLoadServices('en', (int) $this->rootJur->id(), $this->childJur);
    $childCodes = array_column($childServicesEn, 'service_code');
    $this->assertEqualsCanonicalizing(['P-PUB', 'C-PUB', 'C-UNDER-DE-DRAFT'], $childCodes);
  }

  /**
   * Invokes private MarkASpotSettingsController::loadServices() for a language.
   *
   * @return array<int, array<string, mixed>>
   *   The serialized services array.
   */
  private function invokeLoadServices(string $langcode, ?int $jurisdictionId, ?Group $group): array {
    $language = $this->createMock(LanguageInterface::class);
    $language->method('getId')->willReturn($langcode);

    $languageManager = $this->createMock(LanguageManagerInterface::class);
    $languageManager->method('getCurrentLanguage')->willReturn($language);

    $resolver = new JurisdictionHierarchyResolver(
      $this->container->get('entity_type.manager'),
      $this->container->get('database'),
      $this->container->get('logger.factory'),
      $this->container->get('config.factory'),
    );

    $controller = new MarkASpotSettingsController(
      $this->container->get('entity_type.manager'),
      $this->container->get('config.factory'),
      $this->container->get('stream_wrapper_manager'),
      $resolver,
      $this->createMock(EnterpriseFeatureGate::class),
      $this->createMock(OrganisationMetadataBuilder::class),
      $this->createMock(FeatureScopeResolver::class),
      $this->createMock(StatusTermScope::class),
      $languageManager,
      $this->createMock(LogoDimensionResolver::class),
      $this->createMock(ProfileExtensionList::class),
    );
    $controller->setStringTranslation($this->container->get('string_translation'));
    $this->container->set('language_manager', $languageManager);

    $method = new \ReflectionMethod($controller, 'loadServices');
    return $method->invoke($controller, $jurisdictionId, $group);
  }

  /**
   * Creates fields required by loadServices() and child allow-lists.
   */
  private function createFields(): void {
    foreach ([
      'field_parent_jurisdiction' => ['target_type' => 'group', 'cardinality' => 1],
      'field_service_categories' => ['target_type' => 'taxonomy_term', 'cardinality' => -1],
    ] as $fieldName => $spec) {
      FieldStorageConfig::create([
        'field_name' => $fieldName,
        'entity_type' => 'group',
        'type' => 'entity_reference',
        'cardinality' => $spec['cardinality'],
        'settings' => ['target_type' => $spec['target_type']],
      ])->save();
      FieldConfig::create([
        'field_name' => $fieldName,
        'entity_type' => 'group',
        'bundle' => 'jur',
        'label' => $fieldName,
      ])->save();
    }

    FieldStorageConfig::create([
      'field_name' => 'field_jurisdiction',
      'entity_type' => 'taxonomy_term',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'group'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_jurisdiction',
      'entity_type' => 'taxonomy_term',
      'bundle' => 'service_category',
      'label' => 'Jurisdiction',
      'translatable' => FALSE,
    ])->save();

    foreach ([
      'field_service_code' => ['type' => 'string', 'translatable' => FALSE],
      'field_category_icon' => ['type' => 'string', 'translatable' => TRUE],
      'field_category_hex' => ['type' => 'color_field_type', 'translatable' => TRUE],
    ] as $name => $spec) {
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
  }

  /**
   * Creates a multilingual service_category term under rootJur.
   */
  private function createCategory(
    string $code,
    string $deName,
    int $deStatus,
    string $enName,
    int $enStatus,
    int $parentTid = 0,
    int $weight = 0,
  ): Term {
    $term = Term::create([
      'vid' => 'service_category',
      'langcode' => 'de',
      'name' => $deName,
      'status' => $deStatus,
      'weight' => $weight,
      'parent' => [$parentTid],
      'field_jurisdiction' => ['target_id' => $this->rootJur->id()],
      'field_service_code' => $code,
      'field_category_icon' => 'i-lucide-tag',
      'field_category_hex' => ['color' => '#112233', 'opacity' => NULL],
    ]);
    $term->addTranslation('en', [
      'name' => $enName,
      'status' => $enStatus,
      'weight' => $weight,
      'field_service_code' => $code,
      'field_category_icon' => 'i-lucide-tag',
      'field_category_hex' => ['color' => '#112233', 'opacity' => NULL],
    ]);
    $term->save();
    return $term;
  }

}
