<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Enum\ProposalEnd;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\Record\ValueSnapshot;
use Drupal\markaspot_archive\ArchiveService;
use Drupal\taxonomy\Entity\Term;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies report erasure on text edits, archive saves and archive catch-up.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentArchiveErasureKernelTest extends AgentRecordTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['markaspot_archive'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Erases every old sentence and reasoning in the body edit's save.
   */
  public function testBodyEditErasesAllReasonsAndExpiresTheLinePermanently(): void {
    $this->createReport(openProposal: FALSE);
    [$first, $last, $result] = $this->seedHistory();
    $nid = (int) $this->report->id();
    $store = $this->container->get(ProposalStore::class);
    $this->assertTrue($store->hasFieldLine($nid, 'category'));
    $this->assertNotNull($this->stored('markaspot_agent_proposal', $first)['reasoning']);
    $this->assertNotNull($this->stored('markaspot_agent_proposal', $last)['reasoning']);
    $this->assertNotNull($this->stored('markaspot_agent_proposal', $last)['end_actor_id']);
    foreach (['Edited body', 'Original text'] as $body) {
      $this->withCookieAccount(fn () => $this->report->set('body', ['value' => $body, 'format' => 'plain_text'])->save());
      $this->assertFalse($store->hasFieldLine($nid, 'category'));
      $this->assertNull($this->stored('markaspot_agent_proposal', $first)['reasoning']);
      $this->assertNull($this->stored('markaspot_agent_proposal', $last)['reasoning']);
      $this->assertNull($this->stored('markaspot_agent_proposal', $last)['end_actor_id']);
      $this->assertNull($this->stored('markaspot_agent_check', $result)['result_sentence']);
    }
    $this->assertSame([11, 11], array_map('intval', array_column($this->decisionEvents(), 'actor_id')));
    $this->assertTrue($store->isTargetBlocked($nid, (int) $this->target->id(), 'category'));
  }

  /**
   * A real archive save erases derived data and keeps decision facts.
   */
  public function testArchiveTransitionErasesDerivedData(): void {
    $status = $this->configureArchive();
    $this->createReport(['field_feedback' => 'Fictional feedback'], openProposal: FALSE);
    $this->seedHistory();
    $this->report->set('field_status', $status)->save();
    $this->assertSame('', (string) $this->report->get('field_feedback')->value);
    $this->assertErasedHistory();
  }

  /**
   * Finds derived data left by a storage sweep, then finds nothing on retry.
   */
  public function testArchiveCatchUpErasesRetainedDataExactlyOnce(): void {
    $status = $this->configureArchive();
    $this->createReport(['field_status' => $status, 'status' => FALSE], openProposal: FALSE);
    // Reproduce the retained rows a sweep would leave after anonymization.
    $this->seedHistory();
    $nid = (int) $this->report->id();
    $archive = $this->container->get('markaspot_archive.archive');

    $this->assertSame(1, $archive->countBackfillCandidates());
    $this->assertSame(['processed' => 1, 'changed' => 1, 'failed' => 0], $archive->backfillArchived(1));
    $this->assertErasedHistory();
    $this->assertSame(0, $archive->countBackfillCandidates());
    $this->container->get('state')->set(ArchiveService::BACKFILL_CURSOR_STATE, 0);
    $this->assertSame(['processed' => 0, 'changed' => 0, 'failed' => 0], $archive->backfillArchived(1));
    $this->assertErasedHistory();
    $unchanged = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($nid);
    $this->assertSame($this->report->getRevisionId(), $unchanged->getRevisionId());
  }

  /**
   * Configures a real archived status and the archive's erased field.
   */
  private function configureArchive(): int {
    $this->field('node', 'service_request', 'field_feedback', 'string');
    $status = Term::create(['vid' => 'service_status', 'name' => 'Archived']);
    $status->save();
    $this->config('markaspot_archive.settings')->set('status_archived', (string) $status->id())
      ->set('anonymize', 1)->set('anonymize_fields', ['field_feedback'])->save();
    return (int) $status->id();
  }

  /**
   * Records two decisions and a separate model result for the report.
   *
   * @return array{int, int, int}
   *   The two proposal IDs and the result check ID.
   */
  private function seedHistory(): array {
    $nid = (int) $this->report->id();
    $revision = (int) $this->report->getRevisionId();
    $source = new ValueSnapshot((int) $this->source->id(), $this->source->getName());
    $proposals = [];
    foreach ([$this->target, $this->third] as $term) {
      $check = $this->records->createCheck($this->input(report: $nid, text: 'Original text', revision: $revision));
      $target = new ValueSnapshot((int) $term->id(), $term->getName());
      $proposal = $this->records->openProposal($check, $source, $target, [8], 'Fictional reason.');
      $this->assertNotNull($proposal);
      $this->assertTrue($this->records->decideProposal($proposal, ProposalEnd::Rejected, $this->person(), [8], lineRevision: $revision));
      $proposals[] = $proposal;
    }
    $result = $this->records->createCheck($this->input(report: $nid, text: 'Original text', revision: $revision));
    $this->assertTrue($this->records->recordCheckResult($result, CheckState::Matches, [8], sentence: 'Fictional result.'));
    return [$proposals[0], $proposals[1], $result];
  }

  /**
   * Checks that only erasable values were removed from the history.
   */
  private function assertErasedHistory(): void {
    $proposals = $this->rows('markaspot_agent_proposal');
    $this->assertSame([NULL, NULL], array_column($proposals, 'reasoning'));
    $this->assertSame([NULL, NULL], array_column($proposals, 'end_actor_id'));
    $this->assertSame(['rejected', 'rejected'], array_column($proposals, 'end_kind'));
    $this->assertSame([$this->target->getName(), $this->third->getName()], array_column($proposals, 'proposed_category_name'));
    $this->assertSame([NULL, NULL, NULL], array_column($this->rows('markaspot_agent_check'), 'result_sentence'));
    $this->assertSame([NULL, NULL], array_column($this->decisionEvents(), 'actor_id'));
    $this->assertSame(['person', 'person'], array_column($this->decisionEvents(), 'actor_kind'));
    $this->assertSame(2, (int) $this->database->select('markaspot_agent_decision_block')->countQuery()->execute()->fetchField());
  }

}
