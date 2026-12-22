<?php

declare(strict_types=1);

namespace Drupal\markaspot_nuxt\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Enforces private, non-cacheable headers on dashboard category-scope replies.
 *
 * Route-level _custom_access denials (403) bypass the controller's response
 * builder, and FinishResponseSubscriber can normalize cache headers afterwards.
 * Running at low priority guarantees every 200/403/405/HEAD response for
 * /api/dashboard/category-scope/* carries Cache-Control: private, no-store.
 */
final class DashboardCategoryScopeResponseSubscriber implements EventSubscriberInterface {

  /**
   * Matches dashboard category-scope paths with optional index.php or lang prefix.
   */
  private const PATH_PATTERN = '#^(?:/index\.php)?(?:/[a-z]{2}(?:-[a-z0-9]{2,8})?)?/api/dashboard/category-scope(?:/|$)#i';

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      KernelEvents::RESPONSE => ['onResponse', -100],
    ];
  }

  /**
   * Stamps private, no-store headers on category-scope responses.
   */
  public function onResponse(ResponseEvent $event): void {
    if (!$this->isCategoryScopeRequest($event->getRequest())) {
      return;
    }

    $response = $event->getResponse();
    $response->headers->set('Cache-Control', 'private, no-store');
    $response->headers->set('Pragma', 'no-cache');
    $existingVary = array_map('strtolower', $response->getVary());
    if (!in_array('cookie', $existingVary, TRUE)) {
      $response->setVary('Cookie', FALSE);
    }
  }

  /**
   * Checks whether the request targets the dashboard category-scope endpoint.
   */
  private function isCategoryScopeRequest(Request $request): bool {
    if ($request->attributes->get('_route') === 'markaspot_nuxt.dashboard_category_scope') {
      return TRUE;
    }

    $path = $request->getPathInfo();
    if ($path === '') {
      return FALSE;
    }

    $normalized = preg_replace('#/+#', '/', $path);
    return is_string($normalized) && preg_match(self::PATH_PATTERN, $normalized) === 1;
  }

}
