<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Database\Database;
use Drupal\Core\Database\DatabaseException;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Site\Settings;
use Drupal\group\Entity\Group;
use Drupal\markaspot_agent\AgentAffiliation;
use Drupal\markaspot_agent\AgentRecords;
use Drupal\markaspot_agent\AgentReportVisibility;
use Drupal\markaspot_agent\AgentSettings;
use Drupal\markaspot_agent\Drush\Commands\AgentCommands;
use Drupal\markaspot_agent\Enum\CityState;
use Drupal\markaspot_agent\EventStore;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\Tests\ConfigTestTrait;
use PHPUnit\Framework\Attributes\Group as TestGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests private participation, city authority and the eight status words.
 */
#[TestGroup('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentParticipationKernelTest extends AgentReportListTestBase {

  use ConfigTestTrait;

  protected const START_AGENT = FALSE;

  /**
   * Covers the state table, including fresh product flag and provider reads.
   */
  public function testParticipationAndCityWords(): void {
    $settings = $this->container->get(AgentSettings::class);
    $city = (int) $this->city->id();
    $this->assertState(CityState::Disabled, 'nicht freigeschaltet', FALSE, FALSE);
    $this->configureCity(TRUE);
    $this->configureTarget();
    $this->assertTrue($settings->enable($city, 12345));
    $this->assertState(CityState::Stopped, 'noch nicht gestartet', FALSE, FALSE);
    $this->assertFalse($settings->resume($city, $this->operator));
    $this->assertTrue($settings->start($city, $this->operator));
    $this->assertFalse($settings->start($city, $this->operator));

    $this->assertState(CityState::Paused, 'pausiert: Modell oder Adresse gewechselt, der Betreiber prüft', TRUE, FALSE);
    $commands = $this->commands();
    $this->assertSame(0, $commands->enterCombination($city, 'azure', 'fixture-model', 'TEST.INVALID', '2024-12-01-preview'));
    $this->assertState(CityState::Working, 'arbeitet', TRUE, TRUE);

    // Bypass entity cache invalidation to imitate a separate writer.
    $this->database->update('group__field_nuxt_config')
      ->fields(['field_nuxt_config_value' => '{"features":{"aiProcessing":false}}'])
      ->condition('entity_id', $city)->execute();
    $this->assertState(CityState::AiOff, 'KI der Stadt ist ausgeschaltet', FALSE, FALSE);
    $this->database->update('group__field_nuxt_config')
      ->fields(['field_nuxt_config_value' => '{malformed'])
      ->condition('entity_id', $city)->execute();
    $this->assertState(CityState::AiOff, 'KI der Stadt ist ausgeschaltet', FALSE, FALSE);
    $this->configureCity(TRUE);

    $ai = $this->config('markaspot_ai.settings');
    $ai->set('default_provider', 'anthropic')->save();
    $this->assertState(CityState::ProviderWithoutTools, 'kann mit dem eingestellten KI-Anbieter nicht arbeiten', FALSE, FALSE);
    $this->configureTarget();
    $this->assertState(CityState::Working, 'arbeitet', TRUE, TRUE);

    $this->assertTrue($settings->stop($city, $this->operator));
    $this->assertState(CityState::Stopped, 'angehalten', FALSE, FALSE);
    $stopped = $settings->cityState($city);
    $this->assertSame((int) $this->operator->id(), $stopped['account']);
    $this->assertGreaterThan(0, $stopped['changed_at']);
    $this->assertFalse($settings->start($city, $this->operator));
    $this->assertTrue($settings->resume($city, $this->operator));

    $timezone = 'Europe/Berlin';
    $this->config('system.date')->set('timezone.default', $timezone)->save();
    $later = $this->container->get('datetime.time')->getCurrentTime() + 86400;
    $date = $this->container->get('date.formatter');
    $this->database->update('markaspot_agent_city')->fields(['limit_until' => $later])
      ->condition('gid', $city)->execute();
    $this->assertState(CityState::DailyLimit, 'Tagesgrenze erreicht, weiter am ' . $date->format($later, 'custom', 'd.m.Y', $timezone), TRUE, TRUE);
    $this->database->update('markaspot_agent_city')->fields(['limit_until' => NULL])
      ->condition('gid', $city)->execute();

    $since = $later - 90000;
    $this->database->update('markaspot_agent_install')->fields([
      'disturbed_since' => $since,
      'disturbed_code' => 'key_invalid',
    ])->condition('id', 1)->execute();
    $this->assertState(CityState::Disrupted, 'Störung: kann seit ' . $date->format($since, 'custom', 'd.m.Y, H:i') . ' nicht prüfen', TRUE, FALSE);
    $this->database->update('markaspot_agent_install')->fields([
      'disturbed_since' => NULL,
      'disturbed_code' => NULL,
      'paused_since' => $since,
    ])->condition('id', 1)->execute();
    $this->assertState(CityState::Paused, 'pausiert: Modell oder Adresse gewechselt, der Betreiber prüft', TRUE, FALSE);
  }

  /**
   * Every field of the tested target blocks sending when it differs.
   */
  public function testEachTestedTargetFieldMustMatch(): void {
    $settings = $this->container->get(AgentSettings::class);
    $city = (int) $this->city->id();
    $this->configureCity(TRUE);
    $this->configureTarget();
    $commands = $this->commands();
    $this->assertSame(0, $commands->enable($city, 22000));
    $this->assertTrue($settings->start($city, $this->operator));
    $this->config('markaspot_ai.settings')->set('default_provider', 'openai')
      ->set('providers.openai.chat_model', 'fixture-model')
      ->set('providers.openai.api_url', 'https://test.invalid')->save();
    $this->assertSame(0, $commands->enterCombination($city, 'ionos', 'fixture-model', 'test.invalid'));
    $this->assertTrue($settings->participates($city));
    $this->assertFalse($settings->mayWork($city));
    $this->assertSame(0, $commands->enterCombination($city, 'openai', 'fixture-model', 'test.invalid'));
    $this->assertTrue($settings->mayWork($city));

    $this->configureTarget();
    foreach ([
      ['azure', 'other-model', 'test.invalid', '2024-12-01-preview'],
      ['azure', 'fixture-model', 'other.invalid', '2024-12-01-preview'],
      ['azure', 'fixture-model', 'test.invalid', '2025-01-01-preview'],
      ['azure', 'fixture-model', 'test.invalid', '2024-12-01-preview'],
    ] as $index => $args) {
      $this->assertSame(0, $commands->enterCombination($city, ...$args));
      $this->assertTrue($settings->participates($city));
      $this->assertSame($index === 3, $settings->mayWork($city));
    }
    $install = $this->database->select('markaspot_agent_install', 'i')->fields('i')->execute()->fetchAssoc();
    $this->assertNull($install['entered_uid']);
    $event = $this->database->select('markaspot_agent_event', 'e')
      ->fields('e', ['actor_kind', 'actor_id'])->condition('kind', 'combination_entered')
      ->orderBy('id', 'DESC')->range(0, 1)->execute()->fetchAssoc();
    $this->assertSame(['actor_kind' => 'operator', 'actor_id' => NULL], $event);
    $this->assertGreaterThan(0, (int) $install['entered_at']);
    $this->assertSame('test.invalid', $install['host']);
  }

  /**
   * Exercises two overlapping enablements on independent connections.
   */
  public function testSimultaneousEnablementRefusesSecondRoot(): void {
    $settings = $this->container->get(AgentSettings::class);
    $city = (int) $this->city->id();
    $other = (int) $this->otherCity->id();
    Database::addConnectionInfo('agent_settings_contender', 'default', Database::getConnectionInfo('default')['default']);
    $connection = Database::getConnection('default', 'agent_settings_contender');
    $this->assertNotSame($this->database->getClientConnection(), $connection->getClientConnection());
    $time = $this->container->get('datetime.time');
    $events = new EventStore($connection, $time);
    $contender = new AgentSettings(
      $connection, $time, $this->container->get('date.formatter'), $this->container->get('config.factory'),
      $this->container->get('entity_type.manager'), $this->container->get(AgentReportVisibility::class),
      $this->container->get('markaspot_nuxt.feature_scope_resolver'), $this->container->get('markaspot_ai.client'),
      $this->container->get('markaspot_group.organisation_hierarchy_resolver'), $this->container->get(AgentAffiliation::class),
      new AgentRecords($connection, $time, $events, new ProposalStore($connection)), $events, $this->container->get('event_dispatcher'),
    );
    try {
      if ($connection->driver() === 'mysql') {
        $connection->query('SET SESSION innodb_lock_wait_timeout = 1');
      }
      $first = $this->database->startTransaction();
      try {
        $this->assertTrue($settings->enable($city, 1000));
        try {
          $contender->enable($other, 2000);
          $this->fail('Overlapping enablement must wait for the installation lock.');
        }
        catch (DatabaseException $exception) {
          $this->assertMatchesRegularExpression('/Lock wait timeout|database is locked/i', $exception->getMessage());
        }
      }
      finally {
        $first->commitOrRelease();
      }
      $output = new BufferedOutput();
      $this->assertSame(1, $this->commands($output, $contender)->enable($other, 2000));
      $this->assertStringContainsString('Another city is already enabled.', $output->fetch());
      $this->assertSame([$city], array_map('intval', $this->database->select('markaspot_agent_city', 'c')
        ->fields('c', ['gid'])->condition('enabled', 1)->execute()->fetchCol()));
      $this->assertSame(['enabled', 'daily_limit_changed'], array_column($this->events(), 'kind'));
    }
    finally {
      Database::removeConnection('agent_settings_contender');
    }
  }

  /**
   * Rejects self-service and keeps city mutations within city authority.
   */
  public function testSelfServiceAndCityAuthority(): void {
    $settings = $this->container->get(AgentSettings::class);
    $city = (int) $this->city->id();
    $original = Settings::getAll();
    $output = new BufferedOutput();
    $commands = $this->commands($output);
    try {
      new Settings(['markaspot_operating_mode' => 'saas'] + $original);
      $this->assertSame(1, $commands->enable($city, 2000));
      $this->assertStringContainsString('The self-service platform cannot enable the agent.', $output->fetch());
      $this->assertSame([], $this->events());
    }
    finally {
      new Settings($original);
    }

    $this->assertSame(0, $commands->enable($city, 2000));
    $this->withFixtureRequest(function (): void {
      $this->otherCity->addMember($this->moderatorA, ['group_roles' => ['jur-tenant_admin']]);
      $membership = $this->city->getMember($this->moderatorB)->getGroupRelationship();
      $membership->set('group_roles', ['jur-tenant_admin'])->save();
    });
    try {
      $settings->start($city, $this->moderatorA);
      $this->fail('A tenant administrator from another city must be refused.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('City administration is required.', $exception->getMessage());
    }
    $this->assertTrue($settings->start($city, $this->moderatorB));
    $this->assertTrue($settings->stop($city, $this->moderatorB));
    $this->assertTrue($settings->resume($city, $this->moderatorB));
    $this->assertSame(0, $commands->setDayLimit($city, 3000));
    $this->assertSame(0, $commands->setDayLimit($city, 3000));
    $events = $this->events();
    $this->assertSame(['enabled', 'daily_limit_changed', 'started', 'stopped', 'resumed', 'daily_limit_changed'], array_column($events, 'kind'));
    $this->assertSame('operator', $events[5]['actor_kind']);
    $this->assertSame('2000', $events[5]['value_before_name']);
    $this->assertSame('3000', $events[5]['value_after_name']);
    $this->assertSame((int) $this->moderatorB->id(), (int) $events[3]['actor_id']);
    $this->assertSame('an', $events[3]['value_before_name']);
    $this->assertSame('aus', $events[3]['value_after_name']);
    $this->assertNull($events[3]['nid']);
  }

  /**
   * Keeps settings across config import and out of public resources.
   */
  public function testConfigImportAndPublicResources(): void {
    $settings = $this->container->get(AgentSettings::class);
    $city = (int) $this->city->id();
    $this->configureCity(TRUE);
    $this->configureTarget();
    $this->copyConfig($this->container->get('config.storage'), $this->container->get('config.storage.sync'));
    $sync = $this->container->get('config.storage.sync');
    $site = $sync->read('system.site');
    $site['name'] = 'Imported fixture title';
    $sync->write('system.site', $site);

    $commands = $this->commands();
    $this->assertSame(0, $commands->enable($city, 913579));
    $this->assertSame(0, $commands->enterCombination($city, 'azure', 'fixture-model', 'test.invalid', '2024-12-01-preview'));
    $this->assertTrue($settings->start($city, $this->operator));
    $this->assertSame(1, $settings->saveInstruction($city, $this->operator, 'Private instruction fixture'));
    $tables = ['markaspot_agent_city', 'markaspot_agent_install', 'markaspot_agent_instruction'];
    $snapshot = fn (): array => array_map(fn (string $table): array => $this->database->select($table, 't')
      ->fields('t')->execute()->fetchAll(FetchAs::Associative), $tables);
    $before = $snapshot();
    $this->configImporter()->import();
    $this->assertSame('Imported fixture title', $this->config('system.site')->get('name'));
    $this->assertSame($before, $snapshot());
    $this->assertTrue($settings->mayWork($city));

    foreach ($this->container->get('jsonapi.resource_type.repository')->all() as $resource) {
      $this->assertStringNotContainsString('markaspot_agent', $resource->getTypeName());
    }
    $this->assertSame([], $this->container->get('config.storage')->listAll('markaspot_agent.'));
    $this->report('Public fixture report');
    foreach ([
      $this->get(self::COLLECTION),
      $this->get('/georeport/v2/requests.json', ['jurisdiction_id' => $city, '_format' => 'json']),
    ] as [$response, $document]) {
      $this->assertSame(200, $response->getStatusCode());
      $this->assertNotEmpty($document);
      foreach (['Private instruction fixture', '913579', 'fixture-model', 'test.invalid', 'entered_uid', 'stop_uid'] as $private) {
        $this->assertStringNotContainsString($private, $response->getContent());
      }
    }
  }

  /**
   * Writes the fictional product feature switch.
   */
  private function configureCity(bool $enabled): void {
    $this->withFixtureRequest(function () use ($enabled): void {
      // Some tests deliberately change storage without invalidating the cache.
      $this->container->get('entity_type.manager')->getStorage('group')->resetCache([$this->city->id()]);
      $this->city = Group::load($this->city->id());
      $this->city->set('field_nuxt_config', json_encode(['features' => ['aiProcessing' => $enabled]], JSON_THROW_ON_ERROR))->save();
    });
  }

  /**
   * Supplies a temporary request for Group's entity reference validation.
   *
   * @param callable(): void $write
   *   The fixture entity operation.
   */
  private function withFixtureRequest(callable $write): void {
    $requests = $this->container->get('request_stack');
    $requests->push(Request::create('/'));
    try {
      $write();
    }
    finally {
      $requests->pop();
    }
  }

  /**
   * Writes a fictional Azure target; metadata resolution performs no request.
   */
  private function configureTarget(): void {
    $this->config('markaspot_ai.settings')->set('default_provider', 'azure')
      ->set('providers.azure.chat_model', 'fixture-model')
      ->set('providers.azure.api_url', 'https://test.invalid')
      ->set('providers.azure.api_version', '2024-12-01-preview')->save();
  }

  /**
   * Asserts the presentation word and both independent permissions.
   */
  private function assertState(CityState $state, string $word, bool $participates, bool $mayWork): void {
    $settings = $this->container->get(AgentSettings::class);
    $city = (int) $this->city->id();
    $status = $settings->cityState($city);
    $this->assertSame($state, $status['state']);
    $this->assertSame($word, $status['word']);
    $this->assertSame($participates, $settings->participates($city));
    $this->assertSame($mayWork, $settings->mayWork($city));
  }

  /**
   * Creates Drush commands for direct invocation with captured output.
   */
  private function commands(?BufferedOutput $output = NULL, ?AgentSettings $settings = NULL): AgentCommands {
    $commands = $settings === NULL ? AgentCommands::create($this->container) : new AgentCommands($settings, $this->container);
    $commands->setInput(new ArrayInput([]));
    $commands->setOutput($output ?? new BufferedOutput());
    return $commands;
  }

}
