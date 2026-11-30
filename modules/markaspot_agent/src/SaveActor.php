<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Authentication\AuthenticationCollectorInterface;
use Drupal\Core\Session\AccountProxyInterface;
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
  ) {}

  /**
   * Returns the acting account ID or a fixed code for a system save.
   */
  public function identify(): int|string {
    $request = $this->requests->getMainRequest();
    if ($request === NULL) {
      return 'no_web_request';
    }

    try {
      // StaffIntakeSession uses the same provider and session checks before
      // issuing a ticket binding. A decision needs only the account ID.
      foreach ($this->providers->getSortedProviders() as $id => $provider) {
        if ($id !== 'cookie' && $provider->applies($request)) {
          return match ($id) {
            'api_key_auth', 'basic_auth' => $id,
            default => 'other_auth',
          };
        }
      }

      if (!$request->hasSession() || !$this->providers->getProvider('cookie')?->applies($request)) {
        return 'no_cookie_login';
      }

      $session = $request->getSession();
      $account = (int) $this->currentUser->id();
      if (!$this->currentUser->isAuthenticated() || $session->getId() === '' || (int) $session->get('uid', 0) !== $account) {
        return 'cookie_account_mismatch';
      }

      return $account;
    }
    catch (\Throwable) {
      return 'unverified_request';
    }
  }

}
