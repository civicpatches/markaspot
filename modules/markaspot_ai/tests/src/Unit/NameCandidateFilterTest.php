<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_ai\Unit;

use Drupal\markaspot_ai\Privacy\NameCandidateFilter;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__ . '/../../../markaspot_ai.module';

/**
 * Tests filtering of detector name candidates against common false positives.
 */
#[Group('markaspot_ai')]
final class NameCandidateFilterTest extends UnitTestCase {

  /**
   * Unambiguous civic-report nouns and ASCII umlaut spellings are dropped.
   */
  #[DataProvider('falsePositiveCandidates')]
  public function testFalsePositiveCandidatesAreDropped(string $candidate, string $source_text): void {
    $this->assertFalse(
      NameCandidateFilter::shouldRedact($candidate, $source_text),
      "Candidate '$candidate' in '$source_text' must not be redacted as a person name.",
    );
  }

  /**
   * Data provider for non-name false positives.
   */
  public static function falsePositiveCandidates(): array {
    return [
      'ascii muell mid-sentence' => [
        'Muell',
        'Im Goethepark neben der Schillerschule liegt Muell.',
      ],
      'ascii muell sentence start' => [
        'Muell',
        'Muell im Goethepark neben der Schillerschule.',
      ],
      'ascii muell after lowercase von' => [
        'Muell',
        'Ablagerung von Muell am Wegesrand.',
      ],
      'umlaut muell' => [
        'Müll',
        'Wilder Müll liegt am Wegesrand.',
      ],
      'uppercase muell' => [
        'MUELL',
        'HIER LIEGT MUELL!',
      ],
      'compound sperrmuell ascii' => [
        'Sperrmuell',
        'Sperrmuell wurde abgestellt.',
      ],
      'compound sperrmuell after lowercase von' => [
        'Sperrmuell',
        'Berge von Sperrmuell liegen auf dem Gehweg.',
      ],
      'compound sperrmuell umlaut' => [
        'Sperrmüll',
        'Alter Sperrmüll auf dem Gehweg.',
      ],
      'compound gartenmuell suffix' => [
        'Gartenmuell',
        'Gartenmuell im Graben.',
      ],
      'muelleimer' => [
        'Muelleimer',
        'Der Muelleimer ist ueberfuellt.',
      ],
      'place suffix schule' => [
        'Schillerschule',
        'Neben der Schillerschule ist die Lampe aus.',
      ],
      'street suffix strasse' => [
        'Bismarckstrasse',
        'Schlagloch in der Bismarckstrasse.',
      ],
      'street suffix strasse eszett' => [
        'Bismarckstraße',
        'Schlagloch in der Bismarckstraße.',
      ],
      'contact field label telefon' => [
        'Telefon',
        'Telefon: 030 23125000.',
      ],
      'exact generated email marker' => [
        '[REDACTED email]',
        'Kontakt: [REDACTED email]',
      ],
      'exact generated phone marker' => [
        '[REDACTED phone]',
        'Tel. [REDACTED phone]',
      ],
      'english trash' => [
        'Trash',
        'Trash dumped near the sidewalk.',
      ],
      'dutch afval' => [
        'Afval',
        'Afval op de stoep.',
      ],
      'french dechets with accent' => [
        'Déchets',
        'Déchets sur le trottoir.',
      ],
    ];
  }

  /**
   * Real names, titled collisions, and surname-colliding words stay kept.
   */
  #[DataProvider('realPersonalNameCandidates')]
  public function testRealPersonalNamesAreKept(string $candidate, string $source_text): void {
    $this->assertTrue(
      NameCandidateFilter::shouldRedact($candidate, $source_text),
      "Real name '$candidate' in '$source_text' must be kept for redaction.",
    );
  }

