<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\group\Entity\Group as Workspace;
use Drupal\markaspot_agent\AgentDashboardAccess;
use Drupal\markaspot_agent\AgentSettings;
use Drupal\markaspot_agent\Enum\Affiliation;
use Drupal\markaspot_agent\Enum\ActorKind;
use Drupal\markaspot_agent\Enum\ProposalEnd;
use Drupal\markaspot_agent\Hook\AgentHooks;
use Drupal\markaspot_agent\Record\EventActor;
use Drupal\markaspot_agent\Record\ValueSnapshot;
use Drupal\node\Entity\Node;
use Drupal\taxonomy\Entity\Term;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies field-line access, actor disclosure and monotonic expiry.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentFieldLineDisclosureKernelTest extends AgentDashboardTestBase {

  /**
   * Actor whose label the fixture denies.
   */
  private ?int $deniedLabel = NULL;

  /**
   * Whether the fixture overwrites the default revision in place.
   */
  private bool $overwriteRevision = FALSE;

  /**
   * Projects names only when the assignment field and shared area allow them.
   */
  public function testActorNameAndReasonAreReaderSpecific(): void {
    $report = $this->seedDashboardProposal();
    $source = ['id' => (int) $this->source->id(), 'name' => $this->source->getName()];
    $target = ['id' => (int) $this->target->id(), 'name' => $this->target->getName()];
    $this->assertDecisionState('reject', 'rejected');
    $actor = $this->moderatorA;
    $this->assertTrue($report->get('field_assignee')->access('view', $actor));
    $this->assertFalse($report->get('field_assignee')->access('view', $this->moderatorB));
    $result = $this->dashboard($report, $actor);
    $this->assertNull($result['card']);
    $line = $result['line'];
    $time = $this->proposalRow()['ended_at'];
    $this->assertSame([
      'source' => $source,
      'target' => $target,
      'end' => 'abgelehnt',
      'endedAt' => gmdate('Y-m-d\TH:i:s\Z', (int) $time),
      'who' => $actor->getDisplayName(),
      'reason' => self::REASON,
    ], $line);
    $limited = $line;
    $limited['who'] = 'Office A';
    unset($limited['reason']);
    $this->assertSame(['card' => NULL, 'line' => $limited], $this->dashboard($report, $this->moderatorB));

    $this->source->setName('Renamed source')->save();
    $this->target->setName('Renamed target')->save();
    $actor->setUsername('account@example.invalid')->save();
    $line['who'] = 'Office A';
    $this->assertSame($line, $this->dashboard($report, $actor)['line']);

    $this->withFixtureRequest(function () use ($actor): void {
      $this->officeA->removeMember($actor);
      $actor->delete();
    });
    $limited['who'] = 'ehemaliges Konto';
    $this->assertSame($limited, $this->dashboard($report, $this->moderatorB)['line']);
    $this->container->get('database')->update('markaspot_agent_proposal')
      ->fields(['end_actor_id' => NULL])->condition('id', $this->proposal)->execute();
    $this->assertSame($limited, $this->dashboard($report, $this->moderatorB)['line']);
  }

  /**
   * Requires a shared area even for a product account-label exception.
   */
  public function testSharedAreaIsRequiredEvenForEditorialReader(): void {
    $report = $this->seedDashboardProposal();
    $foreign = $this->dashboardAccount('Foreign editor', 'editorial_board');
    $this->joinArea($this->otherCity, $foreign, ['jur-editorial']);
    $reader = $this->dashboardAccount('Local editor', 'editorial_board');
    $this->joinArea($this->city, $reader, ['jur-editorial']);
    $this->assertTrue($report->get('field_assignee')->access('view', $reader));
    $this->assertTrue($foreign->access('view label', $reader));
    $this->assertTrue($this->records->decideProposal(
      $this->proposal,
      ProposalEnd::Rejected,
      new EventActor(ActorKind::Person, (int) $foreign->id(), Affiliation::Other),
      [],
      lineRevision: (int) $report->getRevisionId(),
    ));
    $this->assertSame('andere', $this->dashboard($report, $reader)['line']['who']);
  }

  /**
   * Keeps legacy child office memberships out of unrelated sibling scopes.
   */
  public function testLegacyChildOfficeDoesNotShareSiblingArea(): void {
    $child = $this->dashboardArea('Child area', $this->city);
    $sibling = $this->dashboardArea('Sibling area', $this->city);
    $office = Workspace::create([
      'type' => 'org',
      'label' => 'Legacy child office',
      'uid' => 1,
      'status' => TRUE,
      'field_jurisdiction' => $this->city->id(),
    ]);
    $this->withFixtureRequest($office->save(...));
    // Product writes normalize the parent. Imported office rows can still
    // point to a child and lack the derived root membership.
    $this->database->update('group__field_jurisdiction')
      ->fields(['field_jurisdiction_target_id' => $child->id()])
      ->condition('entity_id', $office->id())->execute();
    $entities = $this->container->get('entity_type.manager');
    $office = $entities->getStorage('group')->loadUnchanged($office->id());
    $person = $this->dashboardAccount('Legacy child office worker', 'moderator');
    $this->joinArea($office, $person, ['org-moderator']);
    $relationships = $entities->getStorage('group_relationship');
    $derived = $relationships->loadByProperties([
      'gid' => $this->city->id(),
      'entity_id' => $person->id(),
      'plugin_id' => 'group_membership',
    ]);
    $this->withFixtureRequest(fn () => $relationships->delete($derived));
    $relationships->resetCache();
    $this->container->get('cache.group_memberships_chained')->deleteAll();
    $reader = $this->dashboardAccount('Sibling moderator', 'moderator');
    $this->joinArea($sibling, $reader, ['jur-moderator']);
    $report = $this->report('Sibling report', $this->officeA, $sibling);
    $proposal = $this->propose($report);
    $this->assertContains((int) $sibling->id(), _markaspot_group_account_scope_jurisdiction_ids((int) $person->id()));
    $this->assertSame([], array_intersect(
      _markaspot_group_private_field_scope_jurisdiction_ids($person),
      _markaspot_group_private_field_scope_jurisdiction_ids($reader),
    ));
    $this->assertTrue($report->get('field_assignee')->access('view', $reader));
    $this->assertTrue($person->access('view label', $reader));
    $actor = new EventActor(
      ActorKind::Person, (int) $person->id(), Affiliation::Office,
      new ValueSnapshot((int) $office->id(), (string) $office->label()),
    );
    $this->assertTrue($this->records->decideProposal(
      $proposal, ProposalEnd::Rejected, $actor, [(int) $office->id()],
      lineRevision: (int) $report->getRevisionId(),
    ));
    $this->assertSame('Legacy child office', $this->dashboard($report, $reader)['line']['who']);
  }

  /**
   * A denied account label falls back to the office within the same area.
   */
  public function testLabelAccessIsRequiredEvenWithAssignmentFieldAccess(): void {
    $report = $this->seedDashboardProposal();
    $this->assertDecisionState('reject', 'rejected');
    $reader = $this->dashboardAccount('Local editor', 'editorial_board');
    $this->joinArea($this->city, $reader, ['jur-editorial']);
    $this->assertTrue($report->get('field_assignee')->access('view', $reader));
    $this->assertSame($this->moderatorA->getDisplayName(), $this->dashboard($report, $reader)['line']['who']);
    $this->deniedLabel = (int) $this->moderatorA->id();
    $this->container->get('entity_type.manager')->getAccessControlHandler('user')->resetCache();
    $this->assertFalse($this->moderatorA->access('view label', $reader));
    $this->assertSame('Office A', $this->dashboard($report, $reader)['line']['who']);
  }

  /**
   * Denies the fixture's account label independently of report field access.
   */
  #[Hook('user_access')]
  public function denyLabel(UserInterface $account, string $operation): AccessResult {
    return AccessResult::forbiddenIf($operation === 'view label' && (int) $account->id() === $this->deniedLabel);
  }

  /**
   * An unrelated save preserves the line. Value reversals cannot restore it.
   */
  public function testLineExpiresAfterCategoryOrTextChange(): void {
    $report = $this->seedDashboardProposal();
    $this->assertDecisionState('reject', 'rejected');
    $this->assertNotNull($this->dashboard($report, $this->moderatorB)['line']);
    $status = Term::create(['vid' => 'service_status', 'name' => 'In progress', 'field_open311_mapping' => 'open']);
    $status->save();
    $revision = (int) $report->getRevisionId();
    $this->container->get('current_user')->setAccount($this->operator);
    $report->setNewRevision(TRUE);
    $report->set('field_status', $status->id())->save();
    $this->assertGreaterThan($revision, (int) $report->getRevisionId());
    $this->assertSame((int) $report->getRevisionId(), (int) $this->proposalRow()['field_line_revision']);
    $this->assertNotNull($this->dashboard($report, $this->moderatorB)['line']);
    foreach ([$this->target->id(), $this->source->id()] as $category) {
      $this->container->get('current_user')->setAccount($this->operator);
      $report = Node::load($report->id());
      $report->set('field_category', $category)->save();
      $this->assertSame(self::EMPTY_DOCUMENT, $this->dashboard($report, $this->moderatorB));
      $this->assertNull($this->proposalRow()['end_actor_id']);
    }
    $this->assertSame((int) $this->moderatorA->id(), (int) $this->decisionEvents()[0]['actor_id']);

    $report = $this->seedDashboardProposal();
    $this->assertDecisionState('reject', 'rejected');
    $this->assertNotNull($this->dashboard($report, $this->moderatorB)['line']);
    foreach (['Changed report text', 'Fictional report text'] as $body) {
      $this->container->get('current_user')->setAccount($this->operator);
      $report = Node::load($report->id());
      $report->set('body', ['value' => $body, 'format' => 'plain_text'])->save();
      $this->assertSame(self::EMPTY_DOCUMENT, $this->dashboard($report, $this->moderatorB));
      $this->assertNull($this->proposalRow()['reasoning']);
      $this->assertNull($this->proposalRow()['end_actor_id']);
    }
  }

  /**
   * A default save without capture hides the line in both revision modes.
   */
  #[DataProvider('failedSaveRevisionModes')]
  public function testCaptureFailureHidesTheFieldLine(bool $overwrite): void {
    $report = $this->seedDashboardProposal();
    $this->assertDecisionState('reject', 'rejected');
    $this->assertNotNull($this->dashboard($report, $this->moderatorB)['line']);
    $revision = (int) $report->getRevisionId();
    $this->overwriteRevision = $overwrite;
    if (!$overwrite) {
      // With a new revision, the GET must fail closed even if the agent
      // cannot write the hidden flag while handling the capture error.
      $this->database->query('ALTER TABLE {markaspot_agent_proposal} ADD CONSTRAINT fixture_line_visible CHECK (field_line_hidden = 0)');
    }
    try {
      $this->saveWithoutCapture($report, 'Text saved despite capture failure');
    }
    finally {
      if (!$overwrite) {
        $this->database->query('ALTER TABLE {markaspot_agent_proposal} DROP CONSTRAINT fixture_line_visible');
      }
    }
    $saved = Node::load($report->id());
    $this->assertSame('Text saved despite capture failure', $saved->get('body')->value);
    $this->assertSame($overwrite, $revision === (int) $saved->getRevisionId());
    $this->assertSame((int) $overwrite, (int) $this->proposalRow()['field_line_hidden']);
    $this->assertSame(self::EMPTY_DOCUMENT, $this->dashboard($saved, $this->moderatorB));
    if (!$overwrite) {
      // A tracked save after the gap must not renew the old proof.
      $this->container->get('current_user')->setAccount($this->operator);
      $saved->setTitle('Tracked save after the gap')->save();
      $this->assertSame(self::EMPTY_DOCUMENT, $this->dashboard($saved, $this->moderatorB));
      $this->assertNull($this->proposalRow()['end_actor_id']);
    }
  }

  /**
   * Supplies normal and in-place product saves.
   */
  public static function failedSaveRevisionModes(): iterable {
    yield 'new revision' => [FALSE];
    yield 'in-place' => [TRUE];
  }

  /**
   * Forces the in-place fixture after the normal product revision policy.
   */
  #[Hook('entity_presave', order: Order::Last)]
  public function overwriteRevisionInPlace(EntityInterface $entity): void {
    if ($this->overwriteRevision && $entity instanceof Node && $entity->id() === $this->report->id()) {
      $entity->setNewRevision(FALSE);
    }
  }

  /**
   * Recovers a missed text edit and clears the reasoning before showing it.
   */
  public function testTextChangeRecoveryClearsStaleReason(): void {
    $report = $this->seedDashboardProposal();
    $this->saveWithoutCapture($report, 'Text awaiting recovery');
    $this->assertSame(self::REASON, $this->proposalRow()['reasoning']);
    $this->container->get(AgentHooks::class)->revalidateProposals();
    $this->assertSame('text_changed', $this->proposalRow()['end_cause']);
    $this->assertNull($this->proposalRow()['reasoning']);
    $line = $this->dashboard(Node::load($report->id()), $this->moderatorA)['line'];
    $this->assertSame('hinfällig', $line['end']);
    $this->assertNull($line['reason']);
  }

  /**
   * Exercises accepted, manually chosen and operator-withdrawn ends.
   */
  public function testAcceptedManualAndWithdrawnFieldLines(): void {
    foreach ([[$this->target, 'übernommen'], [$this->third, 'von Hand anders gesetzt']] as [$category, $end]) {
      $report = $this->seedDashboardProposal();
      $this->withCookieAccount(fn () => $report->set('field_category', $category->id())->save());
      $line = $this->dashboard(Node::load($report->id()), $this->operator)['line'];
      $this->assertSame($end, $line['end']);
    }
    $report = $this->seedDashboardProposal();
    $this->assertTrue($this->container->get(AgentSettings::class)->disable((int) $this->city->id()));
    $line = $this->dashboard($report, $this->moderatorA)['line'];
    $this->assertSame('zurückgezogen', $line['end']);
    $this->assertSame('Betreiber', $line['who']);
  }

  /**
   * Removes the check table temporarily to fail the agent capture query.
   */
  private function saveWithoutCapture(Node $report, string $body): void {
    $schema = $this->database->schema();
    $schema->renameTable('markaspot_agent_check', 'agent_capture_fixture');
    try {
      $this->container->get('current_user')->setAccount($this->operator);
      $report->setNewRevision(TRUE);
      $report->set('body', ['value' => $body, 'format' => 'plain_text'])->save();
    }
    finally {
      $schema->renameTable('agent_capture_fixture', 'markaspot_agent_check');
    }
  }

  /**
   * The staff alternative requires direct area membership and a staff role.
   */
  public function testStaffViewRequiresDirectAreaMembership(): void {
    $child = $this->dashboardArea('Report subarea', $this->city);
    $report = $this->report('Child report', $this->officeB, $child);
    $this->obsoleteProposal($this->propose($report));
    $staff = $this->dashboardAccount('Staff reader', 'moderator');
    $this->joinArea($this->city, $staff);
    $this->assertTrue($staff->hasPermission('access open311 advanced properties'));
    $this->assertTrue($report->access('view', $staff));
    $this->assertFalse(AgentDashboardAccess::canEditCategory($report, $staff));
    $this->assertSame(['error' => 'not_found'], $this->dashboard($report, $staff, 404));
    $this->joinArea($child, $staff);
    $this->assertSame('hinfällig', $this->dashboard($report, $staff)['line']['end']);

    $api = $this->dashboardAccount('API role fixture', 'api_editor');
    $this->joinArea($child, $api);
    $this->assertTrue($api->hasPermission('access open311 advanced properties'));
    $this->assertTrue($report->access('view', $api));
    $this->assertSame(['error' => 'not_found'], $this->dashboard($report, $api, 404));
  }

}
