<?php

declare(strict_types=1);

namespace Drupal\markaspot_nuxt\Authentication;

use Drupal\Core\Authentication\AuthenticationProviderChallengeInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Http\Exception\CacheableUnauthorizedHttpException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Session-bound authentication wrapper preserving challenge delegation.
 */
final class SessionBoundChallengeAuthenticationProvider extends SessionBoundAuthenticationProvider implements AuthenticationProviderChallengeInterface {

  /**
   * {@inheritdoc}
   */
  public function challengeException(Request $request, \Exception $previous): ?HttpExceptionInterface {
    // Core skips challenges when cookie auth applies; keep this guard for
    // direct provider calls carrying a Drupal session cookie.
    if ($this->sessionConfiguration->hasSession($request)) {
      return NULL;
    }
    if ($this->inner instanceof AuthenticationProviderChallengeInterface) {
      $exception = $this->inner->challengeException($request, $previous);
      if ($exception instanceof CacheableUnauthorizedHttpException) {
        // Vary cached 401 challenges on session cookie presence so a warm
        // Dynamic Page Cache entry for cookieless anonymous callers is never
        // replayed to a stale-session request (which must stay 403).
        $cacheability = CacheableMetadata::createFromObject($exception)
          ->addCacheContexts(['session.exists']);
        $headers = $exception->getHeaders();
        $wrapped = new CacheableUnauthorizedHttpException(
          $cacheability,
          (string) ($headers['WWW-Authenticate'] ?? ''),
          $exception->getMessage(),
          $exception->getPrevious(),
          $exception->getCode(),
        );
        if (count($headers) > 1) {
          $wrapped->setHeaders($headers);
        }
        return $wrapped;
      }
      return $exception;
    }
    return NULL;
  }

}
