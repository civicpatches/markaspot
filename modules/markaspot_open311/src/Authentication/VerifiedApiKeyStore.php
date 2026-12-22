<?php

declare(strict_types=1);

namespace Drupal\markaspot_open311\Authentication;

use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Holds verified API key credential identities keyed by request instance.
 */
final class VerifiedApiKeyStore {

  /**
   * Confirmed key and account IDs by request.
   *
   * @var \WeakMap<\Symfony\Component\HttpFoundation\Request, array{string, string}>
   */
  private \WeakMap $verified;

  /**
   * Constructs the request-scoped credential store.
   */
  public function __construct() {
    $this->verified = new \WeakMap();
  }

  /**
   * Clears any recorded credential identity for the given request.
   */
  public function clear(Request $request): void {
    unset($this->verified[$request]);
  }

  /**
   * Records a verified API key ID bound to the authenticated account ID.
   */
  public function record(Request $request, string $keyId, string $accountId): void {
    $this->verified[$request] = [$keyId, $accountId];
  }

  /**
   * Returns the verified key ID for this request and its current account.
   */
  public function credentialId(Request $request, AccountInterface $account): ?string {
    $identity = $this->verified[$request] ?? NULL;
    return $identity !== NULL && $identity[1] === (string) $account->id() ? $identity[0] : NULL;
  }

}
