<?php

declare(strict_types=1);

namespace Drupal\markaspot_restricted_filter_test;

use Drupal\markaspot_open311\Query\RestrictedListFilterInterface;

/**
 * Registers a fixture field to exercise restricted filters over HTTP.
 */
final class TestStatusFilter implements RestrictedListFilterInterface {

  /**
   * {@inheritdoc}
   */
  public function parameter(): string {
    return 'field_fixture_status';
  }

  /**
   * {@inheritdoc}
   */
  public function field(): string {
    return 'field_fixture_status';
  }

  /**
   * {@inheritdoc}
   */
  public function normalize(mixed $value): ?int {
    return $value === '0' ? 0 : NULL;
  }

}
