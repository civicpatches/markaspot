<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\EventSubscriber;

use Drupal\markaspot_areas\Exception\AreaAccessDeniedException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Enforces curated JSON errors and strict non-cache headers on Areas API calls.
 *
 * Scoped strictly to routes starting with "markaspot_areas.api." or normalized
 * paths starting with "/api/areas/" (including optional "/index.php" and
 * language prefixes). Never alters responses outside the Areas HTTP API.
 */
final class AreaApiResponseSubscriber implements EventSubscriberInterface {

  /**
   * Matches Areas API paths with optional index.php and language prefixes.
   */
  private const API_PATH_PATTERN = '#^(?:/index\.php)?(?:/[a-z]{2}(?:-[a-z]{2})?)?/api/areas(?:/|$)#i';

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      // Run after AuthenticationSubscriber (75/80) and
      // ExceptionLoggingSubscriber (50), and before core HTML/JSON/maintenance
      // exception subscribers.
      KernelEvents::EXCEPTION => ['onException', 40],
      // Run after DynamicPageCacheSubscriber (7) and FinishResponseSubscriber
      // (0) so private/no-store headers are never overwritten.
      KernelEvents::RESPONSE => ['onResponse', -100],
    ];
  }

  /**
   * Converts pre-controller and unhandled exceptions into curated JSON.
   */
  public function onException(ExceptionEvent $event): void {
    $request = $event->getRequest();
    if (!$this->isAreasApiRequest($request)) {
      return;
    }

    $exception = $event->getThrowable();
    $headers = [];
    if ($exception instanceof AreaAccessDeniedException) {
      $status = Response::HTTP_FORBIDDEN;
    }
    elseif ($exception instanceof HttpExceptionInterface) {
      $status = $exception->getStatusCode();
      $headers = $this->extractSafeHeaders($exception->getHeaders(), $status);
    }
    else {
      $status = Response::HTTP_INTERNAL_SERVER_ERROR;
    }

    [$code, $message] = $this->describeStatus($status);
    $response = new JsonResponse([
      'error' => $message,
      'code' => $code,
    ], $status, $headers);
    $this->applySecurityHeaders($response);

    if ($exception instanceof HttpExceptionInterface && $exception->getStatusCode() !== $status) {
      $event->allowCustomResponseCode();
    }
    $event->setResponse($response);
  }

  /**
   * Enforces JSON error bodies and non-cacheable headers on every API response.
   */
  public function onResponse(ResponseEvent $event): void {
    $request = $event->getRequest();
    if (!$this->isAreasApiRequest($request)) {
      return;
    }

    $response = $event->getResponse();
    $status = $response->getStatusCode();
    $contentType = strtolower((string) $response->headers->get('Content-Type', ''));
    if ($status >= 400 && !str_starts_with(trim($contentType), 'application/json')) {
      $rawHeaders = [];
      if ($response->headers->has('Allow')) {
        $rawHeaders['Allow'] = (string) $response->headers->get('Allow');
      }
      if ($response->headers->has('Retry-After')) {
        $rawHeaders['Retry-After'] = (string) $response->headers->get('Retry-After');
      }
      [$code, $message] = $this->describeStatus($status);
      $response = new JsonResponse([
        'error' => $message,
        'code' => $code,
      ], $status, $this->extractSafeHeaders($rawHeaders, $status));
      $event->setResponse($response);
    }

    $this->applySecurityHeaders($response);
  }

  /**
   * Checks whether a request targets the Mark-a-Spot Areas HTTP API.
   */
  private function isAreasApiRequest(Request $request): bool {
    $route = $request->attributes->get('_route');
    if (is_string($route) && str_starts_with($route, 'markaspot_areas.api.')) {
      return TRUE;
    }

    $path = $request->getPathInfo();
    if ($path === '') {
      return FALSE;
    }
    $normalized = preg_replace('#/+#', '/', $path);
    return is_string($normalized) && preg_match(self::API_PATH_PATTERN, $normalized) === 1;
  }

  /**
   * Applies mandatory non-caching and security headers.
   */
  private function applySecurityHeaders(Response $response): void {
    $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
    $response->headers->set('Pragma', 'no-cache');
    $response->headers->set('Vary', 'Cookie');
    $response->headers->set('X-Accel-Expires', '0');
    $response->headers->set('X-Content-Type-Options', 'nosniff');
    $response->headers->remove('ETag');
    $response->headers->remove('Last-Modified');
  }

  /**
   * Maps an HTTP status code to a curated machine code and English message.
   *
   * @return array{0: string, 1: string}
   *   Tuple of [code, message].
   */
  private function describeStatus(int $status): array {
    return match ($status) {
      400 => ['bad_request', 'Bad request.'],
      401 => ['unauthorized', 'Authentication required.'],
      403 => ['forbidden', 'Access denied.'],
      404 => ['not_found', 'Resource not found.'],
      405 => ['method_not_allowed', 'Method not allowed.'],
      406 => ['not_acceptable', 'Not acceptable.'],
      409 => ['conflict', 'Conflict.'],
      411 => ['length_required', 'Content-Length header is required.'],
      413 => ['payload_too_large', 'Request payload is too large.'],
      415 => ['unsupported_media_type', 'Unsupported media type.'],
      422 => ['validation_failed', 'Validation failed.'],
      429 => ['rate_limited', 'Too many requests.'],
      503 => ['service_unavailable', 'Service temporarily unavailable.'],
      default => $status >= 500
        ? ['internal_error', 'An internal error occurred.']
        : ['request_error', 'Request could not be processed.'],
    };
  }

  /**
   * Preserves only safe protocol headers (Allow, Retry-After) without CRLF.
   *
   * @param array<string, mixed> $headers
   *   Source headers.
   * @param int $status
   *   HTTP status code.
   *
   * @return array<string, string>
   *   Sanitized header map.
   */
  private function extractSafeHeaders(array $headers, int $status): array {
    $safe = [];
    foreach ($headers as $name => $value) {
      $lower = strtolower((string) $name);
      $str = is_array($value) ? (string) reset($value) : (string) $value;
      if ($str === '' || preg_match('/[\r\n\x00]/', $str) === 1) {
        continue;
      }
      if ($lower === 'allow' && $status === 405 && preg_match('/^[A-Z, ]{1,64}$/', $str) === 1) {
        $safe['Allow'] = $str;
      }
      elseif ($lower === 'retry-after' && ($status === 429 || $status === 503) && preg_match('/^\d{1,6}$/', $str) === 1) {
        $safe['Retry-After'] = $str;
      }
    }
    return $safe;
  }

}
