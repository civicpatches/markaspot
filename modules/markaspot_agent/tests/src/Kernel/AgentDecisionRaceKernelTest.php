<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Database\DatabaseException;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\markaspot_agent\AgentBudget;
use Drupal\markaspot_agent\AgentSettings;
use Drupal\markaspot_agent\Controller\ProposalDecisionController;
use Drupal\markaspot_agent\Hook\AgentHooks;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies serialization when a decision conflicts with a report save.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentDecisionRaceKernelTest extends AgentProposalDecisionTestBase {

  use AgentDatabaseCacheTestTrait;

  /**
   * The winning operation whose report lock should block the second connection.
   */
  private ?string $holding = NULL;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $this->useDatabaseCacheBins($container);
  }

  /**
   * The report save wins and the later rejection receives a fixed conflict.
   */
  public function testSaveWinsAgainstReject(): void {
    $this->seedProposal();
    $this->holding = 'save';
    $this->withCookieAccount(fn () => $this->report->set('field_category', $this->target->id())->save());
    $this->assertNull($this->holding);
    $this->assertRefusal('not_open', 'reject', $this->operator);
    $this->assertSame(['accepted'], array_column($this->decisionEvents(), 'kind'));
  }

  /**
   * Rejection wins and the subsequent save is an ordinary category change.
   */
  public function testRejectWinsAgainstSave(): void {
    $this->seedProposal();
    $this->holding = 'reject';
    $this->assertDecisionState('reject', 'rejected');
    $this->assertNull($this->holding);
    $this->withCookieAccount(fn () => $this->report->set('field_category', $this->target->id())->save());
    $this->assertRefusal('not_open', 'reject', $this->operator);
    $this->assertSame(['rejected'], array_column($this->decisionEvents(), 'kind'));
    $this->assertSame(1, (int) $this->proposalRow()['rejection_changed']);
    $this->assertStoredCategory($this->target);
  }

  /**
   * Decision and cron leave the database cache bins untouched.
   */
  public function testCityLockPathsLeaveCacheTablesUntouched(): void {
    $this->seedProposal();
    $nid = (int) $this->report->id();
    $manager = $this->container->get('entity_type.manager');
    $manager->getStorage('taxonomy_term')->resetCache([$this->target->id()]);
    $cache = $this->container->get('cache.entity');
    $this->assertIsObject($cache->get("values:node:$nid"));
    $this->assertFalse($cache->get('values:taxonomy_term:' . $this->target->id()));
    $decision = $this->container->get(ProposalDecisionController::class);
    $city = (string) $this->city->id();
    $proposal = (string) $this->proposal;
    $this->withCookieAccount(function () use ($decision, $city, $proposal, $nid): void {
      $before = $this->cacheTableChecksums();
      $this->assertSame(200, $decision->reject($city, $proposal)->getStatusCode());
      $this->assertSame($before, $this->cacheTableChecksums());
      $this->assertSame(200, $decision->undo($city, $proposal)->getStatusCode());
      $this->assertSame($before, $this->cacheTableChecksums());
      $this->database->update('node__body')->fields(['body_value' => 'Changed after reopening.'])
        ->condition('entity_id', $nid)->execute();
      $this->container->get(AgentHooks::class)->revalidateProposals();
      $this->assertSame('text_changed', $this->proposalRow()['end_cause']);
      $this->assertSame($before, $this->cacheTableChecksums());
    }, $this->moderatorA);
  }

  /**
   * Disablement reads current office IDs without writing to cache bins.
   */
  public function testDisableLeavesCacheTablesUntouched(): void {
    $this->seedProposal();
    $this->database->update('node__field_organisation')
      ->fields(['field_organisation_target_id' => $this->officeB->id()])
      ->condition('entity_id', $this->report->id())->execute();

    $before = $this->cacheTableChecksums();
    $this->assertTrue($this->container->get(AgentSettings::class)->disable((int) $this->city->id()));
    $this->assertSame($before, $this->cacheTableChecksums());
    $events = $this->decisionEvents();
    $this->assertSame(['withdrawn'], array_column($events, 'kind'));
    $this->assertSame([(int) $this->officeB->id()], json_decode($events[0]['offices_before'], TRUE, flags: JSON_THROW_ON_ERROR));
  }

  /**
   * An uncommitted cold category cache insert cannot hold up rejection.
   */
  public function testRejectDoesNotWaitForColdCategoryCacheInsert(): void {
    $this->seedProposal();
    $this->container->get('entity_type.manager')->getStorage('taxonomy_term')->resetCache([$this->target->id()]);
    $key = 'values:taxonomy_term:' . $this->target->id();
    $this->assertFalse($this->container->get('cache.entity')->get($key));
    $this->database->query('SET SESSION innodb_lock_wait_timeout = 1');
    $contender = AgentBudget::connect($this->database);
    $transaction = $contender->startTransaction();
    try {
      // The product's presave can insert this row before asking for the city
      // lock. Keep it uncommitted while rejection validates on this connection.
      $contender->insert('cache_entity')->fields([
        'cid' => $key,
        'data' => 'Fictional cold category cache item.',
        'expire' => -1,
        'created' => 1000,
        'serialized' => 0,
        'tags' => '',
        'checksum' => '0',
      ])->execute();
      $this->assertDecisionState('reject', 'rejected');
    }
    finally {
      $transaction->rollBack();
    }
  }

  /**
   * Reaches the actual save transaction while the node row is held.
   */
  #[Hook('node_update')]
  public function contendDuringSave(NodeInterface $node): void {
    if ($this->holding === 'save' && $node->id() === $this->report->id()) {
      $this->assertOtherConnectionBlocked();
    }
  }

  /**
   * Reaches the HTTP decision after the report was locked and before writing.
   */
  #[Hook('entity_field_access')]
  public function contendDuringDecision(string $operation, FieldDefinitionInterface $definition, AccountInterface $account): AccessResult {
    if ($this->holding === 'reject' && $operation === 'edit' && $definition->getName() === 'field_category'
      && $account->id() === $this->moderatorA->id()) {
      $this->assertOtherConnectionBlocked();
    }
    return AccessResult::neutral();
  }

  /**
   * Runs the competing first lock on an independent connection.
   */
  private function assertOtherConnectionBlocked(): void {
    $this->holding = NULL;
    $contender = AgentBudget::connect($this->database);
    // The isolated kernel suite runs on MariaDB.
    $contender->query('SET SESSION innodb_lock_wait_timeout = 1');
    $transaction = $contender->startTransaction();
    try {
      $contender->select('node', 'report')->fields('report', ['nid'])
        ->condition('nid', $this->report->id())->forUpdate()->execute()->fetchField();
      $this->fail('The second connection must wait for the pending step.');
    }
    catch (DatabaseException $exception) {
      $this->assertMatchesRegularExpression('/Lock wait timeout/i', $exception->getMessage());
    }
    finally {
      $transaction->rollBack();
    }
  }

}
