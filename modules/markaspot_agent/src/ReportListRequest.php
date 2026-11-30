<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\PageCache\RequestPolicyInterface;
use Drupal\markaspot_agent\Enum\SystemPath;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Identifies private list requests and excludes them from response caching.
 */
final class ReportListRequest implements RequestPolicyInterface, EventSubscriberInterface {

  public const PARAMETER = 'agent-open';
  private const ROUTE = 'jsonapi.node--service_request.collection';
  private const SIGNS_ROUTE = 'markaspot_agent.report_list_signs';

  /**
   * Constructs the private request policy.
   */
  public function __construct(private readonly SaveActor $actor) {}

  /**
   * Returns the addressed root, zero for invalid input, or NULL if inactive.
   */
  public function root(?Request $request): ?int {
    if ($request === NULL
      || $request->attributes->get('_route') !== self::ROUTE
      || !$request->query->has(self::PARAMETER)
      || $this->actor->identify() instanceof SystemPath) {
      return NULL;
    }
    $value = $request->query->all()[self::PARAMETER];
    if (!is_string($value) || preg_match('/^[1-9][0-9]*$/D', $value) !== 1) {
      return 0;
    }
    return (int) filter_var($value, FILTER_VALIDATE_INT);
  }

  /**
   * {@inheritdoc}
   */
  public function check(Request $request) {
    // Dynamic Page Cache consults this before it looks up an ordinary list.
    return $this->isPrivate($request) ? static::DENY : NULL;
  }

  /**
   * Marks private list responses as uncacheable by HTTP caches too.
   */
  public function onResponse(ResponseEvent $event): void {
    if (!$event->isMainRequest() || !$this->isPrivate($event->getRequest())) {
      return;
    }
    $response = $event->getResponse();
    if ($response instanceof CacheableResponseInterface) {
      $response->getCacheableMetadata()->setCacheMaxAge(0);
    }
    $response->setPrivate();
    $response->setMaxAge(0);
    $response->headers->addCacheControlDirective('no-store');
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Drupal's finish-response subscriber sets its default headers at zero.
    return [KernelEvents::RESPONSE => ['onResponse', -10]];
  }

  /**
   * Identifies the private filter and row sign reads.
   */
  private function isPrivate(Request $request): bool {
    return $request->attributes->get('_route') === self::SIGNS_ROUTE || $this->root($request) !== NULL;
  }

}
