<?php

declare(strict_types=1);

namespace Drupal\markaspot_nuxt\Controller;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\file\FileInterface;
use Drupal\group\Entity\GroupInterface;
use Drupal\markaspot_group\Trait\JurisdictionIdResolverTrait;
use Drupal\markaspot_nuxt\Service\JurisdictionFontService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves jurisdiction-scoped WOFF2 font binaries from private storage.
 */
final class JurisdictionFontController extends ControllerBase {

  use JurisdictionIdResolverTrait;

  /**
   * Constructs a JurisdictionFontController.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    ConfigFactoryInterface $config_factory,
    protected JurisdictionFontService $jurisdictionFontService,
  ) {
    $this->entityTypeManager = $entity_type_manager;
    $this->configFactory = $config_factory;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('config.factory'),
      $container->get('markaspot_nuxt.jurisdiction_font_service'),
    );
  }

  /**
   * Serves a verified WOFF2 font file for a published jurisdiction.
   */
  public function serve(Request $request, string $jurisdiction, string $font): Response {
    if (preg_match('/^[a-z0-9_-]{1,64}$/', $jurisdiction) !== 1
      || preg_match('/^([0-9a-f]{64})\.woff2$/', $font, $matches) !== 1) {
      return $this->notFound();
    }
    $hash = $matches[1];

    $jurType = $this->getJurisdictionGroupType();
    $resolvedId = $this->resolveJurisdictionId($jurisdiction, $jurType);
    if ($resolvedId === NULL) {
      return $this->notFound();
    }

    $group = $this->entityTypeManager()->getStorage('group')->load($resolvedId);
    if (!$group instanceof GroupInterface
      || !$this->isJurisdictionGroup($group)
      || !$group->isPublished()) {
      return $this->notFound();
    }

    $face = $this->jurisdictionFontService->findFaceByHash($group, $hash);
    if ($face === NULL) {
      return $this->notFound();
    }

    $file = $this->entityTypeManager()->getStorage('file')->load((int) $face['fid']);
    $expectedUri = $this->jurisdictionFontService->buildPrivateUri((int) $group->id(), $hash);
    if (!$file instanceof FileInterface || $file->getFileUri() !== $expectedUri) {
      $this->getLogger('markaspot_nuxt')->warning(
        'Font file mismatch or missing entity for jurisdiction @gid and hash @hash.',
        ['@gid' => $group->id(), '@hash' => $hash]
      );
      return $this->notFound();
    }

    $bytes = @file_get_contents(
      $file->getFileUri(),
      FALSE,
      NULL,
      0,
      JurisdictionFontService::MAX_FILE_BYTES + 1,
    );
    if (!is_string($bytes)
      || $this->jurisdictionFontService->validateWoff2Bytes($bytes) !== NULL
      || !hash_equals($hash, hash('sha256', $bytes))) {
      $this->getLogger('markaspot_nuxt')->warning(
        'Font file unreadable, hash-mismatched, or invalid WOFF2 bytes for jurisdiction @gid and hash @hash.',
        ['@gid' => $group->id(), '@hash' => $hash]
      );
      return $this->notFound();
    }

    return new Response($bytes, 200, [
      'Content-Type' => 'font/woff2',
      'X-Content-Type-Options' => 'nosniff',
      'Cache-Control' => 'public, max-age=31536000, immutable',
      'X-Accel-Expires' => '0',
    ]);
  }

  /**
   * Builds a fail-closed, uncached 404 response.
   */
  private function notFound(): Response {
    return new Response('Not Found', 404, [
      'Content-Type' => 'text/plain; charset=UTF-8',
      'Cache-Control' => 'no-store',
      'X-Accel-Expires' => '0',
    ]);
  }

}
