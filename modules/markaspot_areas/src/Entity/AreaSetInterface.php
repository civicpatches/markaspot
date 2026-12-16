<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Entity;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\Core\Entity\RevisionLogInterface;

/**
 * Interface for the versioned per-root-jurisdiction AreaSet content entity.
 */
interface AreaSetInterface extends ContentEntityInterface, EntityChangedInterface, RevisionLogInterface {

  /**
   * Revision state constants.
   */
  public const STATE_DRAFT = 'draft';
  public const STATE_ACTIVE = 'active';
  public const STATE_ARCHIVED = 'archived';

  /**
   * Returns the owning root jurisdiction group ID.
   *
   * @return int
   *   Root jurisdiction group ID.
   */
  public function getRootJurisdictionId(): int;

  /**
   * Returns the currently published active revision ID, or NULL.
   *
   * @return int|null
   *   Active revision ID.
   */
  public function getActiveRevisionId(): ?int;

  /**
   * Returns the current draft revision ID, or NULL.
   *
   * @return int|null
   *   Draft revision ID.
   */
  public function getDraftRevisionId(): ?int;

  /**
   * Returns the revision state ('draft', 'active', 'archived').
   *
   * @return string
   *   Revision state.
   */
  public function getRevisionState(): string;

  /**
   * Returns the active revision ID this revision was branched from, or NULL.
   *
   * @return int|null
   *   Base revision ID.
   */
  public function getBaseRevisionId(): ?int;

  /**
   * Returns the canonical AreaSetDocument JSON string stored on this revision.
   *
   * @return string
   *   JSON payload.
   */
  public function getPayloadJson(): string;

  /**
   * Returns the SHA-256 hash of the revision payload.
   *
   * @return string
   *   Hex SHA-256 hash.
   */
  public function getPayloadHash(): string;

}