  /**
   * Data provider for real personal names that must remain redacted.
   */
  public static function realPersonalNameCandidates(): array {
    return [
      'full name erika mustermann' => [
        'Erika Mustermann',
        'Erika Mustermann, Tel. 030 23125000.',
      ],
      'full name jonas becker' => [
        'Jonas Becker',
        'Laterne am Konrad-Adenauer-Platz, gemeldet von Jonas Becker.',
      ],
      'full name anna schulz' => [
        'Anna Schulz',
        'Gemeldet von Anna Schulz.',
      ],
      'lowercase multi-token name' => [
        'erika mustermann',
        'ich bin erika mustermann und melde ein schlagloch',
      ],
      'multibyte utf-8 name ending in U-umlaut' => [
        'AYŞE GÜLÜ',
        'Gemeldet von AYŞE GÜLÜ.',
      ],
      'multibyte utf-8 name ending in e-diaeresis' => [
        'Zoë',
        'Zoë meldet einen Schaden.',
      ],
      'cyrillic name ending in 0x80 byte' => [
        'Владимир',
        'Владимир meldet einen Schaden.',
      ],
      'cyrillic name ending in 0xBB byte' => [
        'Павел',
        'Павел meldet einen Schaden.',
      ],
      'spoofed redacted marker with name is not skipped' => [
        '[REDACTED Anna]',
        'Nachbar [REDACTED Anna] ist schuld.',
      ],
      'digit-like candidate such as birth date stays redacted' => [
        '12.05.1984',
        'Geboren 12.05.1984.',
      ],
      'titled surname herr yilmaz' => [
        'Yilmaz',
        'Herr Yilmaz parkt in der Bismarckstrasse.',
      ],
      'titled colliding surname herr muell' => [
        'Muell',
        'Herr Muell hat den Schaden gemeldet.',
      ],
      'quoted colliding surname herr muell' => [
        'Muell',
        'Herr „Muell“ hat den Schaden gemeldet.',
      ],
      'no-space dotted title hr.muell' => [
        'Muell',
        'Hr.Muell meldet das Problem.',
      ],
      'spaced undotted short title hr muell' => [
        'Muell',
        'Hr Muell meldet das Problem.',
      ],
      'dotted short title with given name hr. peter muell' => [
        'Muell',
        'Hr. Peter Muell meldet das Problem.',
      ],
      'no-space academic title dr.muell' => [
        'Muell',
        'Dr.Muell meldet das Problem.',
      ],
      'declined title nachbarn muell' => [
        'Muell',
        'Gemeldet von meinem Nachbarn Muell.',
      ],
      'intervening given name herr peter muell' => [
        'Muell',
        'Herr Peter Muell hat angerufen.',
      ],
      'titled academic colliding surname' => [
        'Muell',
        'Frau Dr. Muell meldet das Problem.',
      ],
      'contact attribution cue' => [
        'Muell',
        'Kontakt: Muell.',
      ],
      'quoted contact cue without space' => [
        'Muell',
        'Kontakt„Muell“ meldet das Problem.',
      ],
      'explicit colon attribution von: muell' => [
        'Muell',
        'Von: Muell.',
      ],
      'attribution with given name gemeldet von peter muell' => [
        'Muell',
        'Gemeldet von Peter Muell.',
      ],
      'real surname tel' => [
        'Tel',
        'Tel hat den Schaden gemeldet.',
      ],
      'non-breaking hyphen compound surname meier-strasse' => [
        "Meier\u{2011}Straße",
        "Kontakt: Meier\u{2011}Straße.",
      ],
      'surname mueller ascii' => [
        'Mueller',
        'Bitte bei Mueller melden.',
      ],
      'surname mueller umlaut' => [
        'Müller',
        'Bitte bei Müller melden.',
      ],
      'surname schmitz in landmark' => [
        'Schmitz',
        'Schlagloch vor der Bäckerei Schmitz.',
      ],
      'real surname freitag' => [
        'Freitag',
        'Kontakt: Freitag.',
      ],
      'real surname sonntag' => [
        'Sonntag',
        'Gemeldet von Sonntag.',
      ],
      'real surname montag' => [
        'Montag',
        'Montag meldet einen Schaden.',
      ],
      'real surname lampe' => [
        'Lampe',
        'Kontakt: Lampe.',
      ],
      'real surname rauch' => [
        'Rauch',
        'Kontakt: Rauch.',
      ],
      'real surname wiese' => [
        'Wiese',
        'Meldung von Wiese.',
      ],
      'real surname strauch' => [
        'Strauch',
        'Kontakt: Strauch.',
      ],
      'real surname laub' => [
        'Laub',
        'Kontakt: Laub.',
      ],
      'real surname taube' => [
        'Taube',
        'Eheleute Taube melden einen Schaden.',
      ],
      'real surname roller' => [
        'Roller',
        'Kontakt: Roller.',
      ],
      'real surname schild' => [
        'Schild',
        'Kontakt: Schild.',
      ],
      'real surname schacht' => [
        'Schacht',
        'Kontakt: Schacht.',
      ],
      'real surname hund' => [
        'Hund',
        'Kontakt: Hund.',
      ],
      'real surname schnee' => [
        'Schnee',
        'Kontakt: Schnee.',
      ],
      'real surname dunkel' => [
        'Dunkel',
        'Kontakt: Dunkel.',
      ],
      'real surname schmutz' => [
        'Schmutz',
        'Kontakt: Schmutz.',
      ],
      'real surname risse' => [
        'Risse',
        'Kontakt: Risse.',
      ],
      'real surname maerz' => [
        'März',
        'Kontakt: März.',
      ],
      'polish surname kot' => [
        'Kot',
        'Kontakt: Kot.',
      ],
      'indian surname das' => [
        'Das',
        'Reported by Das.',
      ],
      'surname ending in platz' => [
        'Kleinplatz',
        'Kontakt: Kleinplatz.',
      ],
      'french surname ending in allee' => [
        'Lavallée',
        'Signalement par Lavallée.',
      ],
      'surname ending in gasse' => [
        'Bergasse',
        'Kontakt: Bergasse.',
      ],
      'hyphenated double surname kim-park' => [
        'Kim-Park',
        'Reported by Kim-Park.',
      ],
      'hyphenated double surname meier-platz' => [
        'Meier-Platz',
        'Kontakt: Meier-Platz.',
      ],
      'hyphenated double surname schmidt-tonne' => [
        'Schmidt-Tonne',
        'Kontakt: Schmidt-Tonne.',
      ],
      'surname neuhaus' => [
        'Neuhaus',
        'Kontakt: Neuhaus.',
      ],
      'surname gehring' => [
        'Gehring',
        'Kontakt: Gehring.',
      ],
      'surname steinweg' => [
        'Steinweg',
        'Kontakt: Steinweg.',
      ],
      'surname reimer' => [
        'Reimer',
        'Kontakt: Reimer.',
      ],
      'surname rothschild' => [
        'Rothschild',
        'Kontakt: Rothschild.',
      ],
      'surname park' => [
        'Park',
        'Reported by Park.',
      ],
      'surname bauer' => [
        'Bauer',
        'Meldung von Bauer.',
      ],
      'surname mai' => [
        'Mai',
        'Kontakt: Mai.',
      ],
    ];
  }

