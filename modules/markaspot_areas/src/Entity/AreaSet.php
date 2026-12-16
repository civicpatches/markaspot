<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Entity;

use Drupal\Core\Entity\EntityChangedTrait;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\RevisionableContentEntityBase;
use Drupal\Core\Field\BaseFieldDefinition;

/**
 * Defines the internal, revisionable Mark-a-Spot Area Set entity.
 *
 * Exactly one entity exists per root jurisdiction. Each revision holds an
 * immutable AreaSetDocument (normalized areas + routing rules), while the
 * base table maintains atomic active_revision_id and draft_revision_id
 * pointers updated via conditional SQL compare-and-swap in AreaSetManager.
 *
 * Marked internal = TRUE so Drupal JSON:API never exposes internal routing
 * geometries or rules over generic entity endpoints.
 *
 * @ContentEntityType(
 *   id = "markaspot_area_set",
 *   label = @Translation("Mark-a-Spot Area Set"),
 *   label_collection = @Translation("Mark-a-Spot Area Sets"),
 *   internal = TRUE,
 *   base_table = "markaspot_area_set",
 *   revision_table = "markaspot_area_set_revision",
 *   entity_keys = {
 *     "id" = "id",
 *     "revision" = "revision_id",
 *     "uuid" = "uuid",
 *     "label" = "label",
 *   },
 *   revision_metadata_keys = {
 *     "revision_user" = "revision_user",
 *     "revision_created" = "revision_created",
 *     "revision_log_message" = "revision_log_message",
 *   },
 *   handlers = {
 *     "storage" = "Drupal\Core\Entity\Sql\SqlContentEntityStorage",
 *     "storage_schema" = "Drupal\markaspot_areas\Entity\AreaSetStorageSchema",
 *     "access" = "Drupal\markaspot_areas\Entity\AreaSetAccessControlHandler",
 *   },
 * )
 */
class AreaSet extends RevisionableContentEntityBase implements AreaSetInterface {

  use EntityChangedTrait;

  /**
   * {@inheritdoc}
   */
  public function getRootJurisdictionId(): int {
    return (int) $this->get('root_jurisdiction_id')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function getActiveRevisionId(): ?int {
    $val = $this->get('active_revision_id')->value;
    return ($val !== NULL && $val !== '') ? (int) $val : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getDraftRevisionId(): ?int {
    $val = $this->get('draft_revision_id')->value;
    return ($val !== NULL && $val !== '') ? (int) $val : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getRevisionState(): string {
    return (string) ($this->get('revision_state')->value ?? self::STATE_DRAFT);
  }

  /**
   * {@inheritdoc}
   */
  public function getBaseRevisionId(): ?int {
    $val = $this->get('base_revision_id')->value;
    return ($val !== NULL && $val !== '') ? (int) $val : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getPayloadJson(): string {
    return (string) ($this->get('payload_json')->value ?? '');
  }

  /**
   * {@inheritdoc}
   */
  public function getPayloadHash(): string {
    return (string) ($this->get('payload_hash')->value ?? '');
  }

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['root_jurisdiction_id'] = BaseFieldDefinition::create('integer')
      ->setLabel(t('Root jurisdiction ID'))
      ->setDescription(t('The root jurisdiction group ID that owns this area set.'))
      ->setRequired(TRUE)
      ->setSetting('unsigned', TRUE)
      ->setRevisionable(FALSE);

    $fields['label'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Label'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 255)
      ->setRevisionable(FALSE);

    $fields['active_revision_id'] = BaseFieldDefinition::create('integer')
      ->setLabel(t('Active revision ID'))
      ->setDescription(t('Atomic pointer to the single currently active published revision.'))
      ->setSetting('unsigned', TRUE)
      ->setRevisionable(FALSE);

    $fields['draft_revision_id'] = BaseFieldDefinition::create('integer')
      ->setLabel(t('Draft revision ID'))
      ->setDescription(t('Atomic pointer to the current editable draft revision.'))
      ->setSetting('unsigned', TRUE)
      ->setRevisionable(FALSE);

    $fields['revision_state'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Revision state'))
      ->setRequired(TRUE)
      ->setDefaultValue(self::STATE_DRAFT)
      ->setSetting('max_length', 32)
      ->setRevisionable(TRUE);

    $fields['base_revision_id'] = BaseFieldDefinition::create('integer')
      ->setLabel(t('Base revision ID'))
      ->setDescription(t('The active revision ID this revision was branched from.'))
      ->setSetting('unsigned', TRUE)
      ->setRevisionable(TRUE);

    $fields['payload_json'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Document payload'))
      ->setDescription(t('Immutable canonical AreaSetDocument JSON for this revision.'))
      ->setRequired(TRUE)
      ->setRevisionable(TRUE);

    $fields['payload_hash'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Payload SHA-256'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 64)
      ->setRevisionable(TRUE);

    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(t('Changed'))
      ->setRevisionable(TRUE);

    return $fields;
  }

}
