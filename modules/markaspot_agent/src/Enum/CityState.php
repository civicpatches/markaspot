<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Enum;

/**
 * City states from rule 7.4.
 */
enum CityState: string {

  case Disabled = 'disabled';
  case AiOff = 'ai_off';
  case ProviderWithoutTools = 'provider_without_tools';
  case Stopped = 'stopped';
  case Working = 'working';
  case DailyLimit = 'daily_limit';
  case Paused = 'paused';
  case Disrupted = 'disrupted';

  /**
   * Returns the contract wording for this state.
   */
  public function word(bool $neverStarted = FALSE, string $date = ''): string {
    return match ($this) {
      self::Disabled => 'nicht freigeschaltet',
      self::AiOff => 'KI der Stadt ist ausgeschaltet',
      self::ProviderWithoutTools => 'kann mit dem eingestellten KI-Anbieter nicht arbeiten',
      self::Stopped => $neverStarted ? 'noch nicht gestartet' : 'angehalten',
      self::Working => 'arbeitet',
      self::DailyLimit => "Tagesgrenze erreicht, weiter am $date",
      self::Paused => 'pausiert: Modell oder Adresse gewechselt, der Betreiber prüft',
      self::Disrupted => "Störung: kann seit $date nicht prüfen",
    };
  }

  /**
   * Whether new checks can be created in this state.
   */
  public function participates(): bool {
    return match ($this) {
      self::Working, self::DailyLimit, self::Paused, self::Disrupted => TRUE,
      default => FALSE,
    };
  }

}
