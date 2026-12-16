<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Exception;

/**
 * Thrown when area set validation fails on publish or strict save.
 */
class AreaValidationException extends \RuntimeException {

  /**
   * Structured validation errors.
   *
   * @var array<int, array{code: string, message: string, context?: array<string, mixed>}>
   */
  private array $errors;

  /**
   * Constructs an AreaValidationException.
   *
   * @param string $message
   *   Summary message.
   * @param array<int, array{code: string, message: string, context?: array<string, mixed>}> $errors
   *   List of structured validation errors.
   */
  public function __construct(string $message, array $errors = []) {
    parent::__construct($message);
    $this->errors = $errors;
  }

  /**
   * Returns all structured validation errors.
   *
   * @return array<int, array{code: string, message: string, context?: array<string, mixed>}>
   *   Validation errors.
   */
  public function getErrors(): array {
    return $this->errors;
  }

}
