<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_ai\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Field\Entity\BaseFieldOverride;
use Drupal\Core\KeyValueStore\KeyValueDatabaseFactory;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Logger\RfcLoggerTrait;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupInterface;
use Drupal\group\Entity\GroupType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\markaspot_ai\Privacy\NameScreeningResult;
use Drupal\markaspot_ai\Privacy\PiiScreeningHold;
use Drupal\markaspot_ai\Privacy\RetainedPiiOriginal;
use Drupal\markaspot_ai\Service\AiClientService;
use Drupal\markaspot_ai\Service\NlpClientService;
use Drupal\markaspot_ai\Service\PendingNameScreening;
use Drupal\markaspot_nuxt\Service\ReviewBeforePublish;
use Drupal\markaspot_publisher\Plugin\QueueWorker\PublisherQueueWorker;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\user\Entity\User;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group as TestGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Reference;

/**
 * A failed personal-name screening is never treated as a clean result.
 *
 * Enables markaspot_ai and saves reports the ordinary way, so the real hook
 * lifecycle runs (field preSave before hook_node_presave, then insert/update
 * hooks); only the NLP container's HTTP transport (a Guzzle mock) and the
 * external provider client are replaced.
 */
#[TestGroup('markaspot_ai')]
#[RunTestsInSeparateProcesses]
final class PiiNameScreeningKernelTest extends KernelTestBase {

