<?php

declare(strict_types=1);

namespace Drupal\markaspot_open311\Authentication;

use Drupal\Core\Authentication\AuthenticationProviderInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\services_api_key_auth\Authentication\Provider\ApiKeyAuth;
use Drupal\services_api_key_auth\Entity\ApiKey;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;

/**
 * Records the credential identity after successful API key authentication.
 *
 * Extends ApiKeyAuth so consumers type-hinting the concrete provider class
 * (such as services_api_key_auth's DisallowApiKeyRequests cache policy) accept
 * the wrapped service without a TypeError across 3.x/4.x constructor changes.
 *
 * @phpstan-ignore class.extendsDeprecatedClass
 */
final class VerifiedApiKeyAuth extends ApiKeyAuth {

  /**
   * Constructs the verifying API key authentication wrapper.
   */
  public function __construct(
    private readonly AuthenticationProviderInterface $inner,
    private readonly ConfigFactoryInterface $open311ConfigFactory,
    private readonly EntityTypeManagerInterface $open311EntityTypeManager,
    private readonly VerifiedApiKeyStore $store,
  ) {}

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
    $this->store->clear($request);
    $account = $this->inner->authenticate($request);
    if (!$request->isMethod('GET') || !$account instanceof UserInterface) {
      return $account;
    }

    $grants = $this->open311ConfigFactory->get('markaspot_open311.restricted_list_filters')->get('grants');
    if (!is_array($grants) || $grants === []) {
      return $account;
    }

    // Reuse the provider's source and precedence for the actual credential.
    // Verify a unique, enabled match before recording the ID, never its secret.
    // Blocked accounts only qualify when the key explicitly opts into
    // allow_blocked_user (supported by newer services_api_key_auth revisions);
    // older revisions omit that property and stay restricted to active users.
    $secret = $this->getKey($request);
    if (!is_string($secret) || $secret === '') {
      return $account;
    }

    $matches = $this->open311EntityTypeManager->getStorage('api_key')->loadByProperties(['key' => $secret]);
    $key = reset($matches);
    if (count($matches) === 1 && $key instanceof ApiKey && $key->status()
      && ($account->isActive() || $key->get('allow_blocked_user') === TRUE)
      && $key->get('user_uuid') === $account->uuid()
      && is_string($key->get('key')) && hash_equals($key->get('key'), $secret)) {
      $this->store->record($request, (string) $key->id(), (string) $account->id());
    }
    return $account;
  }

  /**
   * {@inheritdoc}
   */
  public function cleanup(Request $request) {
    $this->store->clear($request);
    if (method_exists($this->inner, 'cleanup')) {
      $this->inner->cleanup($request);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function handleException(ExceptionEvent $event) {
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

  /**
   * Returns the verified key ID for this request and its current account.
   */
  public function credentialId(Request $request, AccountInterface $account): ?string {
    return $this->store->credentialId($request, $account);
  }

}
