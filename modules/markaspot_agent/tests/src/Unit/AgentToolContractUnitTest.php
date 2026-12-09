<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Unit;

use Drupal\markaspot_agent\AgentToolContract;
use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Enum\ToolName;
use Drupal\markaspot_agent\Enum\ToolRefusal;
use Drupal\markaspot_agent\ProposalStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Checks the closed model tool schemas and their fixed validation codes.
 */
#[Group('markaspot_agent')]
final class AgentToolContractUnitTest extends TestCase {

  /**
   * Describes exactly four functions with closed argument objects.
   */
  public function testDefinitions(): void {
    $definitions = AgentToolContract::definitions();
    $expected = [
      'read_report' => [],
      'read_categories' => [],
      'propose_category' => ['category_id', 'reason'],
      'record_result' => ['outcome', 'reason'],
    ];
    $this->assertSame(array_keys($expected), array_column(array_column($definitions, 'function'), 'name'));
    foreach ($definitions as $tool) {
      $this->assertSame('function', $tool['type']);
      $function = $tool['function'];
      $parameters = $function['parameters'];
      $properties = get_object_vars($parameters['properties']);
      $this->assertSame('object', $parameters['type']);
      $this->assertFalse($parameters['additionalProperties']);
      $this->assertSame($expected[$function['name']], array_keys($properties));
      $this->assertSame(array_keys($properties), $parameters['required']);
      if (isset($properties['reason'])) {
        $this->assertSame(200, $properties['reason']['maxLength']);
      }
    }
    $this->assertSame('integer', $definitions[2]['function']['parameters']['properties']->category_id['type']);
    $this->assertSame(['passt', 'passt nicht, kein Ziel'], $definitions[3]['function']['parameters']['properties']->outcome['enum']);
    $this->assertStringContainsString('"properties":{}', json_encode($definitions, JSON_THROW_ON_ERROR));
  }

  /**
   * Rejects unrecognized or malformed inputs without echoing them.
   */
  #[DataProvider('invalidCalls')]
  public function testRefusal(string $name, mixed $raw, ToolName $tool, ToolRefusal $refusal): void {
    $this->assertSame([
      'tool' => $tool,
      'category' => NULL,
      'candidate' => NULL,
      'outcome' => NULL,
      'reason' => NULL,
      'refusal' => $refusal,
    ], AgentToolContract::validate($name, $raw));
  }

  /**
   * Samples the validator boundary, including empty-object and letter limits.
   *
   * @return array<string, array{string, mixed, ToolName, ToolRefusal}>
   *   Tool inputs and their fixed outcomes.
   */
  public static function invalidCalls(): array {
    return [
      'unknown' => ['invented', '{}', ToolName::Unknown, ToolRefusal::UnknownTool],
      'extra' => ['read_report', '{"report_id":1}', ToolName::ReadReport, ToolRefusal::UnexpectedInput],
      'array' => ['read_report', '[]', ToolName::ReadReport, ToolRefusal::UnexpectedInput],
      'malformed' => ['read_report', '{', ToolName::ReadReport, ToolRefusal::UnexpectedInput],
      'missing' => ['propose_category', '{"category_id":1}', ToolName::ProposeCategory, ToolRefusal::UnexpectedInput],
      'wrong type' => [
        'propose_category', '{"category_id":"1","reason":"Ein Satz."}', ToolName::ProposeCategory, ToolRefusal::UnexpectedInput,
      ],
      'empty reason' => [
        'record_result', '{"outcome":"passt","reason":"  "}', ToolName::RecordResult, ToolRefusal::UnexpectedInput,
      ],
      'invalid result' => [
        'record_result', '{"outcome":"anderes","reason":"Ein Satz."}', ToolName::RecordResult, ToolRefusal::InvalidResult,
      ],
      'overlong reason' => [
        'propose_category', '{"category_id":1,"reason":"' . str_repeat('ä', 201) . '"}',
        ToolName::ProposeCategory, ToolRefusal::ReasoningTooLong,
      ],
    ];
  }

  /**
   * Recognizes both results and accepts a reason of exactly 200 characters.
   */
  public function testAcceptedArguments(): void {
    $this->assertNull(AgentToolContract::validate('read_report', '{}')['refusal']);
    $this->assertNull(AgentToolContract::validate('read_categories', '{}')['refusal']);
    $this->assertSame(CheckState::Matches, AgentToolContract::validate('record_result', '{"outcome":"passt","reason":"Die Kategorie passt."}')['outcome']);
    $this->assertSame(CheckState::NoTarget, AgentToolContract::validate('record_result', '{"outcome":"passt nicht, kein Ziel","reason":"Es fehlt eine bessere Kategorie."}')['outcome']);
    $call = AgentToolContract::validate('propose_category', '{"category_id":12,"reason":"' . str_repeat('ä', 200) . '"}');
    $this->assertNull($call['refusal']);
    $this->assertSame(12, $call['category']);
    $this->assertSame(200, mb_strlen($call['reason']));
  }

  /**
   * Checks closed duplicate tool schemas, handle bounds and capability scope.
   */
  public function testDuplicateDefinitionsAndArguments(): void {
    $definitions = AgentToolContract::definitions(capability: ProposalStore::DUPLICATE_CAPABILITY);
    $expected = [
      'read_report' => [],
      'read_candidates' => [],
      'propose_duplicate' => ['candidate', 'reason'],
      'record_result' => ['outcome', 'reason'],
    ];
    $this->assertSame(array_keys($expected), array_column(array_column($definitions, 'function'), 'name'));
    $this->assertSame(
      ['candidate_1', 'candidate_2', 'candidate_3', 'candidate_4', 'candidate_5'],
      $definitions[2]['function']['parameters']['properties']->candidate['enum'],
    );
    $this->assertSame(
      [AgentToolContract::NO_DUPLICATE_OUTCOME],
      $definitions[3]['function']['parameters']['properties']->outcome['enum'],
    );

    $valid = AgentToolContract::validate(
      'propose_duplicate',
      '{"candidate":"candidate_2","reason":"Dieselbe kaputte Laterne."}',
      ProposalStore::DUPLICATE_CAPABILITY,
    );
    $this->assertNull($valid['refusal']);
    $this->assertSame('candidate_2', $valid['candidate']);

    $noDup = AgentToolContract::validate(
      'record_result',
      '{"outcome":"kein Duplikat","reason":"Andere Hausnummer."}',
      ProposalStore::DUPLICATE_CAPABILITY,
    );
    $this->assertNull($noDup['refusal']);
    $this->assertSame(CheckState::Matches, $noDup['outcome']);

    $badHandle = AgentToolContract::validate(
      'propose_duplicate',
      '{"candidate":"candidate_6","reason":"Dieselbe Laterne."}',
      ProposalStore::DUPLICATE_CAPABILITY,
    );
    $this->assertSame(ToolRefusal::UnexpectedInput, $badHandle['refusal']);

    $crossCap = AgentToolContract::validate(
      'propose_category',
      '{"category_id":12,"reason":"Falscher Aufruf."}',
      ProposalStore::DUPLICATE_CAPABILITY,
    );
    $this->assertSame(ToolRefusal::UnknownTool, $crossCap['refusal']);
  }

}
