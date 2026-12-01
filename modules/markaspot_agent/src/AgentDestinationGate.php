<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\markaspot_agent\Enum\AttemptError;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Enum\SystemPath;
use Drupal\markaspot_agent\Exception\AgentRequestPolicyException;
use Drupal\markaspot_agent\Exception\AgentRequestException;
use Drupal\markaspot_agent\Record\ModelIdentity;
use Drupal\markaspot_ai\Exception\ToolChatException;
use Drupal\markaspot_ai\Service\AiClientService;

/**
 * Performs one bounded, budgeted Stage 1 send for a pending check.
 */
final class AgentDestinationGate {

  /**
   * Constructs the single-request gate around the agent's Stage 1 client.
   */
  public function __construct(
    private readonly AiClientService $client,
    private readonly AgentSettings $settings,
    private readonly AgentBudget $budget,
    private readonly AgentRecords $records,
    private readonly AgentTools $tools,
    private readonly Connection $database,
    private readonly Connection $admissionConnection,
    private readonly TimeInterface $time,
    private readonly AgentOperatorSignals $signals,
    private readonly ?AgentCronTransaction $timing = NULL,
  ) {}

  /**
   * Sends once after fresh city, destination and report checks.
   *
   * @param int $check
   *   The pending check that owns this request.
   * @param array $messages
   *   The prepared, masked text messages.
   * @param array $tools
   *   The function definitions to send.
   * @param list<array{tool: \Drupal\markaspot_agent\Enum\ToolName, result: array<mixed>}> $earlierReads
   *   The masked tool results reused in these messages.
   * @param float $timeout
   *   The remaining per-request time, capped by Stage 1.
   * @param bool $probe
   *   Whether the caller authorizes one request to probe a disruption.
   * @param \Drupal\markaspot_agent\Enum\SystemPath $path
   *   The system path for any transition.
   * @param int|null $attempt
   *   The active attempt when a session sends this request.
   * @param float|null $startedAt
   *   When the owning session started, including time spent between requests.
   *
   * @return array
   *   The Stage 1 response and usage for the caller's attempt work log.
   *
   * @throws \Drupal\markaspot_agent\Exception\AgentRequestException
   *   The fixed failure, request count indicator and any budget wake time.
   */
  public function send(
    int $check,
    array $messages,
    array $tools,
    array $earlierReads = [],
    float $timeout = AgentRequestBound::REQUEST_TIMEOUT,
    bool $probe = FALSE,
    SystemPath $path = SystemPath::QueueWorker,
    ?int $attempt = NULL,
    ?float $startedAt = NULL,
  ): array {
    $binding = $this->records->pendingToolCheck($check, $attempt);
    if ($binding === NULL) {
      throw new AgentRequestException(AttemptError::CheckUnavailable);
    }
    try {
      return $this->sendForCity($binding['city'], $check, $messages, $tools, $earlierReads, $timeout, $probe, $path, $attempt, $startedAt);
    }
    catch (AgentRequestException $exception) {
      $this->applyOutcome($check, $exception, $probe, $attempt);
      throw $exception;
    }
  }

  /**
   * Probes the registered installation with fixed input and no report context.
   */
  public function probeInstallation(int $city): void {
    $messages = [['role' => 'user', 'content' => 'This is a connectivity check. Reply OK.']];
    $tools = [['type' => 'function', 'function' => [
      'name' => 'health_check',
      'description' => 'Acknowledge a connectivity check.',
      'parameters' => ['type' => 'object', 'properties' => (object) []],
    ]]];
    $this->sendForCity($city, NULL, $messages, $tools, [], AgentRequestBound::REQUEST_TIMEOUT, TRUE, SystemPath::QueueWorker, NULL, NULL);
  }

  /**
   * Checks the registered combination without changing operational state.
   *
   * @return array{provider: ?string, model: ?string, host: ?string, api_version?: ?string, outcome: string}
   *   The allowlisted probe result.
   */
  public function checkConnection(): array {
    return AgentConnectionProbe::check(
      $this->client->toolChatTarget(...),
      $this->sendStageOne(...),
      $this->settings->requestInstallation()['model'],
    );
  }

