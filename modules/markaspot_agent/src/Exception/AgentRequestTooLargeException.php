<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Exception;

/**
 * Identifies the agent middleware's refusal before transport.
 */
final class AgentRequestTooLargeException extends \RuntimeException {}
