<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\markaspot_agent\AgentTools;
use Drupal\markaspot_agent\Enum\AttemptError;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Enum\SystemPath;
use Drupal\markaspot_agent\Loop\AgentLoopRegistry;
use Drupal\markaspot_agent\Session\AgentSessionInterface;
use Drupal\Tests\markaspot_agent\Stub\ScriptedAgentTransport as Transport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Proves prompt version binding and the guarded terminal tool writes.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentResultRaceKernelTest extends AgentSessionTestBase {

  use AgentDatabaseCacheTestTrait;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $this->useDatabaseCacheBins($container);
  }

  /**
   * Whether the fixture revokes city consent during the final body read.
   */
  private bool $turnOffAiAtResultRead = FALSE;

  /**
   * Whether terminal validation uses the last second of the work budget.
   */
  private bool $expireAtResultRead = FALSE;

  /**
   * Whether anonymous body access is denied after the attempt is claimed.
   */
  private bool $denyBody = FALSE;

  /**
   * Distinguishes a gone report from a published report with a private body.
   */
  #[DataProvider('firstRequestRaces')]
  public function testReportChangesBeforeFirstAsk(string $change): void {
    $report = $this->newReport(['changed' => 1000]);
    $report->save();
    $id = (int) $report->id();
    $check = (int) $this->checks($report)[0]['id'];
    $this->loop()->script = function (AgentSessionInterface $session) use ($change, $id): void {
      $this->assertNull($this->agentRows('attempt')[0]['ended_at']);
      match ($change) {
        'delete' => $this->deleteFixtureReport($id),
        'unpublish' => $this->database->update('node_field_data')->fields(['status' => 0])
          ->condition('nid', $id)->execute(),
        'body_denied' => $this->denyBody = TRUE,
      };
      $this->assertNull($session->ask());
    };

    $outcome = $this->runSession($check);
    $this->assertSame(AttemptError::CheckUnavailable, $outcome?->error);
    $this->assertSame(0, $outcome->requests);
    $this->assertNotNull($this->agentRows('attempt')[0]['ended_at']);
    $this->assertSame([], $this->calls);
    $this->assertSame([], $this->outgoing);
    $this->assertSame([], $this->agentRows('proposal'));
    $this->assertSame([], $this->agentRows('tool_call'));
    foreach (['failed', 'matches', 'no_target', 'proposed'] as $kind) {
      $this->assertSame([], $this->requestEvents($kind));
    }
    $row = $this->checks($report)[0];
    $this->assertNull($row['result_sentence']);
    if ($change === 'body_denied') {
      $this->assertSame('not_checked', $row['result']);
      $this->assertSame('not_public', $row['reason']);
      $this->assertSame('nicht geprüft: nicht öffentlich sichtbar', CheckState::from($row['result'])->label() . ': ' . Cause::from($row['reason'])->label());
      $this->assertSame(['not_public'], array_column($this->requestEvents('not_checked'), 'cause'));
    }
    else {
      $this->assertNull($row['result']);
      $this->assertNull($row['reason']);
      $this->assertSame([], $this->requestEvents('not_checked'));
    }
  }

  /**
   * Supplies stored report and anonymous field access changes after claim.
   */
  public static function firstRequestRaces(): iterable {
    yield 'deleted report' => ['delete'];
    yield 'unpublished report' => ['unpublish'];
    yield 'published report with inaccessible body' => ['body_denied'];
  }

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
    $this->container->get('datetime.time')->microTime = 100.0;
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
        'ai_off' => $this->turnOffAiAtResultRead = TRUE,
        'deadline' => $this->expireAtResultRead = TRUE,
        'supersede' => $this->assertTrue($this->records->supersedeCheck($check, Cause::TextChanged, SystemPath::ReportSave, [])),
      };
    };

    $expected = match ($change) {
      'stop' => AttemptError::Stopped,
      'ai_off' => AttemptError::CityAiOff,
      'deadline' => AttemptError::NoResult,
      default => AttemptError::CheckUnavailable,
    };
    $this->assertSame($expected, $this->runSession($check)?->error);
    $this->assertCount(1, $this->outgoing);
    $this->assertSame($change === 'deadline' ? 'failed' : NULL, $this->checks($report)[0]['result']);
    $this->assertNull($this->checks($report)[0]['result_sentence']);
    $this->assertSame([], $this->agentRows('proposal'));
    $this->assertSame([], $this->requestEvents('matches'));
    $this->assertSame([], $this->requestEvents('proposed'));
    $this->assertCount((int) ($change === 'deadline'), $this->requestEvents('failed'));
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
    if ($change === 'ai_off') {
      $this->assertFalse($this->turnOffAiAtResultRead);
      $this->assertSame(0, (int) $this->agentRows('attempt')[0]['counted']);
    }
  }

  /**
   * Supplies report and city races for each of the terminal tools.
   */
  public static function terminalRaces(): iterable {
    foreach (['close', 'unpublish', 'delete', 'text', 'stop', 'ai_off', 'deadline', 'supersede'] as $change) {
      yield "$change before result" => [$change, FALSE];
      yield "$change before proposal" => [$change, TRUE];
    }
  }

  /**
   * Revokes consent after the terminal tool takes its first city snapshot.
   */
  #[Hook('entity_field_access')]
  public function resultBodyRead(string $operation, FieldDefinitionInterface $definition, AccountInterface $account): AccessResult {
    if ($operation !== 'view' || $definition->getName() !== 'body' || !$account->isAnonymous()) {
      return AccessResult::neutral();
    }
    if ($this->expireAtResultRead) {
      $this->expireAtResultRead = FALSE;
      $this->container->get('datetime.time')->microTime += 60;
    }
    if ($this->turnOffAiAtResultRead) {
      $this->turnOffAiAtResultRead = FALSE;
      $changed = $this->database->update('group__field_nuxt_config')
        ->fields(['field_nuxt_config_value' => '{"features":{"aiProcessing":false}}'])
        ->condition('entity_id', $this->city->id())->execute();
      $this->assertSame(1, $changed);
    }
    return $this->denyBody ? AccessResult::forbidden() : AccessResult::neutral();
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
   * Commits a proposal with cold entity rows and preserves every cache bin.
   */
  public function testAttemptResultCommitLeavesCacheTablesUntouched(): void {
    $check = $this->waitingCheck();
    $attempt = $this->records->beginAttempt($check);
    $this->assertNotNull($attempt);
    $storage = $this->container->get('entity_type.manager')->getStorage('taxonomy_term');
    $storage->resetCache([$this->source->id(), $this->target->id()]);
    $arguments = $this->terminalCall(TRUE)['function']['arguments'];
    $execute = $this->container->get(AgentTools::class)->bind($check, $attempt);
    $before = $this->cacheTableChecksums();
    $this->assertSame(['recorded' => TRUE], $execute('propose_category', $arguments));
    $this->assertSame($before, $this->cacheTableChecksums());
    $this->assertSame('proposal_open', $this->checks()[0]['result']);
    $this->assertCount(1, $this->agentRows('proposal'));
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

    $clock = $this->container->get('datetime.time');
    $clock->now = (int) $this->checks()[0]['due_at'];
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
