<?php

namespace Drupal\markaspot_open311\Exception;

use Drupal\Core\Entity\EntityConstraintViolationListInterface;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * HTTP-aware exception for Open311 GeoReport error responses.
 *
 * Implements HttpExceptionInterface so Drupal's ExceptionLoggingSubscriber
 * classifies 4xx responses (including 429 rate limits) as client warnings
 * rather than uncaught PHP server errors, while preserving 5xx error logging.
 */
class GeoreportException extends \Exception implements HttpExceptionInterface {

  /**
   * The constraint violations associated with this exception.
   *
   * @var \Drupal\Core\Entity\EntityConstraintViolationListInterface
   */
  protected $violations;

  /**
   * HTTP headers to attach to the error response.
   *
   * @var array
   */
  protected array $headers = [];

  /**
   * {@inheritdoc}
   */
  public function getStatusCode(): int {
    $code = (int) $this->getCode();
    return ($code >= 100 && $code <= 599) ? $code : 500;
  }

  /**
   * Gets the constraint violations associated with this exception.
   *
   * @return \Drupal\Core\Entity\EntityConstraintViolationListInterface
   *   The constraint violations.
   */
  public function getViolations() {
    return $this->violations;
  }

  /**
   * Sets the constraint violations associated with this exception.
   *
   * @param \Drupal\Core\Entity\EntityConstraintViolationListInterface $violations
   *   The constraint violations.
   */
  public function setViolations(EntityConstraintViolationListInterface $violations) {
    $this->violations = $violations;
  }

  /**
   * Sets the exception code.
   *
   * @param int|string $code
   *   The code.
   *
   * @return $this
   */
  public function setCode($code): self {
    $this->code = $code;

    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getHeaders(): array {
    return $this->headers;
  }

  /**
   * Sets HTTP headers to include on the response.
   *
   * @param array $headers
   *   Associative array of HTTP response headers.
   *
   * @return $this
   */
  public function setHeaders(array $headers): self {
    $this->headers = $headers;

    return $this;
  }

}
