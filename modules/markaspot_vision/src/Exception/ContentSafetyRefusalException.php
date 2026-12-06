<?php

declare(strict_types=1);

namespace Drupal\markaspot_vision\Exception;

/**
 * Thrown when a vision provider refuses an image under its content policy.
 */
final class ContentSafetyRefusalException extends \RuntimeException {

}
