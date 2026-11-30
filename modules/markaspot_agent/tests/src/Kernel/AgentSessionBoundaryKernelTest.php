<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\markaspot_agent\AgentRequestBound;
use Drupal\markaspot_agent\AgentTextMask;
use Drupal\markaspot_agent\Enum\AttemptError;
use Drupal\markaspot_agent\Enum\ToolName;
use Drupal\markaspot_agent\RunLock;
use Drupal\markaspot_agent\Session\AgentSessionInterface;
use Drupal\markaspot_agent\Session\AgentToolCall;
use Drupal\Tests\markaspot_agent\Stub\ScriptedAgentTransport as Transport;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Proves the optional loop, the outgoing boundary and the stop conditions.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentSessionBoundaryKernelTest extends AgentSessionTestBase {

  /**
   * Runs at the last fresh anonymous body read, after report preparation.
   */
  private ?\Closure $atFinalBodyRead = NULL;

  /**
   * The session owns every request, tool projection and recorded result.
   */
  public function testSendsOnlyMaskedSessionMessagesAndRecordsFixedMetrics(): void {
    $loop = $this->loop();
    $loop->prompt = 'Fixture prompt: prompt@example.invalid';
    $loop->firstMessage = 'Fixture first message: 030.12345678';
    $this->settings->saveInstruction((int) $this->city->id(), $this->operator, 'Fixture city instruction: city@example.invalid');
    $report = $this->newReport([
      'changed' => 1_000,
      'title' => 'Excluded title',
      'body' => ['value' => 'Ein Ast. de89-3704-0044-0532-0130-00', 'format' => 'plain_text'],
    ]);
    $report->save();
    $check = (int) $this->checks($report)[0]['id'];
    $this->script(
      Transport::choice(
        Transport::call('tool@example.invalid', '{"private":"excluded arguments"}', 'id@example.invalid'),
        Transport::call('read_report'),
        Transport::call('read_categories'),
      ),
      Transport::choice(
        Transport::call('record_result', '{"outcome":"passt","reason":"Ein Ast passt zur Kategorie. Kontakt: reply@example.invalid"}'),
        Transport::call('read_report'),
      ),
    );
    $clock = $this->container->get('datetime.time');
    $clock->microTime = 10.0;
    $this->beforeResolution = function () use ($clock): void {
      $this->assertFalse($this->database->inTransaction());
      $attempt = (int) $this->agentRows('attempt')[0]['id'];
      $this->assertTrue($this->container->get(RunLock::class)->owns($attempt));
      $clock->microTime += 0.125;
    };

    $outcome = $this->runSession($check);
    $this->assertNotNull($outcome);
    $this->assertNull($outcome->error);
    $this->assertSame(2, $outcome->requests);
    $this->assertSame(240, $outcome->usage);
    $this->assertSame(250, $outcome->durationMs);
    $this->assertCount(2, $this->calls);
    $this->assertSame(['save-fixture.invalid', 'save-fixture.invalid'], array_column($this->outgoing, 'host'));
    $this->assertSame([20.0, 20.0], array_column($this->outgoing, 'timeout'));
    $this->assertSame(['save-fixture-model', 'save-fixture-model'], array_map(static fn (array $options): string => $options['expect_target']['model'], $this->calls));
    $first = json_decode($this->outgoing[0]['body'], TRUE, flags: JSON_THROW_ON_ERROR);
    $second = json_decode($this->outgoing[1]['body'], TRUE, flags: JSON_THROW_ON_ERROR);
    $this->assertSame(1_000, $second['max_tokens']);
    $this->assertCount(4, $second['tools']);
    $this->assertStringContainsString('Fixture prompt: ' . AgentTextMask::EMAIL, $first['messages'][0]['content']);
    $this->assertStringContainsString('Fixture city instruction: ' . AgentTextMask::EMAIL, $first['messages'][0]['content']);
    $this->assertSame('Fixture first message: ' . AgentTextMask::PHONE, $first['messages'][1]['content']);
    $this->assertSame($first['messages'], array_slice($second['messages'], 0, 2));
    $assistant = $second['messages'][2];
    $this->assertSame('assistant', $assistant['role']);
    $this->assertNull($assistant['content']);
    $this->assertSame(['unknown', 'read_report', 'read_categories'], array_column(array_column($assistant['tool_calls'], 'function'), 'name'));
    $this->assertSame(['{}', '{}', '{}'], array_column(array_column($assistant['tool_calls'], 'function'), 'arguments'));
    $this->assertSame(array_column($assistant['tool_calls'], 'id'), array_column(array_slice($second['messages'], 3), 'tool_call_id'));
    $this->assertSame(['refusal' => 'unknown_tool'], json_decode($second['messages'][3]['content'], TRUE, flags: JSON_THROW_ON_ERROR));
    $text = json_decode($second['messages'][4]['content'], TRUE, flags: JSON_THROW_ON_ERROR);
    $this->assertSame('Ein Ast. ' . AgentTextMask::IBAN, $text['body']);
    $catalog = json_decode($second['messages'][5]['content'], TRUE, flags: JSON_THROW_ON_ERROR);
    $this->assertContains('Fixture office', array_column($catalog['categories'], 'office'));
    foreach (['@example.invalid', 'Excluded title', 'excluded arguments', 'Discard this assistant prose.', 'de89-3704'] as $excluded) {
      $this->assertStringNotContainsString($excluded, $this->outgoing[1]['body']);
    }

    $attempt = $this->agentRows('attempt')[0];
    $metrics = array_map('intval', [
      $attempt['request_count'], $attempt['usage'], $attempt['duration_ms'], $attempt['counted'],
    ]);
    $this->assertSame([2, 240, 250, 1], $metrics);
    $requests = $this->agentRows('request');
    $this->assertSame(['id', 'attempt_id', 'bound_bytes'], array_keys($requests[0]));
    $this->assertSame([$attempt['id'], $attempt['id']], array_column($requests, 'attempt_id'));
    $this->assertSame(
      array_map(static fn (string $body): int => strlen($body) + AgentRequestBound::ANSWER_LIMIT, array_column($this->outgoing, 'body')),
      array_map('intval', array_column($requests, 'bound_bytes')),
    );
    $toolLog = $this->agentRows('tool_call');
    $this->assertSame(['unknown', 'read_report', 'read_categories', 'record_result'], array_column($toolLog, 'tool'));
    $this->assertSame(['unknown_tool', NULL, NULL, NULL], array_column($toolLog, 'refusal_code'));
    $this->assertSame(['id', 'attempt_id', 'tool', 'valid', 'refusal_code'], array_keys($toolLog[0]));
    $this->assertSame('matches', $this->checks($report)[0]['result']);
    $this->assertStringContainsString(AgentTextMask::EMAIL, $this->checks($report)[0]['result_sentence']);
    $this->assertCount(1, $this->requestEvents('matches'));
    $this->assertSame([], $this->agentRows('proposal'));
  }

  /**
   * A stop before the second call leaves the check waiting and uncounted.
   */
  public function testStopBetweenTools(): void {
    $check = $this->waitingCheck();
    $clock = $this->container->get('datetime.time');
    $clock->microTime = 100.0;
    $this->beforeResponse = static function () use ($clock): void {
      $clock->microTime += 3.0;
    };
    $this->script(Transport::choice(
      Transport::call('read_report'),
      Transport::call('record_result', '{"outcome":"passt","reason":"Ein Ast passt zur Kategorie."}'),
    ));
    $this->loop()->beforeTool = function (int $index): void {
      if ($index === 1) {
        $this->assertTrue($this->settings->stop((int) $this->city->id(), $this->operator));
      }
    };
    $this->assertSame(AttemptError::Stopped, $this->runSession($check)?->error);
    $this->assertSame(['read_report'], array_column($this->agentRows('tool_call'), 'tool'));
    $this->assertSame(0, (int) $this->agentRows('attempt')[0]['counted']);
    $this->assertSame(1, (int) $this->agentRows('attempt')[0]['request_count']);
    $this->assertSame(3_000, (int) $this->agentRows('attempt')[0]['request_ms']);
    $this->assertSame('waiting', $this->checks()[0]['state']);
    $this->assertSame(0, (int) $this->checks()[0]['attempts']);
    $this->assertNull($this->checks()[0]['result']);
    $this->assertSame([], $this->requestEvents('matches'));
    $this->assertSame([], $this->agentRows('proposal'));
    $this->assertCount(1, $this->outgoing);

    $this->assertTrue($this->settings->resume((int) $this->city->id(), $this->operator));
    $this->script(Transport::choice(
      Transport::call('record_result', '{"outcome":"passt","reason":"Ein Ast passt zur Kategorie."}'),
    ));
    $this->assertTrue($this->container->get('cron')->run());
    $this->assertSame('matches', $this->checks()[0]['result']);
    $this->assertSame([0, 1], array_map('intval', array_column($this->agentRows('attempt'), 'counted')));
    $this->assertCount(2, $this->outgoing);
  }

  /**
   * A loop cannot invent a tool or send a second request after stop.
   */
  public function testForgedToolAndStopBeforeNextRequest(): void {
    $check = $this->waitingCheck();
    $this->script(Transport::choice(Transport::call('read_report')));
    $this->loop()->script = function (AgentSessionInterface $session): void {
      $calls = $session->ask();
      $this->assertNotNull($calls);
      $fake = new AgentToolCall(new \stdClass(), ToolName::ReadReport, '{}');
      try {
        $session->call($fake);
        $this->fail('The loop cannot inject a tool call.');
      }
      catch (\LogicException $exception) {
        $this->assertSame('Only the next call issued by this agent session can run.', $exception->getMessage());
      }
      $this->assertTrue($session->call($calls[0]));
      $this->assertTrue($this->settings->stop((int) $this->city->id(), $this->operator));
      $this->assertNull($session->ask());
      $this->assertFalse($session->call($calls[0]));
    };
    $this->assertSame(AttemptError::Stopped, $this->runSession($check)?->error);
    $this->assertCount(1, $this->outgoing);
    $this->assertCount(1, $this->agentRows('tool_call'));
    $this->assertSame('waiting', $this->checks()[0]['state']);
  }

  /**
   * Consent revoked after preparation prevents any network admission.
   */
  public function testFreshReportConsentAtSendTime(): void {
    $check = $this->waitingCheck();
    $this->atFinalBodyRead = function (): void {
      $changed = $this->database->update('group__field_nuxt_config')
        ->fields(['field_nuxt_config_value' => '{"features":{"aiProcessing":false}}'])
        ->condition('entity_id', $this->city->id())->execute();
      $this->assertSame(1, $changed);
    };
    $this->assertSame(AttemptError::CityAiOff, $this->runSession($check)?->error);
    $this->assertNull($this->atFinalBodyRead);
    $this->assertSame([], $this->calls);
    $this->assertSame([], $this->outgoing);
    $this->assertSame([], $this->agentRows('reservation'));
    $this->assertSame(0, (int) $this->database->select('markaspot_agent_budget_day', 'b')->fields('b', ['tokens'])->execute()->fetchField());
    $this->assertSame(0, (int) $this->checks()[0]['attempts']);
  }

  /**
   * Without a tagged loop, there is no claim or side effect of execution.
   */
  public function testWithoutRegisteredLoop(): void {
    $check = $this->waitingCheck();
    $before = $this->agentRows('event');
    $this->assertNull($this->runSession($check));
    $this->assertSame(0, $this->claims);
    $this->assertSame('waiting', $this->checks()[0]['state']);
    $this->assertSame('pending-loop', $this->checks()[0]['prompt_version']);
    $this->assertSame(0, (int) $this->checks()[0]['attempts']);
    $this->assertSame($before, $this->agentRows('event'));
    $this->assertSame([], $this->agentRows('attempt'));
    $this->assertSame([], $this->agentRows('reservation'));
    $this->assertSame(0, (int) $this->database->select('markaspot_agent_budget_day', 'b')->countQuery()->execute()->fetchField());
    $this->assertSame([], $this->outgoing);
  }

  /**
   * Stage 1 tool chat has one call site in the public module.
   */
  public function testGateOwnsTheOnlyTransportCallSite(): void {
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../../src', \FilesystemIterator::SKIP_DOTS));
    $sites = [];
    foreach ($files as $file) {
      if ($file->getExtension() === 'php') {
        $count = preg_match_all('/->chatWithTools\s*\(/', (string) file_get_contents($file->getPathname()));
        if ($count > 0) {
          $sites[$file->getFilename()] = $count;
        }
      }
    }
    $this->assertSame(['AgentDestinationGate.php' => 1], $sites);
  }

  /**
   * Runs the fixture callback after the preparation transaction has ended.
   */
  #[Hook('entity_field_access')]
  public function finalBodyRead(string $operation, FieldDefinitionInterface $definition, AccountInterface $account): AccessResult {
    if ($this->atFinalBodyRead !== NULL && $operation === 'view' && $definition->getName() === 'body'
      && $account->isAnonymous() && !$this->database->inTransaction()) {
      $callback = $this->atFinalBodyRead;
      $this->atFinalBodyRead = NULL;
      $callback();
    }
    return AccessResult::neutral();
  }

}
