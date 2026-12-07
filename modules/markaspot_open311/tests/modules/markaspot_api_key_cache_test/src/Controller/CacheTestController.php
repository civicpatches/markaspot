<?php

declare(strict_types=1);

namespace Drupal\markaspot_api_key_cache_test\Controller;

use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Controller\ControllerBase;

/**
 * Serves a cacheable response that identifies the active test account.
 */
final class CacheTestController extends ControllerBase {

  /**
   * Returns the active account name.
   */
  public function identity(): CacheableJsonResponse {
    $response = new CacheableJsonResponse([
      'account' => $this->currentUser()->isAnonymous() ? 'anonymous' : $this->currentUser()->getAccountName(),
    ]);
    $response->getCacheableMetadata()->addCacheContexts(['user']);
    return $response;
  }

}
