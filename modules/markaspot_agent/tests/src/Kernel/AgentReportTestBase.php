<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupRole;
use Drupal\group\Entity\GroupType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\markaspot_agent\AgentRecords;
use Drupal\markaspot_agent\Enum\ActorKind;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Enum\CheckTrigger;
use Drupal\markaspot_agent\Enum\ProposalEnd;
use Drupal\markaspot_agent\Enum\SystemPath;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\Record\CheckInput;
use Drupal\markaspot_agent\Record\EventActor;
use Drupal\markaspot_agent\Record\ModelIdentity;
use Drupal\markaspot_agent\Record\ValueSnapshot;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\User;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Provides fictional service requests, groups and cookie sessions for proofs.
 */
abstract class AgentReportTestBase extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'file', 'image',
    'taxonomy', 'options', 'datetime', 'language', 'color_field', 'geolocation',
    'entity', 'entity_reference_revisions', 'paragraphs', 'flexible_permissions',
    'group', 'gnode', 'field_permissions', 'serialization', 'rest',
    'markaspot_validation', 'markaspot_group', 'markaspot_nuxt',
    'markaspot_open311', 'markaspot_request_id', 'services_api_key_auth',
    'service_request', 'markaspot_ai', 'markaspot_agent',
  ];

  /**
   * Database for fixture proposals and event assertions.
   */
  protected Connection $database;

  /**
   * The store used by fixtures and the report hooks.
   */
  protected AgentRecords $records;

  /**
   * Acting account for manual saves and fixture setup.
   */
  protected User $operator;

  /**
   * City shared by the fictional categories and report.
   */
  protected Group $city;

  /**
   * Report under test.
   */
  protected NodeInterface $report;

  /**
   * Original category.
   */
  protected Term $source;

  /**
   * Proposed category.
   */
  protected Term $target;

  /**
   * Category different from the original and the proposal.
   */
  protected Term $third;

  /**
   * ID of the seeded proposal.
   */
  protected int $proposal;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->database = $this->container->get('database');
    foreach (['user', 'node', 'taxonomy_term', 'group', 'group_relationship', 'group_config_wrapper'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('markaspot_ai', [
      'markaspot_ai_embeddings', 'markaspot_ai_duplicate_matches',
      'markaspot_ai_token_usage', 'markaspot_ai_sentiment',
    ]);
    $this->installSchema('markaspot_agent', [
      'markaspot_agent_install', 'markaspot_agent_city', 'markaspot_agent_instruction',
      'markaspot_agent_proposal', 'markaspot_agent_event', 'markaspot_agent_decision_block',
      'markaspot_agent_check', 'markaspot_agent_attempt', 'markaspot_agent_request', 'markaspot_agent_tool_call',
      'markaspot_agent_budget_day', 'markaspot_agent_reservation',
    ]);
    markaspot_agent_install();
    $this->records = $this->container->get(AgentRecords::class);
    $this->installConfig(['system', 'user', 'field', 'filter', 'node', 'group', 'services_api_key_auth']);
    $this->config('markaspot_open311.settings')->set('status_note_auto_create', FALSE)->save();
    $this->config('markaspot_group.settings')->set('single_organisation_assignment', TRUE)->save();

    $this->field('user', 'user', 'field_all_groups_member', 'boolean');
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    $this->operator = User::create(['uid' => 1, 'name' => 'operator', 'status' => 1]);
    $this->operator->save();
    $this->container->get('current_user')->setAccount($this->operator);

    NodeType::create(['type' => 'service_request', 'name' => 'Service request'])->save();
    $this->field('node', 'service_request', 'body', 'text_with_summary');
    Vocabulary::create(['vid' => 'service_category', 'name' => 'Categories'])->save();
    Vocabulary::create(['vid' => 'service_status', 'name' => 'Statuses'])->save();
    GroupType::create(['id' => 'jur', 'label' => 'City', 'creator_membership' => FALSE])->save();
    $this->installRelationshipType('jur');

    $this->field('group', 'jur', 'field_parent_jurisdiction', 'entity_reference', 'group');
    $this->field('node', 'service_request', 'field_jurisdiction', 'entity_reference', 'group', -1);
    $this->field('node', 'service_request', 'field_category', 'entity_reference', 'taxonomy_term');
    $this->field('node', 'service_request', 'field_status', 'entity_reference', 'taxonomy_term');
    $this->field('taxonomy_term', 'service_category', 'field_service_code', 'string');
    $this->field('taxonomy_term', 'service_category', 'field_jurisdiction', 'entity_reference', 'group');
    $this->field('taxonomy_term', 'service_status', 'field_jurisdiction', 'entity_reference', 'group');
    $this->field('taxonomy_term', 'service_status', 'field_open311_mapping', 'string');
    $this->city = Group::create(['type' => 'jur', 'label' => 'Fictional city', 'uid' => 1, 'status' => TRUE]);
    $this->city->save();

    $this->source = $this->category('Paving', 'paving');
    $this->target = $this->category('Trees', 'trees');
    $this->third = $this->category('Waste', 'waste');
  }

  /**
   * Creates a product report and seeds one open proposal.
   *
   * @param array<string, mixed> $fields
   *   Additional fields for the report fixture.
   * @param bool $openProposal
   *   Whether to open a category proposal on the new report.
   */
  protected function createReport(array $fields = [], bool $openProposal = TRUE): void {
    $this->report = $this->container->get('entity_type.manager')->getStorage('node')->create($fields + [
      'type' => 'service_request',
      'title' => 'Fictional report',
      'body' => ['value' => 'Original text', 'format' => 'plain_text'],
      'request_id' => '2026-001',
      'uid' => $this->operator->id(),
      'status' => TRUE,
      'field_category' => $this->source->id(),
      'field_jurisdiction' => $this->city->id(),
    ]);
    $this->report->save();
    // Group can create an additional revision while reconciling the insert.
    $stored = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($this->report->id());
    $this->assertInstanceOf(NodeInterface::class, $stored);
    $this->report = $stored;
    if ($openProposal) {
      $this->proposal = $this->propose($this->report);
    }

    // KernelTestBase's bootstrap request must not shadow the test request.
    $this->container->get('request_stack')->pop();
  }

  /**
   * Opens a proposal through its originating check and the record store.
   */
  protected function propose(NodeInterface $report, ?Group $root = NULL, ?Term $target = NULL, string $capability = ProposalStore::CATEGORY_CAPABILITY): int {
    $target ??= $this->target;
    $source = $report->get('field_category')->entity;
    $offices = $report->hasField('field_organisation')
      ? array_values(array_map('intval', array_column($report->get('field_organisation')->getValue(), 'target_id')))
      : [];
    $status = $report->get('field_status')->target_id;
    $sourceValue = $source instanceof Term ? new ValueSnapshot((int) $source->id(), $source->getName()) : NULL;
    $nid = (int) $report->id();
    $city = (int) ($root ?? $this->city)->id();
    $latest = $this->records->latestCheckForSave($nid, $capability);
    if ($latest !== NULL && $latest['pending'] && $latest['city'] !== $city) {
      // Some visibility fixtures deliberately seed a different recorded city.
      $this->records->recordCheckResult($latest['id'], CheckState::NotChecked, $offices, Cause::AmbiguousArea);
      $latest = NULL;
    }
    $check = $latest !== NULL && $latest['pending'] ? $latest['id'] : $this->records->createCheck(new CheckInput(
      $nid, $city, $capability, CheckTrigger::Published,
      $sourceValue?->id, $status === NULL ? NULL : (int) $status, (int) $report->getRevisionId(),
      hash('sha256', (string) $report->get('body')->value), 'prompt.3', 17,
      hash('sha256', 'Catalog snapshot'), $this->model(), $offices,
      categoryName: $sourceValue?->name,
      reportNumber: $report->get('request_id')->value,
    ));
    $proposal = $this->records->openProposal($check, $sourceValue, new ValueSnapshot((int) $target->id(), $target->getName()), $offices);
    $this->assertNotNull($proposal);
    return $proposal;
  }

  /**
   * Ends a list fixture proposal without changing its report.
   */
  protected function obsoleteProposal(int $proposal): void {
    $binding = $this->container->get(ProposalStore::class)->decisionInput($proposal);
    $this->assertNotNull($binding);
    $this->assertTrue($this->records->decideProposal(
      $proposal, ProposalEnd::Obsolete, new EventActor(ActorKind::System, path: SystemPath::Cron), [], Cause::NoLongerVisible,
      lineRevision: $this->container->get(ProposalStore::class)->defaultRevision($binding['report']),
    ));
  }

  /**
   * Returns a fictional model identity used only as a stored snapshot.
   */
  protected function model(): ModelIdentity {
    return new ModelIdentity('azure', 'fixture-model', 'model.invalid', '2025-01-01');
  }

  /**
   * Creates a request with a server-side session for the real cookie provider.
   */
  protected function attachCookie(Request $request, ?User $account = NULL, ?Session $session = NULL): Session {
    $session ??= new Session(new MockArraySessionStorage());
    if (!$session->isStarted()) {
      $session->start();
    }
    $session->set('uid', (int) ($account ?? $this->operator)->id());
    $request->setSession($session);
    $name = $this->container->get('session_configuration')->getOptions($request)['name'];
    $request->cookies->set($name, $session->getId());
    return $session;
  }

  /**
   * Runs a manual operation under the cookie provider's authenticated account.
   */
  protected function withCookieAccount(callable $operation, ?User $account = NULL): void {
    $account ??= $this->operator;
    $request = Request::create('http://localhost/manual-edit', 'POST');
    $this->attachCookie($request, $account);
    $stack = $this->container->get('request_stack');
    $stack->push($request);
    $currentUser = $this->container->get('current_user');
    $previous = $currentUser->getAccount();
    try {
      $authenticated = $this->container->get('authentication')->authenticate($request);
      $this->assertNotNull($authenticated);
      $this->assertSame((int) $account->id(), (int) $authenticated->id());
      $currentUser->setAccount($authenticated);
      $operation();
    }
    finally {
      $currentUser->setAccount($previous);
      $stack->pop();
    }
  }

  /**
   * Reads the default revision from storage and verifies its actual category.
   */
  protected function assertStoredCategory(Term $category): NodeInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([$this->report->id()]);
    $stored = $storage->load($this->report->id());
    $this->assertInstanceOf(NodeInterface::class, $stored);
    $this->assertSame((int) $category->id(), (int) $stored->get('field_category')->target_id);
    return $stored;
  }

  /**
   * Reads the proposal row.
   *
   * @return array<string, mixed>
   *   The seeded proposal.
   */
  protected function proposalRow(): array {
    $row = $this->database->select('markaspot_agent_proposal', 'proposal')
      ->fields('proposal')->condition('id', $this->proposal)->execute()->fetchAssoc();
    $this->assertIsArray($row);
    return $row;
  }

  /**
   * Reads the full event table, including any duplicate events.
   *
   * @return list<array<string, mixed>>
   *   All events, including openings.
   */
  protected function events(): array {
    return $this->database->select('markaspot_agent_event', 'event')
      ->fields('event')->orderBy('id')->execute()->fetchAll(FetchAs::Associative);
  }

  /**
   * Reads only proposal decisions, excluding opening events from the fixtures.
   *
   * @return list<array<string, mixed>>
   *   The decision events in event order.
   */
  protected function decisionEvents(): array {
    return $this->database->select('markaspot_agent_event', 'event')->fields('event')
      ->condition('kind', array_column(ProposalEnd::cases(), 'value'), 'IN')
      ->orderBy('id')->execute()->fetchAll(FetchAs::Associative);
  }

  /**
   * Verifies that a save left the proposal open with its opening event only.
   */
  protected function assertOpen(): void {
    $proposal = $this->proposalRow();
    $this->assertSame(1, (int) $proposal['open_slot']);
    $this->assertNull($proposal['end_kind']);
    $events = array_filter($this->events(), fn (array $event): bool => (int) $event['proposal_id'] === $this->proposal);
    $this->assertSame(['proposed'], array_column($events, 'kind'));
  }

  /**
   * Verifies the single stored end and returns its event.
   *
   * @return array<string, mixed>
   *   The decision event for the seeded proposal.
   */
  protected function assertDecision(string $kind, ?int $actor, ?string $path = NULL): array {
    $cause = $actor === NULL ? 'category_changed_automatically' : NULL;
    $proposal = $this->proposalRow();
    $this->assertNull($proposal['open_slot']);
    $this->assertSame($kind, $proposal['end_kind']);
    $this->assertSame($cause, $proposal['end_cause']);
    $this->assertGreaterThan(0, (int) $proposal['ended_at']);

    $events = $this->decisionEvents();
    $this->assertCount(1, $events);
    $event = $events[0];
    $this->assertSame($this->proposal, (int) $event['proposal_id']);
    $this->assertSame($kind, $event['kind']);
    $this->assertSame($cause, $event['cause']);
    $this->assertSame($actor, isset($event['actor_id']) ? (int) $event['actor_id'] : NULL);
    $this->assertSame($path, $event['system_path']);
    $this->assertSame((int) $proposal['ended_at'], (int) $event['recorded_at']);
    return $event;
  }

  /**
   * Installs the real Group relationship plugin for the given group bundle.
   */
  protected function installRelationshipType(string $bundle): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('group_relationship_type');
    $storage->createFromPlugin(GroupType::load($bundle), 'group_node:service_request')->save();
  }

  /**
   * Installs the report office field and the product's routing inputs.
   */
  protected function installOfficeFields(): void {
    GroupType::create(['id' => 'org', 'label' => 'Office', 'creator_membership' => FALSE])->save();
    GroupRole::create([
      'id' => 'jur-org_member', 'label' => 'Organisation member', 'group_type' => 'jur', 'scope' => 'individual',
    ])->save();
    $this->installRelationshipType('org');
    $this->field('group', 'org', 'field_jurisdiction', 'entity_reference', 'group');
    $this->field('group', 'org', 'field_service_categories', 'entity_reference', 'taxonomy_term', -1);
    $this->field('node', 'service_request', 'field_organisation', 'entity_reference', 'group', -1);
  }

  /**
   * Creates an office in a city, optionally mapped to a category.
   */
  protected function createOffice(string $name, ?Term $category = NULL, ?Group $city = NULL): Group {
    $office = Group::create([
      'type' => 'org',
      'label' => $name,
      'uid' => 1,
      'status' => TRUE,
      'field_jurisdiction' => ($city ?? $this->city)->id(),
      'field_service_categories' => $category?->id(),
    ]);
    $office->save();
    return $office;
  }

  /**
   * Creates a fixture field using its real Drupal field type.
   */
  protected function field(string $entity, string $bundle, string $name, string $type, ?string $target = NULL, int $cardinality = 1): void {
    if (!FieldStorageConfig::loadByName($entity, $name)) {
      FieldStorageConfig::create([
        'entity_type' => $entity,
        'field_name' => $name,
        'type' => $type,
        'settings' => $target === NULL ? [] : ['target_type' => $target],
        'cardinality' => $cardinality,
      ])->save();
    }
    if (!FieldConfig::loadByName($entity, $bundle, $name)) {
      FieldConfig::create([
        'entity_type' => $entity,
        'bundle' => $bundle,
        'field_name' => $name,
        'label' => $name,
      ])->save();
    }
  }

  /**
   * Creates a category the real GeoReport service can address by code.
   */
  private function category(string $label, string $code): Term {
    $term = Term::create([
      'vid' => 'service_category',
      'name' => $label,
      'field_service_code' => $code,
      'field_jurisdiction' => $this->city->id(),
    ]);
    $term->save();
    return $term;
  }

}
