<?php

namespace Drupal\markaspot_nuxt;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Drupal\markaspot_nuxt\Authentication\SessionBoundApiKeyAuth;
use Drupal\markaspot_nuxt\Authentication\SessionBoundChallengeAuthenticationProvider;
use Drupal\markaspot_nuxt\Logging\CorrelationLoggersPass;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Service provider for markaspot_nuxt module.
 *
 * Registers json_form_widget dependent services only when that module is
 * available. This allows the module to be enabled before json_form_widget
 * during updates from older versions.
 *
 * Also overrides jsonapi.entity_resource with CachedCountEntityResource to
 * cache expensive COUNT queries for service_request collections.
 */
class MarkaspotNuxtServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    if (!$container->hasParameter('monolog.channel_handlers')) {
      return;
    }
    $container->addCompilerPass(new CorrelationLoggersPass());

    // Module YAML is already loaded; site YAML is loaded after register().
    // Defaults apply regardless of module order and remain overridable.
    // Monolog pushes handlers onto a stack: the last handler runs first, so a
    // database failure cannot prevent the stderr write.
    $container->setParameter('monolog.channel_handlers', [
      'default' => [
        'handlers' => [
          [
            'name' => 'correlation_drupal',
            // Preserve templates and variables for all existing Drupal sinks.
            'processors' => ['current_user', 'request_uri', 'ip', 'referer', 'filter_backtrace'],
          ],
          [
            'name' => 'correlation_stderr',
            'formatter' => 'correlation_json',
            'processors' => [],
          ],
        ],
      ],
    ]);
    $processors = $container->hasParameter('monolog.logger.processors')
      ? $container->getParameter('monolog.logger.processors') : [];
    $container->setParameter('monolog.logger.processors', array_unique([...$processors, 'correlation']));
  }

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container) {
    $this->alterSessionBoundAuthProviders($container);
    $this->alterJsonApiReadLanguage($container);

    // Override the JSON:API entity resource controller with our cached version.
    // Guard: only when the jsonapi module is enabled (service must exist).
    // KNOWN CONFLICT (dormant): jsonapi_extras' jsonapi_defaults submodule
    // would also setClass() on this service; whichever alter runs last wins
    // silently and the loser's behavior is dropped. jsonapi_defaults is NOT
    // enabled on this platform. If that changes, CachedCountEntityResource
    // must extend the jsonapi_defaults resource class instead of core's.
    if ($container->has('jsonapi.entity_resource')) {
      $definition = $container->getDefinition('jsonapi.entity_resource');
      $definition->setClass('Drupal\markaspot_nuxt\JsonApi\CachedCountEntityResource');
    }

    // Only register json_form dependent services if json_form_widget is active.
    // Check if json_form.string_helper exists (defined by json_form_widget).
    if ($container->has('json_form.string_helper')) {
      // Register boolean helper using fully qualified class name.
      $container->register('markaspot_nuxt.boolean_helper', 'Drupal\markaspot_nuxt\BooleanHelper');

      // Register extended string helper with color format support.
      $string_helper_definition = $container->getDefinition('json_form.string_helper');
      $container->register('markaspot_nuxt.string_helper', 'Drupal\markaspot_nuxt\ExtendedStringHelper')
        ->setArguments($string_helper_definition->getArguments());

      // Override json_form.router to add boolean and color support.
      $definition = $container->getDefinition('json_form.router');
      $definition->setClass('Drupal\markaspot_nuxt\ExtendedFieldTypeRouter');
      $definition->setArguments([
        new Reference('markaspot_nuxt.string_helper'),
        new Reference('json_form.object_helper'),
        new Reference('json_form.array_helper'),
        new Reference('json_form.integer_helper'),
        new Reference('markaspot_nuxt.boolean_helper'),
      ]);

      // Override json_form.value_handler to add boolean support.
      $definition = $container->getDefinition('json_form.value_handler');
      $definition->setClass('Drupal\markaspot_nuxt\ExtendedValueHandler');

      // Override json_form.object_helper to add additionalProperties support.
      $definition = $container->getDefinition('json_form.object_helper');
      $definition->setClass('Drupal\markaspot_nuxt\ExtendedObjectHelper');
    }
  }

  /**
   * Ensures Drupal cookie sessions take precedence over stateless auth.
   *
   * Both api_key_auth and basic_auth register at priority 100 while cookie auth
   * runs at priority 0. Wrapping them keeps requests carrying a Drupal session
   * cookie bound to the cookie authentication provider.
   */
  private function alterSessionBoundAuthProviders(ContainerBuilder $container): void {
    if (!$container->has('session_configuration')) {
      return;
    }

    $targets = [
      'services_api_key_auth.authentication.api_key_auth' => SessionBoundApiKeyAuth::class,
      'basic_auth.authentication.basic_auth' => SessionBoundChallengeAuthenticationProvider::class,
    ];

    foreach ($targets as $service_id => $wrapper_class) {
      if (!$container->hasDefinition($service_id)) {
        continue;
      }

      $original = $container->getDefinition($service_id);
      if ($original->getClass() === $wrapper_class) {
        continue;
      }

      $auth_tags = $original->getTag('authentication_provider');
      if ($auth_tags === []) {
        continue;
      }

      $inner_id = 'markaspot_nuxt.' . $service_id . '.inner';
      $inner = clone $original;
      $inner->clearTag('authentication_provider');
      $inner->setPublic(FALSE);
      $container->setDefinition($inner_id, $inner);

      $wrapper = new Definition($wrapper_class, [
        new Reference($inner_id),
        new Reference('session_configuration'),
      ]);
      foreach ($auth_tags as $attributes) {
        $wrapper->addTag('authentication_provider', $attributes);
      }
      foreach ($original->getTag('_provider') as $attributes) {
        $wrapper->addTag('_provider', $attributes);
      }
      $wrapper->setPublic($original->isPublic());
      $container->setDefinition($service_id, $wrapper);
    }
  }

  /**
   * Adds API read negotiation only when the JSON:API module is available.
   */
  private function alterJsonApiReadLanguage(ContainerBuilder $container): void {
    if (!$container->has('jsonapi.entity_resource')) {
      // Reduced kernels and module-install bootstraps can enable Nuxt before
      // JSON:API. Its base-path parameter does not exist in those containers.
      foreach (['jsonapi_read_language', 'jsonapi_entity_repository', 'jsonapi_page_cache_request_policy'] as $suffix) {
        $container->removeDefinition('markaspot_nuxt.' . $suffix);
      }
      return;
    }

    // Only the Internal Page Cache middleware needs a URL-cache bypass.
    // Decorating the shared policy would also disable normal HTTP caching.
    if ($container->hasDefinition('http_middleware.page_cache')) {
      $container->getDefinition('http_middleware.page_cache')
        ->replaceArgument(1, new Reference('markaspot_nuxt.jsonapi_page_cache_request_policy'));
    }

    // All JSON:API resource reads (including collections and includes) select
    // their translation before access checks in this service. The converter
    // also needs it for the initial access check on individual resource routes.
    foreach (['jsonapi.entity_access_checker' => 3, 'paramconverter.jsonapi.entity_uuid' => 1] as $service => $argument) {
      if ($container->hasDefinition($service)) {
        $container->getDefinition($service)->replaceArgument($argument, new Reference('markaspot_nuxt.jsonapi_entity_repository'));
      }
    }

  }

}
