<?php

declare(strict_types=1);

namespace Drupal\markaspot_ai\Privacy;

/**
 * Filters detector name candidates to avoid redacting ordinary report words.
 *
 * Name detectors (both cloud LLMs and local NLP models) can misclassify
 * unmistakable civic-report nouns (especially ASCII transliterations without
 * umlauts such as "Muell") as single-token personal names.
 *
 * Filtering errs strictly on the privacy side:
 * - When source text is unavailable (NULL), no dictionary/suffix drop occurs.
 * - Multi-token candidates (two or more words) are always kept.
 * - Single-token candidates preceded by a personal title, attribution cue, or
 *   quoted/middle-name title sequence in the source text are always kept.
 * - Regex errors fail closed (keep the candidate for redaction).
 * - Only exact generated redaction markers, unambiguous non-name nouns, and
 *   pure-letter compound suffixes without surname collisions are dropped.
 */
final class NameCandidateFilter {

  /**
   * Unambiguous single-token non-names (lowercase, ASCII-folded).
   *
   * Strictly limited to multi-morpheme civic-report nouns, waste/ASCII-umlaut
   * spellings, and unambiguous contact-field labels that do not double as real
   * surnames. Deliberately excludes weekdays, months, weather/nature words,
   * and nouns or abbreviations that exist as surnames (for example Tel,
   * Freitag, Sonntag, Montag, Maerz, Lampe, Rauch, Wiese, Strauch, Laub,
   * Taube, Roller, Schild, Schacht, Hund, Schnee, Dunkel, Schmutz, Risse,
   * Kot, Das, Mueller, Bauer, Weber, Schmitz, Park, Kleinplatz, Lavallee,
   * Bergasse).
   *
   * @var array<string, true>
   */
  private const COMMON_NON_NAMES = [
    // Waste and cleanliness (German, ASCII-folded).
    'muell' => TRUE,
    'sperrmuell' => TRUE,
    'restmuell' => TRUE,
    'biomuell' => TRUE,
    'hausmuell' => TRUE,
    'plastikmuell' => TRUE,
    'sondermuell' => TRUE,
    'wildmuell' => TRUE,
    'gartenmuell' => TRUE,
    'gruenmuell' => TRUE,
    'muelleimer' => TRUE,
    'muelltonne' => TRUE,
    'muellsack' => TRUE,
    'muellsaecke' => TRUE,
    'muellberg' => TRUE,
    'muellhaufen' => TRUE,
    'muellbeutel' => TRUE,
    'muellabfuhr' => TRUE,
    'muellplatz' => TRUE,
    'muellcontainer' => TRUE,
    'muellkippe' => TRUE,
    'abfall' => TRUE,
    'abfaelle' => TRUE,
    'abfalleimer' => TRUE,
    'unrat' => TRUE,
    'bauschutt' => TRUE,
    'hundekot' => TRUE,
    'glasscherben' => TRUE,
    'altglas' => TRUE,
    'altpapier' => TRUE,
    'altkleider' => TRUE,
    'papierkorb' => TRUE,
    'glascontainer' => TRUE,
    'altkleidercontainer' => TRUE,

    // Multi-morpheme German civic-report defect and facility nouns.
    'schlagloch' => TRUE,
    'schlagloecher' => TRUE,
    'strassenlaterne' => TRUE,
    'buergersteig' => TRUE,
    'gehweg' => TRUE,
    'radweg' => TRUE,
    'fussweg' => TRUE,
    'fahrbahn' => TRUE,
    'kreisverkehr' => TRUE,
    'unterfuehrung' => TRUE,
    'bushaltestelle' => TRUE,
    'haltestelle' => TRUE,
    'spielplatz' => TRUE,
    'parkplatz' => TRUE,
    'gruenflaeche' => TRUE,
    'sitzbank' => TRUE,
    'kanaldeckel' => TRUE,
    'baustelle' => TRUE,
    'absperrung' => TRUE,
    'umleitung' => TRUE,
    'verkehrsschild' => TRUE,
    'strassenschild' => TRUE,
    'hinweisschild' => TRUE,
    'parkverbotsschild' => TRUE,
    'graffiti' => TRUE,
    'vandalismus' => TRUE,
    'glatteis' => TRUE,
    'hochwasser' => TRUE,
    'abwasser' => TRUE,
    'oelspur' => TRUE,
    'autowrack' => TRUE,
    'fahrradwrack' => TRUE,
    'wespennest' => TRUE,
    'ordnungsamt' => TRUE,
    'stadtverwaltung' => TRUE,
    'nachbarschaft' => TRUE,

    // Unambiguous contact-field labels (excludes "tel", which is a surname).
    'telefon' => TRUE,
    'email' => TRUE,
    'iban' => TRUE,
    'plz' => TRUE,

    // Unambiguous English civic waste and infrastructure nouns.
    'trash' => TRUE,
    'garbage' => TRUE,
    'rubbish' => TRUE,
    'pothole' => TRUE,
    'potholes' => TRUE,
    'streetlight' => TRUE,
    'streetlights' => TRUE,
    'sidewalk' => TRUE,
    'pavement' => TRUE,
    'playground' => TRUE,
    'manhole' => TRUE,

    // Unambiguous Dutch civic waste and infrastructure nouns.
    'afval' => TRUE,
    'vuilnis' => TRUE,
    'grofvuil' => TRUE,
    'zwerfafval' => TRUE,
    'lantaarnpaal' => TRUE,
    'fietspad' => TRUE,
    'speeltuin' => TRUE,
    'stoeptegel' => TRUE,
    'prullenbak' => TRUE,
    'afvalbak' => TRUE,
    'hondenpoep' => TRUE,

    // Unambiguous French civic waste and infrastructure nouns (ASCII-folded).
    'dechets' => TRUE,
    'ordures' => TRUE,
    'encombrants' => TRUE,
    'trottoir' => TRUE,
    'lampadaire' => TRUE,
    'lampadaires' => TRUE,
    'stationnement' => TRUE,
  ];

