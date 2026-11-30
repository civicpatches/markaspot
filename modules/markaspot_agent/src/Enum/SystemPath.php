<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Enum;

/**
 * Fixed execution paths attributed to system events.
 */
enum SystemPath: string {

  case Cron = 'cron';
  case QueueWorker = 'queue_worker';
  case Import = 'import';
  case ReportSave = 'report_save';
  case CommandLine = 'drush';
  case NoWebRequest = 'no_web_request';
  case ApiKeyAuth = 'api_key_auth';
  case BasicAuth = 'basic_auth';
  case OtherAuth = 'other_auth';
  case Subrequest = 'subrequest';
  case SessionWriteDisabled = 'session_write_disabled';
  case NoCookieLogin = 'no_cookie_login';
  case CookieAccountMismatch = 'cookie_account_mismatch';

}
