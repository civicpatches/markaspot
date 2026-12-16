<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Geometry;

/**
 * Exception thrown when GeoJSON parsing, CRS conversion, or topology fails.
 */
class GeometryException extends \RuntimeException {

  /**
   * Machine-readable error code.
   *
   * @var string
   */
  private string $errorCode;

  /**
   * Optional zero-based feature index where the error occurred.
   *
   * @var int|null
   */
  private ?int $featureIndex;

  /**
   * Constructs a GeometryException.
   *
   * @param string $errorCode
   *   Machine-readable error code.
   * @param string $message
   *   Human-readable error description.
   * @param int|null $featureIndex
   *   Optional zero-based feature index.
   * @param \Throwable|null $previous
   *   Optional previous exception.
   */
  public function __construct(
    string $errorCode,
    string $message,
    ?int $featureIndex = NULL,
    ?\Throwable $previous = NULL,
  ) {
    parent::__construct($message, 0, $previous);
    $this->errorCode = $errorCode;
    $this->featureIndex = $featureIndex;
  }

  /**
   * Returns the machine-readable error code.
   *
   * @return string
   *   The error code.
   */
  public function getErrorCode(): string {
    return $this->errorCode;
  }

  /**
   * Returns the optional zero-based feature index.
   *
   * @return int|null
   *   The feature index, or NULL if not feature-specific.
   */
  public function getFeatureIndex(): ?int {
    return $this->featureIndex;
  }

}
