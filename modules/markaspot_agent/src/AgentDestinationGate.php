<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Database\Connection;
use Drupal\markaspot_agent\Enum\AttemptError;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Enum\SystemPath;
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
  ): array {
    if ($this->database->inTransaction()) {
      throw new \LogicException('Commit report work before sending an agent request.');
    }
    $binding = $this->records->pendingToolCheck($check);
    if ($binding === NULL) {
      throw new AgentRequestException(AttemptError::CheckUnavailable);
    }
    $city = $binding['city'];
    try {
      $expected = $this->preflight($city, $messages, $probe, $path);
      $reservation = $this->budget->reserve($city, $path);
    }
    catch (AgentRequestException $exception) {
      $this->applyOutcome($check, $exception, $probe);
      throw $exception;
    }

    try {
      $this->records->recordRequestModel($check, $expected);
      // Re-read report permissions, visibility and all reused tool results
      // after obtaining the reservation and directly before transmission.
      if ($this->tools->prepare($check, $earlierReads, $probe) === NULL) {
        $this->preflight($city, $messages, $probe, $path);
        throw new AgentRequestException(AttemptError::CheckUnavailable);
      }
    }
    catch (\Throwable $exception) {
      $this->budget->release($reservation);
      if ($exception instanceof AgentRequestException) {
        $this->applyOutcome($check, $exception, $probe);
      }
      throw $exception;
    }

    try {
      $result = $this->client->chatWithTools($messages, $tools, [
        'expect_target' => $expected->fields(),
        'max_tokens' => AgentRequestBound::ANSWER_LIMIT,
        'timeout' => min($timeout, AgentRequestBound::REQUEST_TIMEOUT),
      ]);
    }
    catch (ToolChatException $exception) {
      $failure = $this->handleFailure($city, $expected, $reservation, $exception, $path);
      $this->applyOutcome($check, $failure, $probe);
      throw $failure;
    }
    $this->budget->settle($reservation, self::reportedUsage($result['usage'] ?? NULL));
    $this->settings->recordProviderHealth($city, $expected, NULL, $path);
    return $result;
  }

  /**
   * Resolves the target without sending and returns the tested combination.
   */
  private function preflight(int $city, array $messages, bool $probe, SystemPath $path): ModelIdentity {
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
      $observed = ($target['model'] !== NULL && $target['host'] !== NULL)
        ? new ModelIdentity($target['provider'], $target['model'], $target['host'], $target['api_version'])
        : $registered;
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
    return $registered;
  }

  /**
   * Keeps charges after uncertain sends and persists installation transitions.
   */
  private function handleFailure(int $city, ModelIdentity $model, int $reservation, ToolChatException $exception, SystemPath $path): AgentRequestException {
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
    if ($sent) {
      $this->budget->settle($reservation, NULL);
    }
    else {
      $this->budget->release($reservation);
    }
    if ($error === AttemptError::Paused) {
      $this->settings->pause($city, $model, $model, $path);
    }
    elseif ($error->isDisruption()) {
      $this->settings->recordProviderHealth($city, $model, $error, $path);
    }
    return new AgentRequestException($error, $sent);
  }

  /**
   * Applies the single-request outcome without scheduling transient retries.
   */
  private function applyOutcome(int $check, AgentRequestException $failure, bool $probe): void {
    $error = $failure->error;
    if ($error === AttemptError::DailyLimit) {
      $this->records->setCheckProgress($check, CheckState::Deferred, $failure->retryAt, Cause::DailyLimit);
    }
    elseif ($error->releasesSlot() && $error !== AttemptError::CheckUnavailable) {
      $this->records->setCheckProgress($check, CheckState::Waiting);
    }
    elseif (!$error->isTransient() && ($cause = AgentErrorClassification::resultCause($error)) !== NULL) {
      $this->tools->recordRequestFailure($check, $cause, $probe);
    }
  }

  /**
   * Uses a reported total or both components. A partial count is unknown.
   */
  private static function reportedUsage(?array $usage): ?int {
    $total = $usage['total_tokens'] ?? NULL;
    if (is_int($total) && $total >= 0) {
      return $total;
    }
    $prompt = $usage['prompt_tokens'] ?? NULL;
    $completion = $usage['completion_tokens'] ?? NULL;
    return is_int($prompt) && $prompt >= 0 && is_int($completion) && $completion >= 0 && $prompt <= PHP_INT_MAX - $completion
      ? $prompt + $completion
      : NULL;
  }

}
