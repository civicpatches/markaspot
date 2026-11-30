<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Enum;

/**
 * Fixed attempt outcome codes with no provider response data.
 */
enum AttemptError: string {

  case Aborted = 'aborted';
  case Timeout = 'timeout';
  case Connection = 'connection_error';
  case RateLimited = 'http:429';
  case ServerError = 'http:5xx';
  case KeyMissing = 'key_missing';
  case KeyInvalid = 'key_invalid';
  case HostMismatch = 'host_mismatch';
  case NoStats = 'no_stats';
  case SovereignBlocked = 'sovereign_blocked';
  case Unauthorized = 'http:401';
  case Forbidden = 'http:403';
  case Stopped = 'stopped';
  case Paused = 'paused';
  case CityAiOff = 'city_ai_off';
  case OperatorDisabled = 'operator_disabled';
  case CheckUnavailable = 'check_unavailable';
  case DailyLimit = 'daily_limit';
  case UnsupportedProvider = 'provider_unsupported';
  case ReportTooLong = 'report_too_long';
  case NoResult = 'no_result';
  case Unexpected = 'unexpected_error';

  /**
   * Returns whether this failure may be retried on a later attempt.
   */
  public function isTransient(): bool {
    return in_array($this, [self::Timeout, self::Connection, self::RateLimited, self::ServerError], TRUE);
  }

  /**
   * Returns whether this failure changes the installation's health state.
   */
  public function isDisruption(): bool {
    return in_array($this, [
      self::KeyMissing, self::KeyInvalid, self::HostMismatch, self::NoStats,
      self::SovereignBlocked, self::Unauthorized, self::Forbidden,
    ], TRUE);
  }

  /**
   * Returns whether the outcome releases the counted attempt slot.
   */
  public function releasesSlot(): bool {
    return $this->isDisruption() || in_array($this, [
      self::Stopped, self::Paused, self::CityAiOff, self::OperatorDisabled,
      self::CheckUnavailable, self::DailyLimit, self::UnsupportedProvider,
    ], TRUE);
  }

}
