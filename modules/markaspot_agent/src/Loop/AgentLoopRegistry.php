<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Loop;

/**
 * Resolves optional tagged loops by capability.
 */
final class AgentLoopRegistry {

  public const UNBOUND_PROMPT = 'pending-loop';

  /**
   * The unique loop services keyed by capability.
   *
   * @var array<string, \Drupal\markaspot_agent\Loop\AgentLoopInterface>
   */
  private array $loops = [];

  /**
   * Collects the services without requiring a loop to be installed.
   *
   * @param iterable<\Drupal\markaspot_agent\Loop\AgentLoopInterface> $loops
   *   The tagged loop services.
   */
  public function __construct(iterable $loops) {
    foreach ($loops as $loop) {
      $capability = $loop->capability();
      if (!preg_match('/\A[a-z][a-z0-9_]{0,47}\z/', $capability) || isset($this->loops[$capability])) {
        throw new \LogicException('Each agent loop must have a unique capability code.');
      }
      $this->loops[$capability] = $loop;
    }
  }

  /**
   * Returns the registered loop, or NULL if it has no implementation.
   */
  public function find(string $capability): ?AgentLoopInterface {
    return $this->loops[$capability] ?? NULL;
  }

  /**
   * Returns the registered capability codes.
   *
   * @return list<string>
   *   Registered capabilities in registration order.
   */
  public function capabilities(): array {
    return array_keys($this->loops);
  }

  /**
   * Validates a loop's prompt version for the persisted check snapshot.
   */
  public static function version(AgentLoopInterface $loop): string {
    $version = $loop->promptVersion();
    if ($version === self::UNBOUND_PROMPT || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,47}\z/', $version)) {
      throw new \LogicException('The agent loop must supply a valid fixed prompt version.');
    }
    return $version;
  }

}
