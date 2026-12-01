<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_archive\Kernel;

use Drupal\Core\Logger\RfcLogLevel;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\markaspot_archive\ArchiveServiceInterface;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;

/**
 * Tests automatic archive retention and legacy retention migration.
 *
 * @group markaspot_archive
 */
final class ArchiveRetentionFailClosedKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
    'taxonomy',
    'markaspot_archive',
  ];

  /**
   * The archive service.
   */
  private ArchiveServiceInterface $archive;

  /**
   * The status term ID eligible for archival.
   */
  private int $archivableStatus;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('node', ['node_access']);

    NodeType::create([
      'type' => 'service_request',
      'name' => 'Service request',
    ])->save();
    Vocabulary::create([
      'vid' => 'service_category',
      'name' => 'Service category',
    ])->save();
    Vocabulary::create([
      'vid' => 'service_status',
      'name' => 'Service status',
    ])->save();
    $this->installConfig(['markaspot_archive']);

    foreach ([
      'field_category' => 'entity_reference',
      'field_status' => 'entity_reference',
      'field_e_mail' => 'email',
      'field_first_name' => 'string',
    ] as $name => $type) {
      FieldStorageConfig::create([
        'field_name' => $name,
        'entity_type' => 'node',
        'type' => $type,
        'settings' => $type === 'entity_reference' ? ['target_type' => 'taxonomy_term'] : [],
      ])->save();
      FieldConfig::create([
        'field_name' => $name,
        'entity_type' => 'node',
        'bundle' => 'service_request',
        'label' => $name,
      ])->save();
    }

    $open = Term::create(['vid' => 'service_status', 'name' => 'Open']);
    $open->save();
    $archived = Term::create(['vid' => 'service_status', 'name' => 'Archived']);
    $archived->save();
    $this->archivableStatus = (int) $open->id();

    $this->config('markaspot_archive.settings')
      ->clear('default_days')
      ->set('status_archivable', [$this->archivableStatus => (string) $this->archivableStatus])
      ->set('status_archived', (string) $archived->id())
      ->set('cron_always_run', 1)
      ->save();
    $this->archive = $this->container->get('markaspot_archive.archive');
  }

  /**
   * Reports without a configured period are neither loaded nor enqueued.
   */
  public function testMissingRetentionSkipsCandidatesAndQueue(): void {
    $category = $this->createCategory();
    $other_category = $this->createCategory();
    $this->createRequest($category, 120);
    $logger = new ArchiveAnonymizerTestLogger();
    $this->container->get('logger.channel.markaspot_archive')->addLogger($logger);

    $candidates = $this->archive->load(log: FALSE);
    $this->container->get('module_handler')->invoke('markaspot_archive', 'cron');
    $queue = $this->container->get('queue')->get('markaspot_archive_queue_worker');

    self::assertSame([[], 0], [array_keys($candidates), $queue->numberOfItems()]);
    $warnings = array_values(array_filter($logger->records, static fn (array $record): bool => $record['level'] === RfcLogLevel::WARNING));
    self::assertCount(1, $warnings);
    self::assertEqualsCanonicalizing(
      [(string) $category->id(), (string) $other_category->id()],
      explode(', ', $warnings[0]['context']['@categories']),
    );
  }

  /**
   * The default applies to a category with an empty term field.
   */
  public function testPositiveDefaultRetention(): void {
    $this->config('markaspot_archive.settings')->set('default_days', 30)->save();
    $category = $this->createCategory();
    $old = $this->createRequest($category, 31);
    $this->createRequest($category, 29);

    self::assertSame([(int) $old->id()], array_keys($this->archive->load()));
  }

  /**
   * A stored zero falls back to the default for candidate selection.
   */
  public function testZeroTermValueFallsBackToPositiveDefault(): void {
    $this->config('markaspot_archive.settings')->set('default_days', 30)->save();
    $category = $this->createCategory(0);
    $old = $this->createRequest($category, 31);
    $this->createRequest($category, 29);

    self::assertSame([(int) $old->id()], array_keys($this->archive->load()));
    self::assertSame(['days' => 30, 'source' => 'default'], $this->archive->getArchiveRetention($old));
  }

  /**
   * A stored zero without a default prevents archiving.
   */
  public function testZeroTermValueWithMissingDefaultPreventsArchiving(): void {
    $node = $this->createRequest($this->createCategory(0), 31);

    self::assertSame([], $this->archive->load());
    self::assertSame(ArchiveServiceInterface::ARCHIVE_NOT_ARCHIVABLE, $this->archive->archiveRequest((int) $node->id()));
    self::assertSame(['days' => 0, 'source' => 'default'], $this->archive->getArchiveRetention($node));
  }

  /**
   * A positive term override takes effect with or without a default.
   */
  public function testPositiveTermOverride(): void {
    $category = $this->createCategory(99);
    $old = $this->createRequest($category, 100);
    $this->createRequest($category, 98);

    self::assertSame([(int) $old->id()], array_keys($this->archive->load()));
    $this->config('markaspot_archive.settings')->set('default_days', 30)->save();
    self::assertSame([(int) $old->id()], array_keys($this->archive->load()));
  }

  /**
   * Non-positive effective retention disables automatic archiving.
   */
  public function testNonPositiveRetentionDisablesCategory(): void {
    $without_override = $this->createRequest($this->createCategory(), 120);
    $zero = $this->createRequest($this->createCategory(0), 120);
    $negative = $this->createRequest($this->createCategory(-1), 120);
    $config = $this->config('markaspot_archive.settings');

    $config->set('default_days', -1)->save();
    self::assertSame([], $this->archive->load());
    $config->set('default_days', 30)->save();
    self::assertEqualsCanonicalizing(
      [(int) $without_override->id(), (int) $zero->id(), (int) $negative->id()],
      array_keys($this->archive->load()),
    );
  }

  /**
   * Disabling retention also protects requests that were already queued.
   */
  public function testQueuedRequestRechecksRetentionBeforeArchiving(): void {
    $node = $this->createRequest($this->createCategory(), 120);
    $this->config('markaspot_archive.settings')->set('default_days', 30)->save();
    $this->container->get('module_handler')->invoke('markaspot_archive', 'cron');
    $queue = $this->container->get('queue')->get('markaspot_archive_queue_worker');
    self::assertSame(1, $queue->numberOfItems());
    $item = $queue->claimItem();
    self::assertNotFalse($item);

    $this->config('markaspot_archive.settings')->set('default_days', 0)->save();
    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance('markaspot_archive_queue_worker');
    $worker->processItem($item->data);

    $stored = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($node->id());
    self::assertTrue($stored->isPublished());
    self::assertSame($this->archivableStatus, (int) $stored->get('field_status')->target_id);
  }

  /**
   * A queued request must be old enough for the current retention period.
   */
  public function testQueuedRequestRechecksCurrentCutoff(): void {
    $config = $this->config('markaspot_archive.settings');
    $config->set('anonymize', 1)
      ->set('anonymize_fields', [
        'field_e_mail' => 'field_e_mail',
        'field_first_name' => 'field_first_name',
      ])
      ->save();
    $category = $this->createCategory(0);
    $contact = ['field_e_mail' => 'citizen@example.org', 'field_first_name' => 'Jane'];
    $node = $this->createRequest($category, 10, $contact);
    $nid = (int) $node->id();
    $queue = $this->container->get('queue')->get('markaspot_archive_queue_worker');
    // Simulate an item already enqueued under the old zero-day cutoff.
    $queue->createItem(['nid' => $nid, 'attempts' => 1]);
    $category->set('field_archive_days', 99)->save();

    $item = $queue->claimItem();
    self::assertNotFalse($item);
    self::assertSame(ArchiveServiceInterface::ARCHIVE_NOT_ARCHIVABLE, $this->archive->archiveRequest($item->data['nid']));
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $stored = $storage->loadUnchanged($nid);
    self::assertSame($node->getChangedTime(), $stored->getChangedTime());
    self::assertSame($this->archivableStatus, (int) $stored->get('field_status')->target_id);
    foreach ($contact as $field => $value) {
      self::assertSame($value, $stored->get($field)->value);
    }

    $stored->setChangedTime(strtotime('-100 days'))->save();
    self::assertSame(ArchiveServiceInterface::ARCHIVE_DONE, $this->archive->archiveRequest($nid));
    $archived = $storage->loadUnchanged($nid);
    self::assertSame($config->get('status_archived'), (string) $archived->get('field_status')->target_id);
    self::assertStringEndsWith('@anonymized.off', $archived->get('field_e_mail')->value);
  }

  /**
   * A valid general period continues to apply to categories with empty fields.
   */
  public function testLegacyRetentionMigrationPreservesGeneralPeriod(): void {
    $category = $this->createCategory();
    $node = $this->createRequest($category, 120);
    $this->seedLegacyRetention($category, 30, 999);

    self::assertSame(30, $this->archive->getArchiveRetention($node)['days']);
    $result = (string) markaspot_archive_update_9004();
    self::assertSame(30, $this->archive->getArchiveRetention($node)['days']);
    self::assertTrue(Term::load($category->id())->get('field_archive_days')->isEmpty());
    self::assertSame('Legacy archive periods not migrated: a general archive period of 30 days applies.', $result);
  }

  /**
   * A positive general period stored with a leading zero prevents migration.
   */
  public function testLegacyRetentionMigrationPreservesZeroPaddedGeneralPeriod(): void {
    $category = $this->createCategory();
    $this->seedLegacyRetention($category, '030', 999);

    markaspot_archive_update_9004();

    self::assertTrue(Term::load($category->id())->get('field_archive_days')->isEmpty());
  }

  /**
   * A general period stored as the string zero allows migration.
   */
  public function testLegacyRetentionMigrationWithZeroGeneralPeriod(): void {
    $category = $this->createCategory();
    $this->seedLegacyRetention($category, '0', 99);

    markaspot_archive_update_9004();

    self::assertSame(99, (int) Term::load($category->id())->get('field_archive_days')->value);
  }

  /**
   * The update migrates only valid legacy days for empty category fields.
   */
  public function testLegacyRetentionMigrationIsIdempotent(): void {
    $vocabulary = Vocabulary::load('service_category');
    $vocabulary->setNewRevision(TRUE);
    $vocabulary->save();
    $migrated = $this->createCategory();
    $kept = $this->createCategory(75);
    $kept_zero = $this->createCategory(0);
    $invalid = [
      [$this->createCategory(), 0],
      [$this->createCategory(), '-1'],
      [$this->createCategory(), '12.5'],
    ];
    $legacy = [
      $migrated->id() => '99',
      $kept->id() => 60,
      $kept_zero->id() => 60,
      $this->archivableStatus => 30,
      999999 => 30,
    ];
    foreach ($invalid as [$term, $days]) {
      $legacy[$term->id()] = $days;
    }

    // The legacy map no longer has a schema entry. Seed it as stored config.
    $storage = $this->container->get('config.storage');
    $config = $storage->read('markaspot_archive.settings');
    $config['days'] = $legacy;
    $storage->write('markaspot_archive.settings', $config);
    $this->container->get('config.factory')->reset('markaspot_archive.settings');
    $this->container->get('module_handler')->loadInclude('markaspot_archive', 'install');

    $result = (string) markaspot_archive_update_9004();
    self::assertSame('Legacy archive periods: 1 migrated, 2 kept, 2 skipped for unknown category terms.', $result);
    $updated = Term::load($migrated->id());
    self::assertSame(99, (int) $updated->get('field_archive_days')->value);
    self::assertSame($migrated->getRevisionId(), $updated->getRevisionId());
    self::assertSame(75, (int) Term::load($kept->id())->get('field_archive_days')->value);
    self::assertSame('0', (string) Term::load($kept_zero->id())->get('field_archive_days')->value);
    foreach ($invalid as [$term]) {
      self::assertTrue(Term::load($term->id())->get('field_archive_days')->isEmpty());
    }
    self::assertSame($config, $storage->read('markaspot_archive.settings'));

    $result = (string) markaspot_archive_update_9004();
    self::assertSame('Legacy archive periods: 0 migrated, 3 kept, 2 skipped for unknown category terms.', $result);
    self::assertSame($updated->getRevisionId(), Term::load($migrated->id())->getRevisionId());
    self::assertSame($config, $storage->read('markaspot_archive.settings'));
  }

  /**
   * The update handles a missing category field or vocabulary.
   */
  public function testLegacyMigrationHandlesMissingPrerequisites(): void {
    $this->container->get('module_handler')->loadInclude('markaspot_archive', 'install');
    FieldConfig::loadByName('taxonomy_term', 'service_category', 'field_archive_days')->delete();
    self::assertStringContainsString('is missing', (string) markaspot_archive_update_9004());

    Vocabulary::load('service_category')->delete();
    self::assertStringContainsString('is missing', (string) markaspot_archive_update_9004());
  }

  /**
   * Seeds stored config with a legacy map that no longer has a schema entry.
   */
  private function seedLegacyRetention(Term $category, int|string $default_days, int $legacy_days): void {
    $storage = $this->container->get('config.storage');
    $config = $storage->read('markaspot_archive.settings');
    $config['default_days'] = $default_days;
    $config['days'] = [$category->id() => $legacy_days];
    $storage->write('markaspot_archive.settings', $config);
    $this->container->get('config.factory')->reset('markaspot_archive.settings');
    $this->container->get('module_handler')->loadInclude('markaspot_archive', 'install');
  }

  /**
   * Creates a service category with the given override.
   */
  private function createCategory(?int $days = NULL): Term {
    $term = Term::create([
      'vid' => 'service_category',
      'name' => 'Service category',
      'field_archive_days' => $days,
    ]);
    $term->save();
    return $term;
  }

  /**
   * Creates a published request in an archivable status at the given age.
   */
  private function createRequest(Term $category, int $age, array $values = []): Node {
    $node = Node::create($values + [
      'type' => 'service_request',
      'title' => 'Broken streetlight',
      'status' => 1,
      'field_category' => $category->id(),
      'field_status' => $this->archivableStatus,
      'changed' => strtotime('-' . $age . ' days'),
    ]);
    $node->save();
    return $node;
  }

}
