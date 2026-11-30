<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\markaspot_agent\AgentTools;
use Drupal\markaspot_agent\Enum\ActorKind;
use Drupal\markaspot_agent\Enum\Affiliation;
use Drupal\markaspot_agent\Enum\ProposalEnd;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\Record\EventActor;
use Drupal\markaspot_agent\Record\ModelIdentity;
use Drupal\markaspot_agent\ReportProposalEligibility;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Exercises the masked payload and work-log boundary of the bound executor.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentModelPayloadKernelTest extends AgentSaveTriggerTestBase {

  /**
   * Whether the anonymous visitor may read the body in this fixture.
   */
  private bool $denyBody = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->startCity();
    $this->settings->enterCombination((int) $this->city->id(), new ModelIdentity('openai', 'save-fixture-model', 'save-fixture.invalid'));
    $this->assertTrue($this->settings->mayWork((int) $this->city->id()));
  }

  /**
   * Asserts the exact outgoing fields and all free-text masking surfaces.
   */
  public function testExactModelPayloadAndInstruction(): void {
    $this->settings->saveInstruction((int) $this->city->id(), $this->operator, 'Hinweise an team [at] example [punkt] org.');
    $this->source->setName('Gehweg kontakt@example.org')->save();
    $this->target->setDescription('<p>Schäden an Bäumen. Rückfragen:0361.555.01.23</p>')->save();
    $this->target->set('parent', $this->source->id())->save();
    $this->createOffice('Bauhof de89-3704-0044-0532-0130-00', $this->target);
    Term::create([
      'vid' => 'service_category',
      'name' => 'Unpublished fixture',
      'status' => FALSE,
      'field_jurisdiction' => $this->city->id(),
    ])->save();
    Term::create([
      'vid' => 'service_category',
      'name' => 'Other city fixture',
      'field_jurisdiction' => $this->otherCity->id(),
    ])->save();

    ConfigurableLanguage::createFromLangcode('de')->save();
    FieldConfig::loadByName('node', 'service_request', 'body')->setTranslatable(TRUE)->save();
    $fields = [
      'field_e_mail' => 'Private contact marker',
      'field_address' => 'Private address marker',
      'field_coordinates' => 'Private coordinates marker',
      'field_request_media' => 'Private photo marker',
      'field_request_attributes' => 'Private answers marker',
    ];
    foreach (array_keys($fields) as $name) {
      $this->field('node', 'service_request', $name, 'string');
    }
    $report = $this->newReport($fields + [
      'langcode' => 'de',
      'title' => 'Private title marker',
      'created' => 12345,
      'changed' => 1000,
      'body' => [
        'value' => '<p>Ein Ast an der Rosa-Luxemburg-Schule, Schillerstraße 12. An: a@example.org.</p>',
        'format' => 'full_html',
        'summary' => 'Private body summary marker',
      ],
    ]);
    $report->addTranslation('en', [
      'title' => 'Private translated title marker',
      'body' => ['value' => 'Private translated body marker', 'format' => 'plain_text'],
    ]);
    $report->save();

    $tools = $this->container->get(AgentTools::class);
    $check = $this->pendingCheck($report);
    $this->assertSame(['instruction' => 'Hinweise an [REDACTED email].'], $tools->prepare($check));
    $run = $this->bind($report);
    $this->assertSame([
      'body' => 'Ein Ast an der Rosa-Luxemburg-Schule, Schillerstraße 12. An: [REDACTED email].',
      'created' => gmdate('c', 12345),
      'current_category' => 'Gehweg [REDACTED email]',
    ], $run('read_report', '{}'));
    $this->assertSame(['categories' => [
      [
        'category_id' => (int) $this->source->id(),
        'parent_ids' => [],
        'name' => 'Gehweg [REDACTED email]',
        'description' => NULL,
        'office' => NULL,
        'current' => TRUE,
        'proposable' => FALSE,
      ],
      [
        'category_id' => (int) $this->target->id(),
        'parent_ids' => [(int) $this->source->id()],
        'name' => 'Trees',
        'description' => 'Schäden an Bäumen. Rückfragen:[REDACTED phone]',
        'office' => 'Bauhof [REDACTED IBAN]',
        'current' => FALSE,
        'proposable' => TRUE,
      ],
      [
        'category_id' => (int) $this->third->id(),
        'parent_ids' => [],
        'name' => $this->third->label(),
        'description' => NULL,
        'office' => NULL,
        'current' => FALSE,
        'proposable' => FALSE,
      ],
    ]], $run('read_categories', '{}'));
  }

  /**
   * Proves that each rejected call becomes only a row with a fixed code.
   */
  public function testRefusalsOnlyWriteWorkLog(): void {
    $this->createOffice('Trees team', $this->target);
    $report = $this->newReport(['changed' => 1000]);
    $report->save();
    $run = $this->bind($report);
    $badId = json_encode(['category_id' => (int) $this->source->id(), 'reason' => 'Die Kategorie passt.'], JSON_THROW_ON_ERROR);
    $long = json_encode(['category_id' => (int) $this->target->id(), 'reason' => str_repeat('ä', 201)], JSON_THROW_ON_ERROR);
    $this->assertSame(['refusal' => 'unknown_tool'], $run('not_a_tool', '{}'));
    $this->assertSame(['refusal' => 'unexpected_input'], $run('read_report', '{"report_id":123456}'));
    $this->assertSame(['refusal' => 'ineligible_category'], $run('propose_category', $badId));
    $this->assertSame(['refusal' => 'reasoning_too_long'], $run('propose_category', $long));
    $rows = $this->database->select('markaspot_agent_tool_call', 'tool')->fields('tool')->orderBy('id')
      ->execute()->fetchAll(FetchAs::Associative);
    $this->assertCount(4, $rows);
    $this->assertSame(['id', 'attempt_id', 'tool', 'valid', 'refusal_code'], array_keys($rows[0]));
    $this->assertSame(['unknown', 'read_report', 'propose_category', 'propose_category'], array_column($rows, 'tool'));
    $this->assertSame(['unknown_tool', 'unexpected_input', 'ineligible_category', 'reasoning_too_long'], array_column($rows, 'refusal_code'));
    $this->assertSame([0, 0, 0, 0], array_map('intval', array_column($rows, 'valid')));
    $this->assertNull($this->checks($report)[0]['result']);
    $this->assertSame([], $this->container->get(ProposalStore::class)->openInputs((int) $this->city->id(), ProposalStore::CATEGORY_CAPABILITY));
  }

  /**
   * Rechecks the body access and city state after the request is prepared.
   */
  public function testReadAndWriteRecheckAccessAndParticipation(): void {
    $this->createOffice('Trees team', $this->target);
    $report = $this->newReport(['changed' => 1000]);
    $report->save();
    $tools = $this->container->get(AgentTools::class);
    $check = $this->pendingCheck($report);
    $this->assertNotNull($tools->prepare($check));
    $run = $this->bind($report);
    $this->denyBody = TRUE;
    $this->assertSame(['refusal' => 'check_unavailable'], $run('read_report', '{}'));
    $this->assertSame(['refusal' => 'check_unavailable'], $run('record_result', '{"outcome":"passt","reason":"Die Kategorie passt."}'));
    $this->denyBody = FALSE;
    $this->assertSame('Text A', $run('read_report', '{}')['body']);
    $this->assertTrue($this->settings->stop((int) $this->city->id(), $this->operator));
    $this->assertNull($tools->prepare($check));
    $this->assertSame(['refusal' => 'check_unavailable'], $run('record_result', '{"outcome":"passt","reason":"Die Kategorie passt."}'));
    $this->assertNull($this->checks($report)[0]['result']);
  }

  /**
   * Stores the masked proposal reason and clears it on a body change.
   */
  public function testProposalReasonOnlyWhileReportTextIsCurrent(): void {
    $this->createOffice('Trees team', $this->target);
    $report = $this->newReport(['changed' => 1000]);
    $report->save();
    $run = $this->bind($report);
    $args = json_encode([
      'category_id' => (int) $this->target->id(),
      'reason' => '<b>Ein Ast liegt am Gehweg, siehe beispiel.example/weg und Nummer 123456.</b>',
    ], JSON_THROW_ON_ERROR);
    $this->assertSame(['recorded' => TRUE], $run('propose_category', $args));
    $query = $this->database->select('markaspot_agent_proposal', 'proposal')->fields('proposal', ['reasoning'])
      ->condition('nid', $report->id());
    $expected = 'Ein Ast liegt am Gehweg, siehe [REDACTED URL] und Nummer [REDACTED number].';
    $this->assertSame($expected, $query->execute()->fetchField());
    $id = (int) $report->id();
    $city = (int) $this->city->id();
    $eligibility = $this->container->get(ReportProposalEligibility::class);
    $this->assertArrayHasKey($id, $eligibility->eligibleProposals($city, ProposalStore::CATEGORY_CAPABILITY, $this->operator, [$id]));
    $this->denyBody = TRUE;
    $this->assertSame([], $eligibility->eligibleProposals($city, ProposalStore::CATEGORY_CAPABILITY, $this->operator, [$id]));
    $this->denyBody = FALSE;

    $this->stored($report)->setTitle('Unrelated title change')->save();
    $this->assertSame($expected, $query->execute()->fetchField());
    $proposal = $this->container->get(ProposalStore::class)->findOpen($id, ProposalStore::CATEGORY_CAPABILITY);
    $actor = new EventActor(ActorKind::Person, (int) $this->operator->id(), Affiliation::Other);
    $this->assertTrue($this->records->decideProposal($proposal['id'], ProposalEnd::Rejected, $actor, []));
    // The ended proposal can outlive its original check.
    $this->database->delete('markaspot_agent_check')->condition('nid', $id)->execute();
    $this->stored($report)->set('body', ['value' => 'Text B', 'format' => 'plain_text'])->save();
    $this->assertNull($query->execute()->fetchField());
  }

  /**
   * Stores both outcomes with a masked sentence only on the check.
   */
  #[DataProvider('outcomes')]
  public function testRecordBothOutcomes(string $label, string $state): void {
    $this->createOffice('Trees team', $this->target);
    $report = $this->newReport(['changed' => 1000]);
    $report->save();
    $run = $this->bind($report);
    $args = json_encode([
      'outcome' => $label,
      'reason' => '<em>Für Rückfragen an test (at) example (dot) org steht die Nummer 987654.</em>',
    ], JSON_THROW_ON_ERROR);
    $this->assertSame(['recorded' => TRUE], $run('record_result', $args));
    $row = $this->checks($report)[0];
    $this->assertSame($state, $row['result']);
    $this->assertSame('Für Rückfragen an [REDACTED email] steht die Nummer [REDACTED number].', $row['result_sentence']);
    $this->assertSame(0, (int) $this->database->select('markaspot_agent_proposal', 'proposal')->countQuery()->execute()->fetchField());
    $this->stored($report)->set('body', ['value' => 'Text B', 'format' => 'plain_text'])->save();
    $this->assertNull($this->checks($report)[0]['result_sentence']);
  }

  /**
   * Returns the two outcome labels and their stored states.
   *
   * @return list<array{string, string}>
   *   The model-facing labels and fixed database states.
   */
  public static function outcomes(): array {
    return [['passt', 'matches'], ['passt nicht, kein Ziel', 'no_target']];
  }

  /**
   * Exercises the regular Drupal field access boundary for the anonymous read.
   */
  #[Hook('entity_field_access')]
  public function bodyAccess(string $operation, FieldDefinitionInterface $definition, AccountInterface $account): AccessResult {
    return $this->denyBody && $operation === 'view' && $definition->getName() === 'body' && $account->isAnonymous()
      ? AccessResult::forbidden() : AccessResult::neutral();
  }

  /**
   * Gets the report's current pending check.
   */
  private function pendingCheck(NodeInterface $report): int {
    $check = $this->records->latestCheckForSave((int) $report->id(), ProposalStore::CATEGORY_CAPABILITY);
    $this->assertNotNull($check);
    $this->assertTrue($check['pending']);
    return $check['id'];
  }

  /**
   * Creates a bound executor using the attempt ID assigned by Drupal.
   *
   * @return \Closure(string, mixed): array<mixed>
   *   The bound tool executor.
   */
  private function bind(NodeInterface $report): \Closure {
    $check = $this->pendingCheck($report);
    $attempt = $this->records->beginAttempt($check);
    $this->assertNotNull($attempt);
    return $this->container->get(AgentTools::class)->bind($check, $attempt);
  }

}