  /**
   * Unambiguous pure-letter compound suffixes without surname collisions.
   *
   * Requires the entire normalized token to contain only Unicode letters (so
   * ASCII hyphens, non-breaking hyphens like U+2011, and punctuation never
   * match) and at least three letters before the suffix.
   *
   * @var string[]
   */
  private const COMPOUND_NON_NAME_SUFFIXES = [
    'muell',
    'abfall',
    'strasse',
    'schule',
    'haltestelle',
    'container',
    'laterne',
  ];

  /**
   * Wrapper punctuation characters stripped around name candidates.
   *
   * @var array<string, true>
   */
  private const OUTER_WRAPPER_CHARS = [
    '.' => TRUE,
    ',' => TRUE,
    ';' => TRUE,
    ':' => TRUE,
    '!' => TRUE,
    '?' => TRUE,
    '"' => TRUE,
    "'" => TRUE,
    '„' => TRUE,
    '“' => TRUE,
    '«' => TRUE,
    '»' => TRUE,
    '(' => TRUE,
    ')' => TRUE,
    '[' => TRUE,
    ']' => TRUE,
    '{' => TRUE,
    '}' => TRUE,
  ];

  /**
   * Strips leading and trailing whitespace, control chars, and quotes in UTF-8.
   *
   * Implemented without PCRE using mb_str_split() so it can never corrupt
   * multi-byte UTF-8 letters (such as "Ü" = 0xC3 0x9C) and can never fail on
   * low pcre.backtrack_limit settings. Throws on invalid UTF-8 so callers fail
   * closed.
   */
  public static function stripOuterPunctuation(string $value): string {
    if (!mb_check_encoding($value, 'UTF-8')) {
      throw new \RuntimeException('Invalid UTF-8 in name candidate.');
    }
    if ($value === '') {
      return '';
    }
    $chars = mb_str_split($value, 1, 'UTF-8');
    $start = 0;
    $end = count($chars) - 1;
    while ($start <= $end && self::isOuterTrimChar($chars[$start])) {
      $start++;
    }
    while ($end >= $start && self::isOuterTrimChar($chars[$end])) {
      $end--;
    }
    if ($start > $end) {
      return '';
    }
    return implode('', array_slice($chars, $start, $end - $start + 1));
  }

