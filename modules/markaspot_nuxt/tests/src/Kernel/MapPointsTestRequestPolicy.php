<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_nuxt\Kernel;

use Drupal\Core\PageCache\ChainRequestPolicy;
use Symfony\Component\HttpFoundation\Request;

/**
 * Lets GET requests of a kernel test reach the page caches.
 */
final class MapPointsTestRequestPolicy extends ChainRequestPolicy {

  /**
   * {@inheritdoc}
   */
  public function check(Request $request) {
    return $request->isMethodCacheable() ? (parent::check($request) ?? self::ALLOW) : self::DENY;
  }

}
