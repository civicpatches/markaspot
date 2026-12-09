<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\markaspot_agent\Cache\UncachedReads;
use Drupal\markaspot_agent\Enum\ActorKind;
use Drupal\markaspot_agent\Enum\Affiliation;
use Drupal\markaspot_agent\Enum\AttemptError;
use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Enum\CityState;
use Drupal\markaspot_agent\Enum\EventKind;
use Drupal\markaspot_agent\Enum\SystemPath;
use Drupal\markaspot_agent\Event\AgentInstallationSignal;
use Drupal\markaspot_agent\Exception\SettingsConflict;
use Drupal\markaspot_agent\Record\EventActor;
use Drupal\markaspot_agent\Record\ModelIdentity;
use Drupal\markaspot_agent\Record\ValueSnapshot;
use Drupal\markaspot_ai\Exception\ToolChatException;
use Drupal\markaspot_ai\Service\AiClientService;
use Drupal\markaspot_group\Service\JurisdictionHierarchyResolverInterface;
use Drupal\markaspot_nuxt\Service\FeatureScopeResolver;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Reads current city participation and writes the agent's private settings.
 */
final class AgentSettings {

  public const INSTRUCTION_MAX_LENGTH = 2000;

  private const CAPABILITY = ProposalStore::CATEGORY_CAPABILITY;
  private const INSTALLATION = 1;
  private const PROBE_INTERVAL = 60;

  /**
   * Constructs the settings service.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly DateFormatterInterface $dates,
    private readonly ConfigFactoryInterface $config,
    private readonly EntityTypeManagerInterface $entities,
    private readonly AgentReportVisibility $visibility,
    private readonly FeatureScopeResolver $features,
    private readonly AiClientService $client,
    private readonly JurisdictionHierarchyResolverInterface $hierarchy,
    private readonly AgentAffiliation $affiliation,
    private readonly AgentRecords $records,
    private readonly EventStore $events,
    private readonly EventDispatcherInterface $dispatcher,
  ) {}

  /**
   * Checks whether the operator has enabled the addressed root city.
   */
  public function isEnabledRoot(int $city): bool {
    if (empty($this->city($city)['enabled'])) {
      return FALSE;
    }
    $this->hierarchy->resetCache();
    return $this->visibility->rootOfArea($city) === $city;
  }

  /**
   * Locks the city rows in ID order and returns their operator enablement.
   *
   * @return array<int, bool>
   *   Enablement keyed by city ID.
   */
  public function lockWorkCities(int ...$cities): array {
    $cities = array_unique($cities);
    sort($cities, SORT_NUMERIC);
    $enabled = [];
    foreach ($cities as $city) {
      $enabled[$city] = !empty($this->city($city, lock: TRUE)['enabled']);
    }
    return $enabled;
  }

  /**
   * Finds the city that can receive new report work before taking its lock.
   */
  public function enabledWorkCity(): ?int {
    return $this->enabledCity(lock: FALSE);
  }

  /**
   * Checks fresh participation without requiring a tested target.
   */
  public function participates(int $city): bool {
    return $this->evaluate($city)['state']->participates();
  }

