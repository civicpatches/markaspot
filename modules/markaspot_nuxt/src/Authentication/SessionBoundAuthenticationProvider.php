<?php

declare(strict_types=1);

namespace Drupal\markaspot_nuxt\Authentication;

use Drupal\Core\Authentication\AuthenticationProviderInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\SessionConfigurationInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Gives Drupal session cookies precedence over stateless auth providers.
 *
 * Stateless providers such as api_key_auth and basic_auth register at priority
 * 100 while cookie authentication runs at priority 0. Declining requests that
 * already carry a Drupal session cookie keeps each request bound to a single
 * authentication method.
 */
class SessionBoundAuthenticationProvider implements SessionBoundAuthenticationProviderInterface {

  /**
   * Constructs a session-bound authentication provider wrapper.
   *
   * @param \Drupal\Core\Authentication\AuthenticationProviderInterface $inner
   *   The wrapped authentication provider.
   * @param \Drupal\Core\Session\SessionConfigurationInterface $sessionConfiguration
   *   The Drupal session configuration.
   */
  public function __construct(
    protected readonly AuthenticationProviderInterface $inner,
    protected readonly SessionConfigurationInterface $sessionConfiguration,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function applies(Request $request): bool {
    if ($this->sessionConfiguration->hasSession($request)) {
      return FALSE;
    }
    return (bool) $this->inner->applies($request);
  }

  /**
   * {@inheritdoc}
   */
  public function authenticate(Request $request): ?AccountInterface {
    if ($this->sessionConfiguration->hasSession($request)) {
      return NULL;
    }
    // Normalize non-AccountInterface failure values (such as FALSE from
    // orphaned API key lookups) so strict typing never turns them into 500s.
    $account = $this->inner->authenticate($request);
    return $account instanceof AccountInterface ? $account : NULL;
  }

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
  public function hasUnderlyingCredentials(Request $request): bool {
    return (bool) $this->inner->applies($request);
  }

}
