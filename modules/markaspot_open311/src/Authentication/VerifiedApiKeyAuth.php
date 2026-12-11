<?php

declare(strict_types=1);

namespace Drupal\markaspot_open311\Authentication;

use Drupal\Core\Authentication\AuthenticationProviderInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\services_api_key_auth\Entity\ApiKey;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Records the credential identity after successful API key authentication.
 */
final class VerifiedApiKeyAuth implements AuthenticationProviderInterface {

  /**
   * Confirmed key and account IDs by request.
   *
   * @var \WeakMap<\Symfony\Component\HttpFoundation\Request, array{string, string}>
   */
  private \WeakMap $verified;

  public function __construct(
    private readonly AuthenticationProviderInterface $inner,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
    $this->verified = new \WeakMap();
  }

  /**
   * {@inheritdoc}
   */
  public function applies(Request $request) {
    return $this->inner->applies($request);
  }

  /**
   * {@inheritdoc}
   */
  public function authenticate(Request $request) {
    unset($this->verified[$request]);
    $account = $this->inner->authenticate($request);
    if (!$request->isMethod('GET') || !$account instanceof UserInterface || !$account->isActive()) {
      return $account;
    }

    $grants = $this->configFactory->get('markaspot_open311.restricted_list_filters')->get('grants');
    if (!is_array($grants) || $grants === []) {
      return $account;
    }

    // Reuse the provider's source and precedence for the actual credential.
    // Verify a unique, enabled match before recording the ID, never its secret.
    $getKey = [$this->inner, 'getKey'];
    if (!is_callable($getKey)) {
      return $account;
    }
    $secret = $getKey($request);
    if (!is_string($secret) || $secret === '') {
      return $account;
    }

    $matches = $this->entityTypeManager->getStorage('api_key')->loadByProperties(['key' => $secret]);
    $key = reset($matches);
    if (count($matches) === 1 && $key instanceof ApiKey && $key->status()
      && $key->get('user_uuid') === $account->uuid()
      && is_string($key->get('key')) && hash_equals($key->get('key'), $secret)) {
      $this->verified[$request] = [(string) $key->id(), (string) $account->id()];
    }
    return $account;
  }

  /**
   * Returns the verified key ID for this request and its current account.
   */
  public function credentialId(Request $request, AccountInterface $account): ?string {
    $identity = $this->verified[$request] ?? NULL;
    return $identity !== NULL && $identity[1] === (string) $account->id() ? $identity[0] : NULL;
  }

}
