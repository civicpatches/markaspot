<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\markaspot_agent\Enum\AttemptError;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\SystemPath;
use Drupal\markaspot_agent\Loop\AgentLoopRegistry;
use Drupal\Tests\markaspot_agent\Stub\ScriptedAgentTransport as Transport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Proves prompt version binding and the guarded terminal tool writes.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentSessionResultKernelTest extends AgentSessionTestBase {

  /**
   * Races a current attempt against changes after the model has answered.
   */
  #[DataProvider('terminalRaces')]
  public function testTerminalToolCannotWriteAfterBasisChanges(string $change, bool $proposal): void {
    $closed = $this->productStatus('closed');
    $report = $this->newReport(['changed' => 1000, 'field_status' => $this->productStatus('open')]);
    $report->save();
    $id = (int) $report->id();
    $check = (int) $this->checks($report)[0]['id'];
    $this->script(Transport::choice($this->terminalCall($proposal)));
    $this->loop()->beforeTool = function () use ($change, $closed, $check, $id): void {
      // Change the fixture directly to simulate a writer outside the guarded
      // process. The terminal tool must look beyond the check's stored facts.
      match ($change) {
        'close' => $this->database->update('node__field_status')->fields(['field_status_target_id' => $closed])
          ->condition('entity_id', $id)->execute(),
        'unpublish' => $this->database->update('node_field_data')->fields(['status' => 0])
          ->condition('nid', $id)->execute(),
        'delete' => $this->deleteFixtureReport($id),
        'text' => $this->database->update('node__body')->fields(['body_value' => 'Fresh replacement text.'])
          ->condition('entity_id', $id)->execute(),
        'stop' => $this->assertTrue($this->settings->stop((int) $this->city->id(), $this->operator)),
        'supersede' => $this->assertTrue($this->records->supersedeCheck($check, Cause::TextChanged, SystemPath::ReportSave, [])),
      };
    };

    $expected = $change === 'stop' ? AttemptError::Stopped : AttemptError::CheckUnavailable;
    $this->assertSame($expected, $this->runSession($check)?->error);
    $this->assertCount(1, $this->outgoing);
    $this->assertNull($this->checks($report)[0]['result']);
    $this->assertNull($this->checks($report)[0]['result_sentence']);
    $this->assertSame([], $this->agentRows('proposal'));
    $this->assertSame([], $this->requestEvents('matches'));
    $this->assertSame([], $this->requestEvents('proposed'));
    $this->assertSame([], $this->requestEvents('failed'));
    $toolRows = $this->agentRows('tool_call');
    if (in_array($change, ['stop', 'supersede'], TRUE)) {
      $this->assertSame([], $toolRows);
    }
    else {
      $this->assertSame(['check_unavailable'], array_column($toolRows, 'refusal_code'));
    }
    if ($change === 'supersede') {
      $this->assertNotNull($this->checks($report)[0]['superseded_at']);
      $this->assertCount(1, $this->requestEvents('superseded'));
    }
  }

  /**
   * Supplies report and city races for each of the terminal tools.
   */
  public static function terminalRaces(): iterable {
    foreach (['close', 'unpublish', 'delete', 'text', 'stop', 'supersede'] as $change) {
      yield "$change before result" => [$change, FALSE];
      yield "$change before proposal" => [$change, TRUE];
    }
  }

  /**
   * Persists the registered prompt at check creation and opens one proposal.
   */
  public function testRegisteredPromptAndSuccessfulProposal(): void {
    $check = $this->waitingCheck();
    $this->assertSame('fixture.1', $this->checks()[0]['prompt_version']);
    $this->script(Transport::choice($this->terminalCall(TRUE), Transport::call('read_report')));
    $outcome = $this->runSession($check);
    $this->assertNotNull($outcome);
    $this->assertNull($outcome->error);
    $this->assertSame('proposal_open', $this->checks()[0]['result']);
    $this->assertSame('fixture.1', $this->checks()[0]['prompt_version']);
    $this->assertCount(1, $this->agentRows('proposal'));
    $this->assertCount(1, $this->requestEvents('proposed'));
    $this->assertSame(['propose_category'], array_column($this->agentRows('tool_call'), 'tool'));
    $this->assertNull($this->runSession($check));
    $this->assertSame(1, $this->claims);
    $this->assertCount(1, $this->outgoing);
  }

  /**
   * An older check binds before its claim and can only retry that version.
   */
  #[DataProvider('promptRetries')]
  public function testBindsUnversionedCheckAndEnforcesItsRetryVersion(bool $changeVersion): void {
    $check = $this->waitingCheck();
    // Model a check persisted before installing the loop module.
    $this->database->update('markaspot_agent_check')->fields(['prompt_version' => AgentLoopRegistry::UNBOUND_PROMPT])
      ->condition('id', $check)->execute();
    $this->status = 429;
    $outcome = $this->runSession($check, function (): void {
      $this->assertSame('fixture.1', $this->checks()[0]['prompt_version']);
      $this->assertSame([], $this->agentRows('attempt'));
    });
    $this->assertSame(AttemptError::RateLimited, $outcome?->error);
    $this->assertSame(1, $outcome?->requests);
    $this->assertNull($outcome->usage);
    $this->assertNull($this->checks()[0]['result']);

    $this->status = 200;
    $this->script(Transport::choice($this->terminalCall(FALSE)));
    if ($changeVersion) {
      $this->loop()->version = 'fixture.2';
      $this->assertNull($this->runSession($check));
      $this->assertSame(1, $this->claims);
      $this->assertCount(1, $this->outgoing);
      $this->assertCount(1, $this->agentRows('attempt'));
      $this->assertNull($this->checks()[0]['result']);
      $this->assertNull($this->checks()[0]['pending_slot']);
      $this->assertSame('prompt_version_changed', $this->checks()[0]['superseded_cause']);
      $event = $this->requestEvents('superseded');
      $this->assertCount(1, $event);
      $this->assertSame('prompt_version_changed', $event[0]['cause']);
    }
    else {
      $retry = $this->runSession($check);
      $this->assertNotNull($retry);
      $this->assertNull($retry->error);
      $this->assertSame(2, $this->claims);
      $this->assertCount(2, $this->outgoing);
      $this->assertSame('matches', $this->checks()[0]['result']);
    }
    $this->assertSame('fixture.1', $this->checks()[0]['prompt_version']);
  }

  /**
   * Supplies matching and changed prompt versions for the next execution.
   */
  public static function promptRetries(): iterable {
    yield 'same version' => [FALSE];
    yield 'changed version' => [TRUE];
  }

  /**
   * An assistant answer without a tool result fails once and remains failed.
   */
  public function testNoResultStaysFailed(): void {
    $check = $this->waitingCheck();
    $this->assertSame(AttemptError::NoResult, $this->runSession($check)?->error);
    $before = $this->checks()[0];
    $this->assertSame('failed', $before['result']);
    $this->assertSame('no_result', $before['reason']);
    $this->assertNull($this->runSession($check));
    $this->assertSame(1, $this->claims);
    $this->assertSame($before, $this->checks()[0]);
    $this->assertCount(1, $this->requestEvents('failed'));
    $this->assertCount(1, $this->outgoing);
  }

  /**
   * Supplies a valid result or proposal for the fictional category fixture.
   */
  private function terminalCall(bool $proposal): array {
    if (!$proposal) {
      return Transport::call('record_result', '{"outcome":"passt","reason":"Ein Ast passt zur Kategorie."}');
    }
    return Transport::call('propose_category', json_encode([
      'category_id' => (int) $this->target->id(),
      'reason' => 'Ein Ast passt zur Kategorie.',
    ], JSON_THROW_ON_ERROR));
  }

  /**
   * Makes the report disappear from storage without running local hooks.
   */
  private function deleteFixtureReport(int $id): void {
    $this->database->delete('node_field_data')->condition('nid', $id)->execute();
    $this->database->delete('node')->condition('nid', $id)->execute();
  }

}
