<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_ai\Kernel;

use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\KeyValueStore\KeyValueDatabaseFactory;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Logger\RfcLoggerTrait;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupInterface;
use Drupal\group\Entity\GroupType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\markaspot_ai\Privacy\NameScreeningResult;
use Drupal\markaspot_ai\Privacy\PiiScreeningHold;
use Drupal\markaspot_ai\Privacy\RetainedPiiOriginal;
use Drupal\markaspot_ai\Service\AiClientService;
use Drupal\markaspot_ai\Service\NlpClientService;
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
use PHPUnit\Framework\Attributes\Group as TestGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\LoggerInterface;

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
    'workflows', 'content_moderation',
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
    $this->installConfig(['system', 'user', 'field', 'node', 'filter', 'group']);

    NodeType::create(['type' => 'service_request', 'name' => 'Service Request'])->save();
    $this->addField('node', 'service_request', 'body', 'text_with_summary');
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
    parent::tearDown();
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

    $node = $this->submit(self::PROBE . ', reported by ' . self::NAME . '.');

    $this->assertNotHeld($node);
    $this->assertStringNotContainsString(self::NAME, (string) $node->get('body')->value);
    $this->assertStringContainsString('[REDACTED name]', (string) $node->get('body')->value);
    $original = $this->retainedOriginal($node);
    $this->assertNotNull($original);
    $this->assertStringContainsString(self::NAME, (string) $original->get('field_internal_remark_text')->value);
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
    $this->assertSame(1, $this->providerOptions['max_attempts']);
    $this->assertSame(8, $this->providerOptions['timeout']);
    $this->assertSame(3, $this->providerOptions['connect_timeout']);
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
    $this->assertSame(2, $health['options']['timeout']);
    $this->assertSame(2, $health['options']['connect_timeout']);
    $this->assertStringEndsWith('/redact', $redact['request']->getUri()->getPath());
    $this->assertSame(5, $redact['options']['timeout']);
    $this->assertSame(5, $redact['options']['connect_timeout']);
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
    $node = $this->submit(self::PROBE . ', ' . self::NAME . ', ' . self::EMAIL . '.');

    $this->assertSame(1, $this->paragraphCount());
    $original = $this->retainedOriginal($node);
    $this->assertNotNull($original);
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

    $this->container->get('state')->set('markaspot_ai_pii_test.fail_report_save', TRUE);

    $this->nlpHandler->append($this->healthy(), $this->redacted(['name: ' . self::NAME]));
    $redacted = $this->newReport(self::PROBE . ', ' . self::NAME . '.');
    $this->assertSaveFails($redacted);

    $this->nlpHandler->append(new Response(503));
    $held = $this->newReport(self::PROBE . ' held.');
    $this->assertSaveFails($held);

    $this->assertSame($paragraphs, $this->paragraphCount(), 'No orphaned paragraph holds the original text.');
    $this->assertSame($nodes, $this->nodeCount());
    $this->assertFalse(PiiScreeningHold::isHeld($held), 'The hold rolled back with the report.');
    $this->assertCount($holds, PiiScreeningHold::heldIds());
  }

  /**
   * Provider usage stays booked when the report save fails afterwards.
   *
   * Name detection runs inside the report's save transaction; its tokens are
   * consumed either way, so the booking must not roll back with the report.
   */
  public function testProviderUsageSurvivesFailedReportSave(): void {
    $this->installSchema('markaspot_ai', ['markaspot_ai_token_usage']);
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

    $this->container->get('state')->set('markaspot_ai_pii_test.fail_report_save', TRUE);
    $answers->append($answer());
    $nodes = $this->nodeCount();
    $this->assertSaveFails($this->newReport(self::PROBE . ' that fails to save.'));

    $this->assertSame($nodes, $this->nodeCount(), 'The report rolled back.');
    $this->assertSame(2, $this->usageRowCount(), 'The provider usage of the failed save stays booked.');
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
    $node = Node::load($node->id());

    $this->assertHeld($node, NameScreeningResult::REASON_UNAVAILABLE);
    $this->assertSame('draft', $node->get('moderation_state')->value);

    // A screened moderated report keeps the requested state.
    $this->nlpHandler->append($this->healthy(), $this->redacted([]));
    $clean = $this->newReport(self::PROBE . ' moderated clean.');
    $clean->set('moderation_state', 'published');
    $clean->save();
    $this->assertNotHeld(Node::load($clean->id()));
  }

  /**
   * Automatic publication skips held reports.
   */
  public function testPublisherSkipsHeldReports(): void {
    $this->nlpHandler->append(new Response(503));
    $held = $this->submit(self::PROBE . ' held.');

    // An unpublished report that was screened normally.
    $this->nlpHandler->append($this->healthy(), $this->redacted([]));
    $waiting = $this->newReport(self::PROBE . ' waiting.');
    $waiting->setUnpublished();
    $waiting->save();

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
    $this->nlpHandler->append(new Response(503));
    $node = $this->submit(self::PROBE . ' held for screening.');
    $this->preparePublisherReport($node);
    $this->assertHeld($node, NameScreeningResult::REASON_UNAVAILABLE);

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
  private function submit(string $body): NodeInterface {
    $node = $this->newReport($body);
    $node->save();
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    return Node::load($node->id());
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
  private function addField(string $entityType, string $bundle, string $name, string $type, array $storage = [], array $settings = []): void {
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
    ])->save();
  }

}
