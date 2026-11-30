<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\markaspot_agent\AgentBudget;
use Drupal\markaspot_agent\Enum\AttemptError;
use Drupal\markaspot_agent\Enum\CityState;
use Drupal\markaspot_agent\Event\AgentInstallationSignal;
use Drupal\markaspot_agent\Exception\AgentRequestException;
use Drupal\markaspot_agent\Record\ModelIdentity;
use Drupal\Tests\markaspot_agent\Stub\AgentClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Proves the pre-send destination gate and persisted installation transitions.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentDestinationGateKernelTest extends AgentRequestTestBase {

  /**
   * Runs after request preparation has verified the original combination.
   */
  private ?\Closure $duringBodyAccess = NULL;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->getDefinition('datetime.time')->setClass(AgentClock::class);
  }

  /**
   * Every target field pauses before Stage 1 is called and wakes after entry.
   */
  #[DataProvider('driftFields')]
  public function testDriftAndRegistration(string $setting, string $value): void {
    $city = (int) $this->city->id();
    $config = $this->config('markaspot_ai.settings')->set('default_provider', 'azure')
      ->set('providers.azure.chat_model', 'fixture-model')
      ->set('providers.azure.api_url', 'https://azure-fixture.invalid')
      ->set('providers.azure.api_version', '2024-12-01-preview')->save();
    $this->settings->enterCombination($city, new ModelIdentity('azure', 'fixture-model', 'azure-fixture.invalid', '2024-12-01-preview'));
    $check = $this->waitingCheck();
    $signals = [];
    $this->container->get('event_dispatcher')->addListener(AgentInstallationSignal::class, static function (AgentInstallationSignal $signal) use (&$signals): void {
      $signals[] = $signal->kind->value;
    });
    $config->set($setting, $value)->save();

    $this->assertRequestError($check, AttemptError::Paused);
    $this->assertRequestError($check, AttemptError::Paused);
    $this->assertSame([], $this->calls);
    $this->assertSame([], $this->outgoing);
    $this->assertSame(CityState::Paused, $this->settings->cityState($city)['state']);
    $this->assertSame('pausiert: Modell oder Adresse gewechselt, der Betreiber prüft', $this->settings->cityState($city)['word']);
    $this->assertCount(1, $this->requestEvents('paused'));
    $this->assertSame(['paused'], $signals);
    $second = $this->waitingCheck();

    $target = $this->container->get('markaspot_ai.client')->toolChatTarget();
    $registered = new ModelIdentity($target['provider'], $target['model'], $target['host'], $target['api_version']);
    $this->settings->enterCombination($city, $registered);
    $this->assertSame(CityState::Working, $this->settings->cityState($city)['state']);
    $this->assertCount(1, $this->requestEvents('pause_ended'));
    $this->assertSame('waiting', $this->checks()[0]['state']);
    $this->assertSame('waiting', $this->checks()[1]['state']);
    $this->send($check);
    $this->send($second);
    $this->assertSame([$registered->fields(), $registered->fields()], array_column($this->calls, 'expect_target'));
    $this->assertSame([$registered->host, $registered->host], array_column($this->outgoing, 'host'));
    $this->assertSame($registered->model, $this->checks()[0]['model']);
    $this->assertSame($registered->apiVersion, $this->checks()[0]['api_version']);
  }

  /**
   * Supplies a drift for each member of the tested target.
   */
  public static function driftFields(): iterable {
    yield 'provider' => ['default_provider', 'openai'];
    yield 'model' => ['providers.azure.chat_model', 'replacement-model'];
    yield 'host' => ['providers.azure.api_url', 'https://replacement.invalid'];
    yield 'version' => ['providers.azure.api_version', '2025-02-01-preview'];
  }

  /**
   * The real Stage 1 check prevents a race between preflight and transport.
   */
  public function testLastMomentDriftNeverReachesTransport(): void {
    $city = (int) $this->city->id();
    $registered = new ModelIdentity('openai', 'save-fixture-model', 'save-fixture.invalid');
    $this->settings->enterCombination($city, $registered);
    $check = $this->waitingCheck();
    $this->beforeResolution = function (): void {
      $this->config('markaspot_ai.settings')->set('providers.openai.api_url', 'https://late-drift.invalid')->save();
    };
    $this->assertRequestError($check, AttemptError::Paused);
    $this->assertSame([$registered->fields()], array_column($this->calls, 'expect_target'));
    $this->assertSame([], $this->outgoing);
    $this->assertCount(1, $this->requestEvents('paused'));
    $charged = $this->database->select('markaspot_agent_budget_day', 'b')->fields('b', ['tokens'])->execute()->fetchField();
    $this->assertSame(0, (int) $charged);
  }

  /**
   * Final admission uses a replacement registration without provider drift.
   */
  public function testRegistrationReplacedAfterPreflight(): void {
    $city = (int) $this->city->id();
    $this->settings->enterCombination($city, new ModelIdentity('openai', 'save-fixture-model', 'save-fixture.invalid'));
    $check = $this->waitingCheck();
    $replacement = new ModelIdentity('openai', 'replacement-model', 'save-fixture.invalid');
    $this->duringBodyAccess = fn () => $this->settings->enterCombination($city, $replacement);

    $this->assertRequestError($check, AttemptError::Paused);
    $this->assertNull($this->duringBodyAccess);
    $this->assertSame([$replacement->fields()], array_column($this->calls, 'expect_target'));
    $this->assertSame([], $this->outgoing);
    $this->assertSame('waiting', $this->checks()[0]['state']);
    $this->assertSame(CityState::Paused, $this->settings->cityState($city)['state']);
    $this->assertCount(1, $this->requestEvents('paused'));
  }

  /**
   * An unsafe observed identity still records one pause using safe fields.
   */
  public function testUnrepresentableTargetPausesAndNewChecksWait(): void {
    $city = (int) $this->city->id();
    $registered = new ModelIdentity('openai', 'save-fixture-model', 'save-fixture.invalid');
    $this->settings->enterCombination($city, $registered);
    $check = $this->waitingCheck();
    $signals = [];
    $this->container->get('event_dispatcher')->addListener(AgentInstallationSignal::class, static function (AgentInstallationSignal $signal) use (&$signals): void {
      $signals[] = $signal->error;
    });
    $this->config('markaspot_ai.settings')->set('providers.openai.chat_model', 'unsafe model')->save();

    $this->assertRequestError($check, AttemptError::Paused);
    $this->assertRequestError($check, AttemptError::Paused);
    $this->assertSame([], $this->outgoing);
    $events = $this->requestEvents('paused');
    $this->assertCount(1, $events);
    $this->assertSame($registered->model, $events[0]['model']);
    $this->assertSame([AttemptError::Paused], $signals);
    $this->waitingCheck();
    $this->assertSame($registered->model, $this->checks()[1]['model']);
  }

  /**
   * Replaces the registration at an anonymous read inside preparation.
   */
  #[Hook('entity_field_access')]
  public function replaceRegistrationOnBodyAccess(string $operation, FieldDefinitionInterface $definition, AccountInterface $account): AccessResult {
    if ($operation === 'view' && $definition->getName() === 'body' && $account->isAnonymous() && $this->duringBodyAccess !== NULL) {
      $replace = $this->duringBodyAccess;
      $this->duringBodyAccess = NULL;
      $replace();
    }
    return AccessResult::neutral();
  }

  /**
   * Disturbances wait, signal once, and clear after a successful probe.
   */
  public function testDisruptionAndFreshCityAllowability(): void {
    $city = (int) $this->city->id();
    $this->settings->enterCombination($city, new ModelIdentity('openai', 'save-fixture-model', 'save-fixture.invalid'));
    $check = $this->waitingCheck();
    $signals = [];
    $this->container->get('event_dispatcher')->addListener(AgentInstallationSignal::class, static function (AgentInstallationSignal $signal) use (&$signals): void {
      $signals[] = $signal->error;
    });
    $attempt = $this->records->beginAttempt($check);
    $this->assertNotNull($attempt);
    $this->status = 401;
    $failure = $this->assertRequestError($check, AttemptError::Unauthorized, sent: TRUE);
    $this->assertTrue($this->records->finishAttempt($attempt, (int) $failure->sent, NULL, 12, $failure->error));
    $this->assertSame('waiting', $this->checks()[0]['state']);
    $this->assertSame(0, (int) $this->checks()[0]['attempts']);
    $this->assertSame(CityState::Disrupted, $this->settings->cityState($city)['state']);
    $this->assertRequestError($check, AttemptError::Unauthorized);
    $this->assertRequestError($check, AttemptError::Unauthorized, sent: TRUE, probe: TRUE);
    $this->assertCount(2, $this->outgoing);
    $this->assertSame([AttemptError::Unauthorized], $signals);
    $this->assertCount(1, $this->requestEvents('disruption_started'));

    $clock = $this->container->get('datetime.time');
    $clock->microTime = ceil($clock->getCurrentMicroTime()) + 60;
    $clock->now = (int) $clock->microTime;
    $this->settings->setDayLimit($city, 3 * AgentBudget::REQUEST_LIMIT);
    $this->status = 200;
    $this->send($check, probe: TRUE);
    $this->assertSame(CityState::Working, $this->settings->cityState($city)['state']);
    $this->assertCount(1, $this->requestEvents('disruption_ended'));
    $this->assertSame(20.0, $this->outgoing[2]['timeout']);

    $this->setCityAi(FALSE);
    $this->assertRequestError($check, AttemptError::CityAiOff);
    $this->setCityAi(TRUE);
    $this->assertTrue($this->settings->stop($city, $this->operator));
    $this->assertRequestError($check, AttemptError::Stopped);
    $this->assertCount(3, $this->outgoing);
  }

  /**
   * Refuses an oversized request and completion-limit drift before transport.
   */
  public function testWireBoundAndCompletionLimit(): void {
    $city = (int) $this->city->id();
    $this->settings->enterCombination($city, new ModelIdentity('openai', 'save-fixture-model', 'save-fixture.invalid'));
    $large = $this->waitingCheck();
    try {
      $this->send($large, str_repeat("ä\"\\\n", AgentBudget::REQUEST_LIMIT));
      $this->fail('The oversized request reached the provider.');
    }
    catch (AgentRequestException $exception) {
      $this->assertSame(AttemptError::ReportTooLong, $exception->error);
      $this->assertFalse($exception->sent);
    }
    $this->assertSame('not_checked', $this->checks()[0]['result']);
    $this->assertSame('report_too_long', $this->checks()[0]['reason']);
    $this->assertSame('report_too_long', $this->requestEvents('not_checked')[0]['cause']);
    $check = $this->waitingCheck();
    $this->beforeResolution = function (): void {
      $this->config('markaspot_ai.settings')->set('providers.openai.max_tokens_min', 2_000)->save();
    };
    $this->assertRequestError($check, AttemptError::Unexpected);
    $this->assertSame([], $this->outgoing);
    $this->assertSame('unexpected_error', $this->checks()[1]['reason']);
    $tokens = $this->database->select('markaspot_agent_budget_day', 'b')->fields('b', ['tokens'])->execute()->fetchField();
    $this->assertSame(0, (int) $tokens);
  }

  /**
   * Asserts the fixed gate outcome and whether transport could have run.
   */
  private function assertRequestError(int $check, AttemptError $error, bool $sent = FALSE, bool $probe = FALSE): AgentRequestException {
    try {
      $this->send($check, probe: $probe);
      $this->fail('The gate should refuse with a fixed outcome.');
    }
    catch (AgentRequestException $exception) {
      $this->assertSame($error, $exception->error);
      $this->assertSame($sent, $exception->sent);
      return $exception;
    }
  }

}
