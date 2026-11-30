<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Enum;

/**
 * Closed vocabulary of event kinds from rule 9.1.
 */
enum EventKind: string {

  case Proposed = 'proposed';
  case Matches = 'matches';
  case NoTarget = 'no_target';
  case Failed = 'failed';
  case NotChecked = 'not_checked';
  case Accepted = 'accepted';
  case Rejected = 'rejected';
  case RejectionUndone = 'rejection_undone';
  case SetManually = 'set_manually';
  case Started = 'started';
  case Stopped = 'stopped';
  case Resumed = 'resumed';
  case InstructionChanged = 'instruction_changed';
  case Obsolete = 'obsolete';
  case Withdrawn = 'withdrawn';
  case Superseded = 'superseded';
  case DailyLimitReached = 'daily_limit_reached';
  case DisruptionStarted = 'disruption_started';
  case DisruptionEnded = 'disruption_ended';
  case Paused = 'paused';
  case PauseEnded = 'pause_ended';
  case CityAiOff = 'city_ai_off';
  case CityAiOn = 'city_ai_on';
  case Enabled = 'enabled';
  case Disabled = 'disabled';
  case DailyLimitChanged = 'daily_limit_changed';
  case CombinationEntered = 'combination_entered';

  /**
   * Returns the word or phrase used in the contract.
   */
  public function label(): string {
    return match ($this) {
      self::Proposed => 'vorgeschlagen',
      self::Matches => 'passt',
      self::NoTarget => 'passt nicht, kein Ziel',
      self::Failed => 'fehlgeschlagen',
      self::NotChecked => 'nicht geprüft',
      self::Accepted => 'übernommen',
      self::Rejected => 'abgelehnt',
      self::RejectionUndone => 'Ablehnung zurückgenommen',
      self::SetManually => 'von Hand anders gesetzt',
      self::Started => 'gestartet',
      self::Stopped => 'angehalten',
      self::Resumed => 'fortgesetzt',
      self::InstructionChanged => 'Arbeitsanweisung geändert',
      self::Obsolete => 'hinfällig',
      self::Withdrawn => 'zurückgezogen',
      self::Superseded => 'überholt',
      self::DailyLimitReached => 'Tagesgrenze erreicht',
      self::DisruptionStarted => 'Störung begonnen',
      self::DisruptionEnded => 'Störung beendet',
      self::Paused => 'pausiert',
      self::PauseEnded => 'Pause beendet',
      self::CityAiOff => 'KI der Stadt aus',
      self::CityAiOn => 'KI der Stadt an',
      self::Enabled => 'freigeschaltet',
      self::Disabled => 'abgeschaltet',
      self::DailyLimitChanged => 'Tagesgrenze geändert',
      self::CombinationEntered => 'Kombination eingetragen',
    };
  }

  /**
   * Returns the check state recorded by a check event.
   */
  public function checkState(): ?CheckState {
    return match ($this) {
      self::Proposed => CheckState::ProposalOpen,
      self::Matches, self::NoTarget, self::Failed, self::NotChecked, self::Superseded => CheckState::from($this->value),
      default => NULL,
    };
  }

  /**
   * Returns whether this is a city event without a report.
   */
  public function isCityEvent(): bool {
    return $this->checkState() === NULL && ProposalEnd::tryFrom($this->value) === NULL && $this !== self::RejectionUndone;
  }

  /**
   * Returns whether the actor can write this event kind.
   */
  public function acceptsActor(ActorKind $actor): bool {
    return match ($this) {
      self::Proposed, self::Matches, self::NoTarget, self::Failed, self::NotChecked => $actor === ActorKind::Agent,
      self::Accepted, self::Rejected, self::RejectionUndone, self::SetManually,
      self::Started, self::Stopped, self::Resumed, self::InstructionChanged => $actor === ActorKind::Person,
      self::Withdrawn, self::Superseded => $actor === ActorKind::System || $actor === ActorKind::Operator,
      self::Enabled, self::Disabled, self::DailyLimitChanged, self::CombinationEntered => $actor === ActorKind::Operator,
      default => $actor === ActorKind::System,
    };
  }

}
