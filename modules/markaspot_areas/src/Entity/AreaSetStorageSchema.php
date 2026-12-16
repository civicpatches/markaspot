<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Entity;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;

/**
 * Adds a database-level UNIQUE constraint on root_jurisdiction_id.
 */
class AreaSetStorageSchema extends SqlContentEntityStorageSchema {

  /**
   * {@inheritdoc}
   */
  protected function getEntitySchema(ContentEntityTypeInterface $entity_type, $reset = FALSE): array {
    $schema = parent::getEntitySchema($entity_type, $reset);

    if (isset($schema['markaspot_area_set'])) {
      $schema['markaspot_area_set']['unique keys']['markaspot_area_set__root_jurisdiction_id'] = [
        'root_jurisdiction_id',
      ];
      $schema['markaspot_area_set']['indexes']['markaspot_area_set__active_rev'] = [
        'active_revision_id',
      ];
    }

    return $schema;
  }

}
