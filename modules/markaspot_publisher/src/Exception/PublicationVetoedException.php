<?php

declare(strict_types=1);

namespace Drupal\markaspot_publisher\Exception;

/**
 * Thrown when a presave hook vetoes automatic publication of a report.
 */
final class PublicationVetoedException extends \RuntimeException {}
