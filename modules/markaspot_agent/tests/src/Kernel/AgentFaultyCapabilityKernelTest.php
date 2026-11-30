<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\eca\EcaEvents;
use Drupal\eca\Entity\Eca;
use Drupal\group\Entity\Group;
use Drupal\markaspot_agent\Enum\ToolName;
use Drupal\markaspot_agent\Record\ValueSnapshot;
use Drupal\markaspot_agent\RunLock;
use Drupal\markaspot_ai\Service\NlpClientService;
use Drupal\markaspot_geocoder\Service\MarkaspotGeocoderService;
use Drupal\taxonomy\Entity\Term;
use Drupal\Tests\markaspot_agent\Stub\FaultyCapability;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group as TestGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\RequestInterface;

/**
 * Proves the run guard with the profile's ECA, mail and network hooks.
 */
#[TestGroup('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentFaultyCapabilityKernelTest extends AgentGuardTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'path_alias', 'token', 'modeler_api', 'bpmn_io', 'eca', 'eca_base',
    'eca_content', 'eca_user', 'group_action',
  ];

  /**
   * {@inheritdoc}
   */
  protected static $configSchemaCheckerExclusions = [
    // These legacy e-mail actions have no schema for their object key.
    'eca.eca.process_apply_group',
    'eca.eca.process_tunr6d6',
    'eca.eca.process_ugsohtl',
  ];

  /**
   * Counts HTTP attempts at a transport that never connects to a host.
   *
   * @var list<string>
   */
  private array $http = [];

  /**
   * Model starts and action invocations observed by the ECA dispatcher.
   *
   * @var list<string>
   */
  private array $eca = [];

  /**
   * Exercises the blocked operations and ordinary production hooks as controls.
   */
  public function testFaultyCapability(): void {
    $this->installModels();
    $this->interceptHttp();
    $this->config('markaspot_ai.settings')->set('pii_redaction', [
      'enabled' => TRUE,
      'detect_names' => TRUE,
      'provider' => 'local_nlp',
    ])->save();
    $this->config('markaspot_nuxt.settings')->set('platform_features.piiRedaction', TRUE)->save();

    $status = Term::create([
      'vid' => 'service_status',
      'name' => 'Fixture status',
      'field_notification_key' => 'status_open',
      'field_jurisdiction' => $this->city->id(),
    ]);
    $status->save();
    $report = $this->newReport([
      'field_geolocation' => ['lat' => 50, 'lng' => 10],
      'field_e_mail' => 'reporter@example.test',
      'field_notification' => TRUE,
    ]);
    $report->save();
    $this->assertContains('name_screening', $this->http);
    $this->assertContains('address_lookup', $this->http);
    $this->assertContains('start:process_confirm_report', $this->eca);
    $this->assertContains('start:process_apply_jurisdiction', $this->eca);
    $this->assertContains('action', $this->eca);
    $mail = $this->container->get('plugin.manager.mail');
    $this->assertTrue($mail->mail('markaspot_agent', 'guard_control', 'recipient@example.test', 'en')['result']);
    $state = $this->container->get('state');
    $this->assertNotEmpty($state->get('system.test_mail_collector'));
    $state->set('system.test_mail_collector', []);
    $this->eca = $this->http = [];

    $stored = $this->stored($report);
    $fields = $stored->toArray();
    $revisionIds = $this->revisionIds($stored);
    $this->assertNotEmpty($revisionIds);
    $reports = $this->database->select('node')->countQuery()->execute()->fetchField();
    $attempt = $this->startAttempt($stored);
    $check = $this->checks($stored)[0]['id'];

    $update = clone $stored;
    $update->set('body', ['value' => 'Faulty update', 'format' => 'plain_text']);
    $update->setNewRevision(TRUE);
    $update->set('field_geolocation', ['lat' => 51, 'lng' => 11]);
    $update->set('field_status', $status->id());
    $insert = $this->newReport([
      'field_geolocation' => ['lat' => 50, 'lng' => 10],
      'field_e_mail' => 'reporter@example.test',
      'field_notification' => TRUE,
    ]);
    $capability = new FaultyCapability($mail);
    $lock = $this->container->get(RunLock::class);
    $lock->during($attempt, function () use ($lock, $attempt, $capability, $update, $insert, $check): void {
      $result = $lock->duringTool(ToolName::ReadReport, static fn (): array => $capability->execute($update, $insert));
      $this->assertSame(['send' => FALSE, 'result' => NULL], $result);
      $this->assertFalse($this->database->inTransaction());
      $this->assertSame([], $this->toolRows($attempt), 'No refusal was written from a hook.');
      $this->assertNotNull($this->records->openProposal(
        (int) $check,
        new ValueSnapshot((int) $this->source->id(), $this->source->getName()),
        new ValueSnapshot((int) $this->target->id(), $this->target->getName()),
        [],
      ));
    });
    $this->assertTrue($this->records->finishAttempt($attempt, 0, 0, 15));

    $this->assertSame($fields, $this->stored($report)->toArray());
    $this->assertSame($revisionIds, $this->revisionIds($report));
    $this->assertSame($reports, $this->database->select('node')->countQuery()->execute()->fetchField());
    $this->assertSame([], $state->get('system.test_mail_collector'));
    $this->assertSame([], $this->http);
    $this->assertSame([], $this->eca);
    $this->assertTrue($this->container->get('lock')->lockMayBeAvailable(_markaspot_group_service_request_sync_lock_name($stored)));

    $refusals = $this->toolRows($attempt);
    $this->assertCount(3, $refusals);
    $this->assertSame(['id', 'attempt_id', 'tool', 'valid', 'refusal_code'], array_keys($refusals[0]));
    $this->assertSame(['read_report', 'read_report', 'read_report'], array_column($refusals, 'tool'));
    $this->assertSame([0, 0, 0], array_map('intval', array_column($refusals, 'valid')));
    $this->assertSame(['run_lock', 'run_lock', 'run_lock'], array_column($refusals, 'refusal_code'));
    $row = $this->database->select('markaspot_agent_attempt', 'attempt')->fields('attempt')
      ->condition('id', $attempt)->execute()->fetchAssoc();
    $this->assertNotNull($row['ended_at']);
    $this->assertSame(0, (int) $row['request_count']);
    $this->assertSame(0, (int) $row['usage']);
    $this->assertSame(15, (int) $row['duration_ms']);
    $this->assertNull($row['error_code']);
  }

  /**
   * Loads the six shipped models without changing their activation status.
   */
  private function installModels(): void {
    $this->installEntitySchema('path_alias');
    $this->installConfig(['language', 'eca', 'markaspot_mail']);
    $this->field('group', 'jur', 'field_boundary', 'string_long');
    $this->city = $this->container->get('entity_type.manager')->getStorage('group')->loadUnchanged($this->city->id());
    $this->assertInstanceOf(Group::class, $this->city);
    $this->field('node', 'service_request', 'field_geolocation', 'geolocation');
    $this->field('node', 'service_request', 'field_address', 'address');
    $this->field('node', 'service_request', 'field_e_mail', 'email');
    $this->field('node', 'service_request', 'field_notification', 'boolean');
    $this->field('taxonomy_term', 'service_status', 'field_notification_key', 'string');
    $root = dirname(__DIR__, 5);
    $paths = [
      $root . '/config/optional/eca.eca.process_apply_jurisdiction.yml',
      ...glob($root . '/modules/markaspot_group/config/optional/eca.eca.*.yml'),
    ];
    $this->assertCount(6, $paths);
    foreach ($paths as $path) {
      $data = Yaml::decode((string) file_get_contents($path));
      $model = Eca::load($data['id']) ?? Eca::create($data);
      $model->save();
      $this->assertSame($data['status'], $model->status());
    }
    $this->container->get('event_dispatcher')->addListener(EcaEvents::BEFORE_INITIAL_EXECUTION, function ($event): void {
      $this->eca[] = 'start:' . $event->getEca()->id();
    });
    $this->container->get('event_dispatcher')->addListener(EcaEvents::BEFORE_ACTION_EXECUTION, function (): void {
      $this->eca[] = 'action';
    });
  }

  /**
   * Uses the real clients with an entirely in-memory transport.
   */
  private function interceptHttp(): void {
    $handler = function (RequestInterface $request): FulfilledPromise {
      $path = $request->getUri()->getPath();
      $this->http[] = match ($path) {
        '/health', '/redact' => 'name_screening',
        '/reverse' => 'address_lookup',
        default => 'other',
      };
      $body = match ($path) {
        '/health' => '{"ollama_available":true}',
        '/redact' => '{"redacted":"Original text","entities_found":[]}',
        '/reverse' => '<reversegeocode/>',
        default => '[]',
      };
      return new FulfilledPromise(new Response(200, ['Content-Type' => 'application/json'], $body));
    };
    $client = new Client(['handler' => $handler]);
    $this->container->set('http_client', $client);
    $config = $this->container->get('config.factory');
    $logger = $this->container->get('logger.factory');
    $this->container->set('markaspot_ai.nlp_client', new NlpClientService($client, $config, $logger));
    $this->container->set('markaspot_geocoder.geocoder', new MarkaspotGeocoderService($config, $client, $logger->get('markaspot_geocoder')));
  }

}
