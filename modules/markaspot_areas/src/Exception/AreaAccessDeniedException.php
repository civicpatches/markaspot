<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Exception;

/**
 * Thrown when an account lacks root-jurisdiction authorization for an area op.
 */
class AreaAccessDeniedException extends \RuntimeException {}
