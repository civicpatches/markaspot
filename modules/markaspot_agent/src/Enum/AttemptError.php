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
  case Unauthorized = 'http:401';
  case Forbidden = 'http:403';
  case Stopped = 'stopped';
  case Paused = 'paused';
  case CityAiOff = 'city_ai_off';
  case DailyLimit = 'daily_limit';
  case UnsupportedProvider = 'provider_unsupported';
  case NoResult = 'no_result';
  case Unexpected = 'unexpected_error';

  /**
   * Returns whether the outcome releases the counted attempt slot.
   */
  public function releasesSlot(): bool {
    return match ($this) {
      self::KeyMissing, self::KeyInvalid, self::HostMismatch, self::Unauthorized,
      self::Forbidden, self::Stopped, self::Paused, self::CityAiOff,
      self::DailyLimit, self::UnsupportedProvider => TRUE,
      default => FALSE,
    };
  }

}
