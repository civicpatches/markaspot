<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\markaspot_agent\Enum\AttemptError;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_ai\Exception\ToolChatException;

/**
 * Maps Stage 1 failures to the agent's fixed attempt and result vocabulary.
 */
final class AgentErrorClassification {

  /**
   * Classifies the fixed reason, without storing provider exception text.
   */
  public static function fromProvider(ToolChatException $exception): AttemptError {
    $reason = $exception->reason;
    if (preg_match('/\Atransport:([A-Za-z0-9_]+):(\d+)\z/', $reason, $parts)) {
      $errno = (int) $parts[2];
      return match (TRUE) {
        $errno === 28 => AttemptError::Timeout,
        $parts[1] === 'ConnectException',
        in_array($errno, [5, 6, 7, 18, 52, 55, 56], TRUE),
        $parts[1] === 'CurlFactory' && $errno === 0 => AttemptError::Connection,
        default => AttemptError::Unexpected,
      };
    }
    return match ($reason) {
      'target_mismatch' => AttemptError::Paused,
      'provider_unsupported' => AttemptError::UnsupportedProvider,
      'sovereign_blocked' => AttemptError::SovereignBlocked,
      'key_missing' => AttemptError::KeyMissing,
      'key_invalid' => AttemptError::KeyInvalid,
      'host_mismatch' => AttemptError::HostMismatch,
      'no_stats' => AttemptError::NoStats,
      'http:401' => AttemptError::Unauthorized,
      'http:403' => AttemptError::Forbidden,
      'http:429' => AttemptError::RateLimited,
      'no_message' => AttemptError::NoResult,
      default => preg_match('/\Ahttp:5[0-9]{2}\z/', $reason) === 1 ? AttemptError::ServerError : AttemptError::Unexpected,
    };
  }

  /**
   * Returns the terminal reason once transient retries have been exhausted.
   */
  public static function resultCause(AttemptError $error): ?Cause {
    return match (TRUE) {
      $error->isTransient() => Cause::ProviderUnavailable,
      $error === AttemptError::Aborted => Cause::Aborted,
      $error === AttemptError::ReportTooLong => Cause::ReportTooLong,
      $error === AttemptError::NoResult => Cause::NoResult,
      $error === AttemptError::Unexpected => Cause::UnexpectedError,
      default => NULL,
    };
  }

}