  /**
   * Returns TRUE for whitespace, control/format chars (\s/\p{C}), and wrappers.
   *
   * Uses IntlChar when ext-intl is loaded (zero PCRE, immune to low
   * pcre.backtrack_limit even without JIT) and falls back to a fail-closed
   * single-character Unicode regex otherwise.
   */
  private static function isOuterTrimChar(string $char): bool {
    if (isset(self::OUTER_WRAPPER_CHARS[$char])) {
      return TRUE;
    }
    $cp = mb_ord($char, 'UTF-8');
    if ($cp <= 0x20 || $cp === 0x7F || ($cp >= 0x80 && $cp <= 0xA0)) {
      return TRUE;
    }
    if (class_exists(\IntlChar::class)) {
      if (\IntlChar::isUWhiteSpace($cp)) {
        return TRUE;
      }
      return in_array(\IntlChar::charType($cp), [
        \IntlChar::CHAR_CATEGORY_CONTROL_CHAR,
        \IntlChar::CHAR_CATEGORY_FORMAT_CHAR,
        \IntlChar::CHAR_CATEGORY_PRIVATE_USE_CHAR,
        \IntlChar::CHAR_CATEGORY_SURROGATE,
        \IntlChar::CHAR_CATEGORY_UNASSIGNED,
      ], TRUE);
    }
    $matched = @preg_match('/^[\s\p{C}]$/u', $char);
    if ($matched === FALSE) {
      throw new \RuntimeException('Failed to classify Unicode character during normalization.');
    }
    return $matched === 1;
  }

  /**
   * Decides whether a structurally valid name candidate should be redacted.
   *
   * @param string $candidate
   *   Trimmed candidate string (length >= 2, non-blank in Unicode).
   * @param string|null $source_text
   *   Original text screened by the detector. When NULL, dictionary and suffix
   *   filtering is skipped so the title safeguard is never bypassed silently.
   *
   * @return bool
   *   TRUE if the candidate should be redacted, FALSE if it is a clear
   *   non-name false positive.
   */
  public static function shouldRedact(string $candidate, ?string $source_text = NULL): bool {
    // Only skip exact generated redaction markers so spoofed inputs like
    // "[REDACTED Anna]" are still redacted normally.
    $marker_match = @preg_match('/^\[REDACTED (?:IBAN|email|phone|name)\]$/', $candidate);
    if ($marker_match === 1) {
      return FALSE;
    }

    // Without source text we cannot run the title/context safeguard; fail safe.
    if ($source_text === NULL) {
      return TRUE;
    }

    // Keep all multi-token candidates (first + last name, titled names, etc.).
    $is_multi_token = @preg_match('/\s/u', $candidate);
    if ($is_multi_token === FALSE || $is_multi_token === 1) {
      return TRUE;
    }

    // Keep any single-token candidate preceded by a personal title or contact
    // cue in the source text (including quotes, no-space "Hr.Name"/"Dr.Name",
    // declined "Nachbarn Name", or an intervening first name/initial).
    try {
      if (self::isInPersonalNameContext($candidate, $source_text)) {
        return TRUE;
      }

      $normalized = self::normalizeToken($candidate);
    }
    catch (\RuntimeException) {
      return TRUE;
    }
    if ($normalized === '') {
      return TRUE;
    }

    if (isset(self::COMMON_NON_NAMES[$normalized])) {
      return FALSE;
    }

    return !self::hasCompoundNonNameSuffix($normalized);
  }

