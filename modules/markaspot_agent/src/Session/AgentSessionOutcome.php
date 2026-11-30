<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Session;

use Drupal\markaspot_agent\Enum\AttemptError;

/**
 * Fixed outcome and work metrics for one completed session.
 */
final readonly class AgentSessionOutcome {

  /**
   * Constructs the attempt's work log and scheduling facts.
   */
  public function __construct(
    public int $requests,
    public ?int $usage,
    public int $durationMs,
    public ?AttemptError $error,
    public ?int $retryAt,
  ) {}

}
