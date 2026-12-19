<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_nuxt\Unit;

use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\ProfileExtensionList;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\group\Entity\GroupInterface;
use Drupal\markaspot_group\Service\JurisdictionHierarchyResolverInterface;
use Drupal\markaspot_group\Service\OrganisationMetadataBuilder;
use Drupal\markaspot_group\Service\StatusTermScope;
use Drupal\markaspot_nuxt\Controller\MarkASpotSettingsController;
use Drupal\markaspot_nuxt\Image\LogoDimensionResolver;
use Drupal\markaspot_nuxt\Service\EnterpriseFeatureGate;
use Drupal\markaspot_nuxt\Service\FeatureScopeResolver;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests features.areas flags and cache tags in MarkASpotSettingsController.
 */
#[Group('markaspot_nuxt')]
final class MarkASpotSettingsControllerAreasTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    new Settings(['markaspot_operating_mode' => 'self_hosted']);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    new Settings([]);
    parent::tearDown();
  }

  /**
   * Tests features.areas on root, child, opt-out, SaaS, and showcase.
   */
  public function testAreasFeatureMatrixIncludingChildJurisdiction(): void {
    $root = $this->createGroup(7, '{"features":{"organisations":true}}');
    // Child attempts to set areas: false/true — only root determines the flag.
    $child = $this->createGroup(14, '{"features":{"areas":false}}');

    $groups = [7 => $root, 14 => $child];

    // Self-hosted root -> TRUE.
    $response = $this->callSettings(7, $groups, areasInstalled: TRUE);
    $data = json_decode((string) $response->getContent(), TRUE);
    $this->assertSame(TRUE, $data['features']['areas']);
    $this->assertContains('config:markaspot_nuxt.settings', $response->getCacheableMetadata()->getCacheTags());
    $this->assertContains('group:7', $response->getCacheableMetadata()->getCacheTags());

    // Self-hosted child -> evaluated on root 7 -> TRUE, tagged group:7.
    $response = $this->callSettings(14, $groups, areasInstalled: TRUE);
    $data = json_decode((string) $response->getContent(), TRUE);
    $this->assertSame(TRUE, $data['features']['areas']);
    $this->assertContains('group:7', $response->getCacheableMetadata()->getCacheTags());

    // Root opt-out -> child also gets FALSE even if child sets areas: true.
    $groupsOptOut = [
      7 => $this->createGroup(7, '{"features":{"areas":false}}'),
      14 => $this->createGroup(14, '{"features":{"areas":true}}'),
    ];
    $response = $this->callSettings(14, $groupsOptOut, areasInstalled: TRUE);
    $this->assertSame(FALSE, json_decode((string) $response->getContent(), TRUE)['features']['areas']);

    // Module disabled -> FALSE.
    $response = $this->callSettings(7, $groups, areasInstalled: FALSE);
    $this->assertSame(FALSE, json_decode((string) $response->getContent(), TRUE)['features']['areas']);

    // Shared SaaS -> FALSE even with heart tier.
    new Settings(['markaspot_operating_mode' => 'saas']);
    $groupsHeart = [7 => $this->createGroup(7, '{"features":{"areas":true}}', 'heart')];
    $response = $this->callSettings(7, $groupsHeart, areasInstalled: TRUE);
    $this->assertSame(FALSE, json_decode((string) $response->getContent(), TRUE)['features']['areas']);

    // SaaS enterprise showcase -> TRUE.
    $response = $this->callSettings(7, $groupsHeart, areasInstalled: TRUE, enterpriseShowcase: 'enabled');
    $this->assertSame(TRUE, json_decode((string) $response->getContent(), TRUE)['features']['areas']);

    // Broken parent in strict resolver while legacy falls back -> FALSE.
    new Settings(['markaspot_operating_mode' => 'self_hosted']);
    $response = $this->callSettings(14, [14 => $this->createGroup(14, '{}')], areasInstalled: TRUE, legacyMap: [14 => 14], strictMap: [14 => NULL]);
    $this->assertSame(FALSE, json_decode((string) $response->getContent(), TRUE)['features']['areas']);
  }

  /**
   * Executes MarkASpotSettingsController::getMarkASpotSettings().
   */
  private function callSettings(
    int $jurisdictionId,
    array $groups,
    bool $areasInstalled,
    ?string $enterpriseShowcase = NULL,
    array $legacyMap = [7 => 7, 14 => 7],
    array $strictMap = [7 => 7, 14 => 7],
  ) {
    $nuxtConfig = $this->createMock(ImmutableConfig::class);
    $nuxtConfig->method('isNew')->willReturn(FALSE);
    $nuxtConfig->method('get')->willReturnCallback(static fn(string $key): mixed => match ($key) {
      'enterprise_showcase' => $enterpriseShowcase,
      default => NULL,
    });
    $open311Config = $this->createMock(ImmutableConfig::class);
    $open311Config->method('get')->willReturnCallback(static fn(string $key): mixed => match ($key) {
      'jurisdiction_group_type' => 'jur',
      'organisation_group_type' => 'org',
      default => NULL,
    });
    $emptyConfig = $this->createMock(ImmutableConfig::class);
    $emptyConfig->method('getCacheContexts')->willReturn([]);
    $emptyConfig->method('getCacheTags')->willReturn([]);
    $emptyConfig->method('getCacheMaxAge')->willReturn(-1);

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')->willReturnCallback(static fn(string $name): ImmutableConfig => match ($name) {
      'markaspot_nuxt.settings' => $nuxtConfig,
      'markaspot_open311.settings' => $open311Config,
      default => $emptyConfig,
    });

    $groupStorage = $this->createMock(EntityStorageInterface::class);
    $groupStorage->method('load')->willReturnCallback(static fn(int|string $id): ?GroupInterface => $groups[(int) $id] ?? NULL);
    $emptyStorage = $this->createMock(EntityStorageInterface::class);
    $emptyStorage->method('load')->willReturn(NULL);
    $emptyStorage->method('loadByProperties')->willReturn([]);
    $emptyStorage->method('loadMultiple')->willReturn([]);

    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')->willReturnCallback(static fn(string $type): EntityStorageInterface => $type === 'group' ? $groupStorage : $emptyStorage);

    $legacy = $this->createMock(JurisdictionHierarchyResolverInterface::class);
    $legacy->method('getRootJurisdictionId')->willReturnCallback(static fn(int $id): ?int => $legacyMap[$id] ?? NULL);
    $strict = $this->createMock(JurisdictionHierarchyResolverInterface::class);
    $strict->method('getRootJurisdictionId')->willReturnCallback(static fn(int $id): ?int => array_key_exists($id, $strictMap) ? $strictMap[$id] : NULL);

    $moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $moduleHandler->method('moduleExists')->willReturnCallback(static fn(string $m): bool => $m === 'markaspot_areas' && $areasInstalled);
    $moduleHandler->method('alter');

    $featureScopeResolver = new FeatureScopeResolver($entityTypeManager, $configFactory, $legacy, $moduleHandler, $strict);

    $language = $this->createMock(LanguageInterface::class);
    $language->method('getId')->willReturn('en');
    $languageManager = $this->createMock(LanguageManagerInterface::class);
    $languageManager->method('getCurrentLanguage')->willReturn($language);
    $languageManager->method('getLanguages')->willReturn(['en' => $language]);

    $cacheContextsManager = $this->createMock(CacheContextsManager::class);
    $cacheContextsManager->method('assertValidTokens')->willReturn(TRUE);

    $container = new ContainerBuilder();
    $container->set('config.factory', $configFactory);
    $container->set('entity_type.manager', $entityTypeManager);
    $container->set('module_handler', $moduleHandler);
    $container->set('language_manager', $languageManager);
    $container->set('cache_contexts_manager', $cacheContextsManager);
    $container->set('string_translation', $this->getStringTranslationStub());
    // markaspot_group.module is loaded once another test in the suite includes
    // it, and its assignment helpers then read this service statically.
    $container->set('markaspot_group.hierarchy_resolver', $legacy);
    \Drupal::setContainer($container);

    $controller = new MarkASpotSettingsController(
      $entityTypeManager,
      $configFactory,
      $this->createMock(StreamWrapperManagerInterface::class),
      $legacy,
      new EnterpriseFeatureGate($featureScopeResolver),
      $this->createMock(OrganisationMetadataBuilder::class),
      $featureScopeResolver,
      $this->createMock(StatusTermScope::class),
      $languageManager,
      $this->createMock(LogoDimensionResolver::class),
      $this->createMock(ProfileExtensionList::class),
    );

    return $controller->getMarkASpotSettings(Request::create('/api/mark-a-spot-settings?jurisdiction=' . $jurisdictionId, 'GET'));
  }

  /**
   * Creates a mock published jurisdiction group.
   */
  private function createGroup(int $id, string $nuxtConfig, ?string $tier = NULL): GroupInterface {
    $fields = ['field_nuxt_config' => $nuxtConfig];
    if ($tier !== NULL) {
      $fields['field_tier'] = $tier;
    }
    $group = $this->createMock(GroupInterface::class);
    $group->method('id')->willReturn((string) $id);
    $group->method('label')->willReturn('Example City ' . $id);
    $group->method('bundle')->willReturn('jur');
    $group->method('isPublished')->willReturn(TRUE);
    $group->method('isDefaultTranslation')->willReturn(TRUE);
    $group->method('getUntranslated')->willReturnSelf();
    $group->method('getCacheContexts')->willReturn([]);
    $group->method('getCacheTags')->willReturn(['group:' . $id]);
    $group->method('getCacheMaxAge')->willReturn(-1);
    $group->method('hasField')->willReturnCallback(static fn(string $name): bool => array_key_exists($name, $fields));
    $group->method('get')->willReturnCallback(static function (string $name) use ($fields) {
      return new class($fields[$name] ?? NULL) {

        /**
         * Constructs a scalar field stub.
         */
        public function __construct(public mixed $value) {}

        /**
         * Reports whether the field is empty.
         */
        public function isEmpty(): bool {
          return $this->value === NULL || $this->value === '';
        }

        /**
         * Returns the field item value list.
         */
        public function getValue(): array {
          return $this->value === NULL ? [] : [['value' => $this->value]];
        }

      };
    });
    return $group;
  }

}