  /**
   * Checks whether the candidate appears in a personal-name or contact cue.
   *
   * Uses possessive whitespace quantifiers and strictly bounded repetitions so
   * matching stays linear even on adversarial runs of spaces or titles, and
   * fails closed (returns TRUE) on any PCRE error.
   */
  private static function isInPersonalNameContext(string $candidate, string $source_text): bool {
    $clean_candidate = self::stripOuterPunctuation($candidate);
    if ($clean_candidate === '') {
      return TRUE;
    }

    $escaped = preg_quote($clean_candidate, '/');
    $open_quote = '["\'„“«»(]?';

    // Titles with optional bounded academic title (max 2) and optional single
    // intervening given name or initial (e.g. "Herr Peter Muell", "Hr Muell",
    // "Hr. Peter Muell", "Dr.Muell", "Herr „Muell“", "Nachbarn Muell").
    $title_words = '(?:Herrn?|Frau|Hr\.?|Fr\.?|Fam\.?|Familie|Eheleute|Nachbarn?|Nachbarin|Hausmeister|Mr\.?|Mrs\.?|Ms\.?|Miss|Monsieur|Madame|Mademoiselle|M\.|Mme|Mlle|Dhr\.?|Mevr\.?|Dr\.?|Prof\.?)';
    $dot_titles = '(?:Hr\.|Fr\.|Fam\.|M\.|Dr\.|Prof\.)';
    $academic = '(?:Dr\.?|Prof\.?)';
    // Keep the uppercase check case-sensitive. PCRE2 10.45+ treats \p{Lu}
    // as any cased letter under /i.
    $given_name = '(?:\s++(?-i:\p{Lu})[\p{L}.-]{0,30})?';

    $patterns = [
      // Dotted titles allow optional space ("Dr.Muell", "Hr.Muell").
      '/(?<!\p{L})' . $dot_titles . '\s*+' . $open_quote . $escaped . '(?!\p{L})/iu',
      // Spaced titles (+ up to 2 academic titles + optional given name/quote).
      '/(?<!\p{L})' . $title_words . '(?:\s++' . $academic . '){0,2}' . $given_name . '\s++' . $open_quote . $escaped . '(?!\p{L})/iu',
      // Explicit contact / reporter attribution cues with optional given name.
      // Allows immediate opening quote ("Kontakt„Muell“") while requiring a
      // colon for "Von:" so "Ablagerung von Muell" does not match.
      '/(?<!\p{L})(?:(?:Kontakt|Name|Ansprechpartner(?:in)?|Absender|Gemeldet\s++von|Meldung\s++von)(?:\s*+[:,-]\s*+|\s++|(?=["\'„“«»(]))|Von\s*+:\s*+)(?:(?-i:\p{Lu})[\p{L}.-]{0,30}\s++)?' . $open_quote . $escaped . '(?!\p{L})/iu',
    ];

    foreach ($patterns as $pattern) {
      $matched = @preg_match($pattern, $source_text);
      if ($matched === FALSE || $matched === 1) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Normalizes a single token for dictionary and suffix matching.
   */
  private static function normalizeToken(string $token): string {
    $trimmed = self::stripOuterPunctuation($token);
    if ($trimmed === '') {
      return '';
    }
    $lower = mb_strtolower($trimmed, 'UTF-8');
    return strtr($lower, [
      'ä' => 'ae',
      'ö' => 'oe',
      'ü' => 'ue',
      'ß' => 'ss',
      'é' => 'e',
      'è' => 'e',
      'ê' => 'e',
      'ë' => 'e',
      'à' => 'a',
      'â' => 'a',
      'ç' => 'c',
      'î' => 'i',
      'ï' => 'i',
      'ô' => 'o',
      'ù' => 'u',
      'û' => 'u',
    ]);
  }

  /**
   * Checks whether an all-letter token ends with an unambiguous suffix.
   */
  private static function hasCompoundNonNameSuffix(string $normalized): bool {
    // Reject any punctuation or hyphen variant (ASCII '-', U+2011, etc.).
    if (@preg_match('/^\p{L}+$/u', $normalized) !== 1) {
      return FALSE;
    }
    foreach (self::COMPOUND_NON_NAME_SUFFIXES as $suffix) {
      if (!str_ends_with($normalized, $suffix)) {
        continue;
      }
      $prefix = substr($normalized, 0, -strlen($suffix));
      if (mb_strlen($prefix, 'UTF-8') >= 3) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
