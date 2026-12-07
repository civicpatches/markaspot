<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_publisher\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryOverrideInterface;
use Drupal\Core\Config\StorageInterface;
use Drupal\Core\Database\Query\AlterableInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\OrderAfter;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\markaspot_publisher\Form\MarkaspotPublisherSettingsForm;
use Drupal\markaspot_publisher\PublishSchedule;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies weekday pauses, overrides, suspension, and publication revisions.
 */
#[Group('markaspot_publisher')]
#[RunTestsInSeparateProcesses]
final class PublisherWeekdayAndRevisionKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'taxonomy',
    'markaspot_publisher',
  ];

  /**
   * Publisher configuration predates a config schema.
   *
   * @var string[]
   */
  protected static $configSchemaCheckerExclusions = ['markaspot_publisher.settings'];

  /**
   * Controlled request timestamp.
   */
  private int $requestTime;

  /**
   * Controlled current wall-clock timestamp.
   */
  private int $currentTime;

  /**
   * The category under test.
   */
  private Term $category;

  /**
   * The publishable workflow status.
   */
  private Term $status;

  /**
   * Authenticated staff user used as report owner and runner.
   */
  private User $staffUser;

  /**
   * Optional timestamp to jump to inside hook_markaspot_publisher_hold_alter.
   */
  private ?int $advanceClockInHoldAlter = NULL;

  /**
   * Optional timestamp to jump to inside candidate query alter.
   */
  private ?int $advanceClockInCandidateQuery = NULL;

  /**
   * Node IDs forced unpublished inside hook_node_presave.
   *
   * @var array<string, true>
   */
  private array $vetoPresaveNids = [];

  /**
   * Node ID forced unpublished inside a late entity_presave hook.
   */
  private ?string $lateVetoPresaveNid = NULL;

  /**
   * Node ID that throws SuspendQueueException inside hook_node_presave.
   */
  private ?string $suspendPresaveNid = NULL;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'node', 'taxonomy_term'] as $entityType) {
      $this->installEntitySchema($entityType);
    }
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'node']);
    $this->config('system.date')->set('timezone.default', 'Europe/Berlin')->save();

    $this->setClock($this->berlinTimestamp('2026-12-11 09:00:00'));
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturnCallback(fn(): int => $this->requestTime);
    $time->method('getCurrentTime')->willReturnCallback(fn(): int => $this->currentTime);
    $this->container->set('datetime.time', $time);

    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    $this->staffUser = User::create(['uid' => 2, 'name' => 'editor', 'status' => 1]);
    $this->staffUser->save();
    $this->container->get('current_user')->setAccount($this->staffUser);

    NodeType::create(['type' => 'service_request', 'name' => 'Service request'])->save();
    foreach (['service_category', 'service_status'] as $vid) {
      Vocabulary::create(['vid' => $vid, 'name' => $vid])->save();
    }
    foreach (['field_category', 'field_status'] as $name) {
      FieldStorageConfig::create([
        'field_name' => $name,
        'entity_type' => 'node',
        'type' => 'entity_reference',
        'settings' => ['target_type' => 'taxonomy_term'],
      ])->save();
      FieldConfig::create([
        'field_name' => $name,
        'entity_type' => 'node',
        'bundle' => 'service_request',
      ])->save();
    }
    FieldStorageConfig::create([
      'field_name' => 'field_publish_days',
      'entity_type' => 'taxonomy_term',
      'type' => 'integer',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_publish_days',
      'entity_type' => 'taxonomy_term',
      'bundle' => 'service_category',
    ])->save();

    $this->category = Term::create(['vid' => 'service_category', 'name' => 'Road']);
    $this->category->save();
    $this->status = Term::create(['vid' => 'service_status', 'name' => 'Open']);
    $this->status->save();

    $this->config('markaspot_publisher.settings')
      ->set('default_days', 30)
      ->set('manual_unpublish_threshold', 6)
      ->set('status_publishable', [$this->status->id() => $this->status->id()])
      ->set('days', [$this->category->id() => 30])
      ->set('cron_enable', 1)
      ->set('cron_always_run', 1)
      ->save();
  }

  /**
   * Weekend cron skips enqueueing, keeps last_run intact, and runs on Monday.
   */
  public function testWeekendPausePreservesLastRunAndPublishesOnMonday(): void {
    $this->config('markaspot_publisher.settings')
      ->set('default_days', 1)
      ->set('days', [$this->category->id() => 1])
      ->set('cron_enable', 1)
      ->set('cron_always_run', 0)
      ->set('cron_interval', 86400)
      ->set('publish_weekdays', PublishSchedule::toConfigMap([1, 2, 3, 4, 5]))
      ->save();

    // Friday 09:00 CET: initial run records last_run.
    markaspot_publisher_cron();
    $fridayRun = $this->requestTime;
    $this->assertSame($fridayRun, $this->container->get('state')->get('markaspot_publisher.last_run'));

    // Report submitted Saturday 09:00 CET; becomes 1 day old Sunday 09:00 CET.
    $this->setClock($this->berlinTimestamp('2026-12-12 09:00:00'));
    $report = $this->reportAt($this->currentTime);
    $initialVid = (int) $report->getRevisionId();

    // Saturday 12:00 CET: paused, last_run unchanged.
    $this->setClock($this->berlinTimestamp('2026-12-12 12:00:00'));
    markaspot_publisher_cron();
    $queue = $this->container->get('queue')->get('markaspot_publisher_queue_worker');
    $this->assertSame(0, $queue->numberOfItems());
    $this->assertSame([], $this->container->get('markaspot_publisher.publisher')->load());
    $this->assertSame($fridayRun, $this->container->get('state')->get('markaspot_publisher.last_run'));

    // Sunday 23:45 CET: report is overdue, still paused, last_run unchanged.
    $this->setClock($this->berlinTimestamp('2026-12-13 23:45:00'));
    markaspot_publisher_cron();
    $this->assertSame(0, $queue->numberOfItems());
    $this->assertSame([], $this->container->get('markaspot_publisher.publisher')->load());
    $this->assertSame($fridayRun, $this->container->get('state')->get('markaspot_publisher.last_run'));

    // Monday 00:15 CET (still Sunday 23:15 UTC): allowed in Europe/Berlin.
    // Keep requestTime on Sunday 23:59 CET to confirm revision timestamp uses
    // the verified Monday wall-clock time instead of the Sunday request start.
    $this->requestTime = $this->berlinTimestamp('2026-12-13 23:59:50');
    $this->currentTime = $this->berlinTimestamp('2026-12-14 00:15:00');
    markaspot_publisher_cron();
    $this->assertSame($this->requestTime, $this->container->get('state')->get('markaspot_publisher.last_run'));
    $this->assertSame(1, $queue->numberOfItems());

    $item = $queue->claimItem();
    $this->assertSame($report->id(), $item->data['nid']);
    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance('markaspot_publisher_queue_worker');
    $worker->processItem($item->data);
    $queue->deleteItem($item);

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $published = $storage->load($report->id());
    $this->assertTrue($published->isPublished());
    $this->assertGreaterThan($initialVid, (int) $published->getRevisionId());
    $this->assertNotNull($published->get('revision_uid')->target_id);
    $this->assertSame('0', (string) $published->getRevisionUserId());
    $this->assertSame($this->currentTime, (int) $published->getRevisionCreationTime());
    $this->assertSame(
      'Published automatically after 1 day (status #' . $this->status->id() . ').',
      (string) $published->getRevisionLogMessage(),
    );
    $this->assertFalse($storage->loadRevision($initialVid)->isPublished());
  }

  /**
   * Friday 23:30 UTC is already Saturday in Europe/Berlin and stays paused.
   */
  public function testSiteTimezoneControlsWeekdayBoundary(): void {
    $this->config('markaspot_publisher.settings')
      ->set('default_days', 1)
      ->set('days', [$this->category->id() => 1])
      ->set('publish_weekdays', PublishSchedule::toConfigMap([1, 2, 3, 4, 5]))
      ->save();

    $this->setClock((new \DateTimeImmutable('2026-12-11 23:30:00', new \DateTimeZone('UTC')))->getTimestamp());
    $report = $this->reportAt($this->currentTime - 2 * 86400);

    // Saturday 00:30 CET -> blocked.
    $this->assertSame([], $this->container->get('markaspot_publisher.publisher')->load());

    // Switch site timezone to UTC -> Friday 23:30 UTC -> allowed.
    $this->config('system.date')->set('timezone.default', 'UTC')->save();
    $candidates = $this->container->get('markaspot_publisher.publisher')->load();
    $this->assertSame([(int) $report->id()], array_map('intval', array_keys($candidates)));
  }

  /**
   * A request started Friday 23:59 that runs past midnight is blocked Saturday.
   */
  public function testMidnightCrossingRequestUsesCurrentTimeForWeekdayGate(): void {
    $this->config('markaspot_publisher.settings')
      ->set('default_days', 30)
      ->set('publish_weekdays', PublishSchedule::toConfigMap([1, 2, 3, 4, 5]))
      ->save();

    $fridayLate = $this->berlinTimestamp('2026-12-11 23:59:50');
    $saturdayEarly = $this->berlinTimestamp('2026-12-12 00:00:10');
    $report = $this->reportAt($fridayLate - 31 * 86400);

    $this->requestTime = $fridayLate;
    $this->currentTime = $saturdayEarly;

    markaspot_publisher_cron();
    $queue = $this->container->get('queue')->get('markaspot_publisher_queue_worker');
    $this->assertSame(0, $queue->numberOfItems());
    $this->assertSame([], $this->container->get('markaspot_publisher.publisher')->load());

    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance('markaspot_publisher_queue_worker');
    $this->expectException(SuspendQueueException::class);
    $worker->processItem(['nid' => $report->id()]);
  }

  /**
   * Paused items suspend without deletion and publish Monday with cron off.
   */
  public function testQueueWorkerSuspendsAndPreservesItemUntilMonday(): void {
    $this->config('markaspot_publisher.settings')
      ->set('default_days', 30)
      ->set('publish_weekdays', PublishSchedule::toConfigMap([1, 2, 3, 4, 5]))
      ->save();

    // Friday 23:55 CET: enqueue overdue report.
    $this->setClock($this->berlinTimestamp('2026-12-11 23:55:00'));
    $report = $this->reportAt($this->currentTime - 31 * 86400);
    $initialVid = (int) $report->getRevisionId();
    markaspot_publisher_cron();
    $queue = $this->container->get('queue')->get('markaspot_publisher_queue_worker');
    $this->assertSame(1, $queue->numberOfItems());

    // Disable cron so Monday depends entirely on the preserved queue item.
    $this->config('markaspot_publisher.settings')->set('cron_enable', 0)->save();

    // Saturday 00:05 CET: worker suspends and Drupal releases the item back.
    $this->setClock($this->berlinTimestamp('2026-12-12 00:05:00'));
    $item = $queue->claimItem();
    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance('markaspot_publisher_queue_worker');
    $suspended = FALSE;
    try {
      $worker->processItem($item->data);
      $queue->deleteItem($item);
    }
    catch (SuspendQueueException) {
      $suspended = TRUE;
      $queue->releaseItem($item);
    }
    $this->assertTrue($suspended);
    $this->assertSame(1, $queue->numberOfItems());

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $afterSaturday = $storage->load($report->id());
    $this->assertFalse($afterSaturday->isPublished());
    $this->assertSame($initialVid, (int) $afterSaturday->getRevisionId());

    // Monday 08:00 CET: preserved item runs without re-enqueueing.
    $this->setClock($this->berlinTimestamp('2026-12-14 08:00:00'));
    $mondayItem = $queue->claimItem();
    $this->assertSame($report->id(), $mondayItem->data['nid']);
    $worker->processItem($mondayItem->data);
    $queue->deleteItem($mondayItem);
    $this->assertSame(0, $queue->numberOfItems());

    $storage->resetCache();
    $afterMonday = $storage->load($report->id());
    $this->assertTrue($afterMonday->isPublished());
    $this->assertGreaterThan($initialVid, (int) $afterMonday->getRevisionId());
    $this->assertSame('0', (string) $afterMonday->getRevisionUserId());
    $this->assertSame($this->requestTime, (int) $afterMonday->getRevisionCreationTime());
    $this->assertSame(
      'Published automatically after 30 days (status #' . $this->status->id() . ').',
      (string) $afterMonday->getRevisionLogMessage(),
    );
  }

  /**
   * Overrides shrink the 7-day map; NULL and malformed values fail closed.
   */
  public function testConfigOverridesAndFailClosedBehavior(): void {
    // Absent key allows Saturday.
    $this->setClock($this->berlinTimestamp('2026-12-12 14:00:00'));
    $report = $this->reportAt($this->currentTime - 31 * 86400);
    $this->assertArrayNotHasKey('publish_weekdays', $this->config('markaspot_publisher.settings')->get());
    $this->assertArrayHasKey($report->id(), $this->container->get('markaspot_publisher.publisher')->load());

    $override = new class() implements ConfigFactoryOverrideInterface {

      /**
       * Active overrides per config name.
       *
       * @var array<string, array<string, mixed>>
       */
      public array $overrides = [];

      /**
       * {@inheritdoc}
       */
      public function loadOverrides($names): array {
        return array_intersect_key($this->overrides, array_flip($names));
      }

      /**
       * {@inheritdoc}
       */
      public function getCacheSuffix(): string {
        return 'test_weekday_override';
      }

      /**
       * {@inheritdoc}
       */
      public function createConfigObject($name, $collection = StorageInterface::DEFAULT_COLLECTION) {
        return NULL;
      }

      /**
       * {@inheritdoc}
       */
      public function getCacheableMetadata($name): CacheableMetadata {
        return new CacheableMetadata();
      }

    };
    $configFactory = $this->container->get('config.factory');
    $configFactory->addOverride($override);

    // Upgraded site (no stored publish_weekdays) with sparse weekend override:
    // Saturday is blocked and Monday remains allowed.
    $override->overrides = [
      'markaspot_publisher.settings' => [
        'publish_weekdays' => [6 => FALSE, 7 => FALSE],
      ],
    ];
    $configFactory->reset('markaspot_publisher.settings');
    $this->assertSame([], $this->container->get('markaspot_publisher.publisher')->load());
    $this->setClock($this->berlinTimestamp('2026-12-14 14:00:00'));
    $this->assertArrayHasKey($report->id(), $this->container->get('markaspot_publisher.publisher')->load());

    // Fresh-install 7-day map with keyed boolean override: Saturday blocked.
    $this->setClock($this->berlinTimestamp('2026-12-12 14:00:00'));
    $this->config('markaspot_publisher.settings')
      ->set('publish_weekdays', PublishSchedule::toConfigMap(PublishSchedule::ALL_WEEKDAYS))
      ->save();
    $configFactory->reset('markaspot_publisher.settings');
    $this->assertSame([], $this->container->get('markaspot_publisher.publisher')->load());

    // List-shaped override merged onto a stored boolean map fails closed.
    $override->overrides['markaspot_publisher.settings']['publish_weekdays'] = [1, 2, 3, 4, 5];
    $configFactory->reset('markaspot_publisher.settings');
    $this->assertSame([], $this->container->get('markaspot_publisher.publisher')->load());
    $this->setClock($this->berlinTimestamp('2026-12-14 14:00:00'));
    $this->assertSame([], $this->container->get('markaspot_publisher.publisher')->load());

    // Overriding all seven days to FALSE pauses Monday as well.
    $override->overrides['markaspot_publisher.settings']['publish_weekdays'] = PublishSchedule::toConfigMap([]);
    $configFactory->reset('markaspot_publisher.settings');
    $this->assertSame([], $this->container->get('markaspot_publisher.publisher')->load());

    // Explicit NULL override fails closed (not treated as absent key).
    $override->overrides['markaspot_publisher.settings']['publish_weekdays'] = NULL;
    $configFactory->reset('markaspot_publisher.settings');
    $this->assertSame([], $this->container->get('markaspot_publisher.publisher')->load());

    // Explicit NULL written directly to config storage also fails closed.
    $override->overrides = [];
    $configFactory->reset('markaspot_publisher.settings');
    $this->config('markaspot_publisher.settings')->set('publish_weekdays', NULL)->save();
    $this->assertSame([], $this->container->get('markaspot_publisher.publisher')->load());

    // Malformed scalar fails closed on Monday.
    $this->config('markaspot_publisher.settings')->set('publish_weekdays', 'invalid')->save();
    $this->assertSame([], $this->container->get('markaspot_publisher.publisher')->load());
  }

  /**
   * Worker rechecks age and shares normalized status IDs with load().
   */
  public function testListShapedStatusesAndStaleAgeRecheck(): void {
    $this->setClock($this->berlinTimestamp('2026-12-14 10:00:00'));
    // Create extra terms so list indices [0, 1] do not equal the status TIDs.
    $nonPublishable = Term::create(['vid' => 'service_status', 'name' => 'Archived']);
    $nonPublishable->save();
    $statusA = Term::create(['vid' => 'service_status', 'name' => 'QueuedA']);
    $statusA->save();
    $statusB = Term::create(['vid' => 'service_status', 'name' => 'QueuedB']);
    $statusB->save();

    // Plain list [statusA, statusB]: index 1 holds statusB, while status 1 is
    // $this->status (NOT in the list!).
    $this->config('markaspot_publisher.settings')
      ->set('default_days', 30)
      ->set('status_publishable', [(int) $statusA->id(), (int) $statusB->id()])
      ->save();

    $eligible = $this->reportAt($this->currentTime - 31 * 86400, ['field_status' => $statusA->id()]);
    $movedOut = $this->reportAt($this->currentTime - 31 * 86400, ['field_status' => $this->status->id()]);
    $movedVid = (int) $movedOut->getRevisionId();

    $candidates = $this->container->get('markaspot_publisher.publisher')->load();
    $this->assertSame([(int) $eligible->id()], array_map('intval', array_keys($candidates)));

    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance('markaspot_publisher_queue_worker');
    // Report in status 1 (the list index of statusB) must be rejected.
    $worker->processItem(['nid' => $movedOut->id()]);
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $this->assertFalse($storage->load($movedOut->id())->isPublished());
    $this->assertSame($movedVid, (int) $storage->load($movedOut->id())->getRevisionId());

    // Raising default_days after enqueueing blocks a now-premature stale item.
    $eligibleVid = (int) $eligible->getRevisionId();
    $this->config('markaspot_publisher.settings')->set('default_days', 60)->save();
    $worker->processItem(['nid' => $eligible->id()]);
    $storage->resetCache();
    $this->assertFalse($storage->load($eligible->id())->isPublished());
    $this->assertSame($eligibleVid, (int) $storage->load($eligible->id())->getRevisionId());

    // Lowering default_days back to 30 allows the worker to publish it cleanly.
    $this->config('markaspot_publisher.settings')->set('default_days', 30)->save();
    $worker->processItem(['nid' => $eligible->id()]);
    $storage->resetCache();
    $published = $storage->load($eligible->id());
    $this->assertTrue($published->isPublished());
    $this->assertGreaterThan($eligibleVid, (int) $published->getRevisionId());
    $this->assertSame(
      'Published automatically after 30 days (status #' . $statusA->id() . ').',
      (string) $published->getRevisionLogMessage(),
    );

    // Empty status_publishable fails closed in load() too.
    $this->config('markaspot_publisher.settings')->set('status_publishable', [])->save();
    $this->assertSame([], $this->container->get('markaspot_publisher.publisher')->load());
  }

  /**
   * Crossing midnight during hold checks suspends before saving the report.
   */
  public function testMidnightCrossedBeforeSaveSuspendsWithoutPublishing(): void {
    $this->config('markaspot_publisher.settings')
      ->set('default_days', 30)
      ->set('publish_weekdays', PublishSchedule::toConfigMap([1, 2, 3, 4, 5]))
      ->save();

    $this->setClock($this->berlinTimestamp('2026-12-11 23:59:59'));
    $report = $this->reportAt($this->currentTime - 31 * 86400);
    $initialVid = (int) $report->getRevisionId();

    $this->advanceClockInHoldAlter = $this->berlinTimestamp('2026-12-12 00:00:01');
    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance('markaspot_publisher_queue_worker');
    $suspended = FALSE;
    try {
      $worker->processItem(['nid' => $report->id()]);
    }
    catch (SuspendQueueException) {
      $suspended = TRUE;
    }
    finally {
      $this->advanceClockInHoldAlter = NULL;
    }

    $this->assertTrue($suspended);
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $reloaded = $storage->load($report->id());
    $this->assertFalse($reloaded->isPublished());
    $this->assertSame($initialVid, (int) $reloaded->getRevisionId());
  }

  /**
   * Presave vetoes abort without revisions and never starve later candidates.
   */
  public function testPresaveVetoAbortsAndDoesNotStarveCategoryBatch(): void {
    $this->setClock($this->berlinTimestamp('2026-12-14 10:00:00'));
    $vetoedIds = [];
    $initialVids = [];
    for ($i = 0; $i < 21; $i++) {
      $vetoed = $this->reportAt($this->currentTime - 31 * 86400);
      $id = (string) $vetoed->id();
      $vetoedIds[] = $id;
      $initialVids[$id] = (int) $vetoed->getRevisionId();
      $this->vetoPresaveNids[$id] = TRUE;
    }
    $eligible = $this->reportAt($this->currentTime - 31 * 86400);
    $eligibleInitialVid = (int) $eligible->getRevisionId();

    $queue = $this->container->get('queue')->get('markaspot_publisher_queue_worker');
    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance('markaspot_publisher_queue_worker');
    try {
      // First pass fills the 20-item category cap with vetoed reports.
      markaspot_publisher_cron();
      $this->assertSame(20, $queue->numberOfItems());
      while ($item = $queue->claimItem()) {
        $worker->processItem($item->data);
        $queue->deleteItem($item);
      }

      // Second pass filters held reports before the limit and reaches #22.
      markaspot_publisher_cron();
      $this->assertSame(2, $queue->numberOfItems());
      while ($item = $queue->claimItem()) {
        $worker->processItem($item->data);
        $queue->deleteItem($item);
      }
    }
    finally {
      $this->vetoPresaveNids = [];
    }

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    foreach ($vetoedIds as $id) {
      $reloaded = $storage->load($id);
      $this->assertFalse($reloaded->isPublished());
      $this->assertSame($initialVids[$id], (int) $reloaded->getRevisionId());
      $this->assertStringNotContainsString('Published automatically', (string) $reloaded->getRevisionLogMessage());
    }
    $published = $storage->load($eligible->id());
    $this->assertTrue($published->isPublished());
    $this->assertGreaterThan($eligibleInitialVid, (int) $published->getRevisionId());
  }

  /**
   * Even a late entity_presave veto after PublisherHooks rolls back cleanly.
   */
  public function testLateEntityPresaveVetoRollsBackPublicationRevision(): void {
    $this->setClock($this->berlinTimestamp('2026-12-14 10:00:00'));
    $report = $this->reportAt($this->currentTime - 31 * 86400);
    $initialVid = (int) $report->getRevisionId();

    $this->lateVetoPresaveNid = (string) $report->id();
    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance('markaspot_publisher_queue_worker');
    try {
      $worker->processItem(['nid' => $report->id()]);
    }
    finally {
      $this->lateVetoPresaveNid = NULL;
    }

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $reloaded = $storage->load($report->id());
    $this->assertFalse($reloaded->isPublished());
    $this->assertSame($initialVid, (int) $reloaded->getRevisionId());
    $this->assertStringNotContainsString('Published automatically', (string) $reloaded->getRevisionLogMessage());
    $this->assertTrue($this->container->get('markaspot_publisher.unpublish_hold')->isHeld((int) $report->id()));
  }

  /**
   * Cron crossing midnight during candidate selection restores last_run.
   */
  public function testCronCrossingMidnightDuringLoadEnqueuesNothing(): void {
    $this->config('markaspot_publisher.settings')
      ->set('default_days', 30)
      ->set('cron_enable', 1)
      ->set('cron_always_run', 0)
      ->set('cron_interval', 86400)
      ->set('publish_weekdays', PublishSchedule::toConfigMap([1, 2, 3, 4, 5]))
      ->save();

    $previousRun = $this->berlinTimestamp('2026-12-10 09:00:00');
    $this->container->get('state')->set('markaspot_publisher.last_run', $previousRun);

    $this->setClock($this->berlinTimestamp('2026-12-11 23:59:59'));
    $this->reportAt($this->currentTime - 31 * 86400);

    $this->advanceClockInCandidateQuery = $this->berlinTimestamp('2026-12-12 00:00:01');
    try {
      markaspot_publisher_cron();
    }
    finally {
      $this->advanceClockInCandidateQuery = NULL;
    }

    $queue = $this->container->get('queue')->get('markaspot_publisher_queue_worker');
    $this->assertSame(0, $queue->numberOfItems());
    $this->assertSame($previousRun, $this->container->get('state')->get('markaspot_publisher.last_run'));
  }

  /**
   * Advances the test clock during hold evaluation to simulate midnight.
   */
  #[Hook('markaspot_publisher_hold_alter')]
  public function advanceClockDuringHold(bool &$held, NodeInterface $node): void {
    if ($this->advanceClockInHoldAlter !== NULL) {
      $this->currentTime = $this->advanceClockInHoldAlter;
    }
  }

  /**
   * Advances the test clock during candidate selection to simulate midnight.
   */
  #[Hook('query_markaspot_publisher_candidates_alter')]
  public function advanceClockDuringCandidateQuery(AlterableInterface $query): void {
    if ($this->advanceClockInCandidateQuery !== NULL) {
      $this->currentTime = $this->advanceClockInCandidateQuery;
    }
  }

  /**
   * A SuspendQueueException thrown during save propagates unwrapped.
   */
  public function testSuspendQueueExceptionDuringSavePropagates(): void {
    $this->setClock($this->berlinTimestamp('2026-12-14 10:00:00'));
    $report = $this->reportAt($this->currentTime - 31 * 86400);
    $initialVid = (int) $report->getRevisionId();

    $this->suspendPresaveNid = (string) $report->id();
    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance('markaspot_publisher_queue_worker');
    $suspended = FALSE;
    try {
      $worker->processItem(['nid' => $report->id()]);
    }
    catch (SuspendQueueException) {
      $suspended = TRUE;
    }
    finally {
      $this->suspendPresaveNid = NULL;
    }

    $this->assertTrue($suspended);
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $reloaded = $storage->load($report->id());
    $this->assertFalse($reloaded->isPublished());
    $this->assertSame($initialVid, (int) $reloaded->getRevisionId());
    $this->assertFalse($this->container->get('markaspot_publisher.unpublish_hold')->isHeld((int) $report->id()));
  }

  /**
   * Simulates a moderation presave hook restoring unpublished status.
   */
  #[Hook('node_presave')]
  public function vetoPublicationInPresave(NodeInterface $node): void {
    if ($this->suspendPresaveNid === (string) $node->id()) {
      throw new SuspendQueueException('Downstream system unavailable.');
    }
    if (isset($this->vetoPresaveNids[(string) $node->id()])) {
      $node->setUnpublished();
    }
  }

  /**
   * Simulates a late entity_presave hook ordered after markaspot_publisher.
   */
  #[Hook('entity_presave', order: new OrderAfter(['markaspot_publisher']))]
  public function vetoPublicationAfterPublisherGuard(EntityInterface $entity): void {
    if ($entity instanceof NodeInterface && $this->lateVetoPresaveNid === (string) $entity->id()) {
      $entity->setUnpublished();
    }
  }

  /**
   * Category period overrides appear in the automatic publication revision log.
   */
  public function testCategoryOverrideAppearsInRevisionLog(): void {
    $this->category->set('field_publish_days', 2)->save();
    $this->setClock($this->berlinTimestamp('2026-12-14 10:00:00'));
    $report = $this->reportAt($this->currentTime - 3 * 86400);
    $initialVid = (int) $report->getRevisionId();

    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance('markaspot_publisher_queue_worker');
    $worker->processItem(['nid' => $report->id()]);

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $published = $storage->load($report->id());
    $this->assertTrue($published->isPublished());
    $this->assertGreaterThan($initialVid, (int) $published->getRevisionId());
    $this->assertSame('0', (string) $published->getRevisionUserId());
    $this->assertSame(
      'Published automatically after 2 days (status #' . $this->status->id() . ').',
      (string) $published->getRevisionLogMessage(),
    );
  }

  /**
   * Settings form defaults to all days, saves keyed maps, and warns on empty.
   */
  public function testSettingsFormRoundTrip(): void {
    $formObject = MarkaspotPublisherSettingsForm::create($this->container);
    $formState = new FormState();
    $form = $formObject->buildForm([], $formState);
    $this->assertSame(
      [1, 2, 3, 4, 5, 6, 7],
      $form['markaspot_publisher']['publish_weekdays']['#default_value'],
    );

    $submitState = (new FormState())->setValues([
      'tax_status' => 'service_status',
      'status_publishable' => [$this->status->id() => $this->status->id()],
      'cron_enable' => 1,
      'cron_always_run' => 1,
      'cron_interval' => 86400,
      'default_days' => 1,
      'manual_unpublish_threshold' => 6,
      'publish_weekdays' => [
        1 => '1',
        2 => '2',
        3 => '3',
        4 => '4',
        5 => '5',
        6 => 0,
        7 => 0,
      ],
    ]);
    $formObject->submitForm($form, $submitState);
    $expectedMonFri = PublishSchedule::toConfigMap([1, 2, 3, 4, 5]);
    $this->assertSame($expectedMonFri, $this->config('markaspot_publisher.settings')->get('publish_weekdays'));

    // Programmatic submit without publish_weekdays keeps the existing schedule.
    $partialState = (new FormState())->setValues([
      'tax_status' => 'service_status',
      'status_publishable' => [$this->status->id() => $this->status->id()],
      'cron_enable' => 1,
      'cron_always_run' => 1,
      'cron_interval' => 86400,
      'default_days' => 2,
      'manual_unpublish_threshold' => 6,
    ]);
    $formObject->submitForm($form, $partialState);
    $this->assertSame($expectedMonFri, $this->config('markaspot_publisher.settings')->get('publish_weekdays'));

    // Unchecking all days persists an all-FALSE map, warns, and stays empty.
    $this->container->get('messenger')->deleteAll();
    $emptyState = (new FormState())->setValues([
      'tax_status' => 'service_status',
      'status_publishable' => [$this->status->id() => $this->status->id()],
      'cron_enable' => 1,
      'cron_always_run' => 1,
      'cron_interval' => 86400,
      'default_days' => 1,
      'manual_unpublish_threshold' => 6,
      'publish_weekdays' => [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0, 6 => 0, 7 => 0],
    ]);
    $formObject->submitForm($form, $emptyState);
    $this->assertSame(PublishSchedule::toConfigMap([]), $this->config('markaspot_publisher.settings')->get('publish_weekdays'));
    $this->assertNotEmpty($this->container->get('messenger')->messagesByType('warning'));
    $rebuilt = $formObject->buildForm([], new FormState());
    $this->assertSame([], $rebuilt['markaspot_publisher']['publish_weekdays']['#default_value']);
  }

  /**
   * Sets both request and current timestamps to the same instant.
   */
  private function setClock(int $timestamp): void {
    $this->requestTime = $timestamp;
    $this->currentTime = $timestamp;
  }

  /**
   * Returns a UNIX timestamp for a Europe/Berlin local datetime string.
   */
  private function berlinTimestamp(string $datetime): int {
    return (new \DateTimeImmutable($datetime, new \DateTimeZone('Europe/Berlin')))->getTimestamp();
  }

  /**
   * Creates an unpublished staff-owned report with explicit timestamps.
   */
  private function reportAt(int $timestamp, array $values = []): Node {
    $node = Node::create($values + [
      'type' => 'service_request',
      'title' => 'Weekday publisher test report',
      'uid' => $this->staffUser->id(),
      'status' => 0,
      'created' => $timestamp,
      'changed' => $timestamp,
      'field_category' => $this->category->id(),
      'field_status' => $this->status->id(),
    ]);
    $node->save();
    return $node;
  }

}
