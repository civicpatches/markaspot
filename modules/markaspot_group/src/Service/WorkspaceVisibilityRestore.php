<?php

declare(strict_types=1);

namespace Drupal\markaspot_group\Service;

use Drupal\group\Entity\GroupInterface;

/**
 * Scopes the visibility exception to one workspace restore save.
 */
final class WorkspaceVisibilityRestore {

  /**
   * The group and recorded visibility during the restore save.
   *
   * @var array{\Drupal\group\Entity\GroupInterface, string}|null
   */
  private static ?array $active = NULL;

  /**
   * Saves the workspace with an exception for its recorded visibility.
   */
  public static function save(GroupInterface $group, string $visibility): void {
    $previous = self::$active;
    self::$active = [$group, $visibility];
    try {
      $group->save();
    }
    finally {
      self::$active = $previous;
    }
  }

  /**
   * Checks the exact entity instance and visibility being restored.
   */
  public static function matches(GroupInterface $group, string $visibility): bool {
    return self::$active !== NULL
      && self::$active[0] === $group
      && self::$active[1] === $visibility;
  }

}