  /**
   * Dispatches Stage 1 tool chat from the gate's single call site.
   */
  private function sendStageOne(array $messages, array $tools, array $options): array {
    return $this->client->chatWithTools($messages, $tools, $options);
  }

  /**
   * Applies the same admission, budget and one-send policy to both paths.
   */
  private function sendForCity(
    int $city,
    ?int $check,
    array $messages,
    array $tools,
    array $earlierReads,
    float $timeout,
    bool $probe,
    SystemPath $path,
    ?int $attempt,
    ?float $startedAt,
  ): array {
    if ($this->timing !== NULL) {
      if (!$this->timing->contains($this->database) || $this->admissionConnection !== $this->database
        || !$this->client instanceof AgentCronClient) {
        throw new \LogicException('Cron timing requires one rollback-only connection and its local transport.');
      }
    }
    elseif ($this->database->inTransaction()) {
      throw new \LogicException('Commit report work before sending an agent request.');
    }
    return AgentLockWait::during($this->admissionConnection, fn (): array => $this->request(
      $city, $check, $messages, $tools, $earlierReads, $timeout, $probe, $path, $attempt, $startedAt,
    ));
  }

  /**
   * Reserves the budget and sends one bounded request under admission.
   */
  private function request(
    int $city,
    ?int $check,
    array $messages,
    array $tools,
    array $earlierReads,
    float $timeout,
    bool $probe,
    SystemPath $path,
    ?int $attempt,
    ?float $startedAt,
  ): array {
    $this->preflight($city, $messages, $probe, $path);
    if ($check !== NULL && $attempt !== NULL && !$this->records->hasRequestAllowance($check)) {
      throw new AgentRequestException(AttemptError::NoResult);
    }
    $reservation = $this->budget->reserve($city, $path);

    try {
      // Re-read permissions, visibility and reused results after reservation.
      if ($check !== NULL && $this->tools->prepare($check, $earlierReads, $probe, $attempt) === NULL) {
        $this->preflight($city, $messages, $probe, $path);
        throw new AgentRequestException(AttemptError::CheckUnavailable);
      }
    }
    catch (\Throwable $exception) {
      $this->budget->release($reservation);
      throw $exception;
    }

    $reservedGrant = NULL;
    $timeoutMs = NULL;
    $dispatchedAt = NULL;
    $expected = NULL;
    $dispatchRefused = NULL;
    $remaining = 0;
    $reservedAt = NULL;
    try {
      // Only the installation row is locked during I/O. Report preparation
      // has committed, and a replacement registration cannot overtake send.
      $admission = $this->admissionConnection->startTransaction();
      try {
        ['model' => $expected, 'paused' => $paused, 'disruption' => $disruption, 'probe_due' => $probeDue] = $this->settings->requestInstallation($this->admissionConnection);
        if (($error = $this->settings->localRequestError($city)) !== NULL) {
          throw new AgentRequestException($error);
        }
        if ($expected === NULL || $paused) {
          throw new AgentRequestException(AttemptError::Paused);
        }
        if ($disruption !== NULL && (!$probe || !$probeDue)) {
          throw new AgentRequestException($disruption);
        }
        if ($check === NULL && $disruption === NULL) {
          throw new AgentRequestException(AttemptError::CheckUnavailable);
        }
        if ($check !== NULL && $attempt !== NULL) {
          ['grant' => $reservedGrant, 'remaining' => $remaining, 'reserved_at' => $reservedAt] = $this->records->reserveRequest(
            $check, $attempt, $expected, $startedAt, min($timeout, AgentRequestBound::REQUEST_TIMEOUT),
          );
          try {
            $error = $this->tools->finalSendError($check, $attempt, $earlierReads);
          }
          finally {
            $validationMs = $this->elapsedMs($reservedAt);
            $boundedGrant = max(0, min($reservedGrant, $remaining - $validationMs));
            $this->records->chargeRequestValidation($attempt, $validationMs, $reservedGrant - $boundedGrant);
            $reservedGrant = $boundedGrant;
          }
          if ($error !== NULL) {
            throw new AgentRequestException($error);
          }
          $timeoutMs = min($reservedGrant, $remaining - $this->elapsedMs($reservedAt));
          if ($timeoutMs <= 0) {
            throw new AgentRequestException(AttemptError::NoResult);
          }
          $timeout = $timeoutMs / 1_000;
        }
        $beforeTransport = NULL;
        if ($attempt !== NULL || $disruption !== NULL) {
          $beforeTransport = function () use ($check, $attempt, $remaining, $reservedAt, $timeout, $disruption, &$timeoutMs, &$dispatchRefused): float {
            if ($check !== NULL && $attempt !== NULL) {
              if ($this->records->pendingToolCheck($check, $attempt) === NULL || !$this->records->renewAttempt($attempt)) {
                $dispatchRefused = AttemptError::CheckUnavailable;
                throw new AgentRequestPolicyException();
              }
              $timeoutMs = min((int) $timeoutMs, $remaining - $this->elapsedMs($reservedAt));
              if ($timeoutMs <= 0) {
                $dispatchRefused = AttemptError::NoResult;
                throw new AgentRequestPolicyException();
              }
            }
            if ($disruption !== NULL && !$this->settings->claimDisruptionProbe($this->admissionConnection)) {
              $dispatchRefused = $disruption;
              throw new AgentRequestPolicyException();
            }
            return $timeoutMs === NULL ? $timeout : $timeoutMs / 1_000;
          };
        }
        $recordBound = $attempt === NULL ? NULL : fn (int $bound) => $this->records->recordRequestBound($attempt, $bound);
        $dispatchedAt = $this->time->getCurrentMicroTime();
        try {
          $result = AgentRequestBound::withTransportTimeout($timeout, fn (): array => $this->sendStageOne($messages, $tools, [
            'expect_target' => $expected->fields(),
            'max_tokens' => AgentRequestBound::ANSWER_LIMIT,
            'timeout' => min($timeout, AgentRequestBound::REQUEST_TIMEOUT),
          ]), $beforeTransport, $recordBound);
        }
        catch (ToolChatException $exception) {
          // A credential or policy refusal can happen before the HTTP stack.
          // Keep the same retry cadence for these refused probes.
          if ($disruption !== NULL && $dispatchRefused === NULL && !$this->classifyFailure($exception)->sent) {
            $this->settings->claimDisruptionProbe($this->admissionConnection);
          }
          throw $exception;
        }
      }
      finally {
        $admission->commitOrRelease();
      }
    }
    catch (ToolChatException $exception) {
      if ($expected === NULL) {
        $this->budget->release($reservation);
        throw $exception;
      }
      $failure = $dispatchRefused === NULL ? $this->classifyFailure($exception) : new AgentRequestException($dispatchRefused);
      if ($attempt !== NULL && $reservedGrant !== NULL) {
        $elapsed = $failure->error === AttemptError::Timeout ? ($timeoutMs ?? $reservedGrant) : $this->elapsedMs($dispatchedAt);
        $this->records->settleRequest($attempt, $reservedGrant, $elapsed, $failure->sent);
      }
      elseif ($check !== NULL && $failure->sent) {
        $this->records->recordRequestModel($check, $expected);
      }
      $this->recordFailure($city, $expected, $reservation, $failure, $path);
      throw $failure;
    }
    catch (\Throwable $exception) {
      if ($dispatchedAt !== NULL) {
        $this->budget->settle($reservation, NULL);
      }
      else {
        $this->budget->release($reservation);
        if ($attempt !== NULL && $reservedGrant !== NULL) {
          $this->records->settleRequest($attempt, $reservedGrant, 0, FALSE);
        }
      }
      throw $exception;
    }
    if ($attempt !== NULL && $reservedGrant !== NULL) {
      $this->records->settleRequest($attempt, $reservedGrant, $this->elapsedMs($dispatchedAt), TRUE);
    }
    elseif ($check !== NULL) {
      $this->records->recordRequestModel($check, $expected);
    }
    $this->budget->settle($reservation, self::reportedUsage($result['usage'] ?? NULL));
    $this->settings->recordProviderHealth($city, $expected, NULL, $path);
    return $result;
  }

