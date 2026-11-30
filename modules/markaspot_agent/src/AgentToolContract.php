<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Enum\ToolName;
use Drupal\markaspot_agent\Enum\ToolRefusal;

/**
 * Defines and validates the four report-bound category tools.
 */
final class AgentToolContract {

  /**
   * Returns the OpenAI function definitions for chatWithTools().
   *
   * @param \Drupal\markaspot_agent\AgentTextMask|null $mask
   *   The outgoing text mask when building a provider payload.
   *
   * @return list<array{type: string, function: array{name: string, description: string, parameters: array{type: string, properties: object, required: list<string>, additionalProperties: bool}}}>
   *   The tool definitions. Category IDs are validated against Drupal's list.
   */
  public static function definitions(?AgentTextMask $mask = NULL): array {
    $tools = [];
    foreach (self::functions() as $name => [$description, $properties]) {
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
   * @return array{tool: \Drupal\markaspot_agent\Enum\ToolName, refusal: ?\Drupal\markaspot_agent\Enum\ToolRefusal, category: ?int, outcome: ?\Drupal\markaspot_agent\Enum\CheckState, reason: ?string}
   *   The validated tool and arguments, or the fixed refusal.
   */
  public static function validate(string $name, mixed $raw): array {
    $tool = ToolName::tryFrom($name) ?? ToolName::Unknown;
    $defaults = ['tool' => $tool, 'category' => NULL, 'outcome' => NULL, 'reason' => NULL];
    if ($tool === ToolName::Unknown) {
      return $defaults + ['refusal' => ToolRefusal::UnknownTool];
    }
    try {
      $decoded = is_string($raw) ? json_decode($raw, FALSE, 8, JSON_THROW_ON_ERROR) : NULL;
    }
    catch (\JsonException) {
      $decoded = NULL;
    }
    $args = $decoded instanceof \stdClass ? get_object_vars($decoded) : NULL;
    $expected = self::functions()[$tool->value][1];
    if ($args === NULL || array_diff_key($args, $expected) !== [] || array_diff_key($expected, $args) !== []) {
      return $defaults + ['refusal' => ToolRefusal::UnexpectedInput];
    }
    $category = $args['category_id'] ?? NULL;
    $reason = $args['reason'] ?? NULL;
    $outcome = match ($args['outcome'] ?? NULL) {
      CheckState::Matches->label() => CheckState::Matches,
      CheckState::NoTarget->label() => CheckState::NoTarget,
      default => NULL,
    };
    $refusal = match (TRUE) {
      $tool === ToolName::ProposeCategory && !is_int($category) => ToolRefusal::UnexpectedInput,
      $tool === ToolName::RecordResult && $outcome === NULL => ToolRefusal::InvalidResult,
      array_key_exists('reason', $expected) && (!is_string($reason) || trim($reason) === '') => ToolRefusal::UnexpectedInput,
      is_string($reason) && mb_strlen($reason, 'UTF-8') > AgentTextMask::MAX_REASON_LENGTH => ToolRefusal::ReasoningTooLong,
      default => NULL,
    };
    return $refusal === NULL ? [
      'tool' => $tool,
      'refusal' => NULL,
      'category' => is_int($category) ? $category : NULL,
      'outcome' => $outcome,
      'reason' => is_string($reason) ? $reason : NULL,
    ] : $defaults + ['refusal' => $refusal];
  }

  /**
   * Specifies the arguments shared by the schemas and server-side validation.
   *
   * @return array<string, array{string, array<string, array<string, mixed>>}>
   *   The descriptions and required properties keyed by tool name.
   */
  private static function functions(): array {
    $reason = [
      'type' => 'string',
      'description' => 'Ein Satz Begründung auf Deutsch.',
      'minLength' => 1,
      'maxLength' => AgentTextMask::MAX_REASON_LENGTH,
    ];
    return [
      ToolName::ReadReport->value => ['Liest den Meldungstext, das Erstelldatum und die aktuelle Kategorie.', []],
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
