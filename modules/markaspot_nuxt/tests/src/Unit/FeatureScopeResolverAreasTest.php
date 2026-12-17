<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_nuxt\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Site\Settings;
use Drupal\group\Entity\GroupInterface;
use Drupal\markaspot_group\Service\JurisdictionHierarchyResolverInterface;
use Drupal\markaspot_nuxt\Service\FeatureScopeResolver;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests FeatureScopeResolver::isAreasEnabledForRoot() and areas constants.
 */
#[Group('markaspot_nuxt')]
final class FeatureScopeResolverAreasTest extends UnitTestCase {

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
   * Verifies areas is tenant-scoped, self-service-excluded, operator-managed.
   */
  public function testAreasScopeAndEditability(): void {
    $this->assertSame('tenant', FeatureScopeResolver::SCOPE_MAP['areas']);
    $this->assertContains('areas', FeatureScopeResolver::SELF_SERVICE_EXCLUDED);
    $this->assertContains('areas', FeatureScopeResolver::OPERATOR_MANAGED);

    $root = $this->createRootGroup(1, '{}');
    $resolver = $this->createResolver($root);
    $this->assertFalse($resolver->isEditable('areas', $root));

    new Settings(['markaspot_operating_mode' => 'saas']);
    $this->assertFalse($this->createResolver($root)->isEditable('areas', $root));
  }

  /**
   * Fails closed when module, strict resolver, or root group is absent.
   */
  public function testMissingPrerequisitesFailClosed(): void {
    $root = $this->createRootGroup(1, '{}');

    $this->assertFalse($this->createResolver($root, areasInstalled: FALSE)->isAreasEnabledForRoot($root));
    $this->assertFalse($this->createResolver($root, includeModuleHandler: FALSE)->isAreasEnabledForRoot($root));
    $this->assertFalse($this->createResolver($root, includeStrictResolver: FALSE)->isAreasEnabledForRoot($root));
    $this->assertFalse($this->createResolver($root)->isAreasEnabledForRoot(NULL));
  }

  /**
   * Tests operating-mode and showcase matrix including top-tier SaaS.
   */
  public function testOperatingModeAndShowcaseMatrix(): void {
    $root = $this->createRootGroup(1, json_encode(['features' => ['areas' => TRUE]]), fields: ['field_tier' => 'heart']);

    new Settings(['markaspot_operating_mode' => 'self_hosted']);
    $this->assertTrue($this->createResolver($root)->isAreasEnabledForRoot($root));

    new Settings(['markaspot_operating_mode' => 'saas']);
    $this->assertFalse($this->createResolver($root)->isAreasEnabledForRoot($root));
    $this->assertTrue($this->createResolver($root, enterpriseShowcase: 'enabled')->isAreasEnabledForRoot($root));
    $this->assertFalse($this->createResolver($root, enterpriseShowcase: 'false')->isAreasEnabledForRoot($root));

    new Settings([]);
    $this->assertFalse($this->createResolver($root, fastmapInstalled: TRUE)->isAreasEnabledForRoot($root));
    $this->assertTrue($this->createResolver($root, fastmapInstalled: FALSE)->isAreasEnabledForRoot($root));
  }

