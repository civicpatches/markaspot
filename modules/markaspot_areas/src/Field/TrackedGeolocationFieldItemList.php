<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Field;

use Drupal\Core\Field\FieldItemList;

/**
 * Tracks whether geolocation values came solely from field default_value.
 *
 * Preserves exact per-item coordinate-pair provenance across the full Drupal
 * entity lifecycle (Entity API, JSON:API, Open311, entity serialization such as
 * NodeForm previews, and early presave exceptions thrown by any module):
 * - Omitted coordinates populated via applyDefaultValue() carry an internal
 *   synthetic provenance marker in the item's serialized 'data' map until BOTH
 *   'lat' and 'lng' are explicitly supplied on that exact item.
 * - TrackedGeolocationItem::__get('data') strips the internal marker on SQL
 *   dedicated-table writes and property reads, while getValue() preserves it
 *   across entity serialization/unserialization until postSave() succeeds.
 */
final class TrackedGeolocationFieldItemList extends FieldItemList {

  /**
   * Internal data-map key storing per-item synthetic axis provenance.
   */
  public const SYNTHETIC_DATA_KEY = '_markaspot_areas_synthetic';

  /**
   * Nesting depth of internal updates (applyDefaultValue, preSave, setValue).
   */
  private int $internalUpdateDepth = 0;

  /**
   * {@inheritdoc}
   */
  public function applyDefaultValue($notify = TRUE): static {
    $this->runInternal(function () use ($notify): void {
      parent::applyDefaultValue($notify);
      foreach ($this->list as $item) {
        if ($item instanceof TrackedGeolocationItem) {
          $item->markSyntheticDefault(['lat' => FALSE, 'lng' => FALSE]);
        }
      }
    });
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function preSave(): void {
    $this->runInternal(function (): void {
      parent::preSave();
    });
  }

  /**
   * {@inheritdoc}
   */
  public function postSave($update): bool {
    $this->runInternal(function (): void {
      foreach ($this->list as $item) {
        if ($item instanceof TrackedGeolocationItem) {
          $item->clearSyntheticStateAfterPersist();
        }
      }
    });
    return parent::postSave($update);
  }

  /**
   * {@inheritdoc}
   */
  public function setValue($values, $notify = TRUE): void {
    if ($this->internalUpdateDepth > 0) {
      parent::setValue($values, $notify);
      return;
    }

    $this->runInternal(function () use ($values, $notify): void {
      parent::setValue($values, $notify);
      foreach ($this->list as $item) {
        if ($item instanceof TrackedGeolocationItem) {
          $item->syncSyntheticStateFromData();
        }
      }
    });
  }

  /**
   * Returns TRUE while an internal default/preSave/setValue update runs.
   */
  public function isInInternalUpdate(): bool {
    return $this->internalUpdateDepth > 0;
  }

  /**
   * Executes a callback inside an internal update scope.
   *
   * @param callable $callback
   *   Internal field operation.
   */
  public function runInternal(callable $callback): void {
    $this->internalUpdateDepth++;
    try {
      $callback();
    }
    finally {
      $this->internalUpdateDepth--;
    }
  }

  /**
   * Returns TRUE when delta 0 coordinates still rely on synthetic defaults.
   *
   * @return bool
   *   TRUE when delta 0 is a synthetic default or incomplete axis update.
   */
  public function isSyntheticDefaultValue(): bool {
    $first = $this->first();
    return $first instanceof TrackedGeolocationItem && $first->getSyntheticState() !== NULL;
  }

}
