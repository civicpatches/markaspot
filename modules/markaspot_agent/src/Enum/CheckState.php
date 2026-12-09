<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Enum;

/**
 * Report check states and their contract labels.
 */
enum CheckState: string {

  case Waiting = 'waiting';
  case Working = 'working';
  case Deferred = 'deferred';
  case Matches = 'matches';
  case NoTarget = 'no_target';
  case ProposalOpen = 'proposal_open';
  case Failed = 'failed';
  case NotChecked = 'not_checked';
  case Superseded = 'superseded';

  /**
   * Returns the word or phrase used in the contract.
   */
  public function label(): string {
    return match ($this) {
      self::Waiting => 'wartet',
      self::Working => 'wird geprüft',
      self::Deferred => 'aufgeschoben',
      self::Matches => 'passt',
      self::NoTarget => 'passt nicht, kein Ziel',
      self::ProposalOpen => 'Vorschlag offen',
      self::Failed => 'fehlgeschlagen',
      self::NotChecked => 'nicht geprüft',
      self::Superseded => 'überholt',
    };
  }

  /**
   * Validates the reason for a check result.
   */
  public function allowsReason(?Cause $reason): bool {
    return match ($this) {
      self::Matches, self::NoTarget, self::ProposalOpen => $reason === NULL,
      self::Failed => in_array($reason, [
        Cause::ProviderUnavailable, Cause::Aborted, Cause::NoResult, Cause::UnexpectedError,
      ], TRUE),
      self::NotChecked => in_array($reason, [
        Cause::AmbiguousArea, Cause::RestrictedArea, Cause::NotPublic, Cause::ReportTooLong, Cause::NoEligibleCategory, Cause::NoDuplicateCandidates,
      ], TRUE),
      default => FALSE,
    };
  }

}
