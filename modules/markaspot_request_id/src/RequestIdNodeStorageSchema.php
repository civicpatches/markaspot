<?php

declare(strict_types=1);

namespace Drupal\markaspot_request_id;

use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\node\NodeStorageSchema;

/**
 * Adds the request ID index to the shared node data table.
 */
final class RequestIdNodeStorageSchema extends NodeStorageSchema {

  /**
   * {@inheritdoc}
   */
  protected function getSharedTableFieldSchema(FieldStorageDefinitionInterface $storage_definition, $table_name, array $column_mapping) {
    $schema = parent::getSharedTableFieldSchema($storage_definition, $table_name, $column_mapping);
    if ($storage_definition->getName() === 'request_id' && $table_name === 'node_field_data') {
      $this->addSharedTableFieldIndex($storage_definition, $schema, FALSE);
    }
    return $schema;
  }

}