  /**
   * Tests strict root verification using the closed-mode hierarchy resolver.
   */
  public function testStrictRootVerification(): void {
    $root = $this->createRootGroup(1, '{}');
    $child = $this->createRootGroup(2, '{}');
    $broken = $this->createRootGroup(3, '{}');

    // Legacy resolver returns 3 (self), while strict resolver returns NULL.
    $legacy = $this->createMock(JurisdictionHierarchyResolverInterface::class);
    $legacy->method('getRootJurisdictionId')->willReturnMap([
      [1, 1],
      [2, 1],
      [3, 3],
    ]);
    $strict = $this->createMock(JurisdictionHierarchyResolverInterface::class);
    $strict->method('getRootJurisdictionId')->willReturnMap([
      [1, 1],
      [2, 1],
      [3, NULL],
    ]);

    $resolver = $this->createResolver($root, legacyResolver: $legacy, strictResolver: $strict);
    $this->assertTrue($resolver->isAreasEnabledForRoot($root));
    $this->assertFalse($resolver->isAreasEnabledForRoot($child));
    $this->assertFalse($resolver->isAreasEnabledForRoot($broken));

    $unpublished = $this->createRootGroup(1, '{}', published: FALSE);
    $this->assertFalse($resolver->isAreasEnabledForRoot($unpublished));

    $wrongBundle = $this->createRootGroup(1, '{}', bundle: 'org');
    $this->assertFalse($resolver->isAreasEnabledForRoot($wrongBundle));

    $customBundle = $this->createRootGroup(1, '{}', bundle: 'municipality');
    $customResolver = $this->createResolver($customBundle, jurType: 'municipality', legacyResolver: $legacy, strictResolver: $strict);
    $this->assertTrue($customResolver->isAreasEnabledForRoot($customBundle));
    $this->assertFalse($customResolver->isAreasEnabledForRoot($root));
  }

  /**
   * Tests strict untranslated field_nuxt_config parsing rules.
   */
  #[DataProvider('nuxtConfigProvider')]
  public function testNuxtConfigParsing(?string $rawConfig, bool $hasField, bool $expected): void {
    $root = $this->createRootGroup(1, $rawConfig, hasConfigField: $hasField);
    $resolver = $this->createResolver($root);
    $this->assertSame($expected, $resolver->isAreasEnabledForRoot($root));
  }

  /**
   * Provides raw field_nuxt_config payloads and expected outcomes.
   */
  public static function nuxtConfigProvider(): array {
    return [
      'absent field' => [NULL, FALSE, TRUE],
      'empty string' => ['', TRUE, TRUE],
      'empty object' => ['{}', TRUE, TRUE],
      'empty features object' => ['{"features":{}}', TRUE, TRUE],
      'organisations true without areas key' => ['{"features":{"organisations":true}}', TRUE, TRUE],
      'organisations false' => ['{"features":{"organisations":false}}', TRUE, FALSE],
      'organisations object false' => ['{"features":{"organisations":{"enabled":false}}}', TRUE, FALSE],
      'areas true' => ['{"features":{"areas":true}}', TRUE, TRUE],
      'areas false' => ['{"features":{"areas":false}}', TRUE, FALSE],
      'areas object true' => ['{"features":{"areas":{"enabled":true}}}', TRUE, TRUE],
      'areas object false' => ['{"features":{"areas":{"enabled":false}}}', TRUE, FALSE],
      'areas object extra key fails closed' => ['{"features":{"areas":{"enabled":true,"extra":1}}}', TRUE, FALSE],
      'areas empty object fails closed' => ['{"features":{"areas":{}}}', TRUE, FALSE],
      'areas string true fails closed' => ['{"features":{"areas":"true"}}', TRUE, FALSE],
      'areas null fails closed' => ['{"features":{"areas":null}}', TRUE, FALSE],
      'areas int fails closed' => ['{"features":{"areas":1}}', TRUE, FALSE],
      'areas array fails closed' => ['{"features":{"areas":[]}}', TRUE, FALSE],
      'areas enabled string fails closed' => ['{"features":{"areas":{"enabled":"true"}}}', TRUE, FALSE],
      'root array fails closed' => ['[]', TRUE, FALSE],
      'features array fails closed' => ['{"features":[]}', TRUE, FALSE],
      'features null fails closed' => ['{"features":null}', TRUE, FALSE],
      'malformed json fails closed' => ['{broken', TRUE, FALSE],
    ];
  }

