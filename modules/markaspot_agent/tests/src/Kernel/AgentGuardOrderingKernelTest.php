<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Entity\EntityStorageException;
use Drupal\markaspot_agent\Enum\ToolName;
use Drupal\markaspot_agent\Exception\RunLockRefusedException;
use Drupal\markaspot_agent\RunLock;
use Drupal\system\Entity\Action;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Proves hook order, delete refusal and cleanup of the process-local guard.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentGuardOrderingKernelTest extends AgentGuardTestBase {

  /**
   * Verifies the registered order against actual product implementations.
   */
  public function testHookOrder(): void {
    $presave = $this->hookModules('node_presave');
    $this->assertSame('markaspot_agent', $presave[0]);
    $this->assertContains('markaspot_ai', $presave);
    $this->assertContains('markaspot_geocoder', $presave);
    $this->assertContains('markaspot_group', $presave);
    $this->assertContains('service_request', $presave);
    $this->assertSame('markaspot_agent', $this->hookModules('node_predelete')[0]);

    $generic = $this->hookModules('entity_presave');
    $this->assertSame('markaspot_agent', $generic[0]);
    $this->assertContains('markaspot_group', $generic);
    $this->assertSame('markaspot_agent', $this->hookModules('entity_predelete')[0]);

    $mail = $this->hookModules('mail_alter');
    $this->assertContains('markaspot_mail', $mail);
    $this->assertSame('markaspot_agent', end($mail));
  }

  /**
   * Both hook families refuse and a propagated exception releases the lock.
   */
  public function testRefusedDeleteReleasesGuard(): void {
    $report = $this->newReport();
    $report->save();
    $action = Action::create([
      'id' => 'guard_fixture',
      'label' => 'Fixture action',
      'type' => 'node',
      'plugin' => 'entity:publish_action:node',
    ]);
    $action->save();
    $attempt = $this->startAttempt($report);
    $revisions = $this->revisionIds($report);
    $this->assertNotEmpty($revisions);
    $runLock = $this->container->get(RunLock::class);
    try {
      $runLock->during($attempt, function () use ($report, $action, $attempt): void {
        try {
          $action->delete();
          $this->fail('The generic predelete hook must refuse the action delete.');
        }
        catch (RunLockRefusedException $exception) {
          $this->assertSame('run_lock', $exception->getMessage());
        }
        $this->assertSame([], $this->toolRows($attempt));
        $report->delete();
      });
      $this->fail('The guarded report delete should have thrown.');
    }
    catch (EntityStorageException $exception) {
      $this->assertInstanceOf(RunLockRefusedException::class, $exception->getPrevious());
      $this->assertSame('run_lock', $exception->getMessage());
    }

    $this->assertFalse($this->database->inTransaction());
    $this->assertNotNull(Action::load('guard_fixture'));
    $stored = $this->stored($report);
    $this->assertSame($revisions, $this->revisionIds($stored));
    $rows = $this->toolRows($attempt);
    $this->assertSame(['unknown', 'unknown'], array_column($rows, 'tool'));
    $this->assertSame(['run_lock', 'run_lock'], array_column($rows, 'refusal_code'));
    $this->assertTrue($this->records->finishAttempt($attempt, 0, 0, 0));

    $stored->set('body', ['value' => 'Ordinary save after refusal', 'format' => 'plain_text'])->save();
    $this->assertSame('Ordinary save after refusal', $this->stored($report)->get('body')->value);
    $action->delete();
    $this->assertNull(Action::load('guard_fixture'));
  }

  /**
   * A failed flush can be retried after the outer transaction rolls back.
   */
  public function testRefusalsSurviveFailedFlush(): void {
    $report = $this->newReport();
    $report->save();
    $attempt = $this->startAttempt($report);
    $runLock = $this->container->get(RunLock::class);
    $transaction = NULL;
    try {
      $runLock->during($attempt, function () use ($report, &$transaction): void {
        $transaction = $this->database->startTransaction();
        try {
          $report->set('body', ['value' => 'Refused save', 'format' => 'plain_text'])->save();
          $this->fail('The guarded save should have thrown.');
        }
        catch (EntityStorageException $exception) {
          $this->assertInstanceOf(RunLockRefusedException::class, $exception->getPrevious());
        }
      });
      $this->fail('Flushing inside the open operation transaction should have thrown.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('Run lock refusals must be written outside the operation transaction.', $exception->getMessage());
      $this->assertSame([], $this->toolRows($attempt));
    }
    finally {
      $transaction?->rollBack();
    }

    $this->assertFalse($this->database->inTransaction());
    $stored = $this->stored($report);
    $stored->set('body', ['value' => 'Ordinary save after failed flush', 'format' => 'plain_text'])->save();
    $this->assertSame('Ordinary save after failed flush', $this->stored($report)->get('body')->value);
    $runLock->flushRefusals($attempt);
    $runLock->flushRefusals($attempt);
    $this->assertSame(['run_lock'], array_column($this->toolRows($attempt), 'refusal_code'));
    $this->assertTrue($this->records->finishAttempt($attempt, 0, 0, 0));
  }

  /**
   * Nested attempts and tool calls from another Fiber cannot enter the guard.
   */
  public function testOnlyTheOwnerMayEnterTools(): void {
    $report = $this->newReport();
    $report->save();
    $attempt = $this->startAttempt($report);
    $runLock = $this->container->get(RunLock::class);
    $owner = new \Fiber(function () use ($attempt, $runLock): void {
      $runLock->during($attempt, function () use ($attempt, $runLock): void {
        $runLock->duringTool(ToolName::ReadReport, function () use ($attempt, $runLock): void {
          try {
            $runLock->during($attempt, fn () => $this->fail('The nested attempt should never run.'));
            $this->fail('A nested attempt should have thrown.');
          }
          catch (\LogicException $exception) {
            $this->assertSame('The run lock requires an independent attempt.', $exception->getMessage());
          }
          \Fiber::suspend();
          $this->assertTrue($runLock->refuseIfHeld());
        });
      });
    });
    $owner->start();
    $overlap = new \Fiber(function () use ($runLock): void {
      try {
        $runLock->duringTool(ToolName::ReadCategories, fn () => $this->fail('The overlapping tool should never run.'));
        $this->fail('The overlapping tool entry should have thrown.');
      }
      catch (\LogicException $exception) {
        $this->assertSame('The current execution context does not hold the run lock.', $exception->getMessage());
      }
    });
    $overlap->start();
    $this->assertTrue($overlap->isTerminated());
    $owner->resume();
    $this->assertTrue($owner->isTerminated());
    $this->assertSame(['read_report'], array_column($this->toolRows($attempt), 'tool'));
    $this->assertTrue($this->records->finishAttempt($attempt, 0, 0, 0));
  }

  /**
   * Returns the registered hook implementation modules in invocation order.
   *
   * @return list<string>
   *   Modules implementing the hook.
   */
  private function hookModules(string $hook): array {
    $modules = [];
    $this->container->get('module_handler')->invokeAllWith($hook, static function (callable $implementation, string $module) use (&$modules): void {
      $modules[] = $module;
    });
    return $modules;
  }

}
