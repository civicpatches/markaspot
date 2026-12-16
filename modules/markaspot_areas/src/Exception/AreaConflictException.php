<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Exception;

/**
 * Thrown when a concurrent edit or publish invalidates expected revision IDs.
 */
class AreaConflictException extends \RuntimeException {}
