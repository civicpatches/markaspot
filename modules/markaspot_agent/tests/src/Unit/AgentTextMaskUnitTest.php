<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Unit;

use Drupal\markaspot_agent\AgentTextMask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the agent text boundary against contact patterns and ordinary text.
 */
#[Group('markaspot_agent')]
final class AgentTextMaskUnitTest extends TestCase {

  /**
   * Texts that must be masked: [input, expected output].
   */
  public static function maskedCases(): array {
    $e = AgentTextMask::EMAIL;
    $p = AgentTextMask::PHONE;
    $i = AgentTextMask::IBAN;
    return [
      'plain email' => ['Mail: max.mustermann@example.org.', "Mail: $e."],
      'email then sentence dot' => ['an info@stadt.example.de. Danke', "an $e. Danke"],
      'spelled (at) (dot)' => ['lena.beispiel (at) example (dot) org bitte', "$e bitte"],
      'spelled [at] [punkt]' => ['lena [at] example [punkt] org', $e],
      'spelled bare words' => ['schreibt an lena at example dot org', "schreibt an $e"],
      'spelled upper case' => ['LENA (AT) EXAMPLE (DOT) ORG', $e],
      'spelled (at) with real dot' => ['lena(at)mail.example.org', $e],
      'spaced at and dot' => ['lena @ example . org', $e],
      'umlaut in local part' => ['jürgen.müller@example.org', $e],
      'curly at' => ['k.b{ät}example{punkt}org', $e],
      'phone +49 spaced' => ['Tel +49 361 5550123', "Tel $p"],
      'phone +49 (0) slash dash' => ['+49 (0) 361 / 555-0123', $p],
      'phone 0049' => ['0049 361 5550123', $p],
      'phone national' => ['ruft 0361 5550123 an', "ruft $p an"],
      'phone national parens' => ['(0361) 555 01 23', $p],
      'phone mobile slash' => ['0170/5550123', $p],
      'phone mobile dashes' => ['0170-555 01 23!', "$p!"],
      'national directly after colon' => ['Rückfragen:0361 5550123', "Rückfragen:$p"],
      'national directly after comma' => ['Rückfragen,0361 5550123', "Rückfragen,$p"],
      'national directly after slash' => ['Rückfragen/0361 5550123', "Rückfragen/$p"],
      'national directly after hyphen' => ['Rückfragen-0361 5550123', "Rückfragen-$p"],
      'international directly after slash' => ['Rückfragen/0049 361 5550123', "Rückfragen/$p"],
      'dotted phone' => ['0361.555.01.23', $p],
      'local directly after colon' => ['Telefon:555.01.23', "Telefon:$p"],
      'local directly after comma' => ['Telefon,555.01.23', "Telefon,$p"],
      'local directly after slash' => ['Telefon/555.01.23', "Telefon/$p"],
      'local directly after hyphen' => ['Telefon-555.01.23', "Telefon-$p"],
      'local with spaces around hyphen' => ['Telefon - 555.01.23', "Telefon - $p"],
      'phone international other' => ['+31 20 555 0123', $p],
      'local after keyword' => ['Telefon: 555 0123', "Telefon: $p"],
      'local after erreichbar unter' => ['erreichbar unter 5550123', "erreichbar unter $p"],
      'local after Handynummer' => ['Handynummer 1234567', "Handynummer $p"],
      'iban spaced' => ['IBAN DE89 3704 0044 0532 0130 00 bitte', "IBAN $i bitte"],
      'iban lower case' => ['de89 3704 0044 0532 0130 00', $i],
      'iban hyphenated' => ['de89-3704-0044-0532-0130-00 Anna', "$i Anna"],
      'iban compact' => ['DE89370400440532013000', $i],
      'iban with letters' => ['GB82 WEST 1234 5698 7654 32', $i],
      'belgian iban before name' => ['BE68 5390 0754 7034 Anna', "$i Anna"],
      'dutch iban before name' => ['NL91 ABNA 0417 1643 00 Anna', "$i Anna"],
      'iban before upper word' => ['DE89 3704 0044 0532 0130 00 DANKE', "$i DANKE"],
      'all at the end' => [
        'Bitte melden: a.b (at) example (dot) org, Tel 0170 5550123, Konto DE89 3704 0044 0532 0130 00.',
        "Bitte melden: $e, Tel $p, Konto $i.",
      ],
    ];
  }

