<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Enum;

/**
 * Terminal proposal decisions and their contract labels.
 */
enum ProposalEnd: string {

  case Accepted = 'accepted';
  case Rejected = 'rejected';
  case SetManually = 'set_manually';
  case Obsolete = 'obsolete';
  case Withdrawn = 'withdrawn';

  /**
   * Returns the word or phrase used in the contract.
   */
  public function label(): string {
    return match ($this) {
      self::Accepted => 'übernommen',
      self::Rejected => 'abgelehnt',
      self::SetManually => 'von Hand anders gesetzt',
      self::Obsolete => 'hinfällig',
      self::Withdrawn => 'zurückgezogen',
    };
  }

  /**
   * Validates the cause for this proposal end.
   */
  public function allowsCause(?Cause $cause): bool {
    return match ($this) {
      self::Accepted, self::Rejected, self::SetManually => $cause === NULL,
      self::Obsolete => in_array($cause, [
        Cause::TextChanged, Cause::Unpublished, Cause::NoLongerVisible, Cause::DifferentCity,
        Cause::ReportClosed, Cause::AutomaticCategoryChange, Cause::LateCategoryChange,
      ], TRUE),
      self::Withdrawn => in_array($cause, [
        Cause::TargetWithoutOffice, Cause::TargetUnavailable, Cause::OperatorDisabled,
      ], TRUE),
    };
  }

}
