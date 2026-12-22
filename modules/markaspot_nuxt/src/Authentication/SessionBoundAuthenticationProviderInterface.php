<?php

declare(strict_types=1);

namespace Drupal\markaspot_nuxt\Authentication;

use Drupal\Core\Authentication\AuthenticationProviderInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Contract for session-bound authentication provider wrappers.
 */
interface SessionBoundAuthenticationProviderInterface extends AuthenticationProviderInterface {

  /**
   * Checks whether the wrapped provider detects credentials on the request.
   *
   * Unlike applies(), this ignores session precedence so strict session-only
   * verifiers can still detect and reject mixed-credential requests.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The incoming request.
   *
   * @return bool
   *   TRUE when the wrapped provider recognizes credentials on the request.
   */
  public function hasUnderlyingCredentials(Request $request): bool;

}