  /**
   * Unicode wrapper stripping preserves multibyte UTF-8 without PCRE.
   */
  public function testStripOuterPunctuationPreservesMultibyteUtf8(): void {
    foreach (['AYŞE GÜLÜ', 'Zoë', 'Владимир', 'Павел', 'דניאל', '健一'] as $name) {
      $clean = NameCandidateFilter::stripOuterPunctuation('„' . $name . '“');
      $this->assertTrue(mb_check_encoding($clean, 'UTF-8'));
      $this->assertSame($name, $clean);
    }
    $this->assertSame('Erika', NameCandidateFilter::stripOuterPunctuation('(Erika)'));

    // Non-backtracking stripping works even at pcre.backtrack_limit = 1 and
    // covers Unicode format characters such as U+2060 WORD JOINER.
    $previous = ini_set('pcre.backtrack_limit', '1');
    try {
      $this->assertSame('Anna', NameCandidateFilter::stripOuterPunctuation('„Anna“'));
      $this->assertSame('Anna', NameCandidateFilter::stripOuterPunctuation("„\u{2060}Anna\u{2060}“"));
    }
    finally {
      if ($previous !== FALSE) {
        ini_set('pcre.backtrack_limit', $previous);
      }
    }
  }

  /**
   * Missing source text disables dictionary drops to stay fail-closed.
   */
  public function testMissingSourceTextFailsClosedAndKeepsCandidate(): void {
    $this->assertTrue(NameCandidateFilter::shouldRedact('Muell', NULL));
    $this->assertSame(['Muell'], _markaspot_ai_validate_names(['Muell']));
    // Exact generated markers are never overwritten even without source text.
    $this->assertFalse(NameCandidateFilter::shouldRedact('[REDACTED email]', NULL));
  }

