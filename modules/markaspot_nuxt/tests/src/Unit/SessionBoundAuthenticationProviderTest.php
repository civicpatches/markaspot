<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_nuxt\Unit;

use Drupal\Core\Authentication\AuthenticationProviderChallengeInterface;
use Drupal\Core\Authentication\AuthenticationProviderInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Http\Exception\CacheableUnauthorizedHttpException;
use Drupal\Core\PageCache\RequestPolicyInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\SessionConfigurationInterface;
use Drupal\markaspot_group\Service\WorkspaceVisibilityInterface;
use Drupal\markaspot_nuxt\Authentication\SessionBoundApiKeyAuth;
use Drupal\markaspot_nuxt\Authentication\SessionBoundAuthenticationProvider;
use Drupal\markaspot_nuxt\Authentication\SessionBoundAuthenticationProviderInterface;
use Drupal\markaspot_nuxt\Authentication\SessionBoundChallengeAuthenticationProvider;
use Drupal\markaspot_nuxt\Cache\DisallowApiKeyDynamicPageCachePolicy;
use Drupal\markaspot_nuxt\MarkaspotNuxtServiceProvider;
use Drupal\services_api_key_auth\Authentication\Provider\ApiKeyAuth;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

/**
 * Tests session-bound authentication wrappers and service provider wiring.
 */
#[Group('markaspot_nuxt')]
final class SessionBoundAuthenticationProviderTest extends UnitTestCase {

  /**
   * Wrapper declines applies() and authenticate() when a session cookie exists.
   */
  public function testProviderDeclinesWhenSessionCookieExists(): void {
    $request = Request::create('/jsonapi/node/service_request');
    $inner = $this->createMock(AuthenticationProviderInterface::class);
    $inner->expects($this->never())->method('applies');
    $inner->expects($this->never())->method('authenticate');

    $sessionConfig = $this->createMock(SessionConfigurationInterface::class);
    $sessionConfig->method('hasSession')->with($request)->willReturn(TRUE);

    $provider = new SessionBoundAuthenticationProvider($inner, $sessionConfig);
    $this->assertFalse($provider->applies($request));
    $this->assertNull($provider->authenticate($request));
  }

  /**
   * Underlying credential check inspects the wrapped provider despite sessions.
   */
  public function testHasUnderlyingCredentialsDelegatesEvenWithSession(): void {
    $request = Request::create('/api/dashboard/staff-intake-ticket', 'POST');
    $inner = $this->createMock(AuthenticationProviderInterface::class);
    $inner->expects($this->once())->method('applies')->with($request)->willReturn(TRUE);

    $sessionConfig = $this->createMock(SessionConfigurationInterface::class);
    $sessionConfig->method('hasSession')->with($request)->willReturn(TRUE);

    $provider = new SessionBoundAuthenticationProvider($inner, $sessionConfig);
    $this->assertTrue($provider->hasUnderlyingCredentials($request));
  }

  /**
   * Wrapper delegates applies() and authenticate() on stateless requests.
   */
  public function testProviderDelegatesWithoutSessionCookie(): void {
    $request = Request::create('/georeport/v2/requests.json');
    $account = $this->createMock(AccountInterface::class);

    $inner = $this->createMock(AuthenticationProviderInterface::class);
    $inner->expects($this->once())->method('applies')->with($request)->willReturn(TRUE);
    $inner->expects($this->once())->method('authenticate')->with($request)->willReturn($account);

    $sessionConfig = $this->createMock(SessionConfigurationInterface::class);
    $sessionConfig->method('hasSession')->with($request)->willReturn(FALSE);

    $provider = new SessionBoundAuthenticationProvider($inner, $sessionConfig);
    $this->assertTrue($provider->applies($request));
    $this->assertSame($account, $provider->authenticate($request));
  }

