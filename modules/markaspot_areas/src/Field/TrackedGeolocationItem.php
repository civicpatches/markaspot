<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Field;

use Drupal\geolocation\Plugin\Field\FieldType\GeolocationItem;

/**
 * Geolocation item subclass preserving per-item coordinate-pair provenance.
 *
 * Mirrors per-axis synthetic default provenance in both memory and the item's
 * serialized 'data' map so provenance survives entity serialization (such as
 * NodeForm previews), metadata-only 'data' mutations, single-axis updates, and
 * early presave exceptions thrown by any module. Direct property reads and SQL
 * column persistence (__get('data')) strip the internal marker so database
 * blobs remain completely clean, and postSave() clears it once persisted.
 */
final class TrackedGeolocationItem extends GeolocationItem {

  /**
   * Per-axis explicit flags while this item still relies on default_value.
   *
   * NULL means the item's coordinates are genuine explicit input (or empty).
   *
   * @var array{lat: bool, lng: bool}|null
   */
  private ?array $syntheticState = NULL;

  /**
   * Marks this item as carrying synthetic default coordinates.
   *
   * @param array{lat: bool, lng: bool} $state
   *   Per-axis explicit flags.
   */
  public function markSyntheticDefault(array $state): void {
    if ($state['lat'] && $state['lng']) {
      $this->syntheticState = NULL;
      $this->removeMarkerFromData();
      return;
    }
    $this->syntheticState = $state;
    $this->writeMarkerToData($state);
  }

  /**
   * Synchronizes in-memory synthetic state from serialized 'data' map.
   */
  public function syncSyntheticStateFromData(): void {
    $this->syntheticState = $this->readMarkerFromData();
  }

  /**
   * Returns current synthetic state for this item, or NULL when explicit.
   *
   * @return array{lat: bool, lng: bool}|null
   *   Synthetic per-axis flags, or NULL if both axes are explicit.
   */
  public function getSyntheticState(): ?array {
    return $this->syntheticState ?? $this->readMarkerFromData();
  }

  /**
   * Clears synthetic provenance once the entity has been persisted to storage.
   */
  public function clearSyntheticStateAfterPersist(): void {
    $this->syntheticState = NULL;
    $this->removeMarkerFromData();
  }

  /**
   * {@inheritdoc}
   */
  public function __get($name) {
    $value = parent::__get($name);
    if ($name === 'data'
      && is_array($value)
      && array_key_exists(TrackedGeolocationFieldItemList::SYNTHETIC_DATA_KEY, $value)) {
      unset($value[TrackedGeolocationFieldItemList::SYNTHETIC_DATA_KEY]);
      return $value === [] ? NULL : $value;
    }
    return $value;
  }

  /**
   * {@inheritdoc}
   */
  public function setValue($values, $notify = TRUE): void {
    $parent = $this->getParent();
    if (!$parent instanceof TrackedGeolocationFieldItemList || $parent->isInInternalUpdate()) {
      parent::setValue($values, $notify);
      $this->syntheticState = $this->readMarkerFromData();
      return;
    }

    // If $values already carries the serialized synthetic marker (e.g. from
    // entity unserialization), preserve it verbatim.
    if (is_array($values)
      && isset($values['data'])
      && is_array($values['data'])
      && isset($values['data'][TrackedGeolocationFieldItemList::SYNTHETIC_DATA_KEY])) {
      $parent->runInternal(function () use ($values, $notify): void {
        parent::setValue($values, $notify);
      });
      $this->syntheticState = $this->readMarkerFromData();
      return;
    }

    $prev = $this->getSyntheticState();
    $hasLat = is_array($values) && array_key_exists('lat', $values) && $values['lat'] !== NULL && $values['lat'] !== '';
    $hasLng = is_array($values) && array_key_exists('lng', $values) && $values['lng'] !== NULL && $values['lng'] !== '';

    if ($hasLat && $hasLng) {
      $nextState = NULL;
    }
    elseif ($prev !== NULL) {
      $candidate = [
        'lat' => $prev['lat'] || $hasLat,
        'lng' => $prev['lng'] || $hasLng,
      ];
      $nextState = ($candidate['lat'] && $candidate['lng']) ? NULL : $candidate;
    }
    else {
      $nextState = NULL;
    }

    $parent->runInternal(function () use ($values, $notify, $nextState): void {
      parent::setValue($values, $notify);
      if ($nextState !== NULL) {
        $this->markSyntheticDefault($nextState);
      }
      else {
        $this->syntheticState = NULL;
        $this->removeMarkerFromData();
      }
    });
  }

  /**
   * {@inheritdoc}
   */
  public function onChange($property_name, $notify = TRUE): void {
    $parent = $this->getParent();
    if ($parent instanceof TrackedGeolocationFieldItemList && !$parent->isInInternalUpdate()) {
      $state = $this->getSyntheticState();
      if ($state !== NULL) {
        if ($property_name === 'lat' || $property_name === 'lng') {
          $value = $this->get($property_name)->getValue();
          if ($value !== NULL && $value !== '') {
            $state[$property_name] = TRUE;
          }
          $parent->runInternal(function () use ($state): void {
            $this->markSyntheticDefault($state);
          });
        }
        elseif ($property_name === 'data') {
          // Re-attach synthetic provenance if caller replaced the 'data' map
          // without providing explicit coordinates.
          $parent->runInternal(function () use ($state): void {
            $this->writeMarkerToData($state);
          });
        }
      }
    }

    parent::onChange($property_name, $notify);
  }

  /**
   * Reads synthetic provenance state from the 'data' map property if present.
   *
   * @return array{lat: bool, lng: bool}|null
   *   Synthetic state, or NULL when absent or already complete.
   */
  private function readMarkerFromData(): ?array {
    $data = $this->values['data'] ?? $this->get('data')->getValue();
    if (!is_array($data) || !isset($data[TrackedGeolocationFieldItemList::SYNTHETIC_DATA_KEY])) {
      return NULL;
    }
    $marker = $data[TrackedGeolocationFieldItemList::SYNTHETIC_DATA_KEY];
    if (!is_array($marker)) {
      return ['lat' => FALSE, 'lng' => FALSE];
    }
    $lat = !empty($marker['lat']);
    $lng = !empty($marker['lng']);
    if ($lat && $lng) {
      return NULL;
    }
    return ['lat' => $lat, 'lng' => $lng];
  }

  /**
   * Writes the synthetic marker into the item's 'data' map without notifying.
   *
   * @param array{lat: bool, lng: bool} $state
   *   Per-axis explicit flags.
   */
  private function writeMarkerToData(array $state): void {
    $data = $this->get('data')->getValue();
    if (!is_array($data)) {
      $data = [];
    }
    $data[TrackedGeolocationFieldItemList::SYNTHETIC_DATA_KEY] = $state;
    $this->get('data')->setValue($data, FALSE);
    $this->values['data'] = $data;
  }

  /**
   * Removes the internal synthetic marker from the item's 'data' map.
   */
  private function removeMarkerFromData(): void {
    $data = $this->get('data')->getValue();
    if (!is_array($data) || !array_key_exists(TrackedGeolocationFieldItemList::SYNTHETIC_DATA_KEY, $data)) {
      return;
    }
    unset($data[TrackedGeolocationFieldItemList::SYNTHETIC_DATA_KEY]);
    if ($data === []) {
      $this->get('data')->setValue(NULL, FALSE);
      unset($this->values['data']);
    }
    else {
      $this->get('data')->setValue($data, FALSE);
      $this->values['data'] = $data;
    }
  }

}
