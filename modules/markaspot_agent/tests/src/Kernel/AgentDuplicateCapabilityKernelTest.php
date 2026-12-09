<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\group\Entity\Group;
use Drupal\markaspot_agent\AgentAttemptRunner;
use Drupal\markaspot_agent\AgentDuplicateCandidates;
use Drupal\markaspot_agent\AgentTools;
use Drupal\markaspot_agent\Enum\ActorKind;
use Drupal\markaspot_agent\Enum\Affiliation;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Enum\CheckTrigger;
use Drupal\markaspot_agent\Enum\EventKind;
use Drupal\markaspot_agent\Enum\ProposalEnd;
use Drupal\markaspot_agent\Enum\ToolRefusal;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\ProposalValidityInterface;
use Drupal\markaspot_agent\Record\CheckInput;
use Drupal\markaspot_agent\Record\EventActor;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\Tests\markaspot_agent\Stub\ScriptedAgentTransport as Transport;
use Drupal\Tests\markaspot_agent\Stub\ScriptedDuplicateAgentLoop;
use PHPUnit\Framework\Attributes\Group as TestGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies duplicate candidate isolation, tool execution and disablement.
 */
#[TestGroup('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentDuplicateCapabilityKernelTest extends AgentSessionTestBase {

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register(ScriptedDuplicateAgentLoop::class)->addTag('markaspot_agent.loop');
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->field('group', 'jur', 'field_boundary', 'string_long');
    $this->field('node', 'service_request', 'field_geolocation', 'geolocation');
  }

  /**
   * Selects only same-city open published reports within tight geo bounds.
   */
  public function testCandidateSelectionEnforcesCityVisibilityAndRadius(): void {
    $openStatus = $this->statusTerm('Open', 'open');
    $closedStatus = $this->statusTerm('Closed', 'closed');
    $otherCity = Group::create([
      'type' => 'jur',
      'label' => 'Neighbor city',
      'uid' => 1,
      'status' => TRUE,
    ]);
    $otherCity->save();

    $nearby = $this->geoReport('101-2026', 'Defekte Strassenlaterne vor Haus 12.', 50.7374, 7.0982, $this->city, $openStatus);
    $this->geoReport('102-2026', 'Weit entfernte Laterne.', 50.7420, 7.0982, $this->city, $openStatus);
    $this->geoReport('103-2026', 'Schon geschlossene Laterne.', 50.73741, 7.09821, $this->city, $closedStatus);
    $this->geoReport('104-2026', 'Unveroeffentlichte Laterne.', 50.73742, 7.09822, $this->city, $openStatus, FALSE);
    $this->geoReport('105-2026', 'Fremde Stadt Laterne.', 50.73743, 7.09823, $otherCity, $openStatus);

    $incoming = $this->geoReport('106-2026', 'Laterne vor Haus 12 ist aus.', 50.73745, 7.09825, $this->city, $openStatus);
    $candidates = $this->container->get(AgentDuplicateCandidates::class)->candidates($incoming, (int) $this->city->id());

    $this->assertSame(['candidate_1'], array_keys($candidates));
    $this->assertSame((int) $nearby->id(), $candidates['candidate_1']['nid']);
    $this->assertSame('101-2026', $candidates['candidate_1']['number']);
    $this->assertIsInt($candidates['candidate_1']['distance_meters']);
    $this->assertLessThanOrEqual(15, $candidates['candidate_1']['distance_meters']);
  }

  /**
   * Runs the duplicate loop end-to-end without leaking internal node IDs.
   */
  public function testDuplicateLoopProposesBlocksRejectionsAndWithdrawsOnDisable(): void {
    $openStatus = $this->statusTerm('Open', 'open');
    $original = $this->geoReport('201-2026', 'Strassenlaterne an der Ecke Markt 5 flackert.', 50.7374, 7.0982, $this->city, $openStatus);
    $incoming = $this->geoReport('202-2026', 'Die Laterne am Markt 5 ist kaputt.', 50.73744, 7.09824, $this->city, $openStatus);

    $checks = $this->database->select('markaspot_agent_check', 'c')
      ->fields('c', ['id', 'capability', 'pending_slot'])
      ->condition('nid', (int) $incoming->id())
      ->condition('capability', ProposalStore::DUPLICATE_CAPABILITY)
      ->execute()
      ->fetchAll();
    $this->assertCount(1, $checks);
    $dupCheckId = (int) $checks[0]->id;

    $this->script(
      Transport::choice(Transport::call('read_report'), Transport::call('read_candidates')),
      Transport::choice(Transport::call('propose_duplicate', json_encode([
        'candidate' => 'candidate_1',
        'reason' => 'Beide Meldungen betreffen dieselbe defekte Strassenlaterne am Markt 5.',
      ], JSON_THROW_ON_ERROR))),
    );

    $runner = $this->container->get(AgentAttemptRunner::class);
    $this->assertTrue($runner->wake($dupCheckId));

    // Outgoing model payload must expose run-local handle and never raw nid.
    $this->assertCount(2, $this->outgoing);
    $secondRequest = $this->outgoing[1]['body'];
    $this->assertStringContainsString('candidate_1', $secondRequest);
    $this->assertStringNotContainsString('"nid"', $secondRequest);

    $store = $this->container->get(ProposalStore::class);
    $open = $store->findOpen((int) $incoming->id(), ProposalStore::DUPLICATE_CAPABILITY);
    $this->assertNotNull($open);
    $this->assertSame((int) $original->id(), $open['target_nid']);
    $this->assertSame('201-2026', $open['target_report_number']);
    $this->assertNull($open['proposed_category']);

    // Rejecting blocks the same target report from future candidate lists.
    $actor = new EventActor(ActorKind::Person, (int) $this->operator->id(), Affiliation::CityAdministration);
    $saveState = $store->reportSaveState((int) $incoming->id());
    $this->assertTrue($this->records->decideProposal($open['id'], ProposalEnd::Rejected, $actor, [], rejection: $saveState));
    $this->assertTrue($store->isTargetBlocked((int) $incoming->id(), (int) $original->id(), ProposalStore::DUPLICATE_CAPABILITY));
    $this->assertSame([], $this->container->get(AgentDuplicateCandidates::class)->candidates($incoming, (int) $this->city->id()));

    // Undo reopens and restores candidate eligibility.
    $this->assertTrue($this->records->undoRejection($open['id'], $actor, []));
    $this->assertFalse($store->isTargetBlocked((int) $incoming->id(), (int) $original->id(), ProposalStore::DUPLICATE_CAPABILITY));
    $this->assertNotNull($store->findOpen((int) $incoming->id(), ProposalStore::DUPLICATE_CAPABILITY));

    // Disabling the city withdraws both category and duplicate proposals.
    $this->settings->disable((int) $this->city->id());
    $this->assertNull($store->findOpen((int) $incoming->id(), ProposalStore::DUPLICATE_CAPABILITY));
    $this->assertNull($store->findOpen((int) $incoming->id(), ProposalStore::CATEGORY_CAPABILITY));
  }

  /**
   * Skips LLM calls completely when a duplicate check has zero candidates.
   */
  public function testZeroCandidatesSkipsLlmAndMarksNotChecked(): void {
    $openStatus = $this->statusTerm('Open', 'open');
    $lonely = $this->geoReport('301-2026', 'Einzelne Meldung ohne Nachbarn.', 50.8000, 7.2000, $this->city, $openStatus);

    // Save hook must not even enqueue a duplicate check without candidates.
    $queued = $this->database->select('markaspot_agent_check', 'c')
      ->fields('c', ['id'])
      ->condition('nid', (int) $lonely->id())
      ->condition('capability', ProposalStore::DUPLICATE_CAPABILITY)
      ->execute()
      ->fetchCol();
    $this->assertSame([], $queued);

    // Even if a duplicate check is manually created, prepare() skips the LLM.
    $manualCheck = $this->records->createCheck(new CheckInput(
      (int) $lonely->id(),
      (int) $this->city->id(),
      ProposalStore::DUPLICATE_CAPABILITY,
      CheckTrigger::Published,
      (int) $this->source->id(),
      (int) $openStatus->id(),
      (int) $lonely->getRevisionId(),
      hash('sha256', 'Einzelne Meldung ohne Nachbarn.'),
      'dup-fixture.1',
      0,
      hash('sha256', 'duplicate:1'),
      $this->model(),
      [],
      reportNumber: '301-2026',
    ));

    $runner = $this->container->get(AgentAttemptRunner::class);
    $this->assertTrue($runner->wake($manualCheck));
    $this->assertCount(0, $this->outgoing);

    $row = $this->database->select('markaspot_agent_check', 'c')
      ->fields('c', ['state', 'result', 'reason'])
      ->condition('id', $manualCheck)
      ->execute()
      ->fetchAssoc();
    $this->assertSame(CheckState::NotChecked->value, $row['state']);
    $this->assertSame(CheckState::NotChecked->value, $row['result']);
    $this->assertSame(Cause::NoDuplicateCandidates->value, $row['reason']);
  }

  /**
   * Records a no-duplicate check outcome without opening a proposal.
   */
  public function testRecordResultNoDuplicateCreatesNoProposal(): void {
    $openStatus = $this->statusTerm('Open', 'open');
    $this->geoReport('401-2026', 'Defekte Laterne vor Haus 10.', 50.7374, 7.0982, $this->city, $openStatus);
    $other = $this->geoReport('402-2026', 'Defekte Laterne vor Haus 18.', 50.73745, 7.09825, $this->city, $openStatus);

    $checkId = (int) $this->database->select('markaspot_agent_check', 'c')
      ->fields('c', ['id'])
      ->condition('nid', (int) $other->id())
      ->condition('capability', ProposalStore::DUPLICATE_CAPABILITY)
      ->execute()
      ->fetchField();
    $this->assertGreaterThan(0, $checkId);

    $this->script(
      Transport::choice(Transport::call('read_report'), Transport::call('read_candidates')),
      Transport::choice(Transport::call('record_result', json_encode([
        'outcome' => 'kein Duplikat',
        'reason' => 'Die Meldungen betreffen unterschiedliche Hausnummern.',
      ], JSON_THROW_ON_ERROR))),
    );

    $this->assertTrue($this->container->get(AgentAttemptRunner::class)->wake($checkId));
    $row = $this->database->select('markaspot_agent_check', 'c')
      ->fields('c', ['state', 'result', 'result_sentence'])
      ->condition('id', $checkId)
      ->execute()
      ->fetchAssoc();
    $this->assertSame(CheckState::Matches->value, $row['state']);
    $this->assertSame('Die Meldungen betreffen unterschiedliche Hausnummern.', $row['result_sentence']);
    $this->assertNull($this->container->get(ProposalStore::class)->findOpen((int) $other->id(), ProposalStore::DUPLICATE_CAPABILITY));
  }

  /**
   * Prevents blind propose_duplicate and handle-shift TOCTOU mis-binding.
   */
  public function testProposeDuplicateBindsToReadCandidatesHandleNotFreshOrder(): void {
    $openStatus = $this->statusTerm('Open', 'open');
    $closedStatus = $this->statusTerm('Closed', 'closed');
    $first = $this->geoReport('501-2026', 'Schlagloch direkt vor Haus 1.', 50.73740, 7.09820, $this->city, $openStatus);
    $second = $this->geoReport('502-2026', 'Kaputte Bank vor Haus 9.', 50.73760, 7.09840, $this->city, $openStatus);
    $incoming = $this->geoReport('503-2026', 'Schlagloch vor Haus 1 erneut.', 50.73741, 7.09821, $this->city, $openStatus);

    $checkId = (int) $this->database->select('markaspot_agent_check', 'c')
      ->fields('c', ['id'])
      ->condition('nid', (int) $incoming->id())
      ->condition('capability', ProposalStore::DUPLICATE_CAPABILITY)
      ->execute()
      ->fetchField();
    $this->assertGreaterThan(0, $checkId);

    $attempt = $this->records->beginAttempt($checkId);
    $this->assertNotNull($attempt);
    $executor = $this->container->get(AgentTools::class)->tryBind($checkId, $attempt);
    $this->assertNotNull($executor);

    // Calling propose_duplicate before read_candidates must be refused.
    $blind = $executor('propose_duplicate', json_encode([
      'candidate' => 'candidate_1',
      'reason' => 'Blind guess without reading candidates.',
    ], JSON_THROW_ON_ERROR));
    $this->assertSame(['refusal' => ToolRefusal::IneligibleCandidate->value], $blind);

    // Read candidates: candidate_1 is $first (closer), candidate_2 is $second.
    $read = $executor('read_candidates', '{}');
    $this->assertCount(2, $read['candidates']);
    $this->assertSame('candidate_1', $read['candidates'][0]['candidate']);
    $this->assertSame('candidate_2', $read['candidates'][1]['candidate']);
    $this->assertNotSame((int) $first->id(), (int) $second->id());

    // Close $first before the model submits propose_duplicate("candidate_1").
    // Fresh order shifts $second into candidate_1; executor must still refuse.
    $first->set('field_status', $closedStatus->id())->save();
    $shifted = $executor('propose_duplicate', json_encode([
      'candidate' => 'candidate_1',
      'reason' => 'Gleiches Schlagloch vor Haus 1.',
    ], JSON_THROW_ON_ERROR));
    $this->assertSame(['refusal' => ToolRefusal::IneligibleCandidate->value], $shifted);
    $this->assertNull($this->container->get(ProposalStore::class)->findOpen((int) $incoming->id(), ProposalStore::DUPLICATE_CAPABILITY));
  }

  /**
   * Verifies target erasure, deletion, reviewed matches, and category saves.
   */
  public function testTargetErasureDeletionReviewedMatchesAndCategorySave(): void {
    $openStatus = $this->statusTerm('Open', 'open');
    $target = $this->geoReport('601-2026', 'Defekte Ampel am Bahnhof.', 50.73740, 7.09820, $this->city, $openStatus);
    $incoming = $this->geoReport('602-2026', 'Ampel am Bahnhof ausgefallen.', 50.73742, 7.09822, $this->city, $openStatus);

    $checkId = (int) $this->database->select('markaspot_agent_check', 'c')
      ->fields('c', ['id'])
      ->condition('nid', (int) $incoming->id())
      ->condition('capability', ProposalStore::DUPLICATE_CAPABILITY)
      ->execute()
      ->fetchField();
    $this->script(
      Transport::choice(Transport::call('read_report'), Transport::call('read_candidates')),
      Transport::choice(Transport::call('propose_duplicate', json_encode([
        'candidate' => 'candidate_1',
        'reason' => 'Beide Meldungen beschreiben die defekte Ampel am Bahnhof.',
      ], JSON_THROW_ON_ERROR))),
    );
    $this->assertTrue($this->container->get(AgentAttemptRunner::class)->wake($checkId));

    $store = $this->container->get(ProposalStore::class);
    $open = $store->findOpen((int) $incoming->id(), ProposalStore::DUPLICATE_CAPABILITY);
    $this->assertNotNull($open);

    // Category-only save on $incoming keeps duplicate proposal reasoning.
    $reloadedIncoming = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($incoming->id());
    $reloadedIncoming->set('field_category', $this->target->id())->save();
    $afterCategoryChange = $this->database->select('markaspot_agent_proposal', 'p')
      ->fields('p', ['open_slot', 'reasoning'])
      ->condition('id', $open['id'])
      ->execute()
      ->fetchAssoc();
    $this->assertSame('1', (string) $afterCategoryChange['open_slot']);
    $this->assertSame('Beide Meldungen beschreiben die defekte Ampel am Bahnhof.', $afterCategoryChange['reasoning']);

    // Already-reviewed markaspot_ai_duplicate_matches pair invalidates target.
    $this->database->insert('markaspot_ai_duplicate_matches')->fields([
      'source_nid' => min((int) $target->id(), (int) $incoming->id()),
      'match_nid' => max((int) $target->id(), (int) $incoming->id()),
      'similarity_score' => 0.92,
      'status' => 'rejected',
      'created' => 1000,
    ])->execute();
    $this->assertNull($this->container->get(AgentDuplicateCandidates::class)
      ->eligibleTarget($reloadedIncoming, (int) $this->city->id(), (int) $target->id()));
    $decisionInput = $store->decisionInput($open['id']);
    $this->assertNotNull($decisionInput);
    $this->assertSame(
      Cause::TargetUnavailable,
      $this->container->get(ProposalValidityInterface::class)->invalidCause($reloadedIncoming, (int) $this->city->id(), $decisionInput, NULL),
    );

    // Pending report erasure includes target report referenced by reasoning,
    // and anonymizeReport($target) clears the referencing proposal's reasoning.
    $archivedQuery = $this->database->select('node', 'n')->fields('n', ['nid'])->condition('n.nid', (int) $target->id());
    $this->assertSame([(int) $target->id()], $this->records->pendingReportErasure($archivedQuery, 0, 10));
    $this->records->anonymizeReport((int) $target->id());
    $afterAnon = $this->database->select('markaspot_agent_proposal', 'p')
      ->fields('p', ['reasoning'])
      ->condition('id', $open['id'])
      ->execute()
      ->fetchField();
    $this->assertNull($afterAnon);

    // Deleting target report closes the referencing open duplicate proposal and
    // scrubs target_nid, target_report_number, and duplicate event after data.
    $target->delete();
    $afterDelete = $this->database->select('markaspot_agent_proposal', 'p')
      ->fields('p', ['open_slot', 'end_kind', 'end_cause', 'target_nid', 'target_report_number', 'reasoning'])
      ->condition('id', $open['id'])
      ->execute()
      ->fetchAssoc();
    $this->assertNull($afterDelete['open_slot']);
    $this->assertSame(ProposalEnd::Withdrawn->value, $afterDelete['end_kind']);
    $this->assertSame(Cause::TargetUnavailable->value, $afterDelete['end_cause']);
    $this->assertNull($afterDelete['target_nid']);
    $this->assertNull($afterDelete['target_report_number']);
    $this->assertNull($afterDelete['reasoning']);

    $eventAfter = $this->database->select('markaspot_agent_event', 'e')
      ->fields('e', ['category_after', 'value_after_name'])
      ->condition('proposal_id', $open['id'])
      ->condition('capability', ProposalStore::DUPLICATE_CAPABILITY)
      ->execute()
      ->fetchAll();
    $this->assertNotEmpty($eventAfter);
    foreach ($eventAfter as $eventRow) {
      $this->assertNull($eventRow->category_after);
      $this->assertNull($eventRow->value_after_name);
    }

    // A duplicate different_city event stores a destination group ID in
    // category_after and must never be treated as an orphaned report ID.
    $destGroupId = 999999;
    $this->database->insert('markaspot_agent_event')->fields([
      'recorded_at' => 1000,
      'root_jurisdiction' => (int) $this->city->id(),
      'nid' => (int) $incoming->id(),
      'capability' => ProposalStore::DUPLICATE_CAPABILITY,
      'kind' => EventKind::Obsolete->value,
      'actor_kind' => ActorKind::System->value,
      'category_after' => $destGroupId,
      'value_after_name' => 'Other city',
      'cause' => Cause::DifferentCity->value,
    ])->execute();
    $this->assertNotContains($destGroupId, $this->records->orphanedReports());
    $this->records->deleteReport($destGroupId);
    $retainedCity = $this->database->select('markaspot_agent_event', 'e')
      ->fields('e', ['category_after'])
      ->condition('nid', (int) $incoming->id())
      ->condition('kind', EventKind::Obsolete->value)
      ->condition('cause', Cause::DifferentCity->value)
      ->execute()
      ->fetchField();
    $this->assertSame((string) $destGroupId, (string) $retainedCity);
  }

  /**
   * Creates a service_status term with an Open311 mapping.
   */
  private function statusTerm(string $name, string $mapping): Term {
    $term = Term::create([
      'vid' => 'service_status',
      'name' => $name,
      'status' => 1,
      'field_jurisdiction' => $this->city->id(),
      'field_open311_mapping' => $mapping,
    ]);
    $term->save();
    return $term;
  }

  /**
   * Creates a service request report with coordinates and status.
   */
  private function geoReport(
    string $number,
    string $body,
    float $lat,
    float $lng,
    Group $city,
    Term $status,
    bool $published = TRUE,
  ): NodeInterface {
    $node = $this->container->get('entity_type.manager')->getStorage('node')->create([
      'type' => 'service_request',
      'title' => "#$number Test",
      'body' => ['value' => $body, 'format' => 'plain_text'],
      'request_id' => $number,
      'uid' => $this->operator->id(),
      'status' => $published,
      'field_category' => $this->source->id(),
      'field_status' => $status->id(),
      'field_jurisdiction' => $city->id(),
      'field_geolocation' => ['lat' => $lat, 'lng' => $lng],
      'changed' => 1000,
    ]);
    $node->save();
    $loaded = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($node->id());
    $this->assertInstanceOf(NodeInterface::class, $loaded);
    return $loaded;
  }

}
