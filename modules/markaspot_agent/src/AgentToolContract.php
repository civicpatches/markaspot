<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Enum\ToolName;
use Drupal\markaspot_agent\Enum\ToolRefusal;

/**
 * Defines and validates the report-bound tools for each capability.
 */
final class AgentToolContract {

  public const NO_DUPLICATE_OUTCOME = 'kein Duplikat';

  /**
   * Returns the OpenAI function definitions for chatWithTools().
   *
   * @param \Drupal\markaspot_agent\AgentTextMask|null $mask
   *   The outgoing text mask when building a provider payload.
   * @param string $capability
   *   The active capability code.
   *
   * @return list<array{type: string, function: array{name: string, description: string, parameters: array{type: string, properties: object, required: list<string>, additionalProperties: bool}}}>
   *   The tool definitions.
   */
  public static function definitions(?AgentTextMask $mask = NULL, string $capability = ProposalStore::CATEGORY_CAPABILITY): array {
    $tools = [];
    foreach (self::functions($capability) as $name => [$description, $properties]) {
      $tools[] = [
        'type' => 'function',
        'function' => [
          'name' => $name,
          'description' => $mask?->outgoing($description) ?? $description,
          'parameters' => [
            'type' => 'object',
            'properties' => (object) ($mask?->payload($properties) ?? $properties),
            'required' => array_keys($properties),
            'additionalProperties' => FALSE,
          ],
        ],
      ];
    }
    return $tools;
  }

  /**
   * Validates model arguments and returns only fixed codes on refusal.
   *
   * @return array{tool: \Drupal\markaspot_agent\Enum\ToolName, refusal: ?\Drupal\markaspot_agent\Enum\ToolRefusal, category: ?int, candidate: ?string, outcome: ?\Drupal\markaspot_agent\Enum\CheckState, reason: ?string}
   *   The validated tool and arguments, or the fixed refusal.
   */
  public static function validate(string $name, mixed $raw, string $capability = ProposalStore::CATEGORY_CAPABILITY): array {
    $tool = ToolName::tryFrom($name) ?? ToolName::Unknown;
    $defaults = ['tool' => $tool, 'category' => NULL, 'candidate' => NULL, 'outcome' => NULL, 'reason' => NULL];
    $functions = self::functions($capability);
    if ($tool === ToolName::Unknown || !isset($functions[$tool->value])) {
      return [
        'tool' => ToolName::Unknown,
        'category' => NULL,
        'candidate' => NULL,
        'outcome' => NULL,
        'reason' => NULL,
        'refusal' => ToolRefusal::UnknownTool,
      ];
    }
    try {
      $decoded = is_string($raw) ? json_decode($raw, FALSE, 8, JSON_THROW_ON_ERROR) : NULL;
    }
    catch (\JsonException) {
      $decoded = NULL;
    }
    $args = $decoded instanceof \stdClass ? get_object_vars($decoded) : NULL;
    $expected = $functions[$tool->value][1];
    if ($args === NULL || array_diff_key($args, $expected) !== [] || array_diff_key($expected, $args) !== []) {
      return $defaults + ['refusal' => ToolRefusal::UnexpectedInput];
    }
    $category = $args['category_id'] ?? NULL;
    $candidate = $args['candidate'] ?? NULL;
    $reason = $args['reason'] ?? NULL;
    if ($capability === ProposalStore::DUPLICATE_CAPABILITY) {
      $outcome = ($args['outcome'] ?? NULL) === self::NO_DUPLICATE_OUTCOME ? CheckState::Matches : NULL;
    }
    else {
      $outcome = match ($args['outcome'] ?? NULL) {
        CheckState::Matches->label() => CheckState::Matches,
        CheckState::NoTarget->label() => CheckState::NoTarget,
        default => NULL,
      };
    }
    $validHandles = self::candidateHandles();
    $refusal = match (TRUE) {
      $tool === ToolName::ProposeCategory && !is_int($category) => ToolRefusal::UnexpectedInput,
      $tool === ToolName::ProposeDuplicate && (!is_string($candidate) || !in_array($candidate, $validHandles, TRUE)) => ToolRefusal::UnexpectedInput,
      $tool === ToolName::RecordResult && $outcome === NULL => ToolRefusal::InvalidResult,
      array_key_exists('reason', $expected) && (!is_string($reason) || trim($reason) === '') => ToolRefusal::UnexpectedInput,
      is_string($reason) && mb_strlen($reason, 'UTF-8') > AgentTextMask::MAX_REASON_LENGTH => ToolRefusal::ReasoningTooLong,
      default => NULL,
    };
    return $refusal === NULL ? [
      'tool' => $tool,
      'refusal' => NULL,
      'category' => is_int($category) ? $category : NULL,
      'candidate' => is_string($candidate) ? $candidate : NULL,
      'outcome' => $outcome,
      'reason' => is_string($reason) ? $reason : NULL,
    ] : $defaults + ['refusal' => $refusal];
  }