  /**
   * Checks the resolved target against the tested combination without sending.
   */
  public function preflight(int $city, array $messages, bool $probe, SystemPath $path): void {
    $local = $this->settings->localRequestError($city);
    if ($local !== NULL) {
      throw new AgentRequestException($local);
    }
    ['model' => $registered, 'paused' => $paused, 'disruption' => $disruption] = $this->settings->requestInstallation();
    try {
      $target = $this->client->toolChatTarget($messages);
    }
    catch (ToolChatException $exception) {
      $error = AgentErrorClassification::fromProvider($exception);
      if ($error->isDisruption() && $registered !== NULL) {
        $this->settings->recordProviderHealth($city, $registered, $error, $path);
      }
      throw new AgentRequestException($error);
    }
    if (!$target['supports_tools']) {
      throw new AgentRequestException(AttemptError::UnsupportedProvider);
    }
    if ($registered === NULL || !$registered->matches($target)) {
      $observed = ModelIdentity::fromTarget($target) ?? $registered;
      if ($observed !== NULL) {
        $this->settings->pause($city, $registered, $observed, $path);
      }
      throw new AgentRequestException(AttemptError::Paused);
    }
    if ($paused) {
      throw new AgentRequestException(AttemptError::Paused);
    }
    if ($disruption !== NULL && !$probe) {
      throw new AgentRequestException($disruption);
    }
  }