  /**
   * Non-AccountInterface failure returns from inner providers become NULL.
   */
  public function testProviderNormalizesNonAccountFailureReturnsToNull(): void {
    $request = Request::create('/georeport/v2/requests.json');
    $sessionConfig = $this->createMock(SessionConfigurationInterface::class);
    $sessionConfig->method('hasSession')->with($request)->willReturn(FALSE);

    foreach ([FALSE, [], NULL] as $innerResult) {
      $inner = $this->createMock(AuthenticationProviderInterface::class);
      $inner->expects($this->once())->method('authenticate')->with($request)->willReturn($innerResult);

      $provider = new SessionBoundAuthenticationProvider($inner, $sessionConfig);
      $this->assertNull($provider->authenticate($request));
    }
  }

  /**
   * Challenge wrapper suppresses challenges with sessions, delegates without.
   */
  public function testChallengeWrapperRespectsSessionState(): void {
    $request = Request::create('/api/content-translation/node/1/en', 'POST');
    $previous = new AccessDeniedHttpException('Denied');
    $challenge = new UnauthorizedHttpException('Basic realm="Test"', 'No credentials', $previous);

    $innerWithSession = $this->createMock(ChallengeCapableProviderInterface::class);
    $innerWithSession->expects($this->never())->method('applies');
    $innerWithSession->expects($this->never())->method('authenticate');
    $innerWithSession->expects($this->never())->method('challengeException');

    $withSession = $this->createMock(SessionConfigurationInterface::class);
    $withSession->method('hasSession')->with($request)->willReturn(TRUE);

    $sessionProvider = new SessionBoundChallengeAuthenticationProvider($innerWithSession, $withSession);
    $this->assertFalse($sessionProvider->applies($request));
    $this->assertNull($sessionProvider->authenticate($request));
    $this->assertNull($sessionProvider->challengeException($request, $previous));

    $innerStateless = $this->createMock(ChallengeCapableProviderInterface::class);
    $innerStateless->expects($this->once())->method('challengeException')->with($request, $previous)->willReturn($challenge);

    $withoutSession = $this->createMock(SessionConfigurationInterface::class);
    $withoutSession->method('hasSession')->with($request)->willReturn(FALSE);

    $statelessProvider = new SessionBoundChallengeAuthenticationProvider($innerStateless, $withoutSession);
    $this->assertSame($challenge, $statelessProvider->challengeException($request, $previous));

    // Cacheable 401 challenges gain session.exists so Dynamic Page Cache does
    // not replay cookieless challenges to stale-session requests.
    $cacheableMetadata = (new CacheableMetadata())
      ->addCacheTags(['config:user.role.anonymous'])
      ->addCacheContexts(['user.roles:anonymous']);
    $cacheableChallenge = new CacheableUnauthorizedHttpException(
      $cacheableMetadata,
      'Basic realm="Test"',
      'No credentials',
      $previous,
    );
    $innerCacheable = $this->createMock(ChallengeCapableProviderInterface::class);
    $innerCacheable->expects($this->once())
      ->method('challengeException')
      ->with($request, $previous)
      ->willReturn($cacheableChallenge);

    $cacheableProvider = new SessionBoundChallengeAuthenticationProvider($innerCacheable, $withoutSession);
    $wrappedChallenge = $cacheableProvider->challengeException($request, $previous);
    $this->assertInstanceOf(CacheableUnauthorizedHttpException::class, $wrappedChallenge);
    $this->assertSame('Basic realm="Test"', $wrappedChallenge->getHeaders()['WWW-Authenticate'] ?? NULL);
    $this->assertSame('No credentials', $wrappedChallenge->getMessage());
    $this->assertSame($previous, $wrappedChallenge->getPrevious());
    $this->assertContains('config:user.role.anonymous', $wrappedChallenge->getCacheTags());
    $this->assertContains('user.roles:anonymous', $wrappedChallenge->getCacheContexts());
    $this->assertContains('session.exists', $wrappedChallenge->getCacheContexts());
  }

  /**
   * Challenge wrapper returns NULL when the wrapped provider has no challenge.
   */
  public function testChallengeWrapperHandlesNonChallengeInnerProvider(): void {
    $request = Request::create('/jsonapi/node/service_request');
    $inner = $this->createMock(AuthenticationProviderInterface::class);
    $sessionConfig = $this->createMock(SessionConfigurationInterface::class);
    $sessionConfig->method('hasSession')->with($request)->willReturn(FALSE);

    $provider = new SessionBoundChallengeAuthenticationProvider($inner, $sessionConfig);
    $this->assertNull($provider->challengeException($request, new AccessDeniedHttpException()));
  }