  /**
   * The given-name cue requires an uppercase initial on every PCRE2 version.
   */
  public function testGivenNameCueStaysCaseSensitive(): void {
    $this->assertFalse(NameCandidateFilter::shouldRedact('Muell', 'Dr liegt Muell im Park.'));
    $this->assertFalse(NameCandidateFilter::shouldRedact('Muell', 'Kontakt liegt Muell im Park.'));
    $this->assertFalse(NameCandidateFilter::shouldRedact('Muell', 'Gemeldet von viel Muell'));
    $this->assertTrue(NameCandidateFilter::shouldRedact('Muell', 'Herr Peter Muell'));
    $this->assertTrue(NameCandidateFilter::shouldRedact('Muell', 'Kontakt: Erika Muell'));
  }

  /**
   * Context safeguards stay strictly linear on repeated titles and spaces.
   */
  public function testContextSafeguardsRemainLinearOnAdversarialInputs(): void {
    $repeated_titles = str_repeat('Dr ', 1500) . 'liegt Muell im Park.';
    $start = microtime(TRUE);
    $this->assertFalse(NameCandidateFilter::shouldRedact('Muell', $repeated_titles));
    $this->assertLessThan(50.0, (microtime(TRUE) - $start) * 1000);

    $repeated_spaces = 'Kontakt' . str_repeat(' ', 2000) . 'liegt Muell im Park.';
    $start = microtime(TRUE);
    $this->assertFalse(NameCandidateFilter::shouldRedact('Muell', $repeated_spaces));
    $this->assertLessThan(50.0, (microtime(TRUE) - $start) * 1000);
  }

  /**
   * Validation filters non-names, deduplicates, and preserves malformed NULLs.
   */
  public function testValidateNamesAndParseResponsePreserveContracts(): void {
    $text = 'Im Goethepark neben der Schillerschule liegt Muell. Kontakt: Erika Mustermann.';
    $validated = _markaspot_ai_validate_names(
      ['Muell', 'Muell', 'Schillerschule', 'Erika Mustermann', 'Erika Mustermann'],
      $text,
    );
    $this->assertSame(['Erika Mustermann'], $validated);

    // LLM JSON response containing only a false positive becomes clean [].
    $llm_false_positive = [
      'choices' => [
        ['message' => ['content' => '{"names_found": ["Muell", "Muell"]}']],
      ],
    ];
    $this->assertSame([], _markaspot_ai_parse_names_response($llm_false_positive, $text));

    // Structural invalidity (Unicode whitespace / NUL-only) returns NULL.
    $this->assertNull(_markaspot_ai_validate_names([42], $text));
    $this->assertNull(_markaspot_ai_validate_names([''], $text));
    $this->assertNull(_markaspot_ai_validate_names(["\0\0"], $text));
    $this->assertNull(_markaspot_ai_validate_names(["\u{00A0}\u{00A0}"], $text));
    $this->assertNull(_markaspot_ai_validate_names([str_repeat('a', 101)], $text));
    $this->assertNull(_markaspot_ai_validate_names(array_fill(0, 51, 'Anna'), $text));
  }

}