  /**
   * Rounds elapsed time up to avoid giving back a fraction already used.
   */
  private function elapsedMs(?float $startedAt): int {
    return AgentRecords::elapsedMs($startedAt, $this->time->getCurrentMicroTime());
  }

  /**
   * Classifies failures and distinguishes proven pre-transport refusals.
   */
  private function classifyFailure(ToolChatException $exception): AgentRequestException {
    $error = match ($exception->reason) {
      'transport:AgentRequestTooLargeException:0' => AttemptError::ReportTooLong,
      default => AgentErrorClassification::fromProvider($exception),
    };
    // Only reasons that prove a refusal before entering the transport can
    // refund. A host mismatch, missing stats or transport error is uncertain.
    $sent = !in_array($exception->reason, [
      'target_mismatch', 'provider_unsupported', 'key_missing', 'key_invalid', 'sovereign_blocked',
      'transport:AgentRequestTooLargeException:0', 'transport:AgentRequestPolicyException:0',
    ], TRUE);
    return new AgentRequestException($error, $sent);
  }

  /**
   * Keeps charges after uncertain sends and persists installation transitions.
   */
  private function recordFailure(int $city, ModelIdentity $model, int $reservation, AgentRequestException $failure, SystemPath $path): void {
    if ($failure->sent) {
      $this->budget->settle($reservation, NULL);
    }
    else {
      $this->budget->release($reservation);
    }
    $error = $failure->error;
    if ($error === AttemptError::Paused) {
      $this->settings->pause($city, $model, $model, $path);
    }
    elseif ($error->isDisruption()) {
      $this->settings->recordProviderHealth($city, $model, $error, $path);
    }
    else {
      $this->signals->providerError($city, $error);
    }
  }

  /**
   * Applies the single-request outcome without scheduling transient retries.
   */
  private function applyOutcome(int $check, AgentRequestException $failure, bool $probe, ?int $attempt): void {
    $error = $failure->error;
    if ($attempt === NULL && $error === AttemptError::DailyLimit) {
      $this->records->setCheckProgress($check, CheckState::Deferred, $failure->retryAt, Cause::DailyLimit);
    }
    elseif ($attempt === NULL && $error->releasesSlot() && $error !== AttemptError::CheckUnavailable) {
      $this->records->setCheckProgress($check, CheckState::Waiting);
    }
    elseif (!$error->isTransient() && ($cause = AgentErrorClassification::resultCause($error)) !== NULL) {
      $this->tools->recordRequestFailure($check, $cause, $probe && $attempt === NULL, $attempt);
    }
  }

  /**
   * Accepts usage only when it accounts for both parts of a real request.
   */
  public static function reportedUsage(?array $usage): ?int {
    $total = $usage['total_tokens'] ?? NULL;
    $prompt = $usage['prompt_tokens'] ?? NULL;
    $completion = $usage['completion_tokens'] ?? NULL;
    if (!is_int($prompt) || $prompt < 1 || !is_int($completion) || $completion < 1 || $prompt > PHP_INT_MAX - $completion) {
      return NULL;
    }
    $parts = $prompt + $completion;
    return $total === NULL || $total === $parts ? $parts : NULL;
  }

}
