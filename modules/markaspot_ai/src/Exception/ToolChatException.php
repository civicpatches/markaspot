<?php

declare(strict_types=1);

namespace Drupal\markaspot_ai\Exception;

/**
 * A failure of AiClientService::chatWithTools() with a fixed reason code.
 *
 * The reason is built only from fixed words, class names and numbers, never
 * from a provider response, an exception message or the key, so callers may
 * store and log it. No previous exception is chained, because transport
 * exception messages can repeat request headers.
 *
 * Reasons:
 * - provider_unsupported: the resolved provider carries no tools here.
 * - target_mismatch: the expected provider, model, host or API version is
 *   missing or differs from the fresh resolution. No request was sent.
 * - sovereign_blocked: the sovereign-mode policy refused the model or address.
 * - key_missing: no key resolved; nothing was sent.
 * - key_invalid: the key holds a character outside printable ASCII.
 * - host_mismatch: the resolved address has no host, or a host the transfer
 *   reported (the request's or the URL it ended at) differs from it; this
 *   reason also wins over a transport failure.
 * - no_stats: the handler did not establish the final host.
 * - transport:<class>:<errno>: the request failed before a response.
 *   CurlFactory identifies a cURL retry stopped before a second attempt.
 * - http:<status>: the provider answered with a status of 300 or above; the
 *   status is also the exception code.
 * - no_message: the response body was unreadable or carried no first choice
 *   message.
 */
final class ToolChatException extends \RuntimeException {

  /**
   * Constructs the exception from a fixed reason code.
   *
   * @param string $reason
   *   One of the reason codes listed on the class.
   * @param int $code
   *   The HTTP status for http:<status> reasons, otherwise 0.
   */
  public function __construct(public readonly string $reason, int $code = 0) {
    parent::__construct('chatWithTools() failed: ' . $reason, $code);
  }

}
