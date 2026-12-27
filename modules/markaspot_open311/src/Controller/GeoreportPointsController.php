<?php

declare(strict_types=1);

namespace Drupal\markaspot_open311\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\markaspot_open311\Exception\GeoreportException;
use Drupal\markaspot_open311\Plugin\rest\resource\GeoreportRequestIndexResource;
use Drupal\markaspot_open311\Query\ReportReadScope;
use Drupal\markaspot_open311\RateLimit\Open311RateLimitTrait;
use Drupal\markaspot_open311\Service\ReportPointsBuilder;
use Drupal\markaspot_open311\Traits\LanguageNegotiationTrait;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Serves the positions of the public reports of a jurisdiction.
 */
final class GeoreportPointsController implements ContainerInjectionInterface {

  use LanguageNegotiationTrait;
  use Open311RateLimitTrait;

  /**
   * Requests per minute and account for each flood event.
   *
   * All visitors of a site usually share one key account, so these limits only
   * protect the server; a client in front of it has to limit each visitor.
   */
  private const RATE_LIMITS = [
    'georeport_api_points' => 600,
    'georeport_api_points_search' => 60,
  ];

  public function __construct(
    protected ReportPointsBuilder $pointsBuilder,
    protected ReportReadScope $readScope,
    protected AccountInterface $currentUser,
    protected RequestStack $requestStack,
    protected LanguageManagerInterface $languageManager,
    protected FloodInterface $flood,
    protected LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('markaspot_open311.report_points_builder'),
      $container->get('markaspot_open311.report_read_scope'),
      $container->get('current_user'),
      $container->get('request_stack'),
      $container->get('language_manager'),
      $container->get('flood'),
      $container->get('logger.channel.markaspot_open311'),
    );
  }

  /**
   * Limits the endpoint to API keys that may read list extensions.
   *
   * The request list hands status names, colors and icons only to accounts
   * with one of these two permissions.
   */
  public function access(AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIf(
      $this->readScope->currentRequestUsesApiKey()
      && ($account->hasPermission('access open311 extension')
        || $account->hasPermission('access open311 advanced properties'))
    )->setCacheMaxAge(0);
  }

  /**
   * Returns the points of the requested jurisdiction, all or those that match.
   *
   * @throws \Drupal\markaspot_open311\Exception\GeoreportException
   *   Throws 400 without a jurisdiction_id or with an invalid q, 429 above the
   *   rate limit and 503 when the search is not available.
   */
  public function getPoints(Request $request): JsonResponse {
    $search = $request->query->all()['q'] ?? '';
    $this->checkRateLimit($search === '' ? 'georeport_api_points' : 'georeport_api_points_search');
    $search = GeoreportRequestIndexResource::normaliseSearchParameter($search);

    $parameters = array_filter($request->query->all(), 'is_string');
    $jurisdictionId = $parameters['jurisdiction_id'] ?? '';
    if (trim($jurisdictionId) === '') {
      throw new GeoreportException('jurisdiction_id required', 400);
    }
    $langcode = $this->resolveLanguageCode(['langcode' => $parameters['langcode'] ?? '']);

    return new JsonResponse(
      $this->pointsBuilder->build($jurisdictionId, $langcode, $search),
      headers: ['Cache-Control' => 'private, no-store'],
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function rateLimitThreshold(string $name): int {
    return self::RATE_LIMITS[$name];
  }

  /**
   * {@inheritdoc}
   */
  protected function rateLimitWindow(): int {
    return self::RATE_LIMIT_WINDOW;
  }

}
