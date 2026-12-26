<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_passwordless\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Language\LanguageInterface;
use Drupal\language\Config\LanguageConfigOverride;
use Drupal\language\ConfigurableLanguageManagerInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests passwordless mail update coverage.
 */
#[Group('markaspot_passwordless')]
final class PasswordlessMailUpdateTest extends UnitTestCase {

  /**
   * Tests sites that skipped the German repair receive a new update path.
   */
  public function testGermanMailRepairHasNewUpdatePath(): void {
    $source = file_get_contents(dirname(__DIR__, 3) . '/markaspot_passwordless.install');
    $this->assertIsString($source);

    $this->assertStringContainsString('function markaspot_passwordless_update_11908()', $source);
    $this->assertStringContainsString('return markaspot_passwordless_update_11907();', $source);
  }

  /**
   * Existing sites get the shipped Hungarian text; own texts stay untouched.
   */
  #[DataProvider('hungarianSites')]
  public function testHungarianMailUpdate(bool $installed, bool $isNew, bool $writes): void {
    require_once dirname(__DIR__, 3) . '/markaspot_passwordless.install';
    $shipped = Yaml::decode((string) file_get_contents(
      dirname(__DIR__, 3) . '/config/install/language/hu/markaspot_passwordless.mail.yml',
    ));

    $override = $this->createMock(LanguageConfigOverride::class);
    $override->method('isNew')->willReturn($isNew);
    $override->expects($writes ? $this->once() : $this->never())
      ->method('set')
      ->with('verification_code', $shipped['verification_code'])
      ->willReturnSelf();
    $override->expects($writes ? $this->once() : $this->never())->method('save');
    $languageManager = $this->createMock(ConfigurableLanguageManagerInterface::class);
    $languageManager->method('getLanguage')->with('hu')
      ->willReturn($installed ? $this->createMock(LanguageInterface::class) : NULL);
    $languageManager->method('getLanguageConfigOverride')
      ->with('hu', 'markaspot_passwordless.mail')
      ->willReturn($override);
    $container = new ContainerBuilder();
    $container->set('language_manager', $languageManager);
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);

    $this->assertNotSame('', (string) markaspot_passwordless_update_11910());
  }

  /**
   * Whether Hungarian is installed, whether a text is missing, and the result.
   */
  public static function hungarianSites(): array {
    return [
      'text missing' => [TRUE, TRUE, TRUE],
      'own text exists' => [TRUE, FALSE, FALSE],
      'language not installed' => [FALSE, TRUE, FALSE],
    ];
  }

}
