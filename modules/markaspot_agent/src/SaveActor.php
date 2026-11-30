<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Authentication\AuthenticationCollectorInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Session\WriteSafeSessionHandlerInterface;
use Drupal\markaspot_agent\Enum\SystemPath;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Identifies who acted on the main web request during a report save.
 */
final class SaveActor {

  /**
   * Constructs the save actor resolver.
   */
  public function __construct(
    private readonly RequestStack $requests,
    private readonly AuthenticationCollectorInterface $providers,
    private readonly AccountProxyInterface $currentUser,
    private readonly WriteSafeSessionHandlerInterface $sessionHandler,
  ) {}

  /**
   * Returns the acting account or a fixed path for a system save.
   */
  public function identify(): AccountInterface|SystemPath {
    $request = $this->requests->getCurrentRequest();
    if ($request === NULL) {
      return SystemPath::NoWebRequest;
    }

    foreach ($this->providers->getSortedProviders() as $id => $provider) {
      if ($id !== 'cookie' && $provider->applies($request)) {
        return match ($id) {
          'api_key_auth' => SystemPath::ApiKeyAuth,
          'basic_auth' => SystemPath::BasicAuth,
          default => SystemPath::OtherAuth,
        };
      }
    }

    if ($request !== $this->requests->getMainRequest()) {
      return SystemPath::Subrequest;
    }

    // Each of these product routes runs queue items in the calling session.
    if (in_array($request->attributes->get('_route'), [
      'markaspot_ai.processing_run',
      'markaspot_ai.admin_process_queue',
    ], TRUE)) {
      return SystemPath::QueueWorker;
    }

    // Drupal's account switcher disables session writes even for the same UID.
    if (!$this->sessionHandler->isSessionWritable()) {
      return SystemPath::SessionWriteDisabled;
    }

    if (!$request->hasSession() || !$this->providers->getProvider('cookie')?->applies($request)) {
      return SystemPath::NoCookieLogin;
    }

    $session = $request->getSession();
    $account = (int) $this->currentUser->id();
    if (!$this->currentUser->isAuthenticated() || $session->getId() === '' || (int) $session->get('uid', 0) !== $account) {
      return SystemPath::CookieAccountMismatch;
    }

    return $this->currentUser->getAccount();
  }

}
