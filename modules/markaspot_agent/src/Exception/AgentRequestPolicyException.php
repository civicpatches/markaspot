<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Exception;

/**
 * Identifies a request without a provable fixed completion limit.
 */
final class AgentRequestPolicyException extends \RuntimeException {}
