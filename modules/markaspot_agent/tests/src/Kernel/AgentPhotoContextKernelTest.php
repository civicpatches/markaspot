<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\markaspot_agent\AgentAttemptRunner;
use Drupal\markaspot_agent\AgentTools;
use Drupal\markaspot_agent\Enum\ToolName;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use Drupal\media\MediaInterface;
use Drupal\Tests\markaspot_agent\Stub\ScriptedAgentTransport as Transport;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies public photo descriptions, privacy holds, and revocation cleanup.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentPhotoContextKernelTest extends AgentSessionTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['media'];

  /**
   * Counter for unique fixture image filenames.
   */
  private int $fileCounter = 0;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);

    Role::load('anonymous')->grantPermission('view media')->save();

    MediaType::create([
      'id' => 'request_image',
      'label' => 'Request image',
      'source' => 'image',
      'source_configuration' => ['source_field' => 'field_media_image'],
    ])->save();

    FieldStorageConfig::create([
      'field_name' => 'field_media_image',
      'entity_type' => 'media',
      'type' => 'image',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_media_image',
      'entity_type' => 'media',
      'bundle' => 'request_image',
      'label' => 'Image',
    ])->save();

    $this->field('media', 'request_image', 'field_ai_metadata', 'string_long');
    $this->field('media', 'request_image', 'field_ai_privacy_flag', 'boolean');
    $this->field('media', 'request_image', 'field_ai_privacy_issues', 'string_long');

    FieldStorageConfig::create([
      'field_name' => 'field_request_media',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'media'],
      'cardinality' => FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED,
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_request_media',
      'entity_type' => 'node',
      'bundle' => 'service_request',
      'label' => 'Request media',
    ])->save();
  }

  /**
   * Includes masked, deduplicated public photo descriptions in read_report.
   */
  public function testReadReportIncludesCleanMaskedDeduplicatedPhotoDescriptions(): void {
    $this->createOffice('Trees team', $this->target);

    // Text-only report omits photo_descriptions completely.
    $textOnly = $this->newReport(['changed' => 1000]);
    $textOnly->save();
    $textCheck = $this->latestCheckId((int) $textOnly->id());
    $textAttempt = $this->records->beginAttempt($textCheck);
    $this->assertNotNull($textAttempt);
    $textRun = $this->container->get(AgentTools::class)->bind($textCheck, $textAttempt);
    $textPayload = $textRun('read_report', '{}');
    $this->assertArrayNotHasKey('photo_descriptions', $textPayload);

    // Batch upload duplicates + intake_suggestions + alt fallback + noise skip.
    $batchText = '<b>Abgebrochener Ast blockiert den Gehweg. Kontakt: citizen@example.org</b>';
    $m1 = $this->photoMedia(TRUE, json_encode(['description_de' => $batchText], JSON_THROW_ON_ERROR));
    $m2 = $this->photoMedia(TRUE, json_encode(['description_de' => $batchText], JSON_THROW_ON_ERROR));
    $m3 = $this->photoMedia(TRUE, json_encode([
      'intake_suggestions' => ['description' => 'Umgekippte Papiermülltonne neben dem Parkweg.'],
    ], JSON_THROW_ON_ERROR));
    $m4 = $this->photoMedia(TRUE, NULL, 'Documented situation as per description');
    $m5 = $this->photoMedia(TRUE, NULL, 'IMG_20261209.jpg');
    $m6 = $this->photoMedia(TRUE, NULL, 'Beschädigtes Verkehrsschild an der Kreuzung');
    $m7 = $this->photoMedia(TRUE, json_encode(['description' => 'Vierte Beschreibung wird gekappt.'], JSON_THROW_ON_ERROR));

    $report = $this->newReport([
      'changed' => 1000,
      'body' => ['value' => 'Siehe Foto.', 'format' => 'plain_text'],
      'field_request_media' => array_map(static fn (MediaInterface $m): array => ['target_id' => $m->id()], [
        $m1, $m2, $m3, $m4, $m5, $m6, $m7,
      ]),
    ]);
    $report->save();

    $check = $this->latestCheckId((int) $report->id());
    $attempt = $this->records->beginAttempt($check);
    $this->assertNotNull($attempt);
    $run = $this->container->get(AgentTools::class)->bind($check, $attempt);
    $payload = $run('read_report', '{}');

    $this->assertSame([
      'Abgebrochener Ast blockiert den Gehweg. Kontakt: [REDACTED email]',
      'Umgekippte Papiermülltonne neben dem Parkweg.',
      'Beschädigtes Verkehrsschild an der Kreuzung',
    ], $payload['photo_descriptions']);
  }

  /**
   * Fails closed on unpublished media and any persisted or raw privacy flag.
   */
  public function testPrivacyHoldsAndUnpublishedMediaAreExcluded(): void {
    $this->createOffice('Trees team', $this->target);

    $unpublished = $this->photoMedia(FALSE, json_encode(['description_de' => 'Unveröffentlichtes Foto'], JSON_THROW_ON_ERROR), 'Hidden alt');
    $flaggedField = $this->photoMedia(TRUE, json_encode(['description_de' => 'Mit Datenschutz-Flag'], JSON_THROW_ON_ERROR), 'Flagged alt', TRUE);
    $issuesField = $this->photoMedia(TRUE, json_encode(['description_de' => 'Mit Datenschutz-Hinweis'], JSON_THROW_ON_ERROR), 'Issues alt', FALSE, 'license_plate');
    $rawFlag = $this->photoMedia(TRUE, json_encode(['description_de' => 'Raw privacy flag', 'privacy_flag' => TRUE], JSON_THROW_ON_ERROR), 'Raw alt');
    $batchFlag = $this->photoMedia(TRUE, json_encode([
      'description_de' => 'Batch image privacy flag',
      'privacy_image_flags' => [FALSE, TRUE],
    ], JSON_THROW_ON_ERROR), 'Batch alt');
    $malformedMeta = $this->photoMedia(TRUE, '{not-valid-json', 'Malformed alt');
    $intakeFlag = $this->photoMedia(TRUE, json_encode([
      'intake_suggestions' => ['description' => 'Intake flagged', 'privacy_flag' => TRUE],
    ], JSON_THROW_ON_ERROR), 'Intake alt');

    $report = $this->newReport([
      'changed' => 1000,
      'body' => ['value' => 'Siehe Fotos.', 'format' => 'plain_text'],
      'field_request_media' => array_map(static fn (MediaInterface $m): array => ['target_id' => $m->id()], [
        $unpublished, $flaggedField, $issuesField, $rawFlag, $batchFlag, $malformedMeta, $intakeFlag,
      ]),
    ]);
    $report->save();

    $check = $this->latestCheckId((int) $report->id());
    $attempt = $this->records->beginAttempt($check);
    $this->assertNotNull($attempt);
    $run = $this->container->get(AgentTools::class)->bind($check, $attempt);
    $payload = $run('read_report', '{}');
    $this->assertArrayNotHasKey('photo_descriptions', $payload);
  }

  /**
   * Rejects stale reads on unpublish and clears derived text on revocation.
   */
  public function testPhotoContextEndToEndAndPrivacyRevocationClearsText(): void {
    $this->createOffice('Trees team', $this->target);
    $photo = $this->photoMedia(TRUE, json_encode([
      'description_de' => 'Ein großer abgebrochener Baumast liegt quer über dem Gehweg.',
    ], JSON_THROW_ON_ERROR));

    $report = $this->newReport([
      'changed' => 1000,
      'body' => ['value' => 'Siehe Foto.', 'format' => 'plain_text'],
      'field_request_media' => [['target_id' => $photo->id()]],
    ]);
    $report->save();

    // 1. Mid-attempt unpublish invalidates an earlier read_report result.
    $tools = $this->container->get(AgentTools::class);
    $checkId = $this->latestCheckId((int) $report->id());
    $attempt = $this->records->beginAttempt($checkId);
    $this->assertNotNull($attempt);
    $run = $tools->bind($checkId, $attempt);
    $firstRead = $run('read_report', '{}');
    $this->assertCount(1, $firstRead['photo_descriptions']);
    $earlier = [['tool' => ToolName::ReadReport, 'result' => $firstRead]];
    $this->assertNotNull($tools->prepare($checkId, $earlier));

    $photo->setUnpublished()->save();
    $stale = FALSE;
    try {
      $tools->prepare($checkId, $earlier);
    }
    catch (\UnexpectedValueException $exception) {
      $stale = $exception->getMessage() === AgentTools::STALE_TOOL_RESULT;
    }
    $this->assertTrue($stale, 'Unpublishing a photo mid-attempt must invalidate read_report.');

    // In-flight revocation before terminal write must be refused under lock.
    $revokedWrite = $run('propose_category', json_encode([
      'category_id' => (int) $this->target->id(),
      'reason' => 'Begründung aus inzwischen unveröffentlichtem Foto.',
    ], JSON_THROW_ON_ERROR));
    $this->assertSame(['refusal' => 'check_unavailable'], $revokedWrite);
    $this->assertNull($this->container->get(ProposalStore::class)->findOpen((int) $report->id(), ProposalStore::CATEGORY_CAPABILITY));

    // Re-publish and run a full scripted category check end-to-end.
    $photo->setPublished()->save();
    $this->records->finishAttempt($attempt, 0, NULL, NULL, NULL, releaseSlot: TRUE);

    $this->script(
      Transport::choice(Transport::call('read_report'), Transport::call('read_categories')),
      Transport::choice(Transport::call('propose_category', json_encode([
        'category_id' => (int) $this->target->id(),
        'reason' => 'Das angehängte Foto zeigt einen abgebrochenen Baumast, daher passt die Baumkategorie.',
      ], JSON_THROW_ON_ERROR))),
    );
    $this->assertTrue($this->container->get(AgentAttemptRunner::class)->wake($checkId));
    $this->assertCount(2, $this->outgoing);
    $this->assertStringContainsString('photo_descriptions', $this->outgoing[1]['body']);
    $this->assertStringContainsString('abgebrochener Baumast', $this->outgoing[1]['body']);

    $store = $this->container->get(ProposalStore::class);
    $open = $store->findOpen((int) $report->id(), ProposalStore::CATEGORY_CAPABILITY);
    $this->assertNotNull($open);

    // 2. Unpublishing the photo clears derived reasoning on the proposal.
    $photo->setUnpublished()->save();
    $this->assertNull($this->proposalReason($open['id']));

    // 3. Privacy-flagging a published photo clears derived reasoning.
    $photo->setPublished()->save();
    $this->setProposalReason($open['id'], 'Abgeleitet aus Foto.');
    $photo->set('field_ai_privacy_flag', TRUE)->save();
    $this->assertNull($this->proposalReason($open['id']));

    // 4. Deleting an attached photo clears derived reasoning.
    $photo->set('field_ai_privacy_flag', FALSE)->save();
    $this->setProposalReason($open['id'], 'Abgeleitet aus Foto.');
    $photo->delete();
    $this->assertNull($this->proposalReason($open['id']));

    // 5. Detaching a photo via report save clears derived reasoning.
    $secondPhoto = $this->photoMedia(TRUE, json_encode(['description_de' => 'Zweites Foto.'], JSON_THROW_ON_ERROR));
    $reloaded = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($report->id());
    $reloaded->set('field_request_media', [['target_id' => $secondPhoto->id()]])->save();
    $this->setProposalReason($open['id'], 'Abgeleitet aus zweitem Foto.');
    $reloaded = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($report->id());
    $reloaded->set('field_request_media', [])->save();
    $this->assertNull($this->proposalReason($open['id']));
  }

  /**
   * Creates a fixture request_image media entity with optional AI metadata.
   */
  private function photoMedia(
    bool $published,
    ?string $aiMetadata,
    string $alt = '',
    bool $privacyFlag = FALSE,
    string $privacyIssues = '',
  ): MediaInterface {
    $uri = sprintf('public://agent-photo-%d.png', ++$this->fileCounter);
    file_put_contents($uri, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    $file = File::create(['uri' => $uri, 'status' => 1]);
    $file->save();

    $values = [
      'bundle' => 'request_image',
      'name' => 'Fixture photo ' . $this->fileCounter,
      'status' => $published ? 1 : 0,
      'field_media_image' => [
        'target_id' => $file->id(),
        'alt' => $alt,
      ],
      'field_ai_privacy_flag' => $privacyFlag ? 1 : 0,
      'field_ai_privacy_issues' => $privacyIssues,
    ];
    if ($aiMetadata !== NULL) {
      $values['field_ai_metadata'] = $aiMetadata;
    }
    $media = Media::create($values);
    $media->save();
    return $media;
  }

  /**
   * Returns the latest category check ID for a report.
   */
  private function latestCheckId(int $nid): int {
    $id = (int) $this->database->select('markaspot_agent_check', 'c')
      ->fields('c', ['id'])
      ->condition('c.nid', $nid)
      ->condition('c.capability', ProposalStore::CATEGORY_CAPABILITY)
      ->orderBy('c.id', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchField();
    $this->assertGreaterThan(0, $id);
    return $id;
  }

  /**
   * Reads the stored proposal reasoning column.
   */
  private function proposalReason(int $proposalId): ?string {
    $value = $this->database->select('markaspot_agent_proposal', 'p')
      ->fields('p', ['reasoning'])
      ->condition('id', $proposalId)
      ->execute()
      ->fetchField();
    return is_string($value) ? $value : NULL;
  }

  /**
   * Restores proposal reasoning for revocation assertions.
   */
  private function setProposalReason(int $proposalId, string $reason): void {
    $this->database->update('markaspot_agent_proposal')
      ->fields(['reasoning' => $reason])
      ->condition('id', $proposalId)
      ->execute();
  }

}
