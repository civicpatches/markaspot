<?php

declare(strict_types=1);

namespace Drupal\markaspot_nuxt\Authentication;

use Drupal\Core\Authentication\AuthenticationProviderInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\SessionConfigurationInterface;
use Drupal\services_api_key_auth\Authentication\Provider\ApiKeyAuth;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;

/**
 * Session-bound ApiKeyAuth wrapper preserving ApiKeyAuth type compatibility.
 *
 * Extends ApiKeyAuth so services type-hinting the concrete provider class
 * (such as services_api_key_auth's DisallowApiKeyRequests cache policy) accept
 * the wrapped service across 3.x/4.x constructor signatures while keeping
 * Drupal session cookies bound ahead of stateless API key credentials.
 *
 * @phpstan-ignore class.extendsDeprecatedClass
 */
final class SessionBoundApiKeyAuth extends ApiKeyAuth implements SessionBoundAuthenticationProviderInterface {

  /**
   * Constructs a session-bound API key authentication wrapper.
   */
  public function __construct(
    private readonly AuthenticationProviderInterface $inner,
    private readonly SessionConfigurationInterface $sessionConfiguration,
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
    $account = $this->inner->authenticate($request);
    return $account instanceof AccountInterface ? $account : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function hasUnderlyingCredentials(Request $request): bool {
    return (bool) $this->inner->applies($request);
  }

  /**
   * {@inheritdoc}
   */
  public function cleanup(Request $request) {
    if ($this->sessionConfiguration->hasSession($request)) {
      return;
    }
    if (method_exists($this->inner, 'cleanup')) {
      $this->inner->cleanup($request);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function handleException(ExceptionEvent $event) {
    if ($this->sessionConfiguration->hasSession($event->getRequest())) {
      return FALSE;
    }
    if (method_exists($this->inner, 'handleException')) {
      return $this->inner->handleException($event);
    }
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function getKey(Request $request) {
    if (method_exists($this->inner, 'getKey')) {
      return $this->inner->getKey($request);
    }
    return FALSE;
  }

}
