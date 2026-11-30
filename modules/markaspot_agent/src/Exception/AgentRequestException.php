<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Exception;

use Drupal\markaspot_agent\Enum\AttemptError;

/**
 * A single request's fixed failure and scheduling facts for the work log.
 */
final class AgentRequestException extends \RuntimeException {

  /**
   * Constructs a failure without any provider response or report text.
   */
  public function __construct(
    public readonly AttemptError $error,
    public readonly bool $sent = FALSE,
    public readonly ?int $retryAt = NULL,
  ) {
    parent::__construct($error->value);
  }

}
