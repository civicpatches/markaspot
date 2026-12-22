<?php

declare(strict_types=1);

namespace Drupal\markaspot_nuxt\Cache;

use Drupal\Core\PageCache\RequestPolicyInterface;
use Drupal\markaspot_group\Service\WorkspaceVisibilityInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Bypasses Dynamic Page Cache for requests carrying a public API key.
 *
 * Workspace visibility narrows form_only queries to anonymous-equivalent scope
 * when an API key is present, even if a Drupal session cookie binds the account
 * to a staff user. Denying Dynamic Page Cache prevents cached staff responses
 * from being served to API-key-carrying requests or vice versa.
 */
final class DisallowApiKeyDynamicPageCachePolicy implements RequestPolicyInterface {

  /**
   * Constructs the Dynamic Page Cache request policy.
   *
   * @param \Drupal\markaspot_group\Service\WorkspaceVisibilityInterface|null $workspaceVisibility
   *   The workspace visibility service, when markaspot_group is installed.
   */
  public function __construct(
    private readonly ?WorkspaceVisibilityInterface $workspaceVisibility = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function check(Request $request): ?string {
    if ($this->workspaceVisibility?->requestUsesPublicApiKey($request) === TRUE) {
      return static::DENY;
    }
    return NULL;
  }

}
