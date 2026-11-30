<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Supplies guarded attempts with the real report and mail hooks enabled.
 */
abstract class AgentGuardTestBase extends AgentSaveTriggerTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'address', 'markaspot_geocoder', 'media', 'mailsystem', 'markaspot_mail',
  ];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('lock', DatabaseLockBackend::class)
      ->addArgument(new Reference('database'));
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $lock = $this->container->get('lock');
    $this->assertTrue($lock->acquire('agent_guard_fixture'));
    $lock->release('agent_guard_fixture');
    $this->config('mailsystem.settings')->set('defaults', [
      'sender' => 'test_mail_collector',
      'formatter' => 'test_mail_collector',
    ])->save();
    $this->startCity();
  }

  /**
   * Opens the attempt attached to the report's publication check.
   */
  protected function startAttempt(NodeInterface $report): int {
    $check = $this->records->latestCheckForSave((int) $report->id(), ProposalStore::CATEGORY_CAPABILITY);
    $this->assertNotNull($check);
    $attempt = $this->records->beginAttempt($check['id']);
    $this->assertNotNull($attempt);
    return $attempt;
  }

  /**
   * Gets work-log rows for this attempt in insertion order.
   *
   * @return list<array<string, mixed>>
   *   The persisted tool calls and refusals.
   */
  protected function toolRows(int $attempt): array {
    return $this->database->select('markaspot_agent_tool_call', 'log')->fields('log')
      ->condition('attempt_id', $attempt)->orderBy('id')->execute()->fetchAll(FetchAs::Associative);
  }

  /**
   * Reads the IDs of all persisted revisions for the fixture report.
   *
   * @return list<int>
   *   Revision IDs in ascending order.
   */
  protected function revisionIds(NodeInterface $report): array {
    $query = $this->container->get('entity_type.manager')->getStorage('node')->getQuery();
    $ids = $query->accessCheck(FALSE)->allRevisions()->condition('nid', $report->id())->sort('vid')->execute();
    return array_map('intval', array_keys($ids));
  }

}