  /**
   * Locks and reads participation and the resolved identity for a new check.
   *
   * The caller holds the report save transaction. Start, stop and disablement
   * use the same city lock, so none can cross the check creation decision.
   */
  public function checkCreationModel(int $city): ?ModelIdentity {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('Check creation requires a report save transaction.');
    }
    $status = $this->evaluate($city, $this->city($city, lock: TRUE));
    if (!$status['state']->participates()) {
      return NULL;
    }
    return ModelIdentity::fromTarget($status['target']) ?? $this->registeredModel($this->installation());
  }

  /**
   * Checks fresh permission to send. Budget is reserved separately.
   */
  public function mayWork(int $city, bool $lock = FALSE, bool $probe = FALSE): bool {
    $status = $this->evaluate($city, $lock ? $this->city($city, lock: TRUE) : NULL);
    return $status['state']->participates()
      && $status['tested']
      && !$status['paused']
      && ($probe || $status['disturbed_since'] === NULL);
  }

  /**
   * Reads the current city state, its word, and the last start/stop metadata.
   *
   * @return array{state: \Drupal\markaspot_agent\Enum\CityState, word: string, changed_at: ?int, account: ?int}
   *   The private status for the city settings screen.
   */
  public function cityState(int $city): array {
    $status = $this->evaluate($city);
    $state = $status['state'];
    $row = $status['city'];
    $date = match ($state) {
      CityState::DailyLimit => $this->dates->format((int) $row['limit_until'], 'custom', 'd.m.Y', AgentBudget::timezone($this->config)),
      CityState::Disrupted => $this->dates->format($status['disturbed_since'] ?? 0, 'custom', 'd.m.Y, H:i'),
      default => '',
    };
    return [
      'state' => $state,
      'word' => $state->word(!isset($row['started_at']), $date),
      'changed_at' => isset($row['stop_changed']) ? (int) $row['stop_changed'] : NULL,
      'account' => isset($row['stop_uid']) ? (int) $row['stop_uid'] : NULL,
    ];
  }

  /**
   * Enables a single root through the operator command.
   */
  public function enable(int $city, int $dayLimit = AgentBudget::DEFAULT_DAY_LIMIT): bool {
    $this->validateLimit($dayLimit);
    $this->requireRoot($city);
    if ($this->features->isSelfServicePlatform()) {
      throw new \DomainException('The self-service platform cannot enable the agent.');
    }
    return $this->atomic(function () use ($city, $dayLimit): bool {
      $this->lockInstallation();
      $active = $this->enabledCity();
      if ($active === $city) {
        return FALSE;
      }
      if ($active !== NULL) {
        throw new \DomainException('Another city is already enabled.');
      }
      $existing = $this->city($city, lock: TRUE);
      $now = $this->time->getCurrentTime();
      $day = AgentBudget::localTime($this->config, $now)->format('Y-m-d');
      $balance = $this->requireDayBalance($city, $dayLimit, $day);
      $admitsRequest = $balance + AgentBudget::REQUEST_LIMIT <= $dayLimit;
      $this->database->merge('markaspot_agent_city')->key('gid', $city)->fields([
        'enabled' => 1,
        'day_limit' => $dayLimit,
        'stopped' => 1,
        'stop_uid' => NULL,
        'stop_changed' => $now,
        'started_at' => NULL,
        'limit_until' => $admitsRequest ? NULL : ($existing['limit_until'] ?? NULL),
      ])->execute();
      if ($admitsRequest) {
        $this->releaseDailyLimitDeferredChecks($city);
      }
      $this->flagEvent(EventKind::Enabled, $this->operator(), $city, TRUE, $now);
      $previous = isset($existing['day_limit']) ? (int) $existing['day_limit'] : NULL;
      if ($previous !== $dayLimit) {
        $this->numericEvent(EventKind::DailyLimitChanged, $this->operator(), $city, $previous, $dayLimit, $now);
      }
      return TRUE;
    });
  }

  /**
   * Disables one city and closes its open work in the same transaction.
   */
  public function disable(int $city): bool {
    return $this->atomic(function () use ($city): bool {
      // With no report lock to take, follow installation, city, checks,
      // proposals. Disablement never acquires a report row lock.
      $this->lockInstallation();
      if (empty($this->city($city, lock: TRUE)['enabled'])) {
        return FALSE;
      }
      $this->database->update('markaspot_agent_city')->fields(['enabled' => 0])
        ->condition('gid', $city)->execute();
      $this->records->closeDisabledCityWork($city);
      $this->flagEvent(EventKind::Disabled, $this->operator(), $city, FALSE, $this->time->getCurrentTime());
      return TRUE;
    });
  }

  /**
   * Changes the day limit on an enabled city through the operator command.
   */
  public function setDayLimit(int $city, int $dayLimit): bool {
    $this->validateLimit($dayLimit);
    return $this->atomic(function () use ($city, $dayLimit): bool {
      $row = $this->requireEnabledCity($city);
      if ((int) $row['day_limit'] === $dayLimit) {
        return FALSE;
      }
      $now = $this->time->getCurrentTime();
      $day = AgentBudget::localTime($this->config, $now)->format('Y-m-d');
      $balance = $this->requireDayBalance($city, $dayLimit, $day);
      $fields = ['day_limit' => $dayLimit];
      $clearedLatch = $dayLimit > (int) $row['day_limit'] && $balance + AgentBudget::REQUEST_LIMIT <= $dayLimit;
      if ($clearedLatch) {
        $fields['limit_until'] = NULL;
      }
      $this->database->update('markaspot_agent_city')->fields($fields)
        ->condition('gid', $city)->execute();
      if ($clearedLatch) {
        $this->releaseDailyLimitDeferredChecks($city);
      }
      $this->numericEvent(EventKind::DailyLimitChanged, $this->operator(), $city, (int) $row['day_limit'], $dayLimit, $now);
      return TRUE;
    });
  }

  /**
   * Records an operator's tested combination and its audit event.
   */
  public function enterCombination(int $city, ModelIdentity $model): void {
    $this->requireRoot($city);
    if (($model->provider === 'azure') !== ($model->apiVersion !== NULL)) {
      throw new \InvalidArgumentException('The API version is required for Azure only.');
    }
    $this->atomic(function () use ($city, $model): void {
      $this->lockInstallation();
      $active = $this->enabledCity();
      if ($active !== NULL && $active !== $city) {
        throw new \DomainException('Use the enabled city for the combination event.');
      }
      $previous = $this->installation();
      $now = $this->time->getCurrentTime();
      $this->database->update('markaspot_agent_install')->fields($model->fields() + [
        'entered_at' => $now,
        'entered_uid' => NULL,
      ])->condition('id', self::INSTALLATION)->execute();
      $this->events->append(
        EventKind::CombinationEntered, $this->operator(), $city, self::CAPABILITY,
        before: isset($previous['model']) ? new ValueSnapshot(0, $previous['model']) : NULL,
        after: new ValueSnapshot(0, $model->model), model: $model, recordedAt: $now,
      );
      if (isset($previous['paused_since'])) {
        try {
          $matches = $model->matches($this->client->toolChatTarget());
        }
        catch (ToolChatException | \TypeError) {
          $matches = FALSE;
        }
        if ($matches) {
          $this->database->update('markaspot_agent_install')->fields(['paused_since' => NULL])
            ->condition('id', self::INSTALLATION)->execute();
          $this->operationalEvent(EventKind::PauseEnded, $city, $model, SystemPath::CommandLine, FALSE, $now);
        }
      }
    });
  }

  /**
   * Reads city allowability independently of the installation and budget.
   */
  public function localRequestError(int $city): ?AttemptError {
    $row = $this->city($city);
    return match (TRUE) {
      empty($row['enabled']) => AttemptError::OperatorDisabled,
      $this->features->isSelfServicePlatform() || !$this->visibility->allowsTextProcessing($city) => AttemptError::CityAiOff,
      (bool) $row['stopped'] => AttemptError::Stopped,
      default => NULL,
    };
  }

  /**
   * Reads the installation's registered target and persisted send blockers.
   *
   * @param \Drupal\Core\Database\Connection|null $admission
   *   The independent transaction that locks the installation during send.
   *
   * @return array{model: ?\Drupal\markaspot_agent\Record\ModelIdentity, paused: bool, disruption: ?\Drupal\markaspot_agent\Enum\AttemptError, probe_due: bool}
   *   A fresh snapshot of the operator and provider state.
   */
  public function requestInstallation(?Connection $admission = NULL): array {
    if ($admission !== NULL && !$admission->inTransaction()) {
      throw new \LogicException('Installation admission requires a transaction.');
    }
    $install = $this->installation(lock: $admission !== NULL, connection: $admission);
    return [
      'model' => $this->registeredModel($install),
      'paused' => isset($install['paused_since']),
      'disruption' => isset($install['disturbed_since'])
        ? (AttemptError::tryFrom($install['disturbed_code'] ?? '') ?? AttemptError::HostMismatch)
        : NULL,
      'probe_due' => !isset($install['probe_after']) || (int) $install['probe_after'] <= $this->time->getCurrentTime(),
    ];
  }

  /**
   * Advances the probe window immediately before dispatch under admission.
   */
  public function claimDisruptionProbe(Connection $admission): bool {
    if (!$admission->inTransaction()) {
      throw new \LogicException('Probe admission requires a transaction.');
    }
    $now = $this->time->getCurrentTime();
    $next = (int) ceil($this->time->getCurrentMicroTime()) + self::PROBE_INTERVAL;
    $query = $admission->update('markaspot_agent_install')
      ->fields(['probe_after' => $next])
      ->condition('id', self::INSTALLATION)->isNotNull('disturbed_since')->isNull('paused_since');
    return $query->condition($query->orConditionGroup()->isNull('probe_after')
      ->condition('probe_after', $now, '<='))->execute() === 1;
  }

  /**
   * Persists a target mismatch if the registration has not been replaced.
   */
  public function pause(int $city, ?ModelIdentity $registered, ModelIdentity $observed, SystemPath $path): void {
    $changed = $this->atomic(function () use ($city, $registered, $observed, $path): bool {
      $this->lockInstallation();
      $install = $this->installation();
      if (isset($install['paused_since']) || $this->registeredModel($install) != $registered) {
        return FALSE;
      }
      $now = $this->time->getCurrentTime();
      $this->database->update('markaspot_agent_install')->fields(['paused_since' => $now])
        ->condition('id', self::INSTALLATION)->execute();
      $this->operationalEvent(EventKind::Paused, $city, $observed, $path, TRUE, $now);
      return TRUE;
    });
    if ($changed) {
      $this->dispatcher->dispatch(new AgentInstallationSignal($city, EventKind::Paused, AttemptError::Paused));
    }
  }

  /**
   * Starts a disruption on a provider fault or ends it after success.
   */
  public function recordProviderHealth(int $city, ModelIdentity $model, ?AttemptError $error, SystemPath $path): void {
    $changed = $this->atomic(function () use ($city, $model, $error, $path): bool {
      $this->lockInstallation();
      $install = $this->installation();
      if ($this->registeredModel($install) != $model || isset($install['disturbed_since']) === ($error !== NULL)) {
        return FALSE;
      }
      $now = $this->time->getCurrentTime();
      $this->database->update('markaspot_agent_install')->fields([
        'disturbed_since' => $error === NULL ? NULL : $now,
        'disturbed_code' => $error?->value,
        'probe_after' => NULL,
      ])->condition('id', self::INSTALLATION)->execute();
      $kind = $error === NULL ? EventKind::DisruptionEnded : EventKind::DisruptionStarted;
      $this->operationalEvent($kind, $city, $model, $path, $error !== NULL, $now);
      return TRUE;
    });
    if ($changed && $error !== NULL) {
      $this->dispatcher->dispatch(new AgentInstallationSignal($city, EventKind::DisruptionStarted, $error));
    }
  }

  /**
   * Appends an operational transition in the installation update transaction.
   */
  private function operationalEvent(EventKind $kind, int $city, ModelIdentity $model, SystemPath $path, bool $on, int $now): void {
    $this->events->append(
      $kind, new EventActor(ActorKind::System, path: $path), $city, self::CAPABILITY,
      before: new ValueSnapshot($on ? 0 : 1, $on ? 'aus' : 'an'),
      after: new ValueSnapshot($on ? 1 : 0, $on ? 'an' : 'aus'), model: $model, recordedAt: $now,
    );
  }

  /**
   * Starts the city for the first time since the operator enabled it.
   */
  public function start(int $city, AccountInterface $account): bool {
    return $this->changeStop($city, $account, EventKind::Started);
  }

  /**
   * Stops the city while retaining the checks and proposals.
   */
  public function stop(int $city, AccountInterface $account): bool {
    return $this->changeStop($city, $account, EventKind::Stopped);
  }

  /**
   * Resumes a city that had previously started.
   */
  public function resume(int $city, AccountInterface $account): bool {
    return $this->changeStop($city, $account, EventKind::Resumed);
  }

  /**
   * Starts or resumes, selecting the event under the city lock.
   */
  public function startOrResume(int $city, AccountInterface $account): bool {
    return $this->changeStop($city, $account, NULL);
  }

  /**
   * Saves a new plain-text version for the city's category capability.
   */
  public function saveInstruction(int $city, AccountInterface $account, string $text): int {
    if (!mb_check_encoding($text, 'UTF-8') || mb_strlen($text, 'UTF-8') > self::INSTRUCTION_MAX_LENGTH || str_contains($text, "\0")) {
      throw new \InvalidArgumentException('Work instructions must be plain text of at most 2,000 characters.');
    }
    $actor = $this->cityActor($city, $account);
    return $this->atomic(function () use ($city, $text, $actor): int {
      $this->requireEnabledCity($city);
      $latest = $this->database->select('markaspot_agent_instruction', 'i')
        ->fields('i', ['version', 'instruction'])->condition('gid', $city)->condition('capability', self::CAPABILITY)
        ->orderBy('version', 'DESC')->range(0, 1)->forUpdate()->execute()->fetchAssoc();
      if ($latest !== FALSE && $latest['instruction'] === $text) {
        throw new SettingsConflict(SettingsConflict::INSTRUCTION_UNCHANGED, 'The work instruction is unchanged.');
      }
      $previous = (int) ($latest['version'] ?? 0);
      $version = $previous + 1;
      $now = $this->time->getCurrentTime();
      $this->database->insert('markaspot_agent_instruction')->fields([
        'gid' => $city,
        'capability' => self::CAPABILITY,
        'version' => $version,
        'instruction' => $text,
        'uid' => $actor->account,
        'created_at' => $now,
      ])->execute();
      $this->numericEvent(EventKind::InstructionChanged, $actor, $city, $previous ?: NULL, $version, $now);
      return $version;
    });
  }

  /**
   * Reads one retained instruction, with zero representing no instruction.
   */
  public function instruction(int $city, string $capability, int $version): ?string {
    if ($version === 0) {
      return NULL;
    }
    $text = $this->database->select('markaspot_agent_instruction', 'i')
      ->fields('i', ['instruction'])->condition('gid', $city)
      ->condition('capability', $capability)->condition('version', $version)->execute()->fetchField();
    return $text === FALSE ? NULL : $text;
  }

  /**
   * Reads the current instruction and today's charged budget for settings.
   *
   * @return array{city: array<string, mixed>, instruction: array<string, mixed>, day: string, tokens: int}
   *   The private settings records for one city and installation-local day.
   */
  public function dashboardSettings(int $city): array {
    $day = AgentBudget::localTime($this->config, $this->time->getCurrentTime())->format('Y-m-d');
    $tokens = $this->database->select('markaspot_agent_budget_day', 'b')
      ->fields('b', ['tokens'])->condition('gid', $city)->condition('day', $day)->execute()->fetchField();
    $instruction = $this->database->select('markaspot_agent_instruction', 'i')
      ->fields('i', ['version', 'instruction', 'created_at'])->condition('gid', $city)
      ->condition('capability', self::CAPABILITY)->orderBy('version', 'DESC')->range(0, 1)->execute()->fetchAssoc();
    return [
      'city' => $this->city($city),
      'instruction' => $instruction ?: [],
      'day' => $day,
      'tokens' => (int) $tokens,
    ];
  }

  /**
   * Evaluates both permission predicates from current settings.
   *
   * @param int $city
   *   The city ID.
   * @param array<string, mixed>|null $row
   *   The locked city row for check creation, if already read.
   *
   * @return array{state: \Drupal\markaspot_agent\Enum\CityState, city: array<string, mixed>, tested: bool, paused: bool, disturbed_since: ?int, target: ?array{provider: string, model: ?string, host: ?string, api_version: ?string, supports_tools: bool}}
   *   The state and independent gates for sending.
   */
  private function evaluate(int $city, ?array $row = NULL): array {
    $row ??= $this->city($city);
    $tested = $paused = FALSE;
    $disturbed = $target = NULL;
    if (empty($row['enabled'])) {
      $state = CityState::Disabled;
    }
    elseif ($this->features->isSelfServicePlatform() || !$this->visibility->allowsTextProcessing($city)) {
      $state = CityState::AiOff;
    }
    else {
      $this->config->reset('markaspot_ai.settings');
      try {
        $target = $this->client->toolChatTarget();
      }
      catch (\RuntimeException | \TypeError) {
        // Keep creating checks through a resolution disturbance when the
        // last registered identity is available for their audit snapshot.
        $registered = $this->registeredModel($this->installation());
        $target = $registered === NULL ? NULL : $registered->fields() + ['supports_tools' => TRUE];
        $resolutionFailed = TRUE;
      }
      $install = $this->installation();
      $tested = $target !== NULL && empty($resolutionFailed) && $this->registeredModel($install)?->matches($target);
      $paused = isset($install['paused_since']);
      $disturbed = isset($install['disturbed_since']) ? (int) $install['disturbed_since'] : NULL;
      $state = match (TRUE) {
        empty($target['supports_tools']) => CityState::ProviderWithoutTools,
        (bool) $row['stopped'] => CityState::Stopped,
        (int) $row['limit_until'] > $this->time->getCurrentTime() => CityState::DailyLimit,
        $paused || (!$tested && empty($resolutionFailed)) => CityState::Paused,
        $disturbed !== NULL => CityState::Disrupted,
        !$tested => CityState::Paused,
        default => CityState::Working,
      };
    }
    return [
      'state' => $state,
      'city' => $row,
      'tested' => $tested,
      'paused' => $paused,
      'disturbed_since' => $disturbed,
      'target' => $target,
    ];
  }

  /**
   * Updates the city stop flag and records exactly one transition.
   */
  private function changeStop(int $city, AccountInterface $account, ?EventKind $kind): bool {
    $actor = $this->cityActor($city, $account);
    return $this->atomic(function () use ($city, $actor, $kind): bool {
      $row = $this->requireEnabledCity($city);
      $neverStarted = $row['started_at'] === NULL;
      $kind ??= $neverStarted ? EventKind::Started : EventKind::Resumed;
      $stop = $kind === EventKind::Stopped;
      if ((bool) $row['stopped'] === $stop || ($kind === EventKind::Started) !== $neverStarted) {
        return FALSE;
      }
      $now = $this->time->getCurrentTime();
      $this->database->update('markaspot_agent_city')->fields([
        'stopped' => (int) $stop,
        'stop_uid' => $actor->account,
        'stop_changed' => $now,
        'started_at' => $row['started_at'] ?? $now,
      ])->condition('gid', $city)->execute();
      $this->flagEvent($kind, $actor, $city, !$stop, $now);
      return TRUE;
    });
  }

  /**
   * Requires a current city administrator as the actor for a city change.
   */
  private function cityActor(int $city, AccountInterface $account): EventActor {
    $this->requireRoot($city);
    if ($account->isAnonymous() || $this->affiliation->cityRole($account, $city) !== Affiliation::CityAdministration) {
      throw new \DomainException('City administration is required.');
    }
    return new EventActor(ActorKind::Person, (int) $account->id(), Affiliation::CityAdministration);
  }

  /**
   * Accepts only an existing top-level city.
   */
  private function requireRoot(int $city): void {
    $this->hierarchy->resetCache();
    if ($city <= 0 || $this->visibility->rootOfArea($city) !== $city) {
      throw new \DomainException('An existing root city is required.');
    }
  }

  /**
   * Reads the city row, optionally taking the lock for a settings change.
   *
   * @return array<string, mixed>
   *   The city row, or an empty array if it does not exist.
   */
  private function city(int $city, bool $lock = FALSE): array {
    $query = $this->database->select('markaspot_agent_city', 'c')->fields('c')->condition('gid', $city);
    if ($lock) {
      $query->forUpdate();
    }
    return $query->execute()->fetchAssoc() ?: [];
  }

  /**
   * Locks and checks the city row for a change.
   *
   * @return array<string, mixed>
   *   The enabled city row.
   */
  private function requireEnabledCity(int $city): array {
    $row = $this->city($city, lock: TRUE);
    if (empty($row['enabled'])) {
      throw new SettingsConflict(SettingsConflict::NOT_ENABLED, 'The city is not enabled.');
    }
    return $row;
  }

  /**
   * Locks the singleton before reading or changing which city is enabled.
   */
  private function lockInstallation(): void {
    $this->installation(lock: TRUE);
  }

  /**
   * Reads the enabled city, optionally locking it for an operator change.
   */
  private function enabledCity(bool $lock = TRUE): ?int {
    $query = $this->database->select('markaspot_agent_city', 'c')->fields('c', ['gid'])
      ->condition('enabled', 1)->range(0, 1);
    if ($lock) {
      $query->forUpdate();
    }
    $city = $query->execute()->fetchField();
    return $city === FALSE ? NULL : (int) $city;
  }

  /**
   * Reads the installation row fresh.
   *
   * @return array<string, mixed>
   *   The installation row, or an empty array.
   */
  private function installation(bool $lock = FALSE, ?Connection $connection = NULL): array {
    $query = ($connection ?? $this->database)->select('markaspot_agent_install', 'i')->fields('i')->condition('id', self::INSTALLATION);
    if ($lock) {
      $query->forUpdate();
    }
    $row = $query->execute()->fetchAssoc();
    if ($lock && $row === FALSE) {
      throw new \LogicException('The agent installation row is missing.');
    }
    return $row ?: [];
  }

  /**
   * Reads the registered identity from an installation row.
   */
  private function registeredModel(array $row): ?ModelIdentity {
    return isset($row['entered_at'])
      ? new ModelIdentity($row['provider'], $row['model'], $row['host'], $row['api_version'])
      : NULL;
  }

  /**
   * Validates the positive day limit stored in the unsigned integer column.
   */
  private function validateLimit(int $limit): void {
    if ($limit <= 0 || $limit > 2147483647) {
      throw new \InvalidArgumentException('The day limit must be a positive integer up to 2147483647.');
    }
  }

  /**
   * Rejects a limit below today's settled charges and outstanding reserves.
   */
  private function requireDayBalance(int $city, int $limit, string $day): int {
    // Both limit changes and new reservations hold the city row first.
    $balance = (int) $this->database->select('markaspot_agent_budget_day', 'b')->fields('b', ['tokens'])
      ->condition('gid', $city)->condition('day', $day)->forUpdate()->execute()->fetchField();
    if ($balance > $limit) {
      throw new \DomainException('The day limit is below the current charged and reserved balance.');
    }
    return $balance;
  }

  /**
   * Returns checks deferred by daily_limit to waiting after a budget raise.
   */
  private function releaseDailyLimitDeferredChecks(int $city): void {
    $this->database->update('markaspot_agent_check')
      ->fields([
        'state' => CheckState::Waiting->value,
        'due_at' => NULL,
        'defer_code' => NULL,
      ])
      ->condition('root_jurisdiction', $city)
      ->condition('pending_slot', 1)
      ->condition('state', CheckState::Deferred->value)
      ->condition('defer_code', AttemptError::DailyLimit->value)
      ->execute();
  }

  /**
   * Returns the operator actor used for Drush events.
   */
  private function operator(): EventActor {
    return new EventActor(ActorKind::Operator);
  }

  /**
   * Writes an audited on/off transition.
   */
  private function flagEvent(EventKind $kind, EventActor $actor, int $city, bool $on, int $time): void {
    $this->events->append(
      $kind, $actor, $city, self::CAPABILITY,
      before: new ValueSnapshot($on ? 0 : 1, $on ? 'aus' : 'an'),
      after: new ValueSnapshot($on ? 1 : 0, $on ? 'an' : 'aus'), recordedAt: $time,
    );
  }

  /**
   * Writes an audited day limit or instruction version change.
   */
  private function numericEvent(EventKind $kind, EventActor $actor, int $city, ?int $before, int $after, int $time): void {
    $this->events->append(
      $kind, $actor, $city, self::CAPABILITY,
      before: $before === NULL ? NULL : new ValueSnapshot($before, (string) $before),
      after: new ValueSnapshot($after, (string) $after), recordedAt: $time,
    );
  }

  /**
   * Commits a settings change and its events together.
   *
   * @param callable(): T $write
   *   The settings writes.
   *
   * @return T
   *   The change result.
   *
   * @template T
   */
  private function atomic(callable $write): mixed {
    $transaction = $this->database->startTransaction();
    try {
      $result = UncachedReads::run($write);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    $transaction->commitOrRelease();
    return $result;
  }

}
