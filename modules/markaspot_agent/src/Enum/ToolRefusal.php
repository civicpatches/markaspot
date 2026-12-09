<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Enum;

/**
 * Fixed refusal codes for the work log.
 */
enum ToolRefusal: string {

  case UnknownTool = 'unknown_tool';
  case UnexpectedInput = 'unexpected_input';
  case IneligibleCategory = 'ineligible_category';
  case IneligibleCandidate = 'ineligible_candidate';
  case ReasoningTooLong = 'reasoning_too_long';
  case InvalidResult = 'invalid_result';
  case CheckUnavailable = 'check_unavailable';
  case RunLock = 'run_lock';

}
