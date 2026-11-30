<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Cache;

use Drupal\Core\Cache\Context\CacheContextInterface;
use Drupal\group\Cache\Context\GroupPermissionsCacheContext;
use Drupal\markaspot_agent\ReportListRequest;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Disables stored collection counts when they depend on live proposals.
 */
final class ReportListPermissionsCacheContext implements CacheContextInterface {

  /**
   * Constructs the Group permissions context decorator.
   */
  public function __construct(
    private readonly CacheContextInterface $inner,
    private readonly RequestStack $requests,
    private readonly ReportListRequest $listRequest,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getLabel() {
    return GroupPermissionsCacheContext::getLabel();
  }

  /**
   * {@inheritdoc}
   */
  public function getContext() {
    return $this->inner->getContext();
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheableMetadata() {
    $metadata = $this->inner->getCacheableMetadata();
    if ($this->listRequest->root($this->requests->getCurrentRequest()) !== NULL) {
      // CachedCountEntityResource reads this metadata before deciding whether
      // to wrap the count query in its cache. Keep Group's tags and contexts.
      $metadata = (clone $metadata)->setCacheMaxAge(0);
    }
    return $metadata;
  }

}
