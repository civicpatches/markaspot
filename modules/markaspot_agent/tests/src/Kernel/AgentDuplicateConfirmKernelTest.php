<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\markaspot_agent\AgentSettings;
use Drupal\markaspot_agent\Enum\CheckTrigger;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\Record\CheckInput;
use Drupal\markaspot_agent\Record\ValueSnapshot;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\taxonomy\Entity\Term;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies live duplicate confirmation closes reports and invalidates caches.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentDuplicateConfirmKernelTest extends AgentDashboardTestBase {

  use AgentDatabaseCacheTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'language',
    'file',
    'entity_reference_revisions',
    'paragraphs',
    'markaspot_nuxt',
    'markaspot_mail',
    'markaspot_dashboard',
  ];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $this->useDatabaseCacheBins($container);
  }

  /**
   * The open status term.
   */
  private Term $openStatus;

  /**
   * The closed status term.
   */
  private Term $closedStatus;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('paragraph');
    ConfigurableLanguage::createFromLangcode('de')->save();

    $this->openStatus = Term::create([
      'vid' => 'service_status',
      'name' => 'Open',
      'status' => 1,
      'field_open311_mapping' => 'open',
      'field_jurisdiction' => ['target_id' => $this->city->id()],
    ]);
    $this->openStatus->save();
    $this->closedStatus = Term::create([
      'vid' => 'service_status',
      'name' => 'Closed',
      'status' => 1,
      'field_open311_mapping' => 'closed',
      'field_jurisdiction' => ['target_id' => $this->city->id()],
    ]);
    $this->closedStatus->save();
    $this->config('markaspot_open311.settings')
      ->set('status_open', [(int) $this->openStatus->id() => (string) $this->openStatus->id()])
      ->set('status_closed', [(int) $this->closedStatus->id() => (string) $this->closedStatus->id()])
      ->save();

    ParagraphsType::create(['id' => 'status', 'label' => 'Status'])->save();
    $this->field('paragraph', 'status', 'field_status_term', 'entity_reference', 'taxonomy_term');
    $this->field('paragraph', 'status', 'field_status_note', 'text_long');

    FieldStorageConfig::create([
      'field_name' => 'field_status_notes',
      'entity_type' => 'node',
      'type' => 'entity_reference_revisions',
      'settings' => ['target_type' => 'paragraph'],
      'cardinality' => -1,
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_status_notes',
      'entity_type' => 'node',
      'bundle' => 'service_request',
      'label' => 'Status notes',
    ])->save();
  }

  /**
   * Confirming a duplicate updates status, note and evicts cache_entity.
   */
  public function testConfirmClosesReportAndInvalidatesEntityCache(): void {
    $this->container->get(AgentSettings::class)->enable((int) $this->city->id(), 10000);
    $original = $this->report('Original streetlight report.', $this->officeA);
    $original->set('request_id', '400-2026')->set('field_status', $this->openStatus->id());
    $original->save();
    $this->report = $this->report('Duplicate streetlight report.', $this->officeA);
    $this->report->set('request_id', '401-2026')->set('field_status', $this->openStatus->id());
    $this->report->save();

    $this->proposal = $this->openDuplicateProposal($this->report, $original, 7, 'Gleiche Laterne.');
    $closeNid = (int) $this->report->id();
    $keepNid = (int) $original->id();

    // Warm both persistent cache_entity and entity.memory_cache with the open
    // report before confirming, mirroring a real dashboard edit session.
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([$closeNid]);
    $warmed = Node::load($closeNid);
    $this->assertSame((int) $this->openStatus->id(), (int) $warmed->get('field_status')->target_id);
    $this->assertNotFalse($this->container->get('cache.entity')->get('values:node:' . $closeNid));

    // Wrong keep_nid/close_nid returns 409 report_changed for authorized users.
    [$conflictResponse, $conflictJson] = $this->postDecision(
      'confirm',
      $this->moderatorA,
      content: json_encode(['keep_nid' => $closeNid, 'close_nid' => $keepNid], JSON_THROW_ON_ERROR),
    );
    $this->assertSame(409, $conflictResponse->getStatusCode());
    $this->assertSame(['reason' => 'report_changed'], $conflictJson);

    // Confirm with matching keep_nid/close_nid succeeds and closes the report.
    [$response, $json] = $this->postDecision(
      'confirm',
      $this->moderatorA,
      content: json_encode(['keep_nid' => $keepNid, 'close_nid' => $closeNid], JSON_THROW_ON_ERROR),
    );
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame([
      'proposal' => $this->proposal,
      'state' => 'accepted',
      'kept' => ['nid' => $keepNid, 'request_id' => '400-2026'],
      'closed' => ['nid' => $closeNid, 'request_id' => '401-2026'],
    ], $json);

    // Without manual resetCache(), Node::load() must see the closed status and
    // duplicate status note immediately (proving confirmDuplicate ran outside
    // UncachedReads and evicted cache_entity and entity.memory_cache).
    $afterConfirm = Node::load($closeNid);
    $this->assertSame((int) $this->closedStatus->id(), (int) $afterConfirm->get('field_status')->target_id);
    $notes = $afterConfirm->get('field_status_notes')->referencedEntities();
    $this->assertCount(1, $notes);
    $this->assertSame((int) $this->closedStatus->id(), (int) $notes[0]->get('field_status_term')->target_id);
    $this->assertStringContainsString('400-2026', (string) $notes[0]->get('field_status_note')->value);

    // A fresh entity.memory_cache clear (simulating the next HTTP request) also
    // reads the closed status rather than a stale cache_entity entry.
    $this->container->get('entity.memory_cache')->deleteAll();
    $nextRequest = Node::load($closeNid);
    $this->assertSame((int) $this->closedStatus->id(), (int) $nextRequest->get('field_status')->target_id);

    // Per-report proposal endpoint now shows the accepted duplicate line.
    $doc = $this->dashboard($this->report, $this->moderatorA);
    $this->assertArrayNotHasKey('duplicateCard', $doc);
    $this->assertSame('übernommen', $doc['duplicateLine']['end']);
    $this->assertSame('400-2026', $doc['duplicateLine']['target']['number']);
  }

  /**
   * Opens a duplicate proposal through the record store.
   */
  private function openDuplicateProposal(NodeInterface $report, NodeInterface $target, int $distance, string $reason): int {
    $check = $this->records->createCheck(new CheckInput(
      (int) $report->id(),
      (int) $this->city->id(),
      ProposalStore::DUPLICATE_CAPABILITY,
      CheckTrigger::Published,
      (int) $this->source->id(),
      NULL,
      (int) $report->getRevisionId(),
      hash('sha256', (string) $report->get('body')->value),
      '1',
      0,
      hash('sha256', 'duplicate:1'),
      $this->model(),
      [],
      reportNumber: (string) $report->get('request_id')->value,
    ));
    $proposal = $this->records->openProposal(
      $check,
      NULL,
      new ValueSnapshot((int) $target->id(), (string) $target->get('request_id')->value),
      [],
      $reason,
      $distance,
    );
    $this->assertNotNull($proposal);
    return $proposal;
  }

}
