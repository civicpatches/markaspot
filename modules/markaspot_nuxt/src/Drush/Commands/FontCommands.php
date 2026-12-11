<?php

declare(strict_types=1);

namespace Drupal\markaspot_nuxt\Drush\Commands;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\group\Entity\GroupInterface;
use Drupal\markaspot_group\Trait\JurisdictionIdResolverTrait;
use Drupal\markaspot_nuxt\Service\JurisdictionFontService;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Drush commands for importing and clearing jurisdiction WOFF2 fonts.
 */
final class FontCommands extends DrushCommands {

  use JurisdictionIdResolverTrait;

  /**
   * Constructs FontCommands.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
    protected JurisdictionFontService $jurisdictionFontService,
  ) {
    parent::__construct();
  }

  /**
   * Instantiates the command via Drush discovery.
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('entity_type.manager'),
      $container->get('config.factory'),
      $container->get('markaspot_nuxt.jurisdiction_font_service'),
    );
  }

  /**
   * Imports a WOFF2 font face or assigns a shared font family for a slot.
   *
   * @param string $jurisdiction
   *   Jurisdiction group ID or slug.
   * @param array<string, mixed> $options
   *   Command options (slot, family, weight, style, file).
   */
  #[CLI\Command(name: 'markaspot:fonts:import')]
  #[CLI\Argument(name: 'jurisdiction', description: 'Jurisdiction group ID or slug.')]
  #[CLI\Option(name: 'slot', description: 'Typography slot (heading or body).')]
  #[CLI\Option(name: 'family', description: 'Font family name (1-64 ASCII letters, digits, or spaces).')]
  #[CLI\Option(name: 'weight', description: 'Font weight (100..900 step 100). Required when --file is given.')]
  #[CLI\Option(name: 'style', description: 'Font style (normal or italic).')]
  #[CLI\Option(name: 'file', description: 'Path to a WOFF2 file. Omit to assign a shared family to an empty slot.')]
  #[CLI\Usage(name: 'drush markaspot:fonts:import example-city --slot=heading --family="Overpass" --weight=600 --style=normal --file=/path/to/overpass.woff2', description: 'Import a WOFF2 face into the heading slot.')]
  #[CLI\Usage(name: 'drush markaspot:fonts:import example-city --slot=heading --family="Brand Sans"', description: 'Assign a shared font family already configured on the body slot.')]
  public function import(
    string $jurisdiction,
    array $options = [
      'slot' => NULL,
      'family' => NULL,
      'weight' => NULL,
      'style' => 'normal',
      'file' => NULL,
    ],
  ): void {
    $group = $this->loadGroupOrThrow($jurisdiction);
    $slot = (string) ($options['slot'] ?? '');
    $family = (string) ($options['family'] ?? '');
    $filePath = $options['file'] ?? NULL;

    if ($filePath === NULL || $filePath === '') {
      $this->jurisdictionFontService->setFamily($group, $slot, $family);
      $this->logger()?->success(sprintf(
        'Updated %s font family to "%s" for jurisdiction %s.',
        $slot,
        trim($family),
        $group->id()
      ));
      return;
    }

    if (!is_string($filePath) || !is_file($filePath) || !is_readable($filePath)) {
      throw new \RuntimeException(sprintf('Font file is not readable: %s', (string) $filePath), 1);
    }

    $fileSize = @filesize($filePath);
    if ($fileSize === FALSE || $fileSize > JurisdictionFontService::MAX_FILE_BYTES) {
      throw new \InvalidArgumentException('Font file exceeds the 512 KB limit.', 1);
    }

    $bytes = @file_get_contents($filePath);
    if (!is_string($bytes)) {
      throw new \RuntimeException(sprintf('Failed to read font file: %s', $filePath), 1);
    }

    $weight = $options['weight'] ?? NULL;
    $style = (string) ($options['style'] ?? 'normal');

    $this->jurisdictionFontService->importFace($group, $slot, $family, $weight, $style, $bytes);
    $this->logger()?->success(sprintf(
      'Imported %s font "%s" (%s %s) for jurisdiction %s.',
      $slot,
      trim($family),
      (string) $weight,
      $style,
      $group->id()
    ));
  }

  /**
   * Clears configured font faces from one or all typography slots.
   *
   * @param string $jurisdiction
   *   Jurisdiction group ID or slug.
   * @param array<string, mixed> $options
   *   Command options (slot).
   */
  #[CLI\Command(name: 'markaspot:fonts:clear')]
  #[CLI\Argument(name: 'jurisdiction', description: 'Jurisdiction group ID or slug.')]
  #[CLI\Option(name: 'slot', description: 'Optional slot (heading or body). Omit to clear both slots.')]
  #[CLI\Usage(name: 'drush markaspot:fonts:clear example-city --slot=heading', description: 'Clear only the heading font slot.')]
  #[CLI\Usage(name: 'drush markaspot:fonts:clear example-city', description: 'Clear both heading and body font slots.')]
  public function clear(string $jurisdiction, array $options = ['slot' => NULL]): void {
    $group = $this->loadGroupOrThrow($jurisdiction);
    $slot = $options['slot'] ?? NULL;

    if ($slot !== NULL && $slot !== '') {
      $this->jurisdictionFontService->clearSlot($group, (string) $slot);
      $this->logger()?->success(sprintf('Cleared %s font slot for jurisdiction %s.', $slot, $group->id()));
      return;
    }

    $this->jurisdictionFontService->clearAll($group);
    $this->logger()?->success(sprintf('Cleared all font slots for jurisdiction %s.', $group->id()));
  }

  /**
   * Resolves and loads a published jurisdiction group or throws.
   */
  private function loadGroupOrThrow(string $jurisdiction): GroupInterface {
    $jurType = $this->getJurisdictionGroupType();
    $resolvedId = $this->resolveJurisdictionId($jurisdiction, $jurType);
    if ($resolvedId === NULL) {
      throw new \InvalidArgumentException(sprintf('Jurisdiction not found: %s', $jurisdiction), 1);
    }

    $group = $this->entityTypeManager->getStorage('group')->load($resolvedId);
    if (!$group instanceof GroupInterface || !$this->isJurisdictionGroup($group)) {
      throw new \InvalidArgumentException(sprintf('Jurisdiction not found: %s', $jurisdiction), 1);
    }

    return $group;
  }

}
