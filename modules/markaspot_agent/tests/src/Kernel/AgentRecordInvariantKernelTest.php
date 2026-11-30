<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Database\Database;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\markaspot_agent\AgentRecords;
use Drupal\markaspot_agent\Enum\AttemptError;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Enum\ProposalEnd;
use Drupal\markaspot_agent\Enum\SystemPath;
use Drupal\markaspot_agent\Enum\ToolName;
use Drupal\markaspot_agent\Enum\ToolRefusal;
use Drupal\markaspot_agent\EventStore;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\Record\ValueSnapshot;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies the database constraints and the store's conditional writes.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentRecordInvariantKernelTest extends AgentRecordTestBase {

  /**
   * The store on a separate connection to the runner's fixture database.
   */
  private AgentRecords $other;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    Database::addConnectionInfo('agent_record_other', 'default', Database::getConnectionInfo('default')['default']);
    $connection = Database::getConnection('default', 'agent_record_other');
    $this->assertNotSame($this->database->getClientConnection(), $connection->getClientConnection());
    $time = $this->container->get('datetime.time');
    $this->other = new AgentRecords($connection, $time, new EventStore($connection, $time), new ProposalStore($connection));
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    Database::removeConnection('agent_record_other');
    parent::tearDown();
  }

  /**
   * The unique key rejects a second unfinished check for the same pair.
   */
  public function testUnfinishedCheckUniqueness(): void {
    $check = $this->records->createCheck($this->input());
    try {
      $this->other->createCheck($this->input(revision: 125));
      $this->fail('The second unfinished check must be refused by the database.');
    }
    catch (IntegrityConstraintViolationException) {
      $this->assertCount(1, $this->rows('markaspot_agent_check'));
    }
    $this->assertGreaterThan($check, $this->other->createCheck($this->input(capability: 'another_capability')));
    $this->assertGreaterThan($check, $this->other->createCheck($this->input(report: 102)));
    $this->assertTrue($this->records->recordCheckResult($check, CheckState::Matches, [8]));
    $this->assertGreaterThan($check, $this->other->createCheck($this->input()));
  }

  /**
   * The first result stays intact even after the check is superseded.
   */
  public function testResultWriteOnceAndIndependentSupersession(): void {
    $input = $this->input();
    $check = $this->records->createCheck($input);
    $this->assertTrue($this->records->setCheckProgress($check, CheckState::Deferred, 2000000000, Cause::Retry));
    $this->assertTrue($this->other->recordCheckResult($check, CheckState::NoTarget, [8], sentence: 'Fictional result sentence.'));
    $this->assertFalse($this->records->recordCheckResult($check, CheckState::Matches, [8]));
    $this->assertTrue($this->records->supersedeCheck($check, Cause::TextChanged, SystemPath::Cron, [10], 125, [11]));
    $this->assertFalse($this->other->supersedeCheck($check, Cause::ReportClosed, SystemPath::Cron, []));
    $this->assertFalse($this->other->setCheckProgress($check, CheckState::Working));
    $row = $this->stored('markaspot_agent_check', $check);
    $this->assertSame('no_target', $row['result']);
    $this->assertSame('Fictional result sentence.', $row['result_sentence']);
    $this->assertSame('text_changed', $row['superseded_cause']);
    $this->assertNotNull($row['finished_at']);
    $this->assertNotNull($row['superseded_at']);
    $this->assertNull($row['pending_slot']);
    $this->assertNull($row['due_at']);
    $this->assertSame($input->textFingerprint, $row['text_fingerprint']);
    $this->assertSame($input->catalogVersion, $row['catalog_version']);
    $this->assertSame('prompt.3', $row['prompt_version']);
    $this->assertSame(17, (int) $row['instruction_version']);
    $this->assertSame(['no_target', 'superseded'], array_column($this->events(), 'kind'));
    $this->assertSame('[8,9]', $row['offices']);
    $this->assertSame('[10]', $this->events()[1]['offices_before']);
    $this->assertSame('[11]', $this->events()[1]['offices_after']);
  }

  /**
   * The same inputs are reused and new inputs displace the unfinished check.
   */
  public function testUnfinishedCheckReplacement(): void {
    $first = $this->records->createOrReplaceCheck($this->input(offices: [8]), SystemPath::Cron, [8]);
    $this->assertSame($first, $this->other->createOrReplaceCheck($this->input(revision: 124, offices: [9]), SystemPath::Cron, [8]));
    $this->assertSame([], $this->events());
    $next = $this->other->createOrReplaceCheck($this->input(text: 'Changed text', revision: 125, offices: [10]), SystemPath::Cron, [9]);
    $this->assertGreaterThan($first, $next);
    $old = $this->stored('markaspot_agent_check', $first);
    $this->assertNull($old['pending_slot']);
    $this->assertNull($old['result']);
    $this->assertSame('text_changed', $old['superseded_cause']);
    $this->assertFalse($this->records->recordCheckResult($first, CheckState::Matches, [8]));
    $this->assertSame('waiting', $this->stored('markaspot_agent_check', $next)['state']);
    $this->assertCount(1, $this->events());
    $this->assertSame(125, (int) $this->events()[0]['revision_id']);
    $this->assertSame('[8]', $old['offices']);
    $this->assertSame('[10]', $this->stored('markaspot_agent_check', $next)['offices']);
    $this->assertSame('[9]', $this->events()[0]['offices_before']);
    $this->assertSame('[10]', $this->events()[0]['offices_after']);
  }

  /**
   * Attempts are counted before sending and retain fixed numeric metrics.
   */
  public function testCountedAttemptCapAndCrash(): void {
    $check = $this->records->createCheck($this->input());
    $first = $this->records->beginAttempt($check);
    $this->assertNotNull($first);
    $otherDatabase = Database::getConnection('default', 'agent_record_other');
    $reserved = $otherDatabase->select('markaspot_agent_attempt', 'attempt')->fields('attempt')->condition('id', $first)->execute()->fetchAssoc();
    $this->assertIsArray($reserved);
    $this->assertSame(1, (int) $reserved['counted']);
    $this->assertNull($reserved['ended_at']);
    $this->assertTrue($this->other->finishAttempt($first, 0, NULL, NULL, AttemptError::Aborted));

    $second = $this->other->beginAttempt($check);
    $this->assertNotNull($second);
    $this->assertNull($this->records->beginAttempt($check));
    $this->records->recordToolCall($second, ToolName::ReadReport);
    $this->records->recordToolCall($second, ToolName::Unknown, ToolRefusal::UnknownTool);
    $this->records->recordToolCall($second, ToolName::ProposeCategory, ToolRefusal::IneligibleCategory);
    $this->assertTrue($this->other->finishAttempt($second, 2, 104, 25, AttemptError::Timeout));
    $this->assertFalse($this->records->finishAttempt($second, 3, 106, 26));
    $attempts = $this->rows('markaspot_agent_attempt');
    $this->assertSame(['aborted', 'timeout'], array_column($attempts, 'error_code'));
    $this->assertSame([1, 1], array_map('intval', array_column($attempts, 'counted')));
    $this->assertNull($attempts[0]['usage']);
    $this->assertSame(2, (int) $attempts[1]['request_count']);
    $this->assertSame(104, (int) $attempts[1]['usage']);
    $this->assertSame(25, (int) $attempts[1]['duration_ms']);
    $calls = $this->rows('markaspot_agent_tool_call');
    $this->assertSame(['id', 'attempt_id', 'tool', 'valid', 'refusal_code'], array_keys($calls[0]));
    $this->assertSame(['read_report', 'unknown', 'propose_category'], array_column($calls, 'tool'));
    $this->assertSame([1, 0, 0], array_map('intval', array_column($calls, 'valid')));
    $this->assertSame([NULL, 'unknown_tool', 'ineligible_category'], array_column($calls, 'refusal_code'));
  }

  /**
   * An uncounted outcome frees exactly one slot and retains its work log.
   */
  public function testUncountedOutcomeReleasesAttemptSlot(): void {
    $check = $this->records->createCheck($this->input());
    $attempt = $this->records->beginAttempt($check);
    $this->assertNotNull($attempt);
    $this->assertNull($this->other->beginAttempt($check));
    $this->assertTrue($this->other->finishAttempt($attempt, 1, NULL, 10, AttemptError::Unauthorized));
    $this->assertFalse($this->records->finishAttempt($attempt, 1, NULL, 10, AttemptError::Unauthorized));
    $second = $this->records->beginAttempt($check);
    $this->assertNotNull($second);
    $this->assertNull($this->other->beginAttempt($check));
    $this->assertTrue($this->records->finishAttempt($second, 1, 100, 10, AttemptError::Timeout));
    $this->assertNotNull($this->other->beginAttempt($check));
    $stored = $this->stored('markaspot_agent_attempt', $attempt);
    $this->assertSame(0, (int) $stored['counted']);
    $this->assertSame('http:401', $stored['error_code']);
    $this->assertSame(2, (int) $this->stored('markaspot_agent_check', $check)['attempts']);
  }

  /**
   * A second open proposal fails without committing its check result.
   */
  public function testOpenProposalUniqueness(): void {
    $this->createReport(openProposal: FALSE);
    $report = (int) $this->report->id();
    $first = $this->openProposal($this->records->createCheck($this->input(report: $report)));
    $check = $this->other->createCheck($this->input(report: $report));
    try {
      $this->other->openProposal($check, new ValueSnapshot((int) $this->source->id(), 'Source'), new ValueSnapshot((int) $this->third->id(), 'Third'), [8]);
      $this->fail('The second open proposal must be refused by the database.');
    }
    catch (IntegrityConstraintViolationException) {
      $this->assertNull($this->stored('markaspot_agent_check', $check)['result']);
      $this->assertCount(1, $this->events());
    }
    $this->assertTrue($this->other->decideProposal($first, ProposalEnd::Rejected, $this->person(), [8]));
    $source = new ValueSnapshot((int) $this->source->id(), 'Source');
    $blocked = new ValueSnapshot((int) $this->target->id(), 'Blocked target');
    $this->assertNull($this->other->openProposal($check, $source, $blocked, [8]));
    $this->assertNull($this->stored('markaspot_agent_check', $check)['result']);
    $this->assertSame(['proposed', 'rejected'], array_column($this->events(), 'kind'));
    $otherCapability = $this->other->createCheck($this->input(report: $report, capability: 'another_capability'));
    $this->assertGreaterThan($first, $this->openProposal($otherCapability));
    $this->assertGreaterThan($first, $this->records->openProposal($check, $source, new ValueSnapshot((int) $this->third->id(), 'Third'), [8]));
  }

  /**
   * The first committed decision wins even if another decision started first.
   */
  public function testFirstCommittedDecisionWins(): void {
    $proposal = $this->openProposal($this->records->createCheck($this->input()));
    $transaction = $this->database->startTransaction();
    $this->assertTrue($this->records->decideProposal($proposal, ProposalEnd::Rejected, $this->person(), [8]));
    $transaction->rollBack();
    $this->assertTrue($this->other->decideProposal(
      $proposal, ProposalEnd::Accepted, $this->person(12), [8],
      after: new ValueSnapshot((int) $this->target->id(), 'Trees at save'), revision: 135, officesAfter: [9],
      before: new ValueSnapshot((int) $this->source->id(), 'Paving at save'),
    ));
    $this->assertFalse($this->records->decideProposal($proposal, ProposalEnd::Rejected, $this->person(), [8]));
    $row = $this->stored('markaspot_agent_proposal', $proposal);
    $this->assertSame('accepted', $row['end_kind']);
    $this->assertSame(12, (int) $row['end_actor_id']);
    $this->assertSame(135, (int) $row['end_revision']);
    $this->assertSame('Trees at save', $row['chosen_category_name']);
    $this->assertSame(['proposed', 'accepted'], array_column($this->events(), 'kind'));
  }

}
