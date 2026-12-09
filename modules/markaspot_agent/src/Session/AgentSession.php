<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Session;

use Drupal\markaspot_agent\AgentBudget;
use Drupal\markaspot_agent\AgentDestinationGate;
use Drupal\markaspot_agent\AgentRecords;
use Drupal\markaspot_agent\AgentTextMask;
use Drupal\markaspot_agent\AgentToolContract;
use Drupal\markaspot_agent\AgentTools;
use Drupal\markaspot_agent\Enum\AttemptError;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\ToolName;
use Drupal\markaspot_agent\Enum\ToolRefusal;
use Drupal\markaspot_agent\Exception\AgentRequestException;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\RunLock;

/**
 * Holds the model conversation and mediates one claimed attempt.
 *
 * @internal
 */
final class AgentSession implements AgentSessionInterface {

  /**
   * The conversation, with structured masked values for tool messages.
   *
   * @var list<array<string, mixed>>
   */
  private array $messages = [];

  /**
   * Masked read projections to revalidate before reusing them on the wire.
   *
   * @var list<array{tool: \Drupal\markaspot_agent\Enum\ToolName, result: array<mixed>}>
   */
  private array $earlierReads = [];

  /**
   * Outstanding calls in order, without retaining their raw arguments.
   *
   * @var array<string, \WeakReference<AgentToolCall>>
   */
  private array $pendingCalls = [];

  /**
   * The private authority to execute calls issued by this session.
   */
  private readonly object $issuer;

  /**
   * Whether the session has ended with or without a recorded result.
   */
  private bool $ended = FALSE;

  /**
   * The fixed error code if the session ended with an error.
   */
  private ?AttemptError $error = NULL;

  /**
   * The wake time supplied by the budget gate, when applicable.
   */
  private ?int $retryAt = NULL;

  /**
   * Requests that entered or may have entered the transport.
   */
  private int $requests = 0;

  /**
   * Total reported usage, or NULL after any request with unknown usage.
   */
  private ?int $usage = 0;

  /**
   * Constructs the session while the runner owns the attempt lock.
   */
  public function __construct(
    private readonly int $check,
    private readonly int $attempt,
    private readonly RunLock $lock,
    private readonly AgentDestinationGate $destination,
    private readonly AgentTools $tools,
    private readonly AgentRecords $records,
    private readonly AgentTextMask $mask,
    private readonly bool $probe,
    private readonly \Closure $execute,
    private readonly float $startedAt,
    private readonly string $capability = ProposalStore::CATEGORY_CAPABILITY,
  ) {
    $this->requireOwner();
    $this->issuer = new \stdClass();
  }

