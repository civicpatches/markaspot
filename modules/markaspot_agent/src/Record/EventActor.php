<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Record;

use Drupal\markaspot_agent\Enum\ActorKind;
use Drupal\markaspot_agent\Enum\Affiliation;
use Drupal\markaspot_agent\Enum\SystemPath;

/**
 * An actor and the affiliation or execution path known at event time.
 */
final readonly class EventActor {

  /**
   * Constructs a person, system, agent or operator identity.
   */
  public function __construct(
    public ActorKind $kind,
    public ?int $account = NULL,
    public ?Affiliation $affiliation = NULL,
    public ?ValueSnapshot $office = NULL,
    public ?SystemPath $path = NULL,
  ) {
    if (($kind === ActorKind::Person && ($account === NULL || $account <= 0 || $affiliation === NULL))
      || ($kind !== ActorKind::Person && ($account !== NULL || $affiliation !== NULL))
      || (($affiliation === Affiliation::Office) !== ($office !== NULL))
      || ($office !== NULL && $office->id === 0)
      || (($kind === ActorKind::System) !== ($path !== NULL))) {
      throw new \InvalidArgumentException('Invalid event actor.');
    }
  }

  /**
   * Returns the immutable affiliation columns, without the account reference.
   *
   * @return array{affiliation: ?string, affiliation_office_id: ?int, affiliation_office_name: ?string}
   *   The snapshotted affiliation.
   */
  public function affiliationFields(): array {
    return [
      'affiliation' => $this->affiliation?->value,
      'affiliation_office_id' => $this->office?->id,
      'affiliation_office_name' => $this->office?->name,
    ];
  }

}