  use ContentModerationTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'node', 'text', 'filter', 'file', 'options',
    'entity', 'flexible_permissions', 'group',
    'entity_reference_revisions', 'paragraphs',
    'workflows', 'content_moderation', 'language',
    'markaspot_ai', 'markaspot_ai_pii_test',
    'taxonomy', 'markaspot_publisher',
  ];

  /**
   * Synthetic personal data.
   */
  private const NAME = 'Erika Mustermann';
  private const EMAIL = 'private@example.test';
  private const PROBE = 'Streetlight 17 flickers since Monday';

  /**
   * Jurisdiction with PII redaction enabled.
   */
  private GroupInterface $jurisdiction;

  /**
   * Queued HTTP answers of the NLP container.
   */
  private MockHandler $nlpHandler;

  /**
   * Requests made to the NLP container.
   */
  private array $nlpHistory = [];

  /**
   * Number of external provider calls.
   */
  private int $providerCalls = 0;

  /**
   * Options passed to the last external provider call.
   */
  private array $providerOptions = [];

  /**
   * Answer of the external provider, or an exception to throw.
   */
  private string|\Exception $providerAnswer = '{"names_found": []}';

  /**
   * Every log line written during the test, placeholders resolved.
   *
   * @var string[]
   */
  private array $logLines = [];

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
    $types = [
      'user', 'node', 'group', 'group_relationship', 'group_config_wrapper',
      'paragraph', 'content_moderation_state',
    ];
    foreach ($types as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('markaspot_ai', ['markaspot_ai_sentiment']);
    $this->installConfig(['system', 'user', 'field', 'node', 'filter', 'group', 'language']);

    NodeType::create(['type' => 'service_request', 'name' => 'Service Request'])->save();
    $this->addField('node', 'service_request', 'body', 'text_with_summary', [], [], TRUE);
    GroupType::create(['id' => 'jur', 'label' => 'Jurisdiction', 'creator_membership' => FALSE])->save();
    ParagraphsType::create(['id' => 'internal_remark', 'label' => 'Internal remark'])->save();
    $this->addField('paragraph', 'internal_remark', 'field_internal_remark_text', 'text_long');
    $this->addField('node', 'service_request', 'field_internal_remark', 'entity_reference_revisions', [
      'cardinality' => -1,
      'settings' => ['target_type' => 'paragraph'],
    ], [
      'handler' => 'default:paragraph',
      'handler_settings' => ['target_bundles' => ['internal_remark' => 'internal_remark']],
    ]);
    $this->addField('node', 'service_request', 'field_jurisdiction', 'entity_reference', [
      'settings' => ['target_type' => 'group'],
    ]);

    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    User::create(['uid' => 1, 'name' => 'root', 'status' => 1])->save();
    $this->jurisdiction = Group::create(['type' => 'jur', 'label' => 'Tenant']);
    $this->jurisdiction->save();

    // Tenant features come from markaspot_ai_pii_test's resolver stub.
    $this->useProvider('local_nlp');

    $this->nlpHandler = new MockHandler();
    $stack = HandlerStack::create($this->nlpHandler);
    $stack->push(Middleware::history($this->nlpHistory));
    $this->container->set('markaspot_ai.nlp_client', new NlpClientService(
      new Client(['handler' => $stack]),
      $this->container->get('config.factory'),
      $this->container->get('logger.factory'),
    ));

    $provider = $this->createMock(AiClientService::class);
    $provider->method('chat')->willReturnCallback(function (array $messages, array $options): array {
      $this->providerCalls++;
      $this->providerOptions = $options;
      if ($this->providerAnswer instanceof \Exception) {
        throw $this->providerAnswer;
      }
      return ['choices' => [['message' => ['content' => $this->providerAnswer]]]];
    });
    $this->container->set('markaspot_ai.client', $provider);

    $lines = &$this->logLines;
    $this->container->get('logger.factory')->addLogger(new class($lines) implements LoggerInterface {

      use RfcLoggerTrait;

      /**
       * Collected lines.
       *
       * @var string[]
       */
      private array $lines;

      public function __construct(array &$lines) {
        $this->lines = &$lines;
      }

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        $replace = [];
        foreach ($context as $key => $value) {
          if (is_scalar($value) || $value instanceof \Stringable) {
            $replace[$key] = (string) $value;
          }
        }
        $this->lines[] = strtr((string) $message, $replace);
      }

    });
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    putenv('MARKASPOT_AI_IONOS_KEY');
    putenv('AZURE_OPENAI_API_KEY');
    parent::tearDown();
  }

  /**
   * Creation saves regex-redacted text and records intent without screening.
   */
  public function testCreateQueuesScreeningWithoutCallingProvider(): void {
    putenv('MARKASPOT_AI_IONOS_KEY=test-key');
    $this->useProvider('ionos');
    $body = self::PROBE . ', ' . self::NAME . ', ' . self::EMAIL . '.';
    $node = $this->submit($body, FALSE);

    $this->assertSame(0, $this->providerCalls);
    $this->assertSame([], $this->nlpHistory);
    $this->assertFalse($node->isPublished());
    $hold = PiiScreeningHold::get($node);
    $this->assertSame(PiiScreeningHold::PENDING, $hold['reason']);
    $this->assertSame((int) $node->id(), $hold['nid']);
    $this->assertTrue($hold['publish']);
    $this->assertNotEmpty($hold['body_hash']);
    $this->assertStringContainsString(self::NAME, (string) $node->get('body')->value);
    $this->assertStringContainsString('[REDACTED email]', (string) $node->get('body')->value);
    $this->assertCount(1, $node->get('field_internal_remark')->referencedEntities());
    $this->assertSame(RetainedPiiOriginal::remarkText($body), $this->retainedOriginal($node)->get('field_internal_remark_text')->value);
  }

  /**
   * Screening covers translated values and summaries in a single request.
   */
  public function testTranslatedReportStaysUnpublished(): void {
    ConfigurableLanguage::createFromLangcode('de')->save();
    $translation_name = 'Max Beispiel';
    $summary = 'Reported by ' . self::NAME . '.';
    $translated_body = 'Meldung von ' . $translation_name . '.';
    $node = $this->newReport(self::PROBE);
    $node->get('body')->first()->set('summary', $summary);
    $node->addTranslation('de', [
      'title' => 'Meldung',
      'body' => ['value' => $translated_body, 'format' => 'plain_text'],
      'status' => 1,
    ]);
    $node->save();
    $this->assertFalse($node->isPublished());
    $this->assertFalse($node->getTranslation('de')->isPublished());
    $this->assertFalse(PiiScreeningHold::get($node)['publish']);
    $this->assertSame([], $this->nlpHistory);
    $this->assertCount(0, $node->get('field_internal_remark'));

    $creation_revision = $node->getRevisionId();
    $this->nlpHandler->append($this->healthy(), $this->redacted(['name: ' . self::NAME, 'name: ' . $translation_name]));
    $stored = $this->screen($node);
    $this->assertCount(2, $this->nlpHistory, 'One health check and one screening request.');
    $payload = json_decode((string) $this->nlpHistory[1]['request']->getBody(), TRUE, flags: JSON_THROW_ON_ERROR);
    $this->assertSame(implode("\n\n", [self::PROBE, $summary, $translated_body]), $payload['text']);
    $this->assertFalse(PiiScreeningHold::isHeld($stored));
    $this->assertFalse($stored->isPublished());
    $this->assertFalse($stored->getTranslation('de')->isPublished());
    $revision = $this->container->get('entity_type.manager')->getStorage('node')->loadRevision($creation_revision);
    foreach ([$stored, $revision] as $copy) {
      $this->assertSame(self::PROBE, $copy->get('body')->value);
      $this->assertSame('Reported by [REDACTED name].', $copy->get('body')->summary);
      $this->assertSame('Meldung von [REDACTED name].', $copy->getTranslation('de')->get('body')->value);
    }
  }

  /**
   * Adding a translation preserves the report's screening hold.
   */
  #[DataProvider('translationHoldCases')]
  public function testNewTranslationStaysUnpublishedWhileHeld(string $reason, bool $moderated): void {
    ConfigurableLanguage::createFromLangcode('de')->save();
    if ($moderated) {
      $workflow = $this->createEditorialWorkflow();
      $workflow->getTypePlugin()->addEntityTypeAndBundle('node', 'service_request');
      $workflow->save();
    }
    $node = $this->submit(self::PROBE, FALSE);
    if ($reason !== PiiScreeningHold::PENDING) {
      $this->nlpHandler->append(new Response(503));
      $node = $this->screen($node);
    }
    $hold = PiiScreeningHold::get($node);
    $this->assertSame($reason, $hold['reason'] ?? NULL);
    $this->assertFalse($node->isPublished());

    $translation = $node->addTranslation('de', [
      'title' => 'Meldung',
      'body' => ['value' => 'Meldung von ' . self::NAME, 'format' => 'plain_text'],
      'status' => 1,
    ]);
    if ($moderated) {
      $translation->set('moderation_state', 'published');
    }
    $translation->save();

    $stored = Node::load($node->id());
    $this->assertTrue($stored->hasTranslation('de'));
    $this->assertFalse($stored->isPublished());
    $this->assertFalse($stored->getTranslation('de')->isPublished());
    $this->assertSame($hold, PiiScreeningHold::get($stored));
    if ($moderated) {
      $this->assertSame('draft', $stored->getTranslation('de')->get('moderation_state')->value);
    }
  }

  /**
   * Hold and moderation states for translations added on update.
   */
  public static function translationHoldCases(): array {
    return [
      'pending' => [PiiScreeningHold::PENDING, FALSE],
      'failed' => [NameScreeningResult::REASON_UNAVAILABLE, FALSE],
      'moderated pending' => [PiiScreeningHold::PENDING, TRUE],
      'moderated failed' => [NameScreeningResult::REASON_UNAVAILABLE, TRUE],
    ];
  }

  /**
   * Staff can release a hold by publishing a stored translation.
   */
  public function testPublishingExistingTranslationReleasesHold(): void {
    ConfigurableLanguage::createFromLangcode('de')->save();
    $node = $this->newReport(self::PROBE);
    $translation = $node->addTranslation('de', ['title' => 'Meldung']);
    $node->save();
    $this->assertSame(PiiScreeningHold::PENDING, PiiScreeningHold::get($node)['reason'] ?? NULL);
    $this->assertFalse($translation->isPublished());

    $translation->setPublished()->save();

    $stored = $this->screen($node);
    $this->assertFalse($stored->isPublished());
    $this->assertTrue($stored->getTranslation('de')->isPublished());
    $this->assertFalse(PiiScreeningHold::isHeld($stored));
    $this->assertSame([], $this->nlpHistory);
  }

  /**
   * The tenant's unpublished default is preserved after a clean result.
   */
  public function testUnpublishedIntentStaysUnpublished(): void {
    $definition = $this->container->get('entity_field.manager')->getBaseFieldDefinitions('node')['status'];
    BaseFieldOverride::createFromBaseFieldDefinition($definition, 'service_request')->setDefaultValue(0)->save();
    $node = Node::create([
      'type' => 'service_request',
      'title' => 'Report',
      'body' => ['value' => self::PROBE, 'format' => 'plain_text'],
      'field_jurisdiction' => $this->jurisdiction->id(),
    ]);
    $this->assertFalse($node->isPublished());
    $node->save();
    $this->assertFalse(PiiScreeningHold::get($node)['publish']);

    $this->nlpHandler->append($this->healthy(), $this->redacted([]));
    $stored = $this->screen($node);
    $this->assertFalse(PiiScreeningHold::isHeld($stored));
    $this->assertFalse($stored->isPublished());
    $this->assertSame($node->getRevisionId(), $stored->getRevisionId());
  }

  /**
   * Publication intent observes a decision made in entity presave.
   */
  public function testLateCreateDecisionControlsIntent(): void {
    $this->container->get('state')->set('markaspot_ai_pii_test.unpublish_on_create', TRUE);
    $node = $this->submit(self::PROBE, FALSE);
    $this->assertFalse(PiiScreeningHold::get($node)['publish']);

    $this->nlpHandler->append($this->healthy(), $this->redacted([]));
    $stored = $this->screen($node);
    $this->assertFalse(PiiScreeningHold::isHeld($stored));
    $this->assertFalse($stored->isPublished());
  }

  /**
   * A review hold or a publisher veto takes priority over publication intent.
   */
  public function testOtherPublicationHoldsKeepPriority(): void {
    $review = $this->submit(self::PROBE . ' review.', FALSE);
    $vetoed = $this->submit(self::PROBE . ' veto.', FALSE);
    $this->assertTrue(PiiScreeningHold::get($review)['publish']);
    $this->assertTrue(PiiScreeningHold::get($vetoed)['publish']);
    $this->container->get('keyvalue')->get(ReviewBeforePublish::COLLECTION)->set((string) $review->id(), ['created' => 1]);
    $this->container->get('state')->set('markaspot_ai_pii_test.publisher_veto', (int) $vetoed->id());

    $this->nlpHandler->append($this->healthy(), $this->redacted([]), $this->healthy(), $this->redacted([]));
    $review = $this->screen($review);
    $this->assertFalse($review->isPublished());
    $this->assertFalse(PiiScreeningHold::isHeld($review));
    $this->assertTrue($this->container->get('markaspot_nuxt.review_before_publish')->isHeld($review));
    $this->assertFalse(Node::load($vetoed->id())->isPublished());
    $this->assertFalse(PiiScreeningHold::isHeld($vetoed));
  }

  /**
   * The final veto sees a workspace change made during the provider call.
   */
  public function testPublicationChecksFreshWorkspaceState(): void {
    $this->jurisdiction->setPublished()->save();
    $node = $this->submit(self::PROBE, FALSE);
    $this->assertTrue(PiiScreeningHold::get($node)['publish']);
    $this->container->get('state')->set('markaspot_ai_pii_test.check_workspace_status', TRUE);

    $workspace_id = $this->jurisdiction->id();
    $this->nlpHandler->append($this->healthy(), function () use ($workspace_id): Response {
      // Simulate another request closing the workspace without clearing this
      // request's static entity cache.
      Group::load($workspace_id);
      $this->container->get('database')->update('groups_field_data')
        ->fields(['status' => 0])->condition('id', $workspace_id)->execute();
      return $this->redacted([]);
    });

    $stored = $this->screen($node);
    $this->assertFalse($stored->isPublished());
    $this->assertFalse(PiiScreeningHold::isHeld($stored));
    $this->assertFalse(Group::load($workspace_id)->isPublished());
  }

  /**
   * Staff publication before screening releases the hold and preserves text.
   */
  public function testPublicationBeforeScreeningWins(): void {
    $node = $this->submit(self::PROBE . ', ' . self::NAME, FALSE);
    $node->setPublished()->save();
    $stored = $this->screen($node);

    $this->assertNotHeld($stored);
    $this->assertSame($node->getRevisionId(), $stored->getRevisionId());
    $this->assertSame($node->get('body')->value, $stored->get('body')->value);
    $this->assertSame([], $this->nlpHistory);
  }

  /**
   * A description changed before or during screening goes to staff review.
   */
  public function testEditedDescriptionIsNeverOverwritten(): void {
    $before = $this->submit(self::PROBE . ', ' . self::NAME, FALSE);
    $before->set('body', ['value' => 'Edited before screening.', 'format' => 'plain_text']);
    $before->setNewRevision(TRUE);
    $before->save();
    $this->assertHeld($this->screen($before), NameScreeningResult::REASON_CHANGED);
    $this->assertSame([], $this->nlpHistory);

    $during = $this->submit(self::PROBE . ', ' . self::NAME, FALSE);
    $this->nlpHandler->append($this->healthy(), function () use ($during): Response {
      $this->assertFalse($this->container->get('database')->inTransaction());
      $during->set('body', ['value' => 'Edited during screening.', 'format' => 'plain_text']);
      $during->setNewRevision(TRUE);
      $during->save();
      return $this->redacted(['name: ' . self::NAME]);
    });
    $stored = $this->screen($during);
    $this->assertHeld($stored, NameScreeningResult::REASON_CHANGED);
    $this->assertSame('Edited during screening.', $stored->get('body')->value);
  }

  /**
   * Cron recovers old holds, skipping new or already locked reports.
   */
  public function testCronRecoversOldPendingScreeningUnderLock(): void {
    $node = $this->submit(self::PROBE . ', ' . self::NAME, FALSE);
    markaspot_ai_cron();
    $this->assertSame([], $this->nlpHistory);
    $hold = PiiScreeningHold::get($node);
    $hold['created'] -= 301;
    $this->container->get('keyvalue')->get(PiiScreeningHold::COLLECTION)->set($node->uuid(), $hold);

    $other = new DatabaseLockBackend($this->container->get('database'));
    $key = PendingNameScreening::LOCK_PREFIX . $node->id();
    $this->assertTrue($other->acquire($key));
    markaspot_ai_cron();
    $this->assertSame($hold, PiiScreeningHold::get($node));
    $this->assertSame([], $this->nlpHistory);
    $other->release($key);

    $this->nlpHandler->append($this->healthy(), $this->redacted(['name: ' . self::NAME]));
    markaspot_ai_cron();
    $stored = $this->screen($node);
    $this->assertNotHeld($stored);
    $this->assertCount(2, $this->nlpHistory, 'Cron and destruct screened only once.');
  }

  /**
   * A failed health check holds the report and never calls an external API.
   */
  public function testHealthCheckFailureHoldsReport(): void {
    $this->nlpHandler->append(new Response(503));

    $node = $this->submit(self::PROBE . ', reported by ' . self::NAME . '.');

    $this->assertHeld($node, NameScreeningResult::REASON_UNAVAILABLE);
    $this->assertStringContainsString(self::NAME, (string) $node->get('body')->value, 'Nothing was redacted: the text was not screened.');
    $this->assertNull($this->retainedOriginal($node), 'No original is retained when nothing was redacted.');
    $this->assertSame(0, $this->providerCalls, 'An explicitly selected local provider never fails over to an external one.');
    $this->assertLogsFreeOfCitizenText();
  }

  /**
   * A timed-out request holds the report; regex redaction still applies.
   */
  public function testRequestTimeoutHoldsReport(): void {
    $this->nlpHandler->append(
      $this->healthy(),
      new ConnectException('cURL error 28: Operation timed out', new Request('POST', '/redact')),
    );

    $node = $this->submit(self::PROBE . '. Mail me at ' . self::EMAIL . ', ' . self::NAME . '.');

    $this->assertHeld($node, NameScreeningResult::REASON_REQUEST_FAILED);
    $this->assertStringNotContainsString(self::EMAIL, (string) $node->get('body')->value);
    $this->assertStringContainsString('[REDACTED email]', (string) $node->get('body')->value);
    $original = $this->retainedOriginal($node);
    $this->assertNotNull($original);
    $this->assertTrue(RetainedPiiOriginal::isMarked($original));
    $this->assertLogsFreeOfCitizenText();
  }

  /**
   * Unusable payloads are failures, not "no names".
   */
  public function testMalformedOutputHoldsReport(): void {
    $this->nlpHandler->append($this->healthy(), new Response(200, [], '{"status": "ok"}'));
    $first = $this->submit(self::PROBE . ' (1)');
    $this->assertHeld($first, NameScreeningResult::REASON_MALFORMED);

    $this->nlpHandler->append($this->healthy(), new Response(200, [], '{"redacted": "x", "entities_found": "name: Erika"}'));
    $second = $this->submit(self::PROBE . ' (2)');
    $this->assertHeld($second, NameScreeningResult::REASON_MALFORMED);

    $this->nlpHandler->append($this->healthy(), new Response(200, [], 'not json'));
    $third = $this->submit(self::PROBE . ' (3)');
    $this->assertHeld($third, NameScreeningResult::REASON_MALFORMED);

    // A redacted text without an entity list is not "nothing found".
    foreach ([
      '{"redacted": "[REDACTED name]"}',
      '{"redacted": "x", "entities_found": null}',
      '{"redacted": "x", "entities_found": [42]}',
      '{"redacted": "x", "entities_found": [{"type": "name"}]}',
      '{"redacted": "x", "entities_found": ["name: "]}',
      '{"redacted": "x", "entities_found": {"a": "name: Erika"}}',
    ] as $i => $payload) {
      $this->nlpHandler->append($this->healthy(), new Response(200, [], $payload));
      $node = $this->submit(self::PROBE . ' (payload ' . $i . ')');
      $this->assertHeld($node, NameScreeningResult::REASON_MALFORMED);
    }
  }

  /**
   * A successful empty result keeps the ordinary path.
   */
  public function testSuccessfulEmptyResultPublishes(): void {
    $this->nlpHandler->append($this->healthy(), $this->redacted([]));

    $node = $this->submit(self::PROBE . '.');

    $this->assertNotHeld($node);
    $this->assertSame(self::PROBE . '.', $node->get('body')->value);
    $this->assertSame([], $node->get('field_internal_remark')->referencedEntities());
  }

  /**
   * Detected names are redacted and the report is published.
   */
  public function testDetectedNamesAreRedacted(): void {
    $this->nlpHandler->append($this->healthy(), $this->redacted(['name: ' . self::NAME]));

    $body = self::PROBE . ', reported by ' . self::NAME . '.';
    $node = $this->submit($body, FALSE);
    $creation_revision = (int) $node->getRevisionId();
    // An unrelated edit may already have copied the body to another revision.
    $node->setTitle('Edited title')->setNewRevision(TRUE);
    $node->save();
    $node = $this->screen($node);

    $this->assertNotHeld($node);
    $this->assertStringNotContainsString(self::NAME, (string) $node->get('body')->value);
    $this->assertStringContainsString('[REDACTED name]', (string) $node->get('body')->value);
    $this->assertSame('Edited title', $node->label());
    $original = $this->retainedOriginal($node);
    $this->assertCount(1, $node->get('field_internal_remark')->referencedEntities());
    $this->assertNotNull($original);
    $this->assertSame(RetainedPiiOriginal::remarkText($body), $original->get('field_internal_remark_text')->value);
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $ids = array_keys($storage->getQuery()->allRevisions()->accessCheck(FALSE)
      ->condition('nid', $node->id())->execute());
    $this->assertContains($creation_revision, $ids);
    foreach ($storage->loadMultipleRevisions($ids) as $revision) {
      $this->assertStringNotContainsString(self::NAME, (string) $revision->get('body')->value);
    }
  }

  /**
   * Ordinary report nouns are not redacted while real names are scrubbed.
   */
  public function testCommonNounFalsePositivesAreNotRedactedWhileRealNamesAre(): void {
    // 1. Local NLP: full name, case variant, wrapped punctuation, and phone.
    $this->nlpHandler->append($this->healthy(), $this->redacted([
      'name: Erika',
      'name: Erika Mustermann',
      'name: (Erika)',
      'phone: 030 23125000',
    ]));
    $erika = $this->submit('Erika Mustermann (ERIKA), Tel. 030 23125000, meldet einen Schaden.');
    $this->assertNotHeld($erika);
    $this->assertSame(
      '[REDACTED name] ([REDACTED name]), Tel. [REDACTED phone], meldet einen Schaden.',
      $erika->get('body')->value,
    );

    // 2. Local NLP: landmark preserved while reporter name is redacted.
    $this->nlpHandler->append($this->healthy(), $this->redacted([
      'name: Jonas Becker',
    ]));
    $jonas = $this->submit('Laterne am Konrad-Adenauer-Platz defekt, gemeldet von Jonas Becker.');
    $this->assertNotHeld($jonas);
    $this->assertSame('Laterne am Konrad-Adenauer-Platz defekt, gemeldet von [REDACTED name].', $jonas->get('body')->value);

    // 3. Local NLP: ASCII "Muell" returned twice is dropped; no remark saved.
    $this->nlpHandler->append($this->healthy(), $this->redacted([
      'name: Muell',
      'name: Muell',
    ]));
    $muell_text = 'Muell im Goethepark neben der Schillerschule.';
    $muell = $this->submit($muell_text);
    $this->assertNotHeld($muell);
    $this->assertSame($muell_text, $muell->get('body')->value);
    $this->assertSame([], $muell->get('field_internal_remark')->referencedEntities());

    // 4. Local NLP: single surname after "Herr" is kept and redacted.
    $this->nlpHandler->append($this->healthy(), $this->redacted([
      'name: Yilmaz',
      'location: Bismarckstrasse',
    ]));
    $yilmaz = $this->submit('Herr Yilmaz parkt in der Bismarckstrasse.');
    $this->assertNotHeld($yilmaz);
    $this->assertSame('Herr [REDACTED name] parkt in der Bismarckstrasse.', $yilmaz->get('body')->value);

    // 5. Local NLP: titled dictionary collision proves source text wiring.
    $this->nlpHandler->append($this->healthy(), $this->redacted(['name: Muell']));
    $nlp_titled = $this->submit('Herr „Muell“ meldet ein Schlagloch.');
    $this->assertNotHeld($nlp_titled);
    $this->assertSame('Herr „[REDACTED name]“ meldet ein Schlagloch.', $nlp_titled->get('body')->value);

    // 6. Cloud LLM path: ASCII "Muell" is dropped, real & titled names stay.
    putenv('AZURE_OPENAI_API_KEY=test-azure-key');
    $this->useProvider('azure');
    $this->providerAnswer = '{"names_found": ["Muell"]}';
    $azure_muell_text = 'Im Goethepark neben der Schillerschule liegt Muell.';
    $azure_muell = $this->submit($azure_muell_text);
    $this->assertNotHeld($azure_muell);
    $this->assertSame($azure_muell_text, $azure_muell->get('body')->value);
    $this->assertSame([], $azure_muell->get('field_internal_remark')->referencedEntities());

    $this->providerAnswer = '{"names_found": ["Muell", "Mueller"]}';
    $azure_mixed = $this->submit('Nachbar Mueller meldet Muell am Wegesrand.');
    $this->assertNotHeld($azure_mixed);
    $this->assertSame('Nachbar [REDACTED name] meldet Muell am Wegesrand.', $azure_mixed->get('body')->value);

    // Cloud LLM: titled dictionary collision proves source text wiring.
    $this->providerAnswer = '{"names_found": ["Muell"]}';
    $azure_titled = $this->submit('Herr Muell meldet ein Schlagloch.');
    $this->assertNotHeld($azure_titled);
    $this->assertSame('Herr [REDACTED name] meldet ein Schlagloch.', $azure_titled->get('body')->value);

    // 7. Multibyte UTF-8 names ending in 0x9C/0xAB/0x80/0xBB bytes stay valid.
    $this->useProvider('local_nlp');
    $this->nlpHandler->append($this->healthy(), $this->redacted([
      'name: AYŞE GÜLÜ',
      'name: Zoë',
      'name: Владимир',
      'name: Anna',
    ]));
    $utf8_node = $this->submit('AYŞE GÜLÜ, Zoë, Владимир und Anna melden einen Schaden.');
    $this->assertNotHeld($utf8_node);
    $this->assertSame(
      '[REDACTED name], [REDACTED name], [REDACTED name] und [REDACTED name] melden einen Schaden.',
      $utf8_node->get('body')->value,
    );

    // 8. Overlapping candidate spans merge cleanly without leaking surnames.
    $this->nlpHandler->append($this->healthy(), $this->redacted([
      'name: Anna',
      'name: Anna Maria',
      'name: Maria Schmidt',
    ]));
    $overlap_node = $this->submit('Gemeldet von Anna Maria Schmidt.');
    $this->assertNotHeld($overlap_node);
    $this->assertSame('Gemeldet von [REDACTED name].', $overlap_node->get('body')->value);

    // 9. Spoofed "[REDACTED Mustermann]" is still redacted while genuine
    // generated markers stay intact even when a candidate spans across them.
    $this->nlpHandler->append($this->healthy(), $this->redacted([
      'name: Mustermann',
      'name: Anna [REDACTED email]',
    ]));
    $marker_node = $this->submit('Nachbar [REDACTED Mustermann] und Anna anna@example.test.');
    $this->assertNotHeld($marker_node);
    $this->assertSame(
      'Nachbar [REDACTED [REDACTED name]] und [REDACTED name] [REDACTED email].',
      $marker_node->get('body')->value,
    );

    // 10. Numeric PII approved by the filter (birth date, even next to a
    // marker) is actually replaced end-to-end.
    $this->nlpHandler->append($this->healthy(), $this->redacted([
      'name: 12.05.1984',
      'name: 12.05.1984 [REDACTED email]',
    ]));
    $numeric_node = $this->submit('Geboren 12.05.1984, Mail anna@example.test, alt 12.05.1984 anna@example.test.');
    $this->assertNotHeld($numeric_node);
    $this->assertSame(
      'Geboren [REDACTED name], Mail [REDACTED email], alt [REDACTED name] [REDACTED email].',
      $numeric_node->get('body')->value,
    );

    // 11. Self-overlapping repeated candidate merges all occurrences cleanly.
    $this->nlpHandler->append($this->healthy(), $this->redacted([
      'name: Anna Anna',
    ]));
    $self_overlap = $this->submit('Anna Anna Anna.');
    $this->assertNotHeld($self_overlap);
    $this->assertSame('[REDACTED name].', $self_overlap->get('body')->value);
  }

  /**
   * After an outage new reports pass again; publishing releases a hold.
   */
  public function testRecoveryAfterOutage(): void {
    $this->nlpHandler->append(new ConnectException('Connection refused', new Request('GET', '/health')));
    $held = $this->submit(self::PROBE . ' during outage.');
    $this->assertHeld($held, NameScreeningResult::REASON_UNAVAILABLE);

    $this->nlpHandler->append($this->healthy(), $this->redacted([]));
    $later = $this->submit(self::PROBE . ' after recovery.');
    $this->assertNotHeld($later);

    // Staff reviewed the text and publish it (hook_node_update releases).
    $held->setPublished();
    $held->save();
    $this->assertTrue(Node::load($held->id())->isPublished());
    $this->assertFalse(PiiScreeningHold::isHeld($held));
    $this->assertSame([], PiiScreeningHold::heldIds());
  }

  /**
   * External name screening uses one attempt with short timeouts.
   */
  public function testExternalNameScreeningUsesBoundedChatOptions(): void {
    putenv('MARKASPOT_AI_IONOS_KEY=test-key');
    $this->useProvider('ionos');

    $node = $this->submit(self::PROBE . '.');

    $this->assertSame(1, $this->providerCalls);
    $this->assertSame(NameScreeningResult::LLM_MAX_ATTEMPTS, $this->providerOptions['max_attempts']);
    $this->assertSame(15, $this->providerOptions['timeout']);
    $this->assertSame(5, $this->providerOptions['connect_timeout']);
    $this->assertNotHeld($node);
  }

  /**
   * A primary timeout uses bounded NLP requests and holds an unscreened report.
   */
  public function testExternalTimeoutUsesBoundedNlpFallbackAndHoldsReport(): void {
    putenv('MARKASPOT_AI_IONOS_KEY=test-key');
    $this->useProvider('ionos');
    $this->providerAnswer = new \RuntimeException('Provider request timed out.');
    $this->nlpHandler->append(
      $this->healthy(),
      new ConnectException('cURL error 28: Operation timed out', new Request('POST', '/redact')),
    );

    $node = $this->submit(self::PROBE . ', reported by ' . self::NAME . '.');

    $this->assertSame(1, $this->providerCalls);
    $this->assertCount(2, $this->nlpHistory);
    [$health, $redact] = $this->nlpHistory;
    $this->assertStringEndsWith('/health', $health['request']->getUri()->getPath());
    $this->assertSame(3, $health['options']['timeout']);
    $this->assertSame(3, $health['options']['connect_timeout']);
    $this->assertStringEndsWith('/redact', $redact['request']->getUri()->getPath());
    $this->assertSame(30, $redact['options']['timeout']);
    $this->assertSame(10, $redact['options']['connect_timeout']);
    $this->assertHeld($node, NameScreeningResult::REASON_REQUEST_FAILED);
  }

  /**
   * A failing external provider falls back to the local service only.
   */
  public function testExternalFailureFallsBackToLocalServiceOnly(): void {
    putenv('MARKASPOT_AI_IONOS_KEY=test-key');
    $this->useProvider('ionos');

    $this->providerAnswer = new \RuntimeException('Provider said: ' . self::NAME);
    $this->nlpHandler->append(new Response(503));
    $node = $this->submit(self::PROBE . ', reported by ' . self::NAME . '.');
    $this->assertSame(1, $this->providerCalls);
    $this->assertHeld($node, NameScreeningResult::REASON_UNAVAILABLE);
    $this->assertLogsFreeOfCitizenText();

    // An answer without a names_found list is not clean either.
    $this->providerAnswer = 'I cannot help with that.';
    $this->nlpHandler->append($this->healthy(), $this->redacted([]));
    $clean = $this->submit(self::PROBE . ' again.');
    $this->assertSame(2, $this->providerCalls);
    $this->assertNotHeld($clean, 'The local service screened it after the unusable answer.');

    // A names_found list with a non-name entry is not clean either.
    $this->providerAnswer = '{"names_found": [42]}';
    $this->nlpHandler->append(new Response(503));
    $odd = $this->submit(self::PROBE . ' odd.');
    $this->assertHeld($odd, NameScreeningResult::REASON_UNAVAILABLE);

    // A parseable empty answer is clean without touching the local service.
    $this->providerAnswer = '{"names_found": []}';
    $direct = $this->submit(self::PROBE . ' once more.');
    $this->assertNotHeld($direct);
    $this->assertSame(0, $this->nlpHandler->count());
  }

  /**
   * Remarks are stored with an ordinary save and point at their report.
   */
  public function testRemarksAreStoredWithTheReport(): void {
    $this->nlpHandler->append($this->healthy(), $this->redacted(['name: ' . self::NAME]));
    $body = self::PROBE . ', ' . self::NAME . ', ' . self::EMAIL . '.';
    $node = $this->submit($body, FALSE);
    $retained_id = $this->retainedOriginal($node)->id();
    $node = $this->screen($node);

    $this->assertSame(1, $this->paragraphCount());
    $original = $this->retainedOriginal($node);
    $this->assertNotNull($original);
    $this->assertSame($retained_id, $original->id());
    $this->assertSame(RetainedPiiOriginal::remarkText($body), $original->get('field_internal_remark_text')->value);
    $this->assertSame((string) $node->id(), (string) $original->get('parent_id')->value);
    $this->assertSame('node', $original->get('parent_type')->value);
    $this->assertSame('field_internal_remark', $original->get('parent_field_name')->value);
    $this->assertTrue(RetainedPiiOriginal::isMarked($original));

    // The failed-screening notice is stored the same way.
    $this->nlpHandler->append(new Response(503));
    $held = $this->submit(self::PROBE . ' held.');
    $this->assertHeld($held, NameScreeningResult::REASON_UNAVAILABLE);
    foreach ($held->get('field_internal_remark')->referencedEntities() as $remark) {
      $this->assertSame((string) $held->id(), (string) $remark->get('parent_id')->value);
    }
  }

  /**
   * A failed report save rolls back the remarks and the hold.
   */
  public function testFailedReportSaveLeavesNothingBehind(): void {
    // KernelTestBase keeps key/value in memory; a real site stores the holds
    // in the database, inside the report's transaction.
    $this->container->set('keyvalue', new KeyValueDatabaseFactory(
      $this->container->get('serialization.phpserialize'),
      $this->container->get('database'),
    ));
    // Successful submissions first, so every table a save touches exists:
    // creating one lazily is DDL, which implicitly commits an open MySQL
    // transaction and never happens on a real site.
    $this->nlpHandler->append($this->healthy(), $this->redacted(['name: ' . self::NAME]));
    $this->submit(self::PROBE . ', ' . self::NAME . ', warm-up.');
    $this->nlpHandler->append(new Response(503));
    $this->submit(self::PROBE . ' warm-up held.');
    $paragraphs = $this->paragraphCount();
    $nodes = $this->nodeCount();
    $holds = count(PiiScreeningHold::heldIds());

    $this->container->get('state')->set('markaspot_ai_pii_test.fail_report_insert', TRUE);

    $redacted = $this->newReport(self::PROBE . ', ' . self::EMAIL . '.');
    $this->assertSaveFails($redacted);

    $held = $this->newReport(self::PROBE . ' held.');
    $this->assertSaveFails($held);

    $this->assertSame($paragraphs, $this->paragraphCount(), 'No orphaned paragraph holds the original text.');
    $this->assertSame($nodes, $this->nodeCount());
    $this->assertFalse(PiiScreeningHold::isHeld($held), 'The hold rolled back with the report.');
    $this->assertCount($holds, PiiScreeningHold::heldIds());
  }

  /**
   * Provider usage stays booked when applying the screening result fails.
   */
  public function testProviderUsageSurvivesFailedScreeningUpdate(): void {
    $this->installSchema('markaspot_ai', ['markaspot_ai_token_usage']);
    $this->container->set('keyvalue', new KeyValueDatabaseFactory(
      $this->container->get('serialization.phpserialize'),
      $this->container->get('database'),
    ));
    putenv('MARKASPOT_AI_IONOS_KEY=test-key');
    $this->useProvider('ionos');
    $GLOBALS['config']['markaspot_ai.settings']['token_tracking'] = ['enabled' => TRUE, 'daily_limit' => 0];
    $GLOBALS['config']['markaspot_ai.settings']['providers']['ionos'] = [
      'api_url' => 'https://provider.test/v1',
      'chat_model' => 'names-model',
    ];
    $answers = new MockHandler();
    $this->container->set('markaspot_ai.client', new AiClientService(
      new Client(['handler' => HandlerStack::create($answers)]),
      $this->container->get('config.factory'),
      $this->container->get('logger.factory'),
      $this->container->get('markaspot_ai.token_tracking'),
    ));
    $answer = fn(): Response => new Response(200, [], json_encode([
      'choices' => [['message' => ['content' => '{"names_found": []}'], 'finish_reason' => 'stop']],
      'usage' => ['prompt_tokens' => 40, 'completion_tokens' => 5],
    ]));

    // A successful submission first, so every table a save touches exists:
    // creating one lazily is DDL, which commits an open MySQL transaction.
    $answers->append($answer());
    $this->assertNotHeld($this->submit(self::PROBE . ' warm-up.'), 'The provider screened it clean.');
    $this->assertSame(1, $this->usageRowCount());

    $node = $this->submit(self::PROBE . ' that fails to update.', FALSE);
    $this->container->get('state')->set('markaspot_ai_pii_test.fail_report_update', TRUE);
    $answers->append($answer());
    $this->screen($node);

    $this->assertFalse(Node::load($node->id())->isPublished());
    $this->assertSame(PiiScreeningHold::PENDING, PiiScreeningHold::get($node)['reason']);
    $this->assertSame(2, $this->usageRowCount(), 'Provider usage persists after the result transaction rolls back.');
    $this->assertSame(90, $this->container->get('markaspot_ai.token_tracking')->getDailyUsage()['total_tokens']);
  }

  /**
   * Number of booked usage rows.
   */
  private function usageRowCount(): int {
    return (int) $this->container->get('database')->select('markaspot_ai_token_usage')->countQuery()->execute()->fetchField();
  }

  /**
   * Content Moderation cannot re-publish a held report.
   */
  public function testModeratedReportStaysHeld(): void {
    $workflow = $this->createEditorialWorkflow();
    $workflow->getTypePlugin()->addEntityTypeAndBundle('node', 'service_request');
    $workflow->save();

    $this->nlpHandler->append(new Response(503));
    $node = $this->newReport(self::PROBE . ' moderated.');
    $node->set('moderation_state', 'published');
    $node->save();
    $this->assertFalse(PiiScreeningHold::get($node)['publish']);
    $this->assertSame('draft', $node->get('moderation_state')->value);
    $node = $this->screen($node);

    $this->assertHeld($node, NameScreeningResult::REASON_UNAVAILABLE);
    $this->assertSame('draft', $node->get('moderation_state')->value);

    // Staff decide whether a moderated report may be published.
    $this->nlpHandler->append($this->healthy(), $this->redacted([]));
    $clean = $this->newReport(self::PROBE . ' moderated clean.');
    $clean->set('moderation_state', 'published');
    $clean->save();
    $clean = $this->screen($clean);
    $this->assertFalse($clean->isPublished());
    $this->assertFalse(PiiScreeningHold::isHeld($clean));
  }

  /**
   * Automatic publication skips held reports.
   */
  public function testPublisherSkipsHeldReports(): void {
    // Make an unheld candidate, then leave the other report pending.
    $waiting = $this->newReport(self::PROBE . ' waiting.');
    $waiting->setUnpublished();
    $waiting->setSyncing(TRUE);
    $waiting->save();
    $held = $this->submit(self::PROBE . ' held.', FALSE);

    // The same tagged entity query markaspot_publisher builds.
    $nids = array_map('intval', $this->container->get('entity_type.manager')->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'service_request')
      ->condition('status', 0)
      ->addTag('markaspot_publisher_candidates')
      ->execute());

    $this->assertNotContains((int) $held->id(), $nids);
    $this->assertContains((int) $waiting->id(), $nids);
  }

  /**
   * A stale queue item preserves a screening hold until explicit release.
   */
  public function testWorkerPreservesScreeningHold(): void {
    $node = $this->submit(self::PROBE . ' held for screening.', FALSE);
    $this->preparePublisherReport($node);
    $this->assertSame(PiiScreeningHold::PENDING, PiiScreeningHold::get($node)['reason']);

    $this->assertWorkerHonoursScreeningHold($node, ['nid' => $node->id()]);
  }

  /**
   * A screening hold placed after cron enqueueing vetoes the queued item.
   */
  public function testWorkerRechecksScreeningHoldAfterEnqueue(): void {
    $this->nlpHandler->append($this->healthy(), $this->redacted([]));
    $node = $this->submit(self::PROBE . ' screened before enqueueing.');
    $this->assertNotHeld($node);
    $this->preparePublisherReport($node);

    markaspot_publisher_cron();
    $queue = $this->container->get('queue')->get('markaspot_publisher_queue_worker');
    $this->assertSame(1, $queue->numberOfItems());
    $item = $queue->claimItem();
    $this->assertNotFalse($item);
    $this->assertSame((int) $node->id(), (int) $item->data['nid']);

    PiiScreeningHold::place($node, NameScreeningResult::REASON_UNAVAILABLE);
    $this->assertWorkerHonoursScreeningHold($node, $item->data);
    $queue->deleteItem($item);
  }

  /**
   * An unbound UUID hold vetoes publication even without a held node ID.
   */
  public function testWorkerHonoursUnboundScreeningHold(): void {
    $this->nlpHandler->append(new Response(503));
    $node = $this->submit(self::PROBE . ' with an unbound hold.');
    $this->preparePublisherReport($node);
    $hold = PiiScreeningHold::get($node);
    $this->assertNotNull($hold);
    $hold['nid'] = NULL;
    $this->container->get('keyvalue')->get(PiiScreeningHold::COLLECTION)->set($node->uuid(), $hold);
    $this->assertNull(PiiScreeningHold::get($node)['nid']);
    $this->assertNotContains((int) $node->id(), PiiScreeningHold::heldIds());

    $this->assertWorkerHonoursScreeningHold($node, ['nid' => $node->id()]);
  }

  /**
   * The screening hook preserves earlier vetoes and accepts unheld bundles.
   */
  public function testScreeningAlterPreservesEarlierVeto(): void {
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    foreach (['service_request', 'page'] as $bundle) {
      $node = Node::create(['type' => $bundle, 'title' => 'Unheld node']);
      $held = FALSE;
      $this->container->get('module_handler')->alter('markaspot_publisher_hold', $held, $node);
      $this->assertFalse($held);
      $held = TRUE;
      $this->container->get('module_handler')->alter('markaspot_publisher_hold', $held, $node);
      $this->assertTrue($held);
    }
  }

  /**
   * Adds the publisher's status, category and age guards to a saved report.
   */
  private function preparePublisherReport(NodeInterface $node): void {
    $this->installEntitySchema('taxonomy_term');
    $terms = [];
    foreach (['status', 'category'] as $name) {
      $vid = 'service_' . $name;
      Vocabulary::create(['vid' => $vid, 'name' => $vid])->save();
      $this->addField('node', 'service_request', 'field_' . $name, 'entity_reference', [
        'settings' => ['target_type' => 'taxonomy_term'],
      ]);
      $term = Term::create(['vid' => $vid, 'name' => $name]);
      $term->save();
      $terms[$name] = $term->id();
    }
    // Reload after adding fields so the saved entity sees their definitions.
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $prepared = $storage->loadUnchanged($node->id());
    $prepared->setUnpublished();
    $prepared->set('field_status', $terms['status']);
    $prepared->set('field_category', $terms['category']);
    $prepared->save();
    // The setup stands for a report waiting for automatic publication. The
    // published-to-unpublished save above reads as a person taking it
    // offline, which the publisher holds for good; lift that hold so only
    // the screening hold under test decides.
    $this->container->get('markaspot_publisher.unpublish_hold')->release((int) $node->id());
    $past = $this->container->get('datetime.time')->getRequestTime() - 40 * 86400;
    $this->container->get('database')->update('node_field_data')
      ->fields(['created' => $past, 'changed' => $past])
      ->condition('nid', $node->id())
      ->execute();
    $storage->resetCache();

    // Written to storage directly: the publisher settings have no schema.
    $this->container->get('config.storage')->write('markaspot_publisher.settings', [
      'status_publishable' => [$terms['status'] => $terms['status']],
      'days' => [$terms['category'] => 30],
      'default_days' => 30,
      'manual_unpublish_threshold' => 6,
      'cron_enable' => 1,
      'cron_always_run' => 1,
    ]);
  }

  /**
   * Checks the veto, the untouched held report and publication after release.
   */
  private function assertWorkerHonoursScreeningHold(NodeInterface $node, array $item): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $node = $storage->loadUnchanged($node->id());
    $revision = $node->getRevisionId();
    $hold = PiiScreeningHold::get($node);
    $held = FALSE;
    $this->container->get('module_handler')->alter('markaspot_publisher_hold', $held, $node);
    $this->assertTrue($held, 'The alter vetoes directly, without relying on a caught exception.');

    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->expects($this->never())->method('error');
    $logger->expects($this->never())->method('critical');
    $worker = new PublisherQueueWorker(
      [], 'markaspot_publisher_queue_worker', [],
      $this->container->get('markaspot_publisher.publisher'),
      $logger,
      $this->container->get('entity_type.manager'),
      $this->container->get('module_handler'),
    );
    $worker->processItem($item);
    $stored = $storage->loadUnchanged($node->id());
    $this->assertFalse($stored->isPublished());
    $this->assertTrue(PiiScreeningHold::isHeld($stored));
    $this->assertSame($hold, PiiScreeningHold::get($stored), 'The worker does not change or bind the hold.');
    $this->assertSame($revision, $stored->getRevisionId());

    PiiScreeningHold::release($stored);
    $held = FALSE;
    $this->container->get('module_handler')->alter('markaspot_publisher_hold', $held, $stored);
    $this->assertFalse($held, 'Release removes the veto in the same request.');
    $worker->processItem($item);
    $stored = $storage->loadUnchanged($node->id());
    $this->assertTrue($stored->isPublished(), 'The same item publishes after release.');
    $this->assertFalse(PiiScreeningHold::isHeld($stored));
  }

  /**
   * Submits a report through the real presave path.
   */
  private function submit(string $body, bool $screen = TRUE): NodeInterface {
    $node = $this->newReport($body);
    $node->save();
    return $screen ? $this->screen($node) : $node;
  }

  /**
   * Runs the request's post-response work and reloads a report.
   */
  private function screen(NodeInterface $node): NodeInterface {
    $this->container->get('markaspot_ai.pending_name_screening')->destruct();
    return $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($node->id());
  }

  /**
   * Asserts a report save fails.
   */
  private function assertSaveFails(NodeInterface $node): void {
    try {
      $node->save();
      $this->fail('The report save was expected to fail.');
    }
    catch (EntityStorageException $e) {
      $this->assertSame('Forced report save failure.', $e->getMessage());
    }
  }

  /**
   * Creates an unsaved, published report.
   */
  private function newReport(string $body): NodeInterface {
    return Node::create([
      'type' => 'service_request',
      'title' => 'Report',
      'status' => 1,
      'body' => ['value' => $body, 'format' => 'plain_text'],
      'field_jurisdiction' => $this->jurisdiction->id(),
    ]);
  }

  /**
   * Asserts the held state of a stored report.
   */
  private function assertHeld(NodeInterface $node, string $reason): void {
    $this->assertFalse($node->isPublished(), 'An unscreened report is not published.');
    $hold = PiiScreeningHold::get($node);
    $this->assertNotNull($hold, 'The hold is recorded.');
    $this->assertSame($reason, $hold['reason']);
    $this->assertSame((int) $node->id(), $hold['nid']);
    $this->assertContains((int) $node->id(), PiiScreeningHold::heldIds());
    $notices = array_filter(
      $node->get('field_internal_remark')->referencedEntities(),
      fn($p) => str_contains((string) $p->get('field_internal_remark_text')->value, 'screening failed'),
    );
    $this->assertCount(1, $notices, 'Staff see why the report was held.');
  }

  /**
   * Asserts a stored report took the ordinary path.
   */
  private function assertNotHeld(NodeInterface $node, string $message = ''): void {
    $this->assertTrue($node->isPublished(), $message);
    $this->assertFalse(PiiScreeningHold::isHeld($node), $message);
  }

  /**
   * Asserts no log line repeats submitted text.
   */
  private function assertLogsFreeOfCitizenText(): void {
    $this->assertNotEmpty($this->logLines);
    foreach ($this->logLines as $line) {
      $this->assertStringNotContainsString(self::NAME, $line);
      $this->assertStringNotContainsString(self::EMAIL, $line);
      $this->assertStringNotContainsString('Streetlight', $line);
    }
  }

  /**
   * Finds the remark holding the retained original.
   */
  private function retainedOriginal(NodeInterface $node): ?object {
    foreach ($node->get('field_internal_remark')->referencedEntities() as $paragraph) {
      if (RetainedPiiOriginal::isPiiOriginal($paragraph)) {
        return $paragraph;
      }
    }
    return NULL;
  }

  /**
   * Number of stored paragraphs.
   */
  private function paragraphCount(): int {
    return (int) $this->container->get('entity_type.manager')->getStorage('paragraph')
      ->getQuery()->accessCheck(FALSE)->count()->execute();
  }

  /**
   * Number of stored reports.
   */
  private function nodeCount(): int {
    return (int) $this->container->get('entity_type.manager')->getStorage('node')
      ->getQuery()->accessCheck(FALSE)->count()->execute();
  }

  /**
   * A healthy NLP health-check answer.
   */
  private function healthy(): Response {
    return new Response(200, [], '{"status": "ok", "ollama_available": true}');
  }

  /**
   * A successful NLP redaction answer.
   *
   * @param string[] $entities
   *   Entities in "type: value" form.
   */
  private function redacted(array $entities): Response {
    return new Response(200, [], json_encode(['redacted' => 'irrelevant', 'entities_found' => $entities]));
  }

  /**
   * Enables PII redaction with name detection through a provider.
   */
  private function useProvider(string $provider): void {
    $GLOBALS['config']['markaspot_ai.settings']['pii_redaction'] = [
      'enabled' => TRUE,
      'detect_names' => TRUE,
      'provider' => $provider,
    ];
  }

  /**
   * Adds a field to a bundle.
   */
  private function addField(string $entityType, string $bundle, string $name, string $type, array $storage = [], array $settings = [], bool $translatable = FALSE): void {
    FieldStorageConfig::create([
      'field_name' => $name,
      'entity_type' => $entityType,
      'type' => $type,
    ] + $storage)->save();
    FieldConfig::create([
      'field_name' => $name,
      'entity_type' => $entityType,
      'bundle' => $bundle,
      'label' => $name,
      'settings' => $settings,
      'translatable' => $translatable,
    ])->save();
  }

}