  /**
   * {@inheritdoc}
   */
  public function start(string $fixedPrompt, string $firstMessage): void {
    $this->requireOwner();
    if ($this->ended || $this->messages !== []) {
      throw new \LogicException('An agent session can only start once.');
    }
    $instruction = $this->tools->sessionInstruction($this->check, $this->attempt);
    if ($instruction !== NULL && $instruction !== '') {
      $fixedPrompt .= "\n\nArbeitsanweisung der Stadt:\n" . $instruction;
    }
    $this->messages = [
      ['role' => 'system', 'content' => $fixedPrompt],
      ['role' => 'user', 'content' => $firstMessage],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function ask(): ?array {
    if ($this->ended) {
      return NULL;
    }
    $this->requireOwner();
    if ($this->messages === [] || $this->pendingCalls !== []) {
      throw new \LogicException('Start the session and finish the outstanding tool calls before asking.');
    }

    try {
      if (!$this->records->renewAttempt($this->attempt)) {
        throw new AgentRequestException(AttemptError::CheckUnavailable);
      }
      $answer = $this->destination->send(
        $this->check, $this->outgoingMessages(), AgentToolContract::definitions($this->mask, $this->capability), $this->earlierReads,
        probe: $this->probe && $this->requests === 0, attempt: $this->attempt, startedAt: $this->startedAt,
      );
    }
    catch (AgentRequestException $failure) {
      if ($failure->sent) {
        $this->accountForRequest(NULL);
      }
      $this->retryAt = $failure->retryAt;
      $this->end($failure->error);
      return NULL;
    }
    catch (\UnexpectedValueException $failure) {
      if ($failure->getMessage() !== AgentTools::STALE_TOOL_RESULT) {
        throw $failure;
      }
      $this->end(AttemptError::CheckUnavailable);
      return NULL;
    }
    $this->accountForRequest(AgentDestinationGate::reportedUsage($answer['usage']));
    if ($answer['tool_calls'] === [] || in_array($answer['finish_reason'], ['length', 'content_filter'], TRUE)) {
      $this->finishWithoutResult();
      return NULL;
    }

    $calls = [];
    $history = [];
    foreach ($answer['tool_calls'] as $index => $raw) {
      $name = ($raw['type'] ?? NULL) === 'function' ? ($raw['function']['name'] ?? NULL) : NULL;
      $arguments = $raw['function']['arguments'] ?? NULL;
      $tool = is_string($name) ? ToolName::tryFrom($name) : NULL;
      $call = new AgentToolCall($this->issuer, $tool ?? ToolName::Unknown, is_string($arguments) ? $arguments : NULL);
      $id = 'call_' . $this->requests . '_' . $index;
      $calls[] = $call;
      $this->pendingCalls[$id] = \WeakReference::create($call);
      // The tool protocol needs an assistant entry and matching call IDs.
      // Use local IDs and empty arguments so no provider text is echoed.
      $history[] = [
        'id' => $id,
        'type' => 'function',
        'function' => ['name' => $call->tool()->value, 'arguments' => '{}'],
      ];
    }
    $this->messages[] = ['role' => 'assistant', 'content' => NULL, 'tool_calls' => $history];
    return $calls;
  }

  /**
   * {@inheritdoc}
   */
  public function call(AgentToolCall $call): bool {
    if ($this->ended) {
      return FALSE;
    }
    $this->requireOwner();
    $id = array_key_first($this->pendingCalls);
    if ($id === NULL || $this->pendingCalls[$id]->get() !== $call) {
      throw new \LogicException('Only the next call issued by this agent session can run.');
    }
    if (($error = $this->tools->workError($this->check, $this->attempt)) !== NULL) {
      $this->end($error);
      return FALSE;
    }
    if (!$this->records->renewAttempt($this->attempt)) {
      $this->end(AttemptError::CheckUnavailable);
      return FALSE;
    }

    unset($this->pendingCalls[$id]);
    $tool = $call->tool();
    $output = $this->lock->duringTool($tool, fn () => $call->execute($this->issuer, $this->execute));
    if (($output['recorded'] ?? FALSE) === TRUE) {
      $this->end();
      return FALSE;
    }
    if (($output['refusal'] ?? NULL) === ToolRefusal::CheckUnavailable->value) {
      $this->end($this->tools->workError($this->check, $this->attempt)
        ?? ($this->records->deadlineReached($this->check, $this->attempt, $this->startedAt) ? AttemptError::NoResult : AttemptError::CheckUnavailable));
      return FALSE;
    }
    if (!isset($output['refusal'])) {
      $this->earlierReads[] = ['tool' => $tool, 'result' => $output];
    }
    $this->messages[] = ['role' => 'tool', 'tool_call_id' => $id, 'content' => $output];
    return TRUE;
  }

  /**
   * Closes a session that returned and reports only its fixed work metrics.
   */
  public function complete(int $durationMs, ?AttemptError $error = NULL): AgentSessionOutcome {
    $this->requireOwner();
    if (!$this->ended && $error !== NULL) {
      $this->end($error);
    }
    elseif (!$this->ended) {
      $this->finishWithoutResult();
    }
    return new AgentSessionOutcome($this->requests, $this->usage, $durationMs, $this->error, $this->retryAt);
  }

  /**
   * Applies the mask to every dynamic text value at the send boundary.
   *
   * @return list<array<string, mixed>>
   *   The prepared messages, without any provider-generated text or arguments.
   */
  private function outgoingMessages(): array {
    $messages = [];
    foreach ($this->messages as $message) {
      if ($message['role'] === 'tool') {
        $message['content'] = json_encode($this->mask->payload($message['content']), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
      }
      elseif (is_string($message['content'])) {
        $message['content'] = $this->mask->outgoing($message['content']);
      }
      $messages[] = $message;
    }
    return $messages;
  }

  /**
   * Ends with a fixed failure only if the guarded result write succeeds.
   */
  private function finishWithoutResult(): void {
    $error = $this->tools->workError($this->check, $this->attempt);
    if ($error === NULL) {
      $error = $this->tools->recordRequestFailure($this->check, Cause::NoResult, FALSE, $this->attempt)
        ? AttemptError::NoResult
        : ($this->tools->workError($this->check, $this->attempt) ?? AttemptError::CheckUnavailable);
    }
    $this->end($error);
  }

  /**
   * Records one request without retaining its content or raw response.
   */
  private function accountForRequest(?int $usage): void {
    $this->requests++;
    $this->usage = $usage !== NULL && $usage <= AgentBudget::REQUEST_LIMIT && $this->usage !== NULL
      ? $this->usage + $usage
      : NULL;
  }

  /**
   * Closes the capability's access and discards the conversation.
   */
  private function end(?AttemptError $error = NULL): void {
    $this->ended = TRUE;
    $this->error = $error;
    $this->messages = [];
    $this->earlierReads = [];
    $this->pendingCalls = [];
  }

  /**
   * Rejects use outside the owning run lock or from another execution context.
   */
  private function requireOwner(): void {
    if (!$this->lock->owns($this->attempt)) {
      throw new \LogicException('The active attempt must own the agent session.');
    }
  }

}
