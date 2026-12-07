<?php

declare(strict_types=1);

namespace Drupal\markaspot_open311\PageCache;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\PageCache\RequestPolicyInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Bypasses the page cache for requests carrying an API key.
 */
final class ApiKeyRequestPolicy implements RequestPolicyInterface {

  /**
   * Constructs the API key request policy.
   */
  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function check(Request $request): ?string {
    $settings = $this->configFactory->get('services_api_key_auth.settings');

    $headerName = $settings->get('api_key_request_header_name');
    if (is_string($headerName) && $headerName !== '') {
      foreach ($request->headers->all($headerName) as $value) {
        if (is_string($value) && $value !== '') {
          return self::DENY;
        }
      }
    }

    // Reading the whole InputBag avoids exceptions on array parameters.
    $parameters = [
      'api_key_post_parameter_name' => $request->request->all(),
      'api_key_get_parameter_name' => $request->query->all(),
    ];
    foreach ($parameters as $setting => $values) {
      $name = $settings->get($setting);
      if (is_string($name) && $name !== '') {
        $value = $values[$name] ?? NULL;
        if (is_string($value) && $value !== '') {
          return self::DENY;
        }
      }
    }

    return NULL;
  }

}
