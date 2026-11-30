<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\markaspot_agent\Record\ValueSnapshot;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies one proposal end and the corresponding stale check outcome.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentSavePrecedenceKernelTest extends AgentSaveTriggerTestBase {

  /**
   * Whether the fixture should fail after the agent save step.
   */
  private bool $rejectSave = FALSE;

  /**
   * Whether both agent transitions were present before that failure.
   */
  private bool $sawAgentWrites = FALSE;

  /**
   * A check whose proposal is opened after the outer presave capture.
   */
  private ?int $openDuringUpdate = NULL;

  /**
   * Compares each bundled save with the contracted ordering.
   */
  #[DataProvider('changes')]
  public function testSavePrecedence(string $category, bool $human, bool $publish, string $area, bool $closed, string $end, ?string $cause, string $superseded, bool $replacement): void {
    $this->startCity();
    $report = $this->newReport();
    $report->save();
    $this->report = $this->stored($report);
    $this->proposal = $this->propose($this->report);
    $destination = match ($area) {
      'other' => $this->otherCity,
      'restricted' => $this->area('Restricted area', $this->city),
      default => $this->city,
    };
    if ($area === 'restricted') {
      $destination->set('field_visibility', 'authenticated')->save();
    }
    $category = match ($category) {
      'target' => $this->target,
      'third' => $this->third,
      default => $this->source,
    };
    $changes = function () use ($category, $publish, $destination, $closed): void {
      $this->report->set('field_category', $category->id());
      $this->report->set('body', ['value' => 'Text B', 'format' => 'plain_text']);
      $this->report->set('field_jurisdiction', $destination->id());
      $this->report->set('field_status', $this->productStatus($closed ? 'closed' : 'open'));
      $this->report->set('status', $publish);
      $this->report->save();
    };
    if ($human) {
      $this->container->get('request_stack')->pop();
      $this->withCookieAccount($changes);
    }
    else {
      $changes();
    }

    $decisions = $this->decisionEvents();
    $this->assertCount(1, $decisions);
    $event = $decisions[0];
    $this->assertSame($this->proposal, (int) $event['proposal_id']);
    $this->assertSame($end, $event['kind']);
    $this->assertSame($cause, $event['cause']);
    $this->assertSame($human ? 'person' : 'system', $event['actor_kind']);
    $this->assertNotNull($event['revision_id']);
    $this->assertNull($this->proposalRow()['open_slot']);
    if ($cause === 'different_city') {
      $this->assertSame((int) $this->city->id(), (int) $event['root_jurisdiction']);
      $this->assertSame((int) $this->city->id(), (int) $event['category_before']);
      $this->assertSame((int) $destination->id(), (int) $event['category_after']);
    }
    $checks = $this->checks($this->report);
    $this->assertCount($replacement ? 2 : 1, $checks);
    $this->assertSame($superseded, $checks[0]['superseded_cause']);
    $this->assertSame('proposal_open', $checks[0]['result']);
    if ($replacement) {
      $this->assertSame((int) $category->id(), (int) $checks[1]['seen_category']);
      $this->assertSame((int) $this->report->get('field_status')->target_id, (int) $checks[1]['seen_status']);
      $this->assertSame('text_changed', $checks[1]['trigger_code']);
    }
  }

  /**
   * Provides simultaneous category, text, publication, area and status edits.
   *
   * @return array<string, array{string, bool, bool, string, bool, string, ?string, string, bool}>
   *   Save inputs and expected event, cause, supersession and replacement.
   */
  public static function changes(): array {
    return [
      'accept beats unpublish and close' => [
        'target', TRUE, FALSE, 'same', TRUE, 'accepted', NULL, 'category_changed', FALSE,
      ],
      'manual category and text' => ['third', TRUE, TRUE, 'same', FALSE, 'set_manually', NULL, 'category_changed', TRUE],
      'automatic category beats city and unpublish' => [
        'target', FALSE, FALSE, 'other', TRUE, 'obsolete', 'category_changed_automatically', 'category_changed', FALSE,
      ],
      'city beats unpublish' => [
        'same', FALSE, FALSE, 'other', TRUE, 'obsolete', 'different_city', 'different_city', FALSE,
      ],
      'unpublish beats close' => ['same', FALSE, FALSE, 'same', TRUE, 'obsolete', 'unpublished', 'unpublished', FALSE],
      'visibility beats close' => [
        'same', FALSE, TRUE, 'restricted', TRUE, 'obsolete', 'no_longer_visible', 'no_longer_visible', FALSE,
      ],
      'close beats text' => ['same', FALSE, TRUE, 'same', TRUE, 'obsolete', 'report_closed', 'report_closed', FALSE],
      'text makes a replacement' => [
        'same', FALSE, TRUE, 'same', FALSE, 'obsolete', 'text_changed', 'text_changed', TRUE,
      ],
    ];
  }

  /**
   * A city move with unchanged text ends work and creates no new check.
   */
  public function testCityMoveAloneEndsWork(): void {
    $this->startCity();
    $this->report = $this->newReport();
    $this->report->save();
    $this->report = $this->stored($this->report);
    $this->proposal = $this->propose($this->report);
    $this->report->set('field_jurisdiction', $this->otherCity->id())->save();
    $this->assertSame('different_city', $this->proposalRow()['end_cause']);
    $this->assertSame(['different_city'], array_column($this->checks($this->report), 'superseded_cause'));
    $this->assertCount(1, $this->decisionEvents());
  }

  /**
   * A city that starts after the move cannot inherit the publication trigger.
   */
  public function testPublicationDoesNotTransferToAnotherCity(): void {
    $this->startCity();
    $report = $this->newReport();
    $report->save();
    $this->stored($report)->set('field_jurisdiction', $this->otherCity->id())->save();
    $this->assertTrue($this->settings->disable((int) $this->city->id()));
    $this->otherCity->set('field_nuxt_config', '{"features":{"aiProcessing":true}}')->save();
    $destination = (int) $this->otherCity->id();
    $this->assertTrue($this->settings->enable($destination, 12345));
    $this->assertTrue($this->settings->start($destination, $this->operator));
    $this->assertTrue($this->settings->participates($destination));

    $checks = $this->checks($report);
    $this->assertCount(1, $checks);
    $this->assertSame('different_city', $checks[0]['superseded_cause']);
    $moved = $this->stored($report);
    $this->assertSame($destination, (int) $moved->get('field_jurisdiction')->target_id);
    $moved->set('body', ['value' => 'Text after destination start', 'format' => 'plain_text'])->save();
    $this->assertSame($checks, $this->checks($report));
  }

  /**
   * Finds and ends a proposal opened after the presave capture.
   */
  public function testProposalOpenedAfterCaptureStillEnds(): void {
    $this->startCity();
    $this->report = $this->newReport();
    $this->report->save();
    $this->report = $this->stored($this->report);
    $this->openDuringUpdate = (int) $this->checks($this->report)[0]['id'];
    $this->container->get('request_stack')->pop();
    $this->withCookieAccount(function (): void {
      $this->report->set('field_category', $this->target->id())->save();
    });
    $this->assertDecision('accepted', (int) $this->operator->id());
    $this->assertSame(['category_changed'], array_column($this->checks($this->report), 'superseded_cause'));
  }

  /**
   * Simulates a proposal becoming open between capture and reconciliation.
   *
   * @param \Drupal\node\NodeInterface[] $reports
   *   The newly loaded reports.
   */
  #[Hook('node_load')]
  public function openAfterCapture(array $reports): void {
    if ($this->openDuringUpdate === NULL) {
      return;
    }
    $report = $reports[$this->report->id()] ?? NULL;
    if (!$report instanceof NodeInterface || (int) $report->get('field_category')->target_id !== (int) $this->target->id()) {
      return;
    }
    $check = $this->openDuringUpdate;
    $this->openDuringUpdate = NULL;
    $proposal = $this->records->openProposal(
      $check,
      new ValueSnapshot((int) $this->source->id(), $this->source->getName()),
      new ValueSnapshot((int) $this->target->id(), $this->target->getName()),
      [],
    );
    $this->assertNotNull($proposal);
    $this->proposal = $proposal;
  }

  /**
   * Rolls back the proposal, supersession and replacement together.
   */
  public function testOuterRollbackLeavesAllAgentRecordsUnchanged(): void {
    $this->startCity();
    $this->report = $this->newReport();
    $this->report->save();
    $this->report = $this->stored($this->report);
    $this->proposal = $this->propose($this->report);
    $checks = $this->checks($this->report);
    $events = $this->events();
    $this->rejectSave = TRUE;
    try {
      $this->report->set('body', ['value' => 'Text B', 'format' => 'plain_text'])->save();
      $this->fail('The fixture should reject the product save.');
    }
    catch (EntityStorageException $exception) {
      $this->assertSame('Fixture rejects after the agent step.', $exception->getMessage());
    }
    $this->assertTrue($this->sawAgentWrites);
    $this->assertSame('Text A', $this->stored($this->report)->get('body')->value);
    $this->assertSame($checks, $this->checks($this->report));
    $this->assertSame($events, $this->events());
    $this->assertOpen();
  }

  /**
   * Rejects after the real agent transitions have been written.
   */
  #[Hook('entity_update')]
  public function rejectAfterAgent(EntityInterface $entity): void {
    if ($this->rejectSave && $entity instanceof NodeInterface && $entity->id() === $this->report->id() && !_markaspot_group_is_syncing()) {
      $this->sawAgentWrites = count($this->checks($entity)) === 2 && $this->proposalRow()['end_cause'] === 'text_changed';
      throw new EntityStorageException('Fixture rejects after the agent step.');
    }
  }

}