  /**
   * Dynamic Page Cache policy denies API-key requests and ignores others.
   */
  public function testDisallowApiKeyDynamicPageCachePolicy(): void {
    $request = Request::create('/jsonapi/node/service_request');

    $policyWithoutService = new DisallowApiKeyDynamicPageCachePolicy(NULL);
    $this->assertNull($policyWithoutService->check($request));

    $apiKeyVisibility = $this->createMock(WorkspaceVisibilityInterface::class);
    $apiKeyVisibility->expects($this->once())
      ->method('requestUsesPublicApiKey')
      ->with($request)
      ->willReturn(TRUE);
    $this->assertSame(
      RequestPolicyInterface::DENY,
      (new DisallowApiKeyDynamicPageCachePolicy($apiKeyVisibility))->check($request)
    );

    $cleanVisibility = $this->createMock(WorkspaceVisibilityInterface::class);
    $cleanVisibility->expects($this->once())
      ->method('requestUsesPublicApiKey')
      ->with($request)
      ->willReturn(FALSE);
    $this->assertNull(
      (new DisallowApiKeyDynamicPageCachePolicy($cleanVisibility))->check($request)
    );
  }

  /**
   * ServiceProvider wraps optional auth providers cleanly across combinations.
   */
  #[DataProvider('providerCombinations')]
  public function testServiceProviderAlterWrapsOptionalAuthProviders(
    bool $hasSessionConfig,
    bool $hasApiKeyAuth,
    bool $hasBasicAuth,
  ): void {
    $container = new ContainerBuilder();
    if ($hasSessionConfig) {
      $container->register('session_configuration', \stdClass::class)->setSynthetic(TRUE)->setPublic(TRUE);
    }
    if ($hasApiKeyAuth) {
      $container->setDefinition(
        'services_api_key_auth.authentication.api_key_auth',
        (new Definition(\stdClass::class))
          ->setPublic(TRUE)
          ->addTag('authentication_provider', ['provider_id' => 'api_key_auth', 'priority' => 100])
          ->addTag('_provider', ['provider' => 'services_api_key_auth'])
          ->addTag('unrelated_tag', ['keep' => TRUE])
      );
    }
    if ($hasBasicAuth) {
      $container->setDefinition(
        'basic_auth.authentication.basic_auth',
        (new Definition(\stdClass::class))
          ->setPublic(FALSE)
          ->addTag('authentication_provider', ['provider_id' => 'basic_auth', 'priority' => 100, 'global' => TRUE])
          ->addTag('_provider', ['provider' => 'basic_auth'])
      );
    }
    // An untagged provider definition must remain untouched.
    $container->setDefinition('untagged.provider', new Definition(\stdClass::class));

    $serviceProvider = new MarkaspotNuxtServiceProvider();
    $serviceProvider->alter($container);
    // Running alter() twice must stay idempotent.
    $serviceProvider->alter($container);

    $this->assertSame(\stdClass::class, $container->getDefinition('untagged.provider')->getClass());

    if ($hasApiKeyAuth) {
      $def = $container->getDefinition('services_api_key_auth.authentication.api_key_auth');
      $innerId = 'markaspot_nuxt.services_api_key_auth.authentication.api_key_auth.inner';
      if ($hasSessionConfig) {
        $this->assertSame(SessionBoundApiKeyAuth::class, $def->getClass());
        $this->assertTrue($def->isPublic());
        $this->assertSame([['provider_id' => 'api_key_auth', 'priority' => 100]], $def->getTag('authentication_provider'));
        $this->assertSame([['provider' => 'services_api_key_auth']], $def->getTag('_provider'));
        $this->assertSame([], $def->getTag('unrelated_tag'));
        $this->assertSame($innerId, (string) $def->getArgument(0));
        $this->assertSame('session_configuration', (string) $def->getArgument(1));

        $inner = $container->getDefinition($innerId);
        $this->assertSame(\stdClass::class, $inner->getClass());
        $this->assertFalse($inner->isPublic());
        $this->assertSame([], $inner->getTag('authentication_provider'));
        $this->assertSame([['keep' => TRUE]], $inner->getTag('unrelated_tag'));
      }
      else {
        $this->assertSame(\stdClass::class, $def->getClass());
        $this->assertFalse($container->hasDefinition($innerId));
      }
    }

    if ($hasBasicAuth) {
      $def = $container->getDefinition('basic_auth.authentication.basic_auth');
      $innerId = 'markaspot_nuxt.basic_auth.authentication.basic_auth.inner';
      if ($hasSessionConfig) {
        $this->assertSame(SessionBoundChallengeAuthenticationProvider::class, $def->getClass());
        $this->assertFalse($def->isPublic());
        $this->assertSame([['provider_id' => 'basic_auth', 'priority' => 100, 'global' => TRUE]], $def->getTag('authentication_provider'));
        $this->assertSame([['provider' => 'basic_auth']], $def->getTag('_provider'));
        $this->assertSame($innerId, (string) $def->getArgument(0));
        $this->assertSame('session_configuration', (string) $def->getArgument(1));

        $inner = $container->getDefinition($innerId);
        $this->assertSame(\stdClass::class, $inner->getClass());
        $this->assertFalse($inner->isPublic());
        $this->assertSame([], $inner->getTag('authentication_provider'));
      }
      else {
        $this->assertSame(\stdClass::class, $def->getClass());
        $this->assertFalse($container->hasDefinition($innerId));
      }
    }
  }

