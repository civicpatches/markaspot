<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Component\Utility\Html;

/**
 * Removes contracted contact patterns at the model and storage boundaries.
 */
final class AgentTextMask {

  public const EMAIL = '[REDACTED email]';
  public const PHONE = '[REDACTED phone]';
  public const IBAN = '[REDACTED IBAN]';
  public const UNREADABLE = '[REDACTED text]';
  public const MAX_REASON_LENGTH = 200;

  /**
   * Masks email, IBAN and phone patterns in that order.
   */
  public function outgoing(string $text): string {
    $local = '[\p{L}\p{N}._%+-]+';
    $label = '[\p{L}\p{N}-]+';
    $at = '(?:\s*@\s*|\s*[\[({<]\s*(?:at|ät|@)\s*[\])}>]\s*|\s+(?:at|ät)\s+)';
    $dot = '(?:\.(?=[\p{L}\p{N}])|\s+\.\s+|\s*[\[({<]\s*(?:dot|punkt|\.)\s*[\])}>]\s*|\s+(?:dot|punkt)\s+)';
    $separator = '[\p{Zs}\t\/().-]';
    $after = '(?!\p{N}|[.]\p{N})';
    // Dotted German dates also resemble national phone numbers.
    $date = '(?!0[1-9]\.(?:0[1-9]|1[0-2])\.[12][0-9]{3}(?!\d|[.\/-]\d))';

    return $this->replace($text, [
      '/(?<![\p{L}\p{N}._%+-])' . $local . $at . $label . '(?:' . $dot . $label . ')*' . $dot . '\p{L}{2,}(?![\p{L}\p{N}])/iu' => self::EMAIL,
      '/(?<![\p{L}\p{N}])de\d{2}(?:[ -]?\d{4}){4}[ -]?\d{2}(?![\p{L}\p{N}])/iu' => self::IBAN,
      '/(?<![\p{L}\p{N}])[a-z]{2}\d{2}(?:[ -]?[a-z0-9]{4}){2,7}(?:[ -]?[a-z0-9]{1,3})?(?![\p{L}\p{N}])/iu' => self::IBAN,
      '/(?<![\p{L}\p{N}+])\+\h?\d{1,3}(?:' . $separator . '{0,3}\d){6,14}' . $after . '/u' => self::PHONE,
      '/(?<![\p{L}\p{N}])00[1-9]\d{0,2}(?:' . $separator . '{0,3}\d){6,13}' . $after . '/u' => self::PHONE,
      '/(?<![\p{L}\p{N}])' . $date . '\(?0[1-9]\d{1,4}\)?(?:' . $separator . '{0,3}\d){4,10}' . $after . '/u' => self::PHONE,
      '/(\b(?:tel(?:efon(?:isch)?(?:nummer)?)?|fon|phone|handy(?:nummer)?|mobil(?:nummer|funk)?|fax|r(?:ü|ue)ckruf(?:nummer)?|erreichbar|anrufen\s+unter|ruf(?:en\s+sie)?\s+(?:mich\s+)?an(?:\s+unter)?)\b\.?:?\s*(?:unter|bei|auf|an)?\s*(?:der\s+(?:nummer|nr\.?)|nr\.?|nummer)?\s*:?\s*)(\d(?:[\p{Zs}\t\/.-]?\d){4,14})' . $after . '/iu' => '$1' . self::PHONE,
    ]);
  }

  /**
   * Masks all text values of a payload with a fixed structure.
   *
   * @param array<mixed> $payload
   *   Structured tool output with fixed keys and scalar values or arrays.
   *
   * @return array<mixed>
   *   The same structure with its text values masked.
   */
  public function payload(array $payload): array {
    foreach ($payload as $key => $value) {
      $payload[$key] = match (TRUE) {
        is_array($value) => $this->payload($value),
        is_string($value) => $this->outgoing($value),
        is_int($value), is_bool($value), $value === NULL => $value,
        default => self::UNREADABLE,
      };
    }
    return $payload;
  }

  /**
   * Returns a masked plain-text sentence, or NULL for unusable input.
   */
  public function sentence(string $input): ?string {
    if (!mb_check_encoding($input, 'UTF-8')) {
      return NULL;
    }
    $plain = strip_tags(Html::decodeEntities($input));
    $plain = $this->replace($plain, ['/[\p{Cc}\p{Z}]+/u' => ' ']);
    $masked = $this->outgoing($plain);
    $masked = $this->replace($masked, [
      '~(?<![\p{L}\p{N}@])(?:(?:[a-z][a-z0-9+.-]*://|www\.)[^\s<>"\[\]]+|(?:[\p{L}\p{N}](?:[\p{L}\p{N}-]*[\p{L}\p{N}])?\.)+\p{L}{2,}(?![\p{L}\p{N}-])(?:[/?#][^\s<>"\[\]]*)?)~iu' => '[REDACTED URL]',
      '/\p{Nd}{6,}/u' => '[REDACTED number]',
    ]);
    $masked = trim($masked);
    return $masked === '' || $masked === self::UNREADABLE ? NULL : mb_substr($masked, 0, self::MAX_REASON_LENGTH, 'UTF-8');
  }

  /**
   * Applies ordered patterns and discards the entire text on a regex error.
   *
   * @param string $text
   *   The text being masked.
   * @param array<string, string> $patterns
   *   Patterns and replacements, in order.
   */
  private function replace(string $text, array $patterns): string {
    foreach ($patterns as $pattern => $replacement) {
      $masked = @preg_replace($pattern, $replacement, $text);
      if ($masked === NULL) {
        return self::UNREADABLE;
      }
      $text = $masked;
    }
    return $text;
  }

}
