<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_default_content\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\migrate\MigrateExecutable;
use Drupal\migrate\MigrateMessage;
use Drupal\migrate\Plugin\MigrationInterface;
use Drupal\migrate_plus\Entity\Migration;
use Drupal\node\Entity\Node;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\markaspot_mail\Kernel\StatusMailKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Proves that a fresh installation starts new reports as "New".
 *
 * Runs the shipped status migration against the shipped Open311 settings and
 * the shipped mapping field, whose default value is "open". A status that the
 * migration does not map would therefore silently count as open.
 */
#[Group('markaspot_default_content')]
#[RunTestsInSeparateProcesses]
final class FreshInstallStatusTest extends StatusMailKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    static::$modules = array_merge(static::$modules, [
      'serialization',
      'rest',
      'services_api_key_auth',
      'json_form_widget',
      'markaspot_open311',
      'migrate',
      'migrate_plus',
      'migrate_source_csv',
      'markaspot_default_content',
    ]);
    parent::setUp();
    $this->installSchema('file', ['file_usage']);

    foreach (Term::loadMultiple() as $term) {
      $term->delete();
    }
    $modules = $this->container->get('extension.list.module');
    $open311 = $modules->getPath('markaspot_open311') . '/config/install/';
    $entities = $this->container->get('entity_type.manager');
    foreach ([
      'field_storage_config' => 'field.storage.taxonomy_term.field_open311_mapping.yml',
      'field_config' => 'field.field.taxonomy_term.service_status.field_open311_mapping.yml',
    ] as $type => $file) {
      $entities->getStorage($type)->createFromStorageRecord($this->shipped($open311 . $file))->save();
    }
    $this->writeSettings($this->shipped($open311 . 'markaspot_open311.settings.yml'));
    $this->createField('taxonomy_term', 'service_status', 'field_status_hex', 'string');
    $this->createField('taxonomy_term', 'service_status', 'field_status_hex_opacity', 'decimal');
    $this->createField('taxonomy_term', 'service_status', 'field_status_icon', 'string');

    // The jurisdiction comes first, as in scripts/import.sh.
    $migrations = $modules->getPath('markaspot_default_content') . '/migrations/migrate_plus.migration.markaspot_migrate_default_content_';
    foreach (['group_jurisdiction', 'service_status'] as $part) {
      Migration::create($this->shipped($migrations . $part . '.yml') + ['migration_tags' => []])->save();
    }
    $manager = $this->container->get('plugin.manager.migration');
    $manager->clearCachedDefinitions();
    foreach (['group_jurisdiction', 'service_status'] as $part) {
      $executable = new MigrateExecutable($manager->createInstance('markaspot_migrate_default_content_' . $part), new MigrateMessage());
      $this->assertSame(MigrationInterface::RESULT_COMPLETED, $executable->import());
    }

    // The base class replaces the processor with a stub.
    $this->container = $this->container->get('kernel')->rebuildContainer();
  }

  /**
   * The import maps every shipped status, so none falls back to "open".
   */
  public function testImportedMapping(): void {
    $processor = $this->container->get('markaspot_open311.processor');
    $expected = [
      'New' => ['initial', 'open'],
      'Open' => ['open', 'open'],
      'Closed' => ['closed', 'closed'],
      'Archived' => ['closed', 'closed'],
    ];
    $tids = [];
    foreach ($expected as $name => [$mapping, $value]) {
      $status = $this->statusByName($name);
      $this->assertSame($mapping, $status->get('field_open311_mapping')->value, $name);
      $this->assertSame($value, $processor->mapStatusToOpenClosedValue((int) $status->id()), $name);
      $tids[$value][] = (int) $status->id();
    }
    foreach ($tids as $value => $ids) {
      $this->assertEqualsCanonicalizing($ids, $processor->mapStatusToTaxonomyIds($value));
    }
  }

  /**
   * A report with a category gets the initial status of its jurisdiction.
   *
   * This is the path of a citizen report. The settings name another status
   * here, so only the imported mapping can lead to "New".
   */
  public function testReportWithCategoryIsNew(): void {
    $this->writeSettings(['status_open_start' => (string) $this->statusByName('Closed')->id()]
      + $this->config('markaspot_open311.settings')->getRawData());
    $jurisdiction = (int) $this->statusByName('New')->get('field_jurisdiction')->target_id;
    $this->assertGreaterThan(0, $jurisdiction);

    Vocabulary::create(['vid' => 'service_category', 'name' => 'Category'])->save();
    $this->createField('taxonomy_term', 'service_category', 'field_jurisdiction', 'entity_reference', ['target_type' => 'group']);
    $this->createField('node', 'service_request', 'field_category', 'entity_reference', ['target_type' => 'taxonomy_term']);
    $category = Term::create([
      'vid' => 'service_category',
      'name' => 'Benches',
      'field_jurisdiction' => $jurisdiction,
    ]);
    $category->save();

    $report = Node::create([
      'type' => 'service_request',
      'title' => 'Broken bench',
      'field_category' => $category->id(),
    ]);
    $report->save();
    $this->assertSame('New', $report->get('field_status')->entity->label());
  }

  /**
   * A report without a category gets the start status of the settings.
   */
  public function testReportWithoutCategoryIsNew(): void {
    $report = Node::create(['type' => 'service_request', 'title' => 'Broken bench']);
    $report->save();
    $this->assertSame('New', $report->get('field_status')->entity->label());
  }

  /**
   * The shipped settings do not contradict the imported statuses.
   *
   * The settings also reach new sites without this default content, where the
   * same IDs may name other terms. StatusClassifier::closedTids() adds
   * status_closed to the mapped terms, so an ID that is not needed there could
   * close the start status of such a site.
   */
  public function testSettingsMatchTheImportedStatuses(): void {
    $settings = $this->config('markaspot_open311.settings');
    $tid = fn(string $name): string => (string) $this->statusByName($name)->id();
    $this->assertSame($tid('New'), $settings->get('status_open_start'));
    $this->assertEqualsCanonicalizing([$tid('New'), $tid('Open')], $settings->get('status_open'));
    $this->assertSame([$tid('Archived')], array_values($settings->get('status_closed')));
  }

  /**
   * Writes the Open311 settings the way the base class does.
   */
  private function writeSettings(array $settings): void {
    $this->container->get('config.storage')->write('markaspot_open311.settings', $settings);
    $this->container->get('config.factory')->reset('markaspot_open311.settings');
  }

  /**
   * Reads a shipped YAML file.
   */
  private function shipped(string $path): array {
    return Yaml::decode(file_get_contents($path));
  }

  /**
   * Loads the imported status with the given name.
   */
  private function statusByName(string $name): Term {
    $terms = $this->container->get('entity_type.manager')->getStorage('taxonomy_term')
      ->loadByProperties(['vid' => 'service_status', 'name' => $name]);
    $this->assertCount(1, $terms, $name);
    return reset($terms);
  }

}
