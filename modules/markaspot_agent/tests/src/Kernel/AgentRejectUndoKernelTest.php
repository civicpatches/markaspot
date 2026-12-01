<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\markaspot_agent\AgentSettings;
use Drupal\markaspot_agent\Enum\CityState;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Exercises scoped rejection, undo, retained blocks and decision events.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentRejectUndoKernelTest extends AgentProposalDecisionTestBase {

  /**
   * Whether the fixture must bypass the product's mandatory revision policy.
   */
  private bool $saveWithoutRevision = FALSE;

  /**
   * Requires a cookie, a valid CSRF header and both product edit grants.
   */
  public function testDecisionAccess(): void {
    $this->seedProposal();
    $this->assertFalse($this->report->access('update', $this->moderatorB));
    $this->assertTrue($this->report->access('update', $this->contractor));
    $this->assertFalse($this->report->get('field_category')->access('edit', $this->contractor));
    $denied = [
      [NULL, 'valid'],
      [$this->moderatorA, 'missing'],
      [$this->moderatorA, 'wrong'],
    ];
    foreach (['reject', 'undo'] as $decision) {
      foreach ($denied as [$actor, $csrf]) {
        [$response] = $this->postDecision($decision, $actor, $csrf);
        $this->assertSame(403, $response->getStatusCode());
      }
      foreach ([$this->moderatorB, $this->contractor] as $actor) {
        [$response, $document] = $this->postDecision($decision, $actor);
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(['error' => 'not_found'], $document);
      }
      foreach ([[$this->otherCity, $this->proposal], [$this->city, $this->proposal + 100]] as [$city, $proposal]) {
        [$response] = $this->postDecision($decision, $this->operator, root: $city, proposal: $proposal);
        $this->assertSame(404, $response->getStatusCode());
      }
    }

    $this->assertOpen();
    $this->report = $this->report('Report in another city', root: $this->otherCity);
    $this->proposal = $this->propose($this->report);
    [$response] = $this->postDecision('reject', $this->operator);
    $this->assertSame(404, $response->getStatusCode());
    $this->assertOpen();
  }

  /**
   * A language prefix preserves the JSON and cache policy on both routes.
   */
  public function testLanguagePrefixedDecisions(): void {
    $this->installConfig(['language']);
    ConfigurableLanguage::createFromLangcode('de')->save();
    $this->config('language.negotiation')->set('url.prefixes.de', 'de')->save();
    $this->container->get('kernel')->rebuildContainer();
    $this->container->get('router.builder')->rebuild();
    $this->seedProposal();

    foreach (['reject' => 'rejected', 'undo' => 'open'] as $decision => $state) {
      [$response, $document] = $this->postDecision($decision, $this->moderatorA, 'missing', prefix: '/de');
      $this->assertSame(403, $response->getStatusCode());
      $this->assertSame(['error' => 'forbidden'], $document);
      [$response, $document] = $this->postDecision($decision, $this->moderatorA, prefix: '/de');
      $this->assertSame(200, $response->getStatusCode());
      $this->assertSame(['proposal' => $this->proposal, 'state' => $state], $document);
    }
  }

  /**
   * Changes the signs and count for all eligible readers in both directions.
   */
  public function testRejectAndUndoSameProposal(): void {
    $this->seedProposal();
    $revision = $this->report->getRevisionId();
    $nid = (int) $this->report->id();
    $store = $this->container->get(ProposalStore::class);
    $this->assertDelivered(TRUE);
    $this->assertDecisionState('reject', 'rejected');
    $rejected = $this->proposalRow();
    $this->assertSame((int) $this->moderatorA->id(), (int) $rejected['end_actor_id']);
    $this->assertGreaterThan(0, (int) $rejected['ended_at']);
    $this->assertSame((int) $revision, (int) $rejected['rejection_revision']);
    $this->assertSame((int) $revision, (int) $rejected['rejection_latest_revision']);
    $this->assertTrue($store->isTargetBlocked($nid, (int) $this->target->id(), 'category'));
    $this->assertDelivered(FALSE);
    $this->assertDelivered(FALSE, $this->operator);
    $this->assertRefusal('not_open', 'reject', $this->operator);
    $this->assertRefusal('not_rejecting_actor', actor: $this->operator);

    $this->assertDecisionState('undo', 'open');
    $restored = $this->proposalRow();
    $this->assertNull($restored['ended_at']);
    $this->assertNull($restored['end_actor_id']);
    $this->assertFalse($store->isTargetBlocked($nid, (int) $this->target->id(), 'category'));
    $this->assertDelivered(TRUE);
    $this->assertDelivered(TRUE, $this->operator);
    $events = array_values(array_filter($this->events(), fn (array $event): bool => (int) $event['proposal_id'] === $this->proposal));
    $this->assertSame(['proposed', 'rejected', 'rejection_undone'], array_column($events, 'kind'));
    foreach (array_slice($events, 1) as $event) {
      $this->assertSame('person', $event['actor_kind']);
      $this->assertSame((int) $this->moderatorA->id(), (int) $event['actor_id']);
      $this->assertSame('office', $event['affiliation']);
      $this->assertSame((int) $this->officeA->id(), (int) $event['affiliation_office_id']);
      $this->assertNull($event['revision_id']);
    }
    $this->assertSame((int) $rejected['ended_at'], (int) $events[1]['recorded_at']);
    $current = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($nid);
    $this->assertSame($revision, $current->getRevisionId());
    $this->assertRefusal('not_rejected');
  }

  /**
   * An edit and a return to the rejected basis never restores undo.
   */
  #[DataProvider('interveningEdits')]
  public function testReportEditBlocksUndo(string $field, bool $restore): void {
    $this->seedProposal();
    $this->assertDecisionState('reject', 'rejected', $this->operator);
    $original = $this->report->get($field)->getValue();
    $this->container->get('current_user')->setAccount($this->operator);
    $this->report->set($field, $field === 'body' ? ['value' => 'Edited text', 'format' => 'plain_text'] : $this->third->id())->save();
    if ($restore) {
      $this->report->set($field, $original)->save();
    }
    $this->assertSame(1, (int) $this->proposalRow()['rejection_changed']);
    $this->assertRefusal('report_changed', actor: $this->operator);
  }

  /**
   * Supplies text and category edits after rejection.
   */
  public static function interveningEdits(): iterable {
    yield 'category and back' => ['field_category', TRUE];
    yield 'text change' => ['body', FALSE];
    yield 'text and back' => ['body', TRUE];
  }

  /**
   * A retained edit blocks undo even when the save marker could not be written.
   */
  public function testUndoChecksRevisionsAfterMarkerWriteFails(): void {
    $this->seedProposal();
    $this->assertDecisionState('reject', 'rejected');
    $original = $this->report->get('body')->getValue();
    $this->database->query('ALTER TABLE {markaspot_agent_proposal} ADD CONSTRAINT fixture_rejection_marker CHECK (rejection_changed = 0)');
    try {
      $this->withCookieAccount(function (): void {
        $this->report->setNewRevision(TRUE);
        $this->report->set('body', ['value' => 'Intervening edit', 'format' => 'plain_text'])->save();
      });
      $edited = $this->assertStoredCategory($this->source);
      $this->assertSame('Intervening edit', $edited->get('body')->value);
      $this->assertGreaterThan((int) $this->proposalRow()['rejection_revision'], (int) $edited->getRevisionId());
      $this->withCookieAccount(function () use ($original): void {
        $this->report->setNewRevision(TRUE);
        $this->report->set('body', $original)->save();
      });
    }
    finally {
      $this->database->query('ALTER TABLE {markaspot_agent_proposal} DROP CONSTRAINT fixture_rejection_marker');
    }
    $this->assertSame($original, $this->assertStoredCategory($this->source)->get('body')->getValue());
    $this->assertSame(0, (int) $this->proposalRow()['rejection_changed']);
    $this->assertRefusal('report_changed');
  }

  /**
   * A status-only save blocks undo with or without a new revision.
   */
  #[DataProvider('statusRevisionModes')]
  public function testStatusSaveAfterRejection(bool $newRevision): void {
    $this->seedProposal();
    $status = Term::create(['vid' => 'service_status', 'name' => 'In progress', 'field_open311_mapping' => 'open']);
    $status->save();
    $this->assertDecisionState('reject', 'rejected');
    $rejected = $this->proposalRow();
    $this->saveWithoutRevision = !$newRevision;
    $this->withCookieAccount(function () use ($newRevision, $status): void {
      $this->report->setNewRevision($newRevision);
      $now = $this->container->get('datetime.time')->getCurrentTime();
      if ($newRevision) {
        $this->report->setRevisionCreationTime($now);
      }
      $this->report->setChangedTime($now);
      $this->report->set('field_status', $status->id())->save();
    });
    $saved = $this->assertStoredCategory($this->source);
    $this->assertSame($status->id(), $saved->get('field_status')->target_id);
    $this->assertSame(1, (int) $this->proposalRow()['rejection_changed']);
    if ($newRevision) {
      $this->assertGreaterThan((int) $rejected['rejection_revision'], (int) $saved->getRevisionId());
    }
    else {
      $this->assertSame((int) $rejected['rejection_revision'], (int) $saved->getRevisionId());
      $this->assertGreaterThan((int) $rejected['rejection_report_changed'], (int) $saved->getChangedTime());
    }
    $this->assertRefusal('report_changed');
  }

  /**
   * A deleted revision of another report has no bearing on immediate undo.
   */
  public function testUnrelatedRevisionDeletionDoesNotBlockUndo(): void {
    $this->seedProposal();
    $other = $this->report('Unrelated report', $this->officeA);
    $oldRevision = $other->getRevisionId();
    $other->setNewRevision(TRUE);
    $other->save();
    $pending = clone $this->report;
    $pending->setNewRevision(TRUE);
    $pending->isDefaultRevision(FALSE);
    $pending->save();
    $this->assertDecisionState('reject', 'rejected');
    $this->container->get('entity_type.manager')->getStorage('node')->deleteRevision($oldRevision);
    $this->assertDecisionState('undo', 'open');
  }

  /**
   * Only a pending revision saved after rejection changes the snapshot.
   */
  public function testPendingRevisionsAreBoundedByRejection(): void {
    $this->seedProposal();
    $draft = clone $this->report;
    $draft->setNewRevision(TRUE);
    $draft->isDefaultRevision(FALSE);
    $draft->set('body', ['value' => 'A pending change', 'format' => 'plain_text'])->save();
    $this->assertDecisionState('reject', 'rejected');
    $rejected = $this->proposalRow();
    $this->assertSame((int) $this->report->getRevisionId(), (int) $rejected['rejection_revision']);
    $this->assertSame((int) $draft->getRevisionId(), (int) $rejected['rejection_latest_revision']);
    $this->assertDecisionState('undo', 'open');
    $this->assertDecisionState('reject', 'rejected');
    $draft->setNewRevision(TRUE);
    $draft->save();
    $this->assertGreaterThan((int) $rejected['rejection_latest_revision'], (int) $draft->getRevisionId());
    $this->assertSame(0, (int) $this->proposalRow()['rejection_changed']);
    $this->assertRefusal('report_changed');
  }

  /**
   * Selects whether the status change creates a revision.
   */
  public static function statusRevisionModes(): iterable {
    yield 'in-place save' => [FALSE];
    yield 'new revision' => [TRUE];
  }

  /**
   * Forces the in-place fixture after the normal product revision policy.
   */
  #[Hook('entity_presave', order: Order::Last)]
  public function overwriteRevisionInPlace(EntityInterface $node): void {
    if ($this->saveWithoutRevision && $node instanceof NodeInterface && $node->id() === $this->report->id()) {
      $node->setNewRevision(FALSE);
    }
  }

  /**
   * Decisions do not depend on operational gates that apply to attempts.
   */
  #[DataProvider('operationalStates')]
  public function testDecisionsWhileWorkCannotRun(CityState $state): void {
    $this->seedProposal();
    $city = (int) $this->city->id();
    $settings = $this->container->get(AgentSettings::class);
    match ($state) {
      CityState::Stopped => $settings->stop($city, $this->operator),
      CityState::DailyLimit => $this->database->update('markaspot_agent_city')
        ->fields(['limit_until' => $this->container->get('datetime.time')->getCurrentTime() + 3600])
        ->condition('gid', $city)->execute(),
      CityState::AiOff => $this->withCookieAccount(
        fn () => $this->city->set('field_nuxt_config', '{"features":{"aiProcessing":false}}')->save(),
      ),
      CityState::Paused => $this->database->update('markaspot_agent_install')
        ->fields(['paused_since' => 1000])->condition('id', 1)->execute(),
      default => $this->fail('Unexpected state fixture.'),
    };
    $this->assertSame($state, $settings->cityState($city)['state']);
    $this->assertDecisionState('reject', 'rejected');
    $this->assertDecisionState('undo', 'open');
  }

  /**
   * Supplies enabled cities with a temporarily blocked attempt path.
   */
  public static function operationalStates(): iterable {
    foreach ([CityState::Stopped, CityState::DailyLimit, CityState::AiOff, CityState::Paused] as $state) {
      yield $state->value => [$state];
    }
  }

  /**
   * Disablement closes open proposals and prevents restoring a rejection.
   */
  public function testDisableClosesProposalsAndBlocksUndo(): void {
    $this->seedProposal();
    $this->assertDecisionState('reject', 'rejected');
    $other = $this->propose($this->report('Second report', $this->officeA));
    $settings = $this->container->get(AgentSettings::class);
    $this->assertTrue($settings->disable((int) $this->city->id()));
    $this->assertRefusal('city_disabled');
    $this->proposal = $other;
    $this->assertSame('operator_disabled', $this->proposalRow()['end_cause']);
    $this->assertRefusal('not_open', 'reject');
  }

}
