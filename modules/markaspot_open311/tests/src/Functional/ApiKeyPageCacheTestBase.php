<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_open311\Functional;

use Drupal\Tests\BrowserTestBase;
use Psr\Http\Message\ResponseInterface;

/**
 * Builds a minimal test site that can discover Mark-a-Spot profile modules.
 */
abstract class ApiKeyPageCacheTestBase extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected $profile = 'testing';

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function initMink(): void {
    // All assertions use real HTTP via Guzzle, including the session login.
  }

  /**
   * Sends a fresh HTTP request without a persistent cookie jar by default.
   */
  protected function request(string $path, array $headers = [], string $method = 'GET', array $options = []): ResponseInterface {
    return $this->container->get('http_client')->request($method, $this->getAbsoluteUrl($path), $options + [
      'headers' => $headers + ['Accept' => 'application/json'],
      'http_errors' => FALSE,
      'allow_redirects' => FALSE,
      'cookies' => FALSE,
    ]);
  }

  /**
   * {@inheritdoc}
   */
  protected function prepareSettings(): void {
    parent::prepareSettings();

    // PHPUnit treats stderr from an isolated test process as an error.
    $this->setContainerParameter('monolog.channel_handlers', [
      'default' => ['handlers' => ['correlation_drupal']],
    ]);

    // Make the profile modules discoverable only within this test site.
    $modules = dirname(__DIR__, 4);
    $this->assertTrue(symlink($modules, $this->root . '/' . $this->siteDirectory . '/modules'));
  }

  /**
   * {@inheritdoc}
   */
  protected function cleanupEnvironment(): void {
    // Remove the link before core chmods the test site's files and directories.
    $link = $this->root . '/' . $this->siteDirectory . '/modules';
    if (is_link($link)) {
      unlink($link);
    }
    parent::cleanupEnvironment();
  }

}
