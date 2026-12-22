<?php

declare(strict_types=1);

namespace Drupal\markaspot_open311\DependencyInjection;

use Drupal\markaspot_open311\Authentication\VerifiedApiKeyAuth;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Wraps the services_api_key_auth provider when that module is enabled.
 *
 * Runs at positive priority before ModifyServiceDefinitionsPass so session
 * precedence wrappers (such as markaspot_nuxt) still wrap on the outside while
 * keeping the original _provider tag intact for REST config dependencies.
 */
final class VerifiedApiKeyAuthPass implements CompilerPassInterface {

  /**
   * {@inheritdoc}
   */
  public function process(ContainerBuilder $container): void {
    $serviceId = 'services_api_key_auth.authentication.api_key_auth';
    if (!$container->hasDefinition($serviceId)) {
      return;
    }

    $original = $container->getDefinition($serviceId);
    if ($original->getClass() === VerifiedApiKeyAuth::class) {
      return;
    }

    $authTags = $original->getTag('authentication_provider');
    if ($authTags === []) {
      return;
    }

    $innerId = 'markaspot_open311.services_api_key_auth.inner';
    $inner = clone $original;
    $inner->clearTag('authentication_provider');
    $inner->setPublic(FALSE);
    $container->setDefinition($innerId, $inner);

    $wrapper = new Definition(VerifiedApiKeyAuth::class, [
      new Reference($innerId),
      new Reference('config.factory'),
      new Reference('entity_type.manager'),
      new Reference('markaspot_open311.verified_api_key_store'),
    ]);
    foreach ($authTags as $attributes) {
      $wrapper->addTag('authentication_provider', $attributes);
    }
    foreach ($original->getTag('_provider') as $attributes) {
      $wrapper->addTag('_provider', $attributes);
    }
    $wrapper->setPublic($original->isPublic());
    $container->setDefinition($serviceId, $wrapper);
  }

}
