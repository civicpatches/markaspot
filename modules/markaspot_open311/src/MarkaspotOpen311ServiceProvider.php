<?php

declare(strict_types=1);

namespace Drupal\markaspot_open311;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Drupal\markaspot_open311\DependencyInjection\VerifiedApiKeyAuthPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;

/**
 * Service provider for markaspot_open311.
 */
class MarkaspotOpen311ServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    $container->addCompilerPass(new VerifiedApiKeyAuthPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 10);
  }

}