  /**
   * Masks the specified contact pattern.
   */
  #[DataProvider('maskedCases')]
  public function testMasked(string $input, string $expected): void {
    $this->assertSame($expected, (new AgentTextMask())->outgoing($input));
  }

  /**
   * Texts that must pass through unchanged.
   */
  public static function unchangedCases(): array {
    return [
      'german date and time' => ['am 26.11.2026 um 17:08 Uhr'],
      'date with leading zero' => ['seit 01.12.2026'],
      'iso timestamp' => ['2026-11-26T17:08:57+01:00'],
      'time with leading zero' => ['um 09:30 Uhr'],
      'postcode' => ['99084 Musterstadt'],
      'postcode with leading zero' => ['01067 Musterstadt'],
      'report number' => ['Meldung #1-2026 und 12-2026'],
      'school and street' => ['Anna Beispiel steht vor der Rosa-Luxemburg-Schule in der Schillerstraße 12.'],
      'house number' => ['Hausnummer 12'],
      'category ids' => ['{"category_id":"1234","name":"Müll"}'],
      'lamp number with zero' => ['Laterne Nr. 0815'],
      'money' => ['Kosten 1.500,00 Euro'],
      'measure' => ['ca. 2 m x 0,5 m'],
      'english at' => ['look at the lamp'],
      'word with at' => ['Rathaus at night'],
      'plain number' => ['seit 3 Wochen, 45 Minuten'],
      'year range' => ['2025-2026'],
      'uppercase code' => ['Linie DE12 fährt nicht'],
    ];
  }

  /**
   * Preserves text outside the contracted patterns.
   */
  #[DataProvider('unchangedCases')]
  public function testUnchanged(string $input): void {
    $this->assertSame($input, (new AgentTextMask())->outgoing($input));
  }

  /**
   * Visits each text value in a structured payload.
   */
  public function testDeepMasksLeavesNotKeys(): void {
    $out = (new AgentTextMask())->payload([
      'description' => 'x@example.org',
      'list' => [['name' => 'Tel 0361 5550123'], 7, NULL],
    ]);
    $this->assertSame(AgentTextMask::EMAIL, $out['description']);
    $this->assertSame('Tel ' . AgentTextMask::PHONE, $out['list'][0]['name']);
    $this->assertSame(7, $out['list'][1]);
    $this->assertNull($out['list'][2]);
  }

  /**
   * Store only a bounded plain-text sentence with the additional redactions.
   */
  public function testStoredSentence(): void {
    $mask = new AgentTextMask();
    $this->assertSame(
      'Die Schule meldet den Schaden per [REDACTED email] über [REDACTED URL] mit Nummer [REDACTED number].',
      $mask->sentence('<p>Die Schule meldet den Schaden per a (at) example (dot) org über https://example.org/hilfe mit Nummer 123456.</p>'),
    );
    $this->assertSame('Auf [REDACTED URL] steht [REDACTED number].', $mask->sentence('Auf meldung.example.org steht ١٢٣٤٥٦.'));
    $this->assertSame('Nummer 12345.', $mask->sentence('Nummer 12345.'));
    $this->assertSame('A B', $mask->sentence("A\nB"));
    $this->assertNull($mask->sentence('<b></b>'));
    $extended = str_repeat('ä', 188) . ' a@b.org';
    $this->assertSame(200, mb_strlen($mask->sentence($extended)));
  }

  /**
   * A regex processing error discards the entire input.
   */
  public function testRegexFailureDiscardsInput(): void {
    $mask = new AgentTextMask();
    $invalid = "a@example.org \xC3\x28";
    $this->assertSame(AgentTextMask::UNREADABLE, $mask->outgoing($invalid));
    $this->assertSame(PREG_BAD_UTF8_ERROR, preg_last_error());
    $this->assertNull($mask->sentence($invalid));
  }

}
