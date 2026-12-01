<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Database\Statement\FetchAs;
use Drupal\markaspot_agent\AgentSettings;
use Drupal\markaspot_agent\ProposalStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies account erasure through Drupal and the member anonymization save.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentAccountErasureKernelTest extends AgentDashboardTestBase {

  /**
   * Clears all account references only for irreversible product operations.
   */
  #[DataProvider('accountTransitions')]
  public function testAccountTransition(string $transition): void {
    $report = $this->seedDashboardProposal();
    $this->assertDecisionState('reject', 'rejected');
    $actor = $this->moderatorA;
    $uid = (int) $actor->id();
    $city = (int) $this->city->id();
    $settings = $this->container->get(AgentSettings::class);
    $this->assertTrue($settings->stop($city, $this->operator));
    $this->assertSame(1, $settings->saveInstruction($city, $this->operator, 'Earlier instruction.'));
    $this->assertSame(2, $settings->saveInstruction($city, $this->operator, 'First retained instruction.'));
    $this->assertSame(3, $settings->saveInstruction($city, $this->operator, 'Second retained instruction.'));
    $this->database->update('markaspot_agent_city')->fields(['stop_uid' => $uid])->condition('gid', $city)->execute();
    $this->database->update('markaspot_agent_instruction')->fields(['uid' => $uid])
      ->condition('gid', $city)->condition('version', 1, '>')->execute();
    $this->database->update('markaspot_agent_install')->fields(['entered_uid' => $uid])->condition('id', 1)->execute();
    $snapshot = $this->proposalRow();
    $events = $this->events();
    $this->assertSame($uid, (int) $snapshot['end_actor_id']);
    $this->assertSame($uid, (int) $this->decisionEvents()[0]['actor_id']);
    $this->assertAuthors($uid);
    $this->assertSame('Office A', $this->dashboard($report, $this->moderatorB)['line']['who']);

    $this->withFixtureRequest(function () use ($transition, $actor, $uid): void {
      if (in_array($transition, ['delete', 'user_cancel_delete', 'user_cancel_reassign'], TRUE)) {
        $this->officeA->removeMember($actor);
      }
      switch ($transition) {
        case 'block-and-unblock':
          $actor->block()->save();
          $this->assertAuthors($uid);
          $this->assertSame($uid, (int) $this->proposalRow()['end_actor_id']);
          $this->assertSame($uid, (int) $this->decisionEvents()[0]['actor_id']);
          $actor->activate()->save();
          break;

        case 'anonymize':
          $actor->setUsername('anonymized_' . $uid);
          $actor->setEmail('anonymized_' . $uid . '@deleted.invalid');
          $actor->block()->save();
          break;

        case 'rename-active':
          $this->assertTrue($actor->isActive());
          $actor->setUsername('anonymized_' . $uid)->save();
          break;

        case 'delete':
          $actor->delete();
          break;

        default:
          user_cancel([], $uid, $transition);
          if ($transition !== 'user_cancel_delete') {
            // Drupal calls the cancellation hook before the final batch step.
            $this->assertAuthors(NULL);
          }
          _user_cancel([], $actor, $transition);
          break;
      }
    });

    $erased = !in_array($transition, ['block-and-unblock', 'rename-active'], TRUE);
    $this->assertAuthors($erased ? NULL : $uid);
    if ($erased) {
      $snapshot['end_actor_id'] = NULL;
      foreach ($events as &$event) {
        if ((int) $event['actor_id'] === $uid) {
          $event['actor_id'] = NULL;
        }
      }
      unset($event);
    }
    $this->assertSame($snapshot, $this->proposalRow());
    $this->assertSame($events, $this->events());
    $this->assertTrue($this->container->get(ProposalStore::class)->isTargetBlocked((int) $report->id(), (int) $this->target->id(), 'category'));
    $this->assertSame($erased ? 'ehemaliges Konto' : 'Office A', $this->dashboard($report, $this->moderatorB)['line']['who']);
  }

  /**
   * Supplies every core cancellation method and the product account saves.
   */
  public static function accountTransitions(): array {
    return [
      ['user_cancel_block'],
      ['user_cancel_block_unpublish'],
      ['user_cancel_reassign'],
      ['user_cancel_delete'],
      ['delete'],
      ['anonymize'],
      ['block-and-unblock'],
      ['rename-active'],
    ];
  }

  /**
   * Checks current settings and all retained instruction author references.
   */
  private function assertAuthors(?int $uid): void {
    foreach (['install' => 'entered_uid', 'city' => 'stop_uid'] as $table => $column) {
      $author = $this->database->select('markaspot_agent_' . $table, 'record')->fields('record', [$column])->execute()->fetchField();
      $this->assertSame($uid, $author === NULL ? NULL : (int) $author);
    }
    $rows = $this->database->select('markaspot_agent_instruction', 'i')
      ->fields('i', ['uid', 'instruction'])->orderBy('version')->execute()->fetchAll(FetchAs::Associative);
    $this->assertSame([(int) $this->operator->id(), $uid, $uid], array_map(
      static fn ($value): ?int => $value === NULL ? NULL : (int) $value,
      array_column($rows, 'uid'),
    ));
    $this->assertSame(['Earlier instruction.', 'First retained instruction.', 'Second retained instruction.'], array_column($rows, 'instruction'));
  }

}