  /**
   * Returns the allowed run-local candidate handles.
   *
   * @return list<string>
   *   candidate_1 through candidate_5.
   */
  private static function candidateHandles(): array {
    $handles = [];
    for ($i = 1; $i <= AgentDuplicateCandidates::MAX_CANDIDATES; $i++) {
      $handles[] = 'candidate_' . $i;
    }
    return $handles;
  }

  /**
   * Specifies the arguments shared by the schemas and server-side validation.
   *
   * @return array<string, array{string, array<string, array<string, mixed>>}>
   *   The descriptions and required properties keyed by tool name.
   */
  private static function functions(string $capability): array {
    $reason = [
      'type' => 'string',
      'description' => 'Ein Satz Begründung auf Deutsch.',
      'minLength' => 1,
      'maxLength' => AgentTextMask::MAX_REASON_LENGTH,
    ];
    if ($capability === ProposalStore::DUPLICATE_CAPABILITY) {
      return [
        ToolName::ReadReport->value => [
          'Liest den Meldungstext, das Erstelldatum, die aktuelle Kategorie, den öffentlichen Ortshinweis und ggf. öffentliche Bildbeschreibungen.',
          [],
        ],
        ToolName::ReadCandidates->value => [
          'Liest bis zu 5 offene Nachbar-Meldungen derselben Stadt mit lokalem Kennzeichen, Text, Kategorie, Erstelldatum, Ortshinweis und Entfernung in Metern.',
          [],
        ],
        ToolName::ProposeDuplicate->value => ['Schlägt einen Kandidaten als fachliches Duplikat dieser Meldung vor.', [
          'candidate' => [
            'type' => 'string',
            'enum' => self::candidateHandles(),
          ],
          'reason' => $reason,
        ]],
        ToolName::RecordResult->value => ['Hält fest, dass kein Kandidat ein fachliches Duplikat ist.', [
          'outcome' => [
            'type' => 'string',
            'enum' => [self::NO_DUPLICATE_OUTCOME],
          ],
          'reason' => $reason,
        ]],
      ];
    }
    return [
      ToolName::ReadReport->value => [
        'Liest den Meldungstext, das Erstelldatum, die aktuelle Kategorie und ggf. öffentliche Bildbeschreibungen.',
        [],
      ],
      ToolName::ReadCategories->value => [
        'Liest den Kategorienbaum der Stadt mit der aktuellen und den vorschlagbaren Kategorien.',
        [],
      ],
      ToolName::ProposeCategory->value => ['Schlägt eine vorschlagbare Kategorie vor.', [
        'category_id' => ['type' => 'integer'],
        'reason' => $reason,
      ]],
      ToolName::RecordResult->value => ['Hält ein Ergebnis ohne Vorschlag fest.', [
        'outcome' => [
          'type' => 'string',
          'enum' => [CheckState::Matches->label(), CheckState::NoTarget->label()],
        ],
        'reason' => $reason,
      ]],
    ];
  }

}
