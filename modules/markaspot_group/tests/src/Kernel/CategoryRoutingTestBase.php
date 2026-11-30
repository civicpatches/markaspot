<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_group\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupRole;
use Drupal\group\Entity\GroupType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\User;

/**
 * Builds fictional reports and mappings for the category routing proofs.
 */
abstract class CategoryRoutingTestBase extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'options', 'node',
    'taxonomy', 'file', 'dblog', 'entity_reference_revisions', 'paragraphs',
    'entity', 'flexible_permissions', 'group', 'gnode', 'field_permissions',
    'markaspot_validation', 'markaspot_group', 'service_request',
  ];

  protected const MATCHED = 'Jurisdiction-aware org derivation: category TID=@tid matched org @org_id in jurisdiction @jur_id.';
  protected const UNMAPPED = 'Cannot derive organisation for service request @nid: category term @tid has no org mapping for jurisdiction @jur_id and field_category_gid is empty.';
  protected const INACTIVE = 'Category term @tid maps to inactive organisation group @gid via field_category_gid.';
  protected const OUTSIDE = 'Category change derived org @gid outside node jurisdiction @jur_id. Leaving field_organisation without that org.';
  protected const AMBIGUOUS_LOCAL = 'Category @tid maps to multiple organisation groups in its own jurisdiction @jurisdiction. Using first match @org_id for compatibility.';
  protected const AMBIGUOUS_ANCESTOR = 'Category @tid maps to multiple organisation groups in jurisdiction @jurisdiction. Skipping automatic assignment.';

  /**
   * The report's immediate jurisdiction.
   */
  protected Group $area;

  /**
   * Office groups by fixture name.
   *
   * @var array<string, \Drupal\group\Entity\Group>
   */
  protected array $offices = [];

  /**
   * Category terms by fixture name.
   *
   * @var array<string, \Drupal\taxonomy\Entity\Term>
   */
  protected array $categories = [];

  /**
   * An assignee belonging to the hand-picked office.
   */
  protected User $assignee;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'node', 'taxonomy_term', 'paragraph', 'group', 'group_relationship', 'group_config_wrapper'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'user', 'field', 'filter', 'node', 'group', 'dblog']);
    $this->container->get('config.storage')->write('markaspot_open311.settings', ['status_note_auto_create' => FALSE]);
    $this->config('markaspot_group.settings')->set('org_notification_via_eca', FALSE)->save();
    // Keep the initial status unset in the fixture without enabling Open311.
    $this->container->set('markaspot_open311.processor', new class {

      /**
       * Leaves the initial status unset.
       */
      public function getInitialStatusTid(int $jurisdictionId): ?int {
        return NULL;
      }

    });

    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    $admin = User::create(['uid' => 1, 'name' => 'routing-editor', 'status' => 1, 'mail' => 'editor@example.test']);
    $admin->save();
    $this->container->get('current_user')->setAccount($admin);

    NodeType::create(['type' => 'service_request', 'name' => 'Service request'])->save();
    Vocabulary::create(['vid' => 'service_category', 'name' => 'Categories'])->save();
    $relationshipTypes = $this->container->get('entity_type.manager')->getStorage('group_relationship_type');
    foreach (['jur' => 'Jurisdiction', 'org' => 'Organisation'] as $id => $label) {
      $type = GroupType::create(['id' => $id, 'label' => $label]);
      $type->save();
      $relationshipTypes->createFromPlugin($type, 'group_node:service_request')->save();
    }
    GroupRole::create([
      'id' => 'jur-org_member',
      'label' => 'Organisation member',
      'group_type' => 'jur',
      'scope' => 'individual',
    ])->save();

    $this->createField('user', 'user', 'field_all_groups_member', 'boolean');
    $this->createField('group', 'jur', 'field_parent_jurisdiction', 'entity_reference', 'group');
    $this->createField('group', 'jur', 'field_nuxt_config', 'string_long');
    $this->createField('group', 'org', 'field_jurisdiction', 'entity_reference', 'group');
    $this->createField('group', 'org', 'field_service_categories', 'entity_reference', 'taxonomy_term', -1);
    $this->createField('group', 'org', 'field_head_organisation_e_mail', 'email');
    $this->createField('node', 'service_request', 'field_jurisdiction', 'entity_reference', 'group', -1);
    $this->createField('node', 'service_request', 'field_organisation', 'entity_reference', 'group', -1);
    $this->createField('node', 'service_request', 'field_category', 'entity_reference', 'taxonomy_term');
    $this->createField('node', 'service_request', 'field_status', 'entity_reference', 'taxonomy_term');
    $this->createField('node', 'service_request', 'field_assignee', 'entity_reference', 'user');
    $this->createField('taxonomy_term', 'service_category', 'field_jurisdiction', 'entity_reference', 'group');
    $this->createField('taxonomy_term', 'service_category', 'field_category_gid', 'entity_reference', 'group');

    $root = Group::create([
      'type' => 'jur',
      'label' => 'Routing root',
      'field_nuxt_config' => json_encode([
        'features' => ['personalAssignment' => TRUE, 'assignmentSyncsOrganisation' => TRUE],
      ], JSON_THROW_ON_ERROR),
    ]);
    $root->save();
    $district = Group::create([
      'type' => 'jur',
      'label' => 'Routing district',
      'field_parent_jurisdiction' => $root->id(),
    ]);
    $district->save();
    $this->area = Group::create([
      'type' => 'jur',
      'label' => 'Routing area',
      'field_parent_jurisdiction' => $district->id(),
    ]);
    $this->area->save();

    $categories = [
      'original', 'local', 'root', 'unmapped', 'inactive', 'intermediate',
      'same', 'ambiguous-local', 'ambiguous-root', 'fallback',
    ];
    foreach ($categories as $name) {
      $term = Term::create(['vid' => 'service_category', 'name' => $name, 'field_jurisdiction' => $root->id()]);
      $term->save();
      $this->categories[$name] = $term;
    }

    $this->createOffice('original', $this->area, ['original', 'same']);
    $this->createOffice('local', $this->area, ['local', 'ambiguous-local']);
    $this->createOffice('root', $root, ['root', 'intermediate', 'ambiguous-root']);
    $this->createOffice('manual', $this->area, ['ambiguous-local']);
    $this->createOffice('intermediate', $district, ['intermediate']);
    $this->createOffice('inactive', $this->area, ['inactive'], FALSE);
    $this->createOffice('fallback', $root, ['ambiguous-root']);
    foreach (['inactive', 'intermediate', 'ambiguous-root', 'fallback'] as $name) {
      $office = match ($name) {
        'inactive' => 'inactive',
        'intermediate' => 'root',
        default => 'fallback',
      };
      $this->categories[$name]->set('field_category_gid', $this->offices[$office]->id())->save();
    }

    $this->assignee = User::create(['name' => 'routing-assignee', 'status' => 1]);
    $this->assignee->save();
    $this->offices['manual']->addMember($this->assignee);
  }

  /**
   * Provides category-only saves in both assignment modes.
   *
   * @return iterable<string, array{bool, string, list<string>, list<string>, ?string, list<string>}>
   *   Mode, category, before, stored order, category office and diagnostics.
   */
  public static function categoryCases(): iterable {
    $cases = [
      'local' => ['local', [self::MATCHED]],
      'root' => ['root', [self::MATCHED]],
      'unmapped' => [NULL, [self::UNMAPPED]],
      'inactive' => [NULL, [self::INACTIVE]],
      'intermediate' => [NULL, [self::MATCHED, self::OUTSIDE]],
      'same' => ['original', [self::MATCHED]],
      'ambiguous-local' => ['local', [self::AMBIGUOUS_LOCAL, self::MATCHED]],
      'ambiguous-root' => ['fallback', [self::AMBIGUOUS_ANCESTOR]],
      'fallback' => ['fallback', []],
    ];
    foreach ($cases as $category => [$office, $logs]) {
      yield 'single ' . $category => [
        TRUE, $category, ['original'], [$office ?? 'original'], $office, [self::MATCHED, ...$logs],
      ];
      $stored = match ($office) {
        'original' => ['original', 'manual'],
        NULL => ['manual'],
        default => ['manual', $office],
      };
      yield 'multiple ' . $category => [
        FALSE, $category, ['original', 'manual'], $stored, $office, [self::MATCHED, ...$logs],
      ];
    }
    yield 'multiple keeps nonascending field order' => [
      FALSE, 'same', ['manual', 'original'], ['manual', 'original'], 'original', [self::MATCHED, self::MATCHED],
    ];
    yield 'multiple already contains destination' => [
      FALSE, 'local', ['original', 'local', 'manual'], ['local', 'manual'], 'local', [self::MATCHED, self::MATCHED],
    ];
  }

  /**
   * Supplies both modes for each same-save override.
   *
   * @return iterable<string, array{bool, string}>
   *   Assignment mode and the overriding field.
   */
  public static function overrideCases(): iterable {
    yield 'single manual office' => [TRUE, 'field_organisation'];
    yield 'multiple manual office' => [FALSE, 'field_organisation'];
    yield 'single assignee' => [TRUE, 'field_assignee'];
    yield 'multiple assignee' => [FALSE, 'field_assignee'];
  }

  /**
   * Creates a report and reloads it to get its stored field values.
   *
   * @param bool $single
   *   Whether to use single-office mode.
   * @param list<string> $before
   *   Offices already stored on the report.
   */
  protected function createReport(bool $single, array $before): Node {
    $this->config('markaspot_group.settings')->set('single_organisation_assignment', $single)->save();
    $report = Node::create([
      'type' => 'service_request',
      'title' => 'Damaged pavement',
      'status' => 1,
      'uid' => 1,
      'field_jurisdiction' => $this->area->id(),
      'field_category' => $this->categories['original']->id(),
      'field_organisation' => $this->officeIds($before),
    ]);
    $report->save();
    return $this->reloadReport($report);
  }

  /**
   * Reloads the persisted report without any unsaved edits.
   */
  protected function reloadReport(Node $report): Node {
    $stored = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($report->id());
    $this->assertInstanceOf(Node::class, $stored);
    return $stored;
  }

  /**
   * Resolves office names to fixture IDs, preserving the given order.
   *
   * @param list<string> $names
   *   Offices by fixture name.
   *
   * @return list<int>
   *   The corresponding group IDs.
   */
  protected function officeIds(array $names): array {
    return array_map(fn(string $name): int => (int) $this->offices[$name]->id(), $names);
  }

  /**
   * Asserts the category, field order and organisation relations after a save.
   *
   * @param \Drupal\node\Entity\Node $report
   *   The report that was saved.
   * @param string $category
   *   The saved category.
   * @param list<string> $expected
   *   Offices in field order.
   */
  protected function assertStoredRouting(Node $report, string $category, array $expected): void {
    $stored = $this->reloadReport($report);
    $this->assertSame((int) $this->categories[$category]->id(), (int) $stored->get('field_category')->target_id);
    $ids = $this->officeIds($expected);
    $this->assertSame($ids, array_map('intval', array_column($stored->get('field_organisation')->getValue(), 'target_id')));

    sort($ids);
    $relations = $this->container->get('database')->select('group_relationship_field_data', 'd')
      ->fields('d', ['gid'])
      ->condition('d.entity_id', $report->id())
      ->condition('d.plugin_id', 'group_node:service_request')
      ->condition('d.group_type', 'org')
      ->orderBy('d.gid')
      ->execute()
      ->fetchCol();
    $this->assertSame($ids, array_map('intval', $relations));
  }

  /**
   * Returns the group routing diagnostics recorded in order.
   *
   * @return list<string>
   *   Message templates as written by Drupal's database logger.
   */
  protected function routingLogs(): array {
    return $this->container->get('database')->select('watchdog', 'w')
      ->fields('w', ['message'])
      ->condition('w.type', 'markaspot_group')
      ->condition('w.message', [
        self::MATCHED, self::UNMAPPED, self::INACTIVE, self::OUTSIDE,
        self::AMBIGUOUS_LOCAL, self::AMBIGUOUS_ANCESTOR,
      ], 'IN')
      ->orderBy('w.wid')
      ->execute()
      ->fetchCol();
  }

  /**
   * Returns mail addresses recorded by the test mail collector.
   *
   * @return list<string>
   *   Recipient addresses.
   */
  protected function mailRecipients(): array {
    return array_column($this->container->get('state')->get('system.test_mail_collector', []), 'to');
  }

  /**
   * Creates an office with its category mappings.
   *
   * @param string $name
   *   Fixture office name.
   * @param \Drupal\group\Entity\Group $jurisdiction
   *   The office's jurisdiction.
   * @param list<string> $categories
   *   Categories listed on the office.
   * @param bool $active
   *   Whether the office is published.
   */
  private function createOffice(string $name, Group $jurisdiction, array $categories, bool $active = TRUE): void {
    $jurisdictionId = (int) $jurisdiction->id();
    $rootId = $this->container->get('markaspot_group.hierarchy_resolver')->getRootJurisdictionId($jurisdictionId);
    $office = Group::create([
      'type' => 'org',
      'label' => $name,
      'status' => $active,
      'field_jurisdiction' => $rootId,
      'field_service_categories' => array_map(fn(string $category) => $this->categories[$category]->id(), $categories),
      'field_head_organisation_e_mail' => $name . '@example.test',
    ]);
    $office->save();
    // New office saves normalize the jurisdiction to the root. Seed the legacy
    // child-area mapping that the report save must still handle.
    if ($rootId !== $jurisdictionId) {
      $database = $this->container->get('database');
      foreach (['group__field_jurisdiction', 'group_revision__field_jurisdiction'] as $table) {
        $database->update($table)
          ->fields(['field_jurisdiction_target_id' => $jurisdictionId])
          ->condition('entity_id', $office->id())
          ->execute();
      }
      $office = $this->container->get('entity_type.manager')->getStorage('group')->loadUnchanged($office->id());
      $this->assertInstanceOf(Group::class, $office);
    }
    $this->offices[$name] = $office;
  }

  /**
   * Creates one field on a fixture bundle.
   *
   * @param string $entityType
   *   Entity type ID.
   * @param string $bundle
   *   Bundle ID.
   * @param string $name
   *   Field name.
   * @param string $type
   *   Field type.
   * @param string|null $target
   *   Target entity type for references.
   * @param int $cardinality
   *   Field storage cardinality.
   */
  private function createField(string $entityType, string $bundle, string $name, string $type, ?string $target = NULL, int $cardinality = 1): void {
    if (!FieldStorageConfig::loadByName($entityType, $name)) {
      FieldStorageConfig::create([
        'field_name' => $name,
        'entity_type' => $entityType,
        'type' => $type,
        'cardinality' => $cardinality,
        'settings' => $target === NULL ? [] : ['target_type' => $target],
      ])->save();
    }
    if (!FieldConfig::loadByName($entityType, $bundle, $name)) {
      FieldConfig::create([
        'field_name' => $name,
        'entity_type' => $entityType,
        'bundle' => $bundle,
        'label' => $name,
      ])->save();
    }
  }

}
