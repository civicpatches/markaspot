<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Enum;

/**
 * Fixed reasons for check states and proposal decisions.
 */
enum Cause: string {

  case Retry = 'retry';
  case DailyLimit = 'daily_limit';
  case ProviderUnavailable = 'provider_unavailable';
  case Aborted = 'aborted';
  case NoResult = 'no_result';
  case UnexpectedError = 'unexpected_error';
  case AmbiguousArea = 'ambiguous_area';
  case RestrictedArea = 'restricted_area';
  case NotPublic = 'not_public';
  case ReportTooLong = 'report_too_long';
  case NoEligibleCategory = 'no_eligible_category';
  case NoDuplicateCandidates = 'no_duplicate_candidates';
  case CategoryChanged = 'category_changed';
  case OperatorDisabled = 'operator_disabled';
  case TextChanged = 'text_changed';
  case PromptVersionChanged = 'prompt_version_changed';
  case Unpublished = 'unpublished';
  case NoLongerVisible = 'no_longer_visible';
  case DifferentCity = 'different_city';
  case ReportClosed = 'report_closed';
  case AutomaticCategoryChange = 'category_changed_automatically';
  case LateCategoryChange = 'category_change_detected_late';
  case TargetWithoutOffice = 'target_without_office';
  case TargetUnavailable = 'target_unavailable';

  /**
   * Returns the word or phrase used in the contract.
   */
  public function label(): string {
    return match ($this) {
      self::Retry => 'neuer Versuch',
      self::DailyLimit => 'Tagesgrenze erreicht',
      self::ProviderUnavailable => 'Anbieter antwortet nicht',
      self::Aborted => 'abgebrochen',
      self::NoResult => 'kein Ergebnis',
      self::UnexpectedError => 'unerwarteter Fehler',
      self::AmbiguousArea => 'Gebiet nicht eindeutig',
      self::RestrictedArea => 'Gebiet eingeschränkt',
      self::NotPublic => 'nicht öffentlich sichtbar',
      self::ReportTooLong => 'Meldung zu lang',
      self::NoEligibleCategory => 'keine vorschlagbare Kategorie',
      self::NoDuplicateCandidates => 'keine Nachbar-Meldungen',
      self::CategoryChanged => 'Kategorie geändert',
      self::OperatorDisabled => 'vom Betreiber abgeschaltet',
      self::TextChanged => 'Text geändert',
      self::PromptVersionChanged => 'Auftrag geändert',
      self::Unpublished => 'nicht mehr veröffentlicht',
      self::NoLongerVisible => 'nicht mehr sichtbar',
      self::DifferentCity => 'andere Stadt',
      self::ReportClosed => 'Meldung abgeschlossen',
      self::AutomaticCategoryChange => 'Kategorie automatisch geändert',
      self::LateCategoryChange => 'Änderung nachträglich erkannt',
      self::TargetWithoutOffice => 'Die vorgeschlagene Kategorie hat keine zuständige Stelle mehr',
      self::TargetUnavailable => 'Die vorgeschlagene Kategorie ist nicht mehr wählbar (gelöscht, unveröffentlicht oder kein Blatt mehr)',
    };
  }

  /**
   * Returns whether this reason can supersede a check.
   */
  public function supersedesCheck(): bool {
    return match ($this) {
      self::CategoryChanged, self::OperatorDisabled, self::TextChanged, self::Unpublished,
      self::NoLongerVisible, self::DifferentCity, self::ReportClosed, self::PromptVersionChanged => TRUE,
      default => FALSE,
    };
  }

}
