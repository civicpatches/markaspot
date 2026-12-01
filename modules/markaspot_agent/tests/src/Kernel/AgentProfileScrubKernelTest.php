<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Database\Statement\FetchAs;
use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Enum\ProposalEnd;
use Drupal\markaspot_agent\ProposalStore;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies the agent's text carriers in the profile dump scrub.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentProfileScrubKernelTest extends AgentRecordTestBase {

  /**
   * Clears every version and keeps the decision and audit records intact.
   */
  public function testScrubClearsAgentFreeTextAndPreservesHistory(): void {
    $input = $this->input();
    $check = $this->records->createCheck($input);
    $this->assertTrue($this->records->recordCheckResult($check, CheckState::Matches, [8], sentence: 'Fixture result.'));
    $proposal = $this->openProposal($this->records->createCheck($input), 'Fixture reason.');
    $this->assertTrue($this->records->decideProposal($proposal, ProposalEnd::Rejected, $this->person(), [8]));

    $instructions = $this->database->insert('markaspot_agent_instruction')
      ->fields(['gid', 'capability', 'version', 'instruction', 'uid', 'created_at']);
    foreach ([1 => 'Fixture instruction.', 2 => ' ', 3 => ''] as $version => $text) {
      $instructions->values([
        (int) $this->city->id(),
        ProposalStore::CATEGORY_CAPABILITY,
        $version,
        $text,
        11,
        100 + $version,
      ]);
    }
    $instructions->execute();

    $checks = $this->rows('markaspot_agent_check');
    $proposals = $this->rows('markaspot_agent_proposal');
    $events = $this->events();
    $blocks = $this->database->select('markaspot_agent_decision_block', 'b')->fields('b')->orderBy('category_id');
    $beforeBlocks = $blocks->execute()->fetchAll(FetchAs::Associative);
    $this->assertNotEmpty($beforeBlocks);
    $versions = $this->database->select('markaspot_agent_instruction', 'i')->fields('i')->orderBy('version');
    $beforeVersions = $versions->execute()->fetchAll(FetchAs::Associative);

    $dryRun = $this->runScrub();
    $this->assertStringContainsString('Derived text markaspot_agent_proposal (reasoning): 1 rows would be cleared', $dryRun);
    $this->assertStringContainsString('Derived text markaspot_agent_check (result_sentence): 1 rows would be cleared', $dryRun);
    $this->assertStringContainsString('Derived text markaspot_agent_instruction (instruction): 2 rows would be cleared', $dryRun);

    $this->expectOutputString(
      "ok   markaspot_ai_sentiment\n"
      . "FAIL markaspot_agent_proposal: 1 rows still hold derived text in reasoning\n"
      . "FAIL markaspot_agent_check: 1 rows still hold derived text in result_sentence\n"
      . "FAIL markaspot_agent_instruction: 2 rows still hold derived text in instruction\n"
      . "ok   markaspot_ai_sentiment\nok   markaspot_agent_proposal\n"
      . "ok   markaspot_agent_check\nok   markaspot_agent_instruction\n"
    );
    $this->assertSame(4, scrub_verify_derived_text());
    foreach (SCRUB_DERIVED_TEXT_COLUMNS as $table => ['columns' => $columns]) {
      if (scrub_count_derived_text($table, $columns) > 0) {
        scrub_clear_derived_text($table, $columns);
      }
    }
    $this->assertSame(0, scrub_verify_derived_text());

    $checks[0]['result_sentence'] = NULL;
    $proposals[0]['reasoning'] = NULL;
    $this->assertSame($checks, $this->rows('markaspot_agent_check'));
    $this->assertSame($proposals, $this->rows('markaspot_agent_proposal'));
    $this->assertSame($events, $this->events());
    $this->assertSame($beforeBlocks, $blocks->execute()->fetchAll(FetchAs::Associative));
    $this->assertSame(array_map(static fn (array $row): array => array_replace($row, ['instruction' => '']), $beforeVersions),
      $versions->execute()->fetchAll(FetchAs::Associative));
  }

  /**
   * Passes verify in the absence of the module's tables.
   */
  public function testVerifyPassesWithoutAgentTables(): void {
    foreach (array_keys(markaspot_agent_schema()) as $table) {
      $this->database->schema()->dropTable($table);
    }
    $verify = $this->runScrub(['--verify', '--keep-admin']);
    $this->assertStringContainsString('VERIFY PASSED for the carriers this tool covers.', $verify);
    $this->assertStringNotContainsString('markaspot_agent_', $verify);
  }

  /**
   * Runs the profile scrub against this test's isolated database.
   */
  private function runScrub(array $extra = []): string {
    putenv('IS_DDEV_PROJECT=true');
    ob_start();
    try {
      include dirname(__DIR__, 5) . '/scripts/scrub-pii.php';
      return (string) ob_get_contents();
    }
    finally {
      ob_end_clean();
      putenv('IS_DDEV_PROJECT');
    }
  }

}
