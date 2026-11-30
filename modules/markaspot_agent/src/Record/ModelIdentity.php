<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Record;

/**
 * Stores only the operational identity of the resolved model combination.
 */
final readonly class ModelIdentity {

  /**
   * Constructs a combination from provider and model codes and a bare host.
   */
  public function __construct(
    public string $provider,
    public string $model,
    public string $host,
    public ?string $apiVersion = NULL,
  ) {
    if (!preg_match('/\A[a-z][a-z0-9_]{0,47}\z/', $provider)
      || !preg_match('~\A[A-Za-z0-9][A-Za-z0-9_.:/+-]{0,254}\z~', $model)
      || (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === FALSE
        && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === FALSE)
      || ($apiVersion !== NULL && !preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,47}\z/', $apiVersion))) {
      throw new \InvalidArgumentException('Invalid model identity.');
    }
  }

  /**
   * Returns a resolved target only if it is safe to store in an audit record.
   */
  public static function fromTarget(?array $target): ?self {
    if (!isset($target['model'], $target['host'])) {
      return NULL;
    }
    try {
      return new self($target['provider'], $target['model'], $target['host'], $target['api_version']);
    }
    catch (\InvalidArgumentException) {
      return NULL;
    }
  }

  /**
   * Returns the columns shared by check, proposal and event records.
   *
   * @return array{provider: string, model: string, host: string, api_version: ?string}
   *   The combination columns.
   */
  public function fields(): array {
    return [
      'provider' => $this->provider,
      'model' => $this->model,
      'host' => $this->host,
      'api_version' => $this->apiVersion,
    ];
  }

  /**
   * Compares all registered facts with a freshly resolved Stage 1 target.
   */
  public function matches(array $target): bool {
    foreach ($this->fields() as $field => $expected) {
      if (!array_key_exists($field, $target) || $target[$field] !== $expected) {
        return FALSE;
      }
    }
    return TRUE;
  }

}