  /**
   * Translated root field_nuxt_config must be ignored in favor of default.
   */
  public function testTranslatedConfigIsIgnored(): void {
    $untranslated = $this->createRootGroup(1, '{"features":{"areas":false}}');
    $translated = $this->createMock(GroupInterface::class);
    $translated->method('isDefaultTranslation')->willReturn(FALSE);
    $translated->method('getUntranslated')->willReturn($untranslated);

    $resolver = $this->createResolver($untranslated);
    $this->assertFalse($resolver->isAreasEnabledForRoot($translated));
  }

  /**
   * Builds a FeatureScopeResolver configured for areas entitlement tests.
   */
  private function createResolver(
    GroupInterface $root,
    bool $areasInstalled = TRUE,
    bool $fastmapInstalled = FALSE,
    bool $includeModuleHandler = TRUE,
    bool $includeStrictResolver = TRUE,
    ?string $enterpriseShowcase = NULL,
    string $jurType = 'jur',
    ?JurisdictionHierarchyResolverInterface $legacyResolver = NULL,
    ?JurisdictionHierarchyResolverInterface $strictResolver = NULL,
  ): FeatureScopeResolver {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturnCallback(
      static fn(int|string $id): ?GroupInterface => (int) $id === (int) $root->id() ? $root : NULL,
    );
    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')->willReturn($storage);

    $nuxtConfig = $this->createMock(ImmutableConfig::class);
    $nuxtConfig->method('get')->willReturnCallback(
      static fn(string $key): mixed => match ($key) {
        'enterprise_showcase' => $enterpriseShowcase,
        default => NULL,
      },
    );
    $open311Config = $this->createMock(ImmutableConfig::class);
    $open311Config->method('get')->willReturnCallback(
      static fn(string $key): mixed => $key === 'jurisdiction_group_type' ? $jurType : NULL,
    );
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')->willReturnCallback(
      static fn(string $name): ImmutableConfig => $name === 'markaspot_open311.settings' ? $open311Config : $nuxtConfig,
    );

    if ($legacyResolver === NULL) {
      $legacyResolver = $this->createMock(JurisdictionHierarchyResolverInterface::class);
      $legacyResolver->method('getRootJurisdictionId')->willReturn((int) $root->id());
    }
    if ($includeStrictResolver && $strictResolver === NULL) {
      $strictResolver = $this->createMock(JurisdictionHierarchyResolverInterface::class);
      $strictResolver->method('getRootJurisdictionId')->willReturn((int) $root->id());
    }

    $moduleHandler = NULL;
    if ($includeModuleHandler) {
      $moduleHandler = $this->createMock(ModuleHandlerInterface::class);
      $moduleHandler->method('moduleExists')->willReturnCallback(
        static fn(string $module): bool => match ($module) {
          'markaspot_areas' => $areasInstalled,
          'markaspot_fastmap' => $fastmapInstalled,
          default => FALSE,
        },
      );
    }

    return new FeatureScopeResolver(
      $entityTypeManager,
      $configFactory,
      $legacyResolver,
      $moduleHandler,
      $includeStrictResolver ? $strictResolver : NULL,
    );
  }

  /**
   * Builds a mock jurisdiction group entity.
   */
  private function createRootGroup(
    int $id,
    ?string $nuxtConfig,
    bool $published = TRUE,
    string $bundle = 'jur',
    bool $hasConfigField = TRUE,
    array $fields = [],
  ): GroupInterface {
    if ($hasConfigField) {
      $fields['field_nuxt_config'] = $nuxtConfig;
    }
    $group = $this->createMock(GroupInterface::class);
    $group->method('id')->willReturn((string) $id);
    $group->method('bundle')->willReturn($bundle);
    $group->method('isPublished')->willReturn($published);
    $group->method('isDefaultTranslation')->willReturn(TRUE);
    $group->method('getUntranslated')->willReturnSelf();
    $group->method('hasField')->willReturnCallback(
      static fn(string $name): bool => array_key_exists($name, $fields),
    );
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