  /**
   * SessionBoundApiKeyAuth preserves ApiKeyAuth type and session precedence.
   */
  public function testSessionBoundApiKeyAuthPreservesTypeAndDelegates(): void {
    $request = Request::create('/georeport/v2/requests.json');
    $account = $this->createMock(AccountInterface::class);
    $inner = $this->createMock(ApiKeyAuth::class);
    $inner->method('applies')->with($request)->willReturn(TRUE);
    $inner->method('authenticate')->with($request)->willReturn($account);
    $inner->method('getKey')->with($request)->willReturn('synthetic-key');

    $withSession = $this->createMock(SessionConfigurationInterface::class);
    $withSession->method('hasSession')->with($request)->willReturn(TRUE);
    $sessionProvider = new SessionBoundApiKeyAuth($inner, $withSession);
    $this->assertInstanceOf(ApiKeyAuth::class, $sessionProvider);
    $this->assertInstanceOf(SessionBoundAuthenticationProviderInterface::class, $sessionProvider);
    $this->assertFalse($sessionProvider->applies($request));
    $this->assertNull($sessionProvider->authenticate($request));
    $this->assertTrue($sessionProvider->hasUnderlyingCredentials($request));
    $this->assertSame('synthetic-key', $sessionProvider->getKey($request));

    $withoutSession = $this->createMock(SessionConfigurationInterface::class);
    $withoutSession->method('hasSession')->with($request)->willReturn(FALSE);
    $statelessProvider = new SessionBoundApiKeyAuth($inner, $withoutSession);
    $this->assertTrue($statelessProvider->applies($request));
    $this->assertSame($account, $statelessProvider->authenticate($request));
  }

  /**
   * Provider presence combinations for alter().
   */
  public static function providerCombinations(): array {
    return [
      'no session config' => [FALSE, TRUE, TRUE],
      'no optional auth modules' => [TRUE, FALSE, FALSE],
      'only api_key_auth' => [TRUE, TRUE, FALSE],
      'only basic_auth' => [TRUE, FALSE, TRUE],
      'both providers' => [TRUE, TRUE, TRUE],
    ];
  }

}

/**
 * Combined interface stub for mocking challenge-capable auth providers.
 */
interface ChallengeCapableProviderInterface extends AuthenticationProviderInterface, AuthenticationProviderChallengeInterface {
}
