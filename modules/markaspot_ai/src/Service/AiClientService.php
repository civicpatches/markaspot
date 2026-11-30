<?php

declare(strict_types=1);

namespace Drupal\markaspot_ai\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\markaspot_ai\Utility\SovereignPolicy;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;
use Drupal\markaspot_ai\Utility\ProviderError;
use Drupal\markaspot_ai\Exception\ProviderRequestException;
use Drupal\markaspot_ai\Exception\ToolChatException;
use GuzzleHttp\TransferStats;

/**
 * Provider-agnostic HTTP client for AI APIs.
 *
 * This service handles communication with various AI providers (OpenAI, Azure,
 * Anthropic, etc.) using a unified interface. It supports different
 * authentication methods and includes retry logic with exponential backoff.
 *
 * Token accounting: this client is the single owner of the daily token limit
 * (TokenTrackingService). chat() and embed() check the limit before a request
 * and book every provider response that came back, once per attempt, before
 * the caller sees it: successful answers, refusals and token-exhausted
 * answers alike, because each of them consumed tokens. Failed requests
 * (transport errors, 4xx/5xx) return no usage and are not booked. Callers
 * name their workflow with the 'operation' option (optionally 'entity_type'
 * and 'entity_id') and must not book chat or embedding usage themselves.
 * When a provider omits usage, a conservative estimate is booked instead
 * (see estimateTokens()), so a provider without usage reporting cannot
 * bypass the limit.
 * The one exception is chatWithTools(): it neither checks the daily limit nor
 * books usage, and returns the provider-reported usage to its caller, the
 * report agent, which keeps its own count.
 *
 * The daily limit is the install-wide provider-cost ceiling for everything
 * that goes through this client. Two separate limits sit next to it and are
 * not replaced by it: Vision analysis (markaspot_vision) calls its own
 * provider endpoint; imported image analysis checks this daily limit and
 * accounts for responses through accountChatResponse(). Vision is also
 * bounded by the per-jurisdiction SaaS analysis count; the Fastmap onboarding
 * chat runs in the frontend with its own controls. Server-side Fastmap
 * workspace provisioning does use this client and therefore counts against
 * the daily limit.
 */
class AiClientService {

  /**
   * Token estimate for one image part when a provider reports no usage.
   *
   * Matches a high-detail OpenAI image tile budget; deliberately generous.
   */
  protected const ESTIMATED_IMAGE_TOKENS = 765;

  /**
   * Payload keys that carry parameters, not prompt text, for the estimate.
   */
  protected const NON_PROMPT_KEYS = [
    'model',
    'temperature',
    'top_p',
    'max_tokens',
    'max_completion_tokens',
    'response_format',
    'dimensions',
    'role',
    'type',
  ];

  /**
   * Default chat model matching the untouched install configuration.
   *
   * Providers with different model or deployment identifiers must configure
   * their own chat_model. This constant is the final fallback only.
   *
   * @var string
   */
  public const DEFAULT_CHAT_MODEL = 'gpt-4.1-mini';

  /**
   * Default embedding model when no provider model is configured.
   */
  public const DEFAULT_EMBEDDING_MODEL = 'text-embedding-3-large';

  /**
   * The HTTP client.
   *
   * @var \GuzzleHttp\ClientInterface
   */
  protected ClientInterface $httpClient;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected ConfigFactoryInterface $configFactory;

  /**
   * The logger channel.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected LoggerInterface $logger;

  /**
   * The token tracking service.
   *
   * @var \Drupal\markaspot_ai\Service\TokenTrackingService
   */
  protected TokenTrackingService $tokenTracking;

  /**
   * Constructs a new AiClientService.
   *
   * @param \GuzzleHttp\ClientInterface $http_client
   *   The HTTP client.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $logger_factory
   *   The logger factory.
   * @param \Drupal\markaspot_ai\Service\TokenTrackingService $token_tracking
   *   The token tracking service.
   */
  public function __construct(
    ClientInterface $http_client,
    ConfigFactoryInterface $config_factory,
    LoggerChannelFactoryInterface $logger_factory,
    TokenTrackingService $token_tracking,
  ) {
    $this->httpClient = $http_client;
    $this->configFactory = $config_factory;
    $this->logger = $logger_factory->get('markaspot_ai');
    $this->tokenTracking = $token_tracking;
  }

  /**
   * Sends a chat completion request to the AI API.
   *
   * @param array $messages
   *   Array of message objects with 'role' and 'content' keys.
   *   Example: [['role' => 'user', 'content' => 'Hello']].
   * @param array $options
   *   Optional parameters:
   *   - 'model': Override the default model.
   *   - 'temperature': Float between 0 and 2.
   *   - 'max_tokens': Maximum tokens in response.
   *   - 'response_format': Response format specification.
   *   - 'provider': Override the default provider.
   *   - 'timeout': Per-attempt HTTP timeout in seconds, clamped to 1-120.
   *   - 'connect_timeout': Connection timeout, clamped to 1-30 and timeout.
   *   - 'max_attempts': Maximum attempts, clamped to 1-3 (default: 3).
   *   - 'operation': Workflow name the token usage is booked under
   *     (default: 'chat').
   *   - 'entity_type', 'entity_id': Optional usage attribution.
   *
   * @return array
   *   The API response containing:
   *   - 'choices': Array of completion choices.
   *   - 'usage': Token usage information.
   *   - 'model': The model used.
   *
   * @throws \Exception
   *   When the API request fails after all retry attempts.
   */
  public function chat(array $messages, array $options = []): array {
    // Check token limit before making API call.
    if (!$this->tokenTracking->checkLimit()) {
      throw new \Exception('Daily token limit exceeded. API request blocked.');
    }

    $config = $this->getConfig();
    $provider = SovereignPolicy::provider($options['provider'] ?? $config->get('default_provider') ?? 'openai');
    $provider_config = $config->get("providers.{$provider}") ?? [];

    $model = $this->resolveChatModel($options['model'] ?? NULL, $provider, $messages);
    if (SovereignPolicy::enforced()) {
      $provider_config['auth_type'] = 'bearer';
    }
    if ($provider === 'anthropic') {
      return $this->chatAnthropic($messages, $provider_config, $model, $options);
    }

    $endpoint = $this->buildEndpoint($provider, $provider_config, $model, 'chat/completions');

    $headers = $this->buildAuthHeaders(
      $provider_config['auth_type'] ?? 'bearer',
      $this->resolveApiKey($provider, $provider_config)
    );

    $payload = [
      'model' => $model,
      'messages' => $messages,
    ];

    // Add optional parameters if provided.
    if (isset($options['temperature']) && ($provider_config['send_temperature'] ?? TRUE)) {
      $payload['temperature'] = (float) $options['temperature'];
    }
    $limit_param = $provider_config['max_tokens_param'] ?? 'max_tokens';
    if (isset($options['max_tokens']) && $limit_param !== 'none') {
      $payload[$limit_param] = max((int) $options['max_tokens'], (int) ($provider_config['max_tokens_min'] ?? 0));
    }
    $format_mode = $provider_config['response_format_mode'] ?? 'native';
    if (isset($options['response_format']) && $format_mode !== 'none') {
      $payload['response_format'] = $format_mode === 'json_object' && ($options['response_format']['type'] ?? '') === 'json_schema'
        ? ['type' => 'json_object'] : $options['response_format'];
    }
    if (isset($options['top_p'])) {
      $payload['top_p'] = (float) $options['top_p'];
    }

    return $this->sendChatRequest($endpoint, $headers, $payload, $options, $provider, $model);
  }

  /**
   * Sends one tool-enabled chat completion to the installation's provider.
   *
   * Provider, address, key and model are resolved read-only and exactly as
   * chat() resolves them without call options, including the sovereign-mode
   * policy: the 'provider' and 'model' options are ignored. Tools are carried
   * for OpenAI, Azure and IONOS; any other provider, Anthropic included, is
   * refused before anything is sent. Unlike chat(), the method makes exactly
   * one HTTP attempt with redirects off and no parameter repair, compares the
   * host actually called with the host of the resolved address (the host of
   * the request as the handler received it and, where the handler reports
   * it, the host of the URL the transfer ended at), never checks the daily
   * token limit and books no usage: the caller counts usage itself from the
   * returned 'usage'.
   *
   * @param array $messages
   *   OpenAI-style messages, including assistant tool_calls and tool results.
   * @param array $tools
   *   OpenAI-style function tool definitions, sent with tool_choice 'auto'.
   * @param array $options
   *   Optional request parameters:
   *   - 'timeout': Seconds for the single attempt, clamped to 1-20
   *     (default: 20).
   *   - 'max_tokens': Answer limit, sent under providers.<provider>
   *     .max_tokens_param like chat() does: not sent at all when that is
   *     'none', and raised to providers.<provider>.max_tokens_min when the
   *     option is lower, so the limit sent can differ from the option.
   *   - 'temperature': Sent only when providers.<provider>.send_temperature
   *     allows it.
   *   - 'expect_target': Expected provider, model, host and api_version from
   *     toolChatTarget(). A difference throws 'target_mismatch' before
   *     resolving credentials or sending a request.
   *
   * @return array
   *   - 'provider': The provider the request was sent to.
   *   - 'model': The model or deployment sent.
   *   - 'host': The host actually called (lowercase).
   *   - 'api_version': The api-version sent (Azure), otherwise NULL.
   *   - 'message': The first choice message as the provider returned it.
   *   - 'tool_calls': The message's tool_calls as a list, or an empty list.
   *   - 'finish_reason': The first choice finish reason, or NULL.
   *   - 'usage': ['prompt_tokens' => ?int, 'completion_tokens' => ?int,
   *     'total_tokens' => ?int] as the provider reported them, or NULL when
   *     it reported none of them (unknown).
   *
   * @throws \Drupal\markaspot_ai\Exception\ToolChatException
   *   With a fixed reason code (see the exception class). No message contains
   *   the key or any provider response text.
   */
  public function chatWithTools(array $messages, array $tools, array $options = []): array {
    $config = $this->getFreshToolChatConfig();
    [$target, $endpoint] = $this->resolveToolChatTarget($config, $messages);
    if (array_key_exists('expect_target', $options)) {
      $expected = $options['expect_target'];
      foreach (['provider', 'model', 'host', 'api_version'] as $field) {
        if (!is_array($expected) || !array_key_exists($field, $expected) || $expected[$field] !== $target[$field]) {
          throw new ToolChatException('target_mismatch');
        }
      }
    }
    if ($endpoint === NULL) {
      throw new ToolChatException('provider_unsupported');
    }
    ['provider' => $provider, 'model' => $model, 'host' => $expected_host, 'api_version' => $api_version] = $target;
    if ($expected_host === NULL) {
      throw new ToolChatException('host_mismatch');
    }
    $provider_config = $config->get("providers.{$provider}") ?? [];
    if (SovereignPolicy::enforced()) {
      $provider_config['auth_type'] = 'bearer';
    }

    $key = $this->resolveApiKey($provider, $provider_config);
    if ($key === '') {
      throw new ToolChatException('key_missing');
    }
    // A control character would make the HTTP client throw an exception
    // whose message repeats the header value. Space and non-ASCII bytes are
    // refused as well, stricter than the client and than chat(): no key
    // carries them, and a stray blank is better named than sent.
    if (preg_match('/[^\x21-\x7E]/', $key)) {
      throw new ToolChatException('key_invalid');
    }
    $headers = $this->buildAuthHeaders($provider_config['auth_type'] ?? 'bearer', $key);

    $payload = [
      'model' => $model,
      'messages' => $messages,
      'tools' => $tools,
      'tool_choice' => 'auto',
    ];
    if (isset($options['temperature']) && ($provider_config['send_temperature'] ?? TRUE)) {
      $payload['temperature'] = (float) $options['temperature'];
    }
    $limit_param = $provider_config['max_tokens_param'] ?? 'max_tokens';
    if (isset($options['max_tokens']) && $limit_param !== 'none') {
      $payload[$limit_param] = max((int) $options['max_tokens'], (int) ($provider_config['max_tokens_min'] ?? 0));
    }
    $timeout = max(1.0, min(20.0, (float) ($options['timeout'] ?? 20)));

    try {
      SovereignPolicy::assertEndpoint($endpoint, $this->logger);
    }
    catch (\RuntimeException) {
      throw new ToolChatException('sovereign_blocked');
    }
    $called = NULL;
    $retry_errno = NULL;
    try {
      $response = $this->httpClient->request('POST', $endpoint, [
        'headers' => $headers,
        'json' => $payload,
        'http_errors' => FALSE,
        'allow_redirects' => FALSE,
        'debug' => FALSE,
        'timeout' => $timeout,
        'connect_timeout' => $timeout,
        'on_stats' => static function (TransferStats $stats) use (&$called, &$retry_errno): void {
          $called = [$stats->getEffectiveUri()->getHost(), $stats->getHandlerStat('url')];
          $errno = $stats->getHandlerErrorData();
          // CurlFactory calls on_stats before it can retry an empty response
          // with errno 0 or a transfer that failed to rewind with errno 65.
          if (($errno === 0 && !$stats->hasResponse()) || $errno === 65) {
            $retry_errno = $errno;
            throw new \RuntimeException('cURL retry blocked.');
          }
        },
      ] + $this->toolChatTransportOverrides());
    }
    catch (\Throwable $e) {
      // A called host that is known and deviates is named first, so it does
      // not read like a temporary fault.
      if ($called !== NULL && self::toolChatHostCheck($called, $expected_host) === 'host_mismatch') {
        throw new ToolChatException('host_mismatch');
      }
      if ($retry_errno !== NULL) {
        throw new ToolChatException('transport:CurlFactory:' . $retry_errno);
      }
      // No message of the transport leaves this method: it can repeat the
      // request headers. The cURL errno tells a timeout (28) from DNS (6).
      $context = method_exists($e, 'getHandlerContext') ? $e->getHandlerContext() : [];
      $errno = is_numeric($context['errno'] ?? NULL) ? (int) $context['errno'] : 0;
      throw new ToolChatException('transport:' . (new \ReflectionClass($e))->getShortName() . ':' . $errno);
    }

    // The host is checked before the answer is read at all.
    $host_failure = self::toolChatHostCheck($called, $expected_host);
    if ($host_failure !== NULL) {
      throw new ToolChatException($host_failure);
    }
    $status = $response->getStatusCode();
    if ($status >= 300) {
      throw new ToolChatException('http:' . $status, $status);
    }
    try {
      $decoded = json_decode((string) $response->getBody(), TRUE);
    }
    catch (\Throwable) {
      throw new ToolChatException('no_message');
    }
    $message = is_array($decoded) ? ($decoded['choices'][0]['message'] ?? NULL) : NULL;
    if (!is_array($message)) {
      throw new ToolChatException('no_message');
    }

    return [
      'provider' => $provider,
      'model' => $model,
      'host' => $expected_host,
      'api_version' => $api_version,
      'message' => $message,
      'tool_calls' => is_array($message['tool_calls'] ?? NULL) ? array_values($message['tool_calls']) : [],
      'finish_reason' => is_string($decoded['choices'][0]['finish_reason'] ?? NULL) ? $decoded['choices'][0]['finish_reason'] : NULL,
      'usage' => $this->toolChatUsage($decoded['usage'] ?? NULL),
    ];
  }

  /**
   * Resolves the current tool chat target without resolving credentials.
   *
   * @param array $messages
   *   Messages for the planned call, including any images that affect model
   *   selection in sovereign mode.
   *
   * @return array{provider: string, model: ?string, host: ?string,
   *   api_version: ?string, supports_tools: bool}
   *   The effective provider, model and lowercase endpoint host, the Azure
   *   API version (otherwise NULL) and whether the provider carries tools.
   *   An unsupported provider has no model, host or API version. An address
   *   without a host returns NULL for the host.
   *
   * @throws \Drupal\markaspot_ai\Exception\ToolChatException
   *   If sovereign policy blocks resolution.
   */
  public function toolChatTarget(array $messages = []): array {
    [$target] = $this->resolveToolChatTarget($this->getFreshToolChatConfig(), $messages);
    return $target;
  }

  /**
   * Refreshes the target configuration in case another process changed it.
   */
  private function getFreshToolChatConfig(): ImmutableConfig {
    $this->configFactory->reset('markaspot_ai.settings');
    $this->configFactory->reset('markaspot_ai.sovereign');
    return $this->getConfig();
  }

  /**
   * Resolves the target facts and the endpoint to use for the same request.
   *
   * @return array{array{provider: string, model: ?string, host: ?string,
   *   api_version: ?string, supports_tools: bool}, ?string}
   *   The public target facts and the internal endpoint, if supported.
   */
  private function resolveToolChatTarget(ImmutableConfig $config, array $messages): array {
    $provider = SovereignPolicy::provider($config->get('default_provider') ?? 'openai');
    $supports_tools = in_array($provider, ['openai', 'azure', 'ionos'], TRUE);
    $model = $host = $api_version = $endpoint = NULL;
    if ($supports_tools) {
      try {
        // In non-sovereign mode, use the same fallback as resolveChatModel()
        // while reading only the model field from provider configuration.
        $model = SovereignPolicy::enforced()
          ? $this->resolveChatModel(NULL, $provider, $messages)
          : ($config->get("providers.{$provider}.chat_model") ?: self::DEFAULT_CHAT_MODEL);
        $endpoint = $this->buildEndpoint($provider, [
          'api_url' => $config->get("providers.{$provider}.api_url"),
          'api_version' => $config->get("providers.{$provider}.api_version"),
        ], $model, 'chat/completions');
      }
      catch (\RuntimeException) {
        throw new ToolChatException('sovereign_blocked');
      }

      $host = parse_url($endpoint, PHP_URL_HOST);
      $host = is_string($host) && $host !== '' ? strtolower($host) : NULL;
      if ($provider === 'azure') {
        parse_str((string) parse_url($endpoint, PHP_URL_QUERY), $query);
        $api_version = is_string($query['api-version'] ?? NULL) ? $query['api-version'] : NULL;
      }
    }

    return [[
      'provider' => $provider,
      'model' => $model,
      'host' => $host,
      'api_version' => $api_version,
      'supports_tools' => $supports_tools,
    ], $endpoint];
  }

  /**
   * Removes raw overrides so the handlers keep redirects and debugging off.
   */
  private function toolChatTransportOverrides(): array {
    $overrides = [];
    // Guzzle 7 has no other public accessor for inherited request options.
    // @phpstan-ignore method.deprecated
    $curl = $this->httpClient->getConfig('curl');
    if (is_array($curl) && defined('CURLOPT_FOLLOWLOCATION') && defined('CURLOPT_VERBOSE')) {
      unset($curl[\CURLOPT_FOLLOWLOCATION], $curl[\CURLOPT_VERBOSE]);
      $overrides['curl'] = $curl;
    }
    // @phpstan-ignore method.deprecated
    $stream = $this->httpClient->getConfig('stream_context');
    if (is_array($stream) && is_array($stream['http'] ?? NULL)) {
      unset($stream['http']['follow_location']);
      $overrides['stream_context'] = $stream;
    }
    return $overrides;
  }

  /**
   * Compares the hosts a chatWithTools() transfer reported with the expected.
   *
   * The effective URI is the request as the handler received it. The 'url'
   * handler stat, which the cURL handler fills from CURLINFO_EFFECTIVE_URL,
   * is where the transfer ended, also when cURL itself followed a redirect.
   * Both must report a host. A known mismatch takes precedence.
   *
   * @param array|null $called
   *   The effective URI host and the 'url' handler stat, or NULL when the
   *   transfer reported no stats.
   * @param string $expected_host
   *   The lowercase host of the resolved address.
   *
   * @return string|null
   *   'no_stats', 'host_mismatch', or NULL when the hosts agree.
   */
  private static function toolChatHostCheck(?array $called, string $expected_host): ?string {
    [$effective, $handler_url] = $called ?? ['', NULL];
    $final = is_string($handler_url) ? (string) parse_url($handler_url, PHP_URL_HOST) : '';
    if (($effective !== '' && strtolower($effective) !== $expected_host) || ($final !== '' && strtolower($final) !== $expected_host)) {
      return 'host_mismatch';
    }
    return $effective === '' || $final === '' ? 'no_stats' : NULL;
  }

  /**
   * Reads the usage a provider reported for chatWithTools(), or NULL.
   */
  private function toolChatUsage(mixed $usage): ?array {
    $counts = [];
    foreach (['prompt_tokens', 'completion_tokens', 'total_tokens'] as $field) {
      $value = is_array($usage) ? ($usage[$field] ?? NULL) : NULL;
      $counts[$field] = is_numeric($value) ? max(0, (int) $value) : NULL;
    }
    return array_filter($counts, static fn (?int $count): bool => $count !== NULL) === [] ? NULL : $counts;
  }

  /**
   * Resolves the effective text or image model for dispatch and reporting.
   */
  public function resolveChatModel(?string $override = NULL, ?string $provider = NULL, array $messages = []): string {
    if (SovereignPolicy::enforced()) {
      $feature = 'chat';
      foreach ($messages as $message) {
        foreach (is_array($message['content'] ?? NULL) ? $message['content'] : [] as $part) {
          if (in_array($part['type'] ?? '', ['image_url', 'image'], TRUE)) {
            $feature = 'vision';
          }
        }
      }
      return SovereignPolicy::model($this->configFactory, $feature, $this->logger);
    }
    $provider ??= $this->getConfig()->get('default_provider') ?? 'openai';
    return trim($override ?? '') !== '' ? $override : (($this->getConfig()->get("providers.{$provider}")['chat_model'] ?? NULL) ?: self::DEFAULT_CHAT_MODEL);
  }

  /**
   * Resolves the embedding model consistently for requests and stored vectors.
   */
  public function resolveEmbeddingModel(?string $override = NULL, ?string $provider = NULL): string {
    if (SovereignPolicy::enforced()) {
      return SovereignPolicy::model($this->configFactory, 'embedding', $this->logger);
    }
    $provider ??= $this->getConfig()->get('default_provider') ?? 'openai';
    return trim($override ?? '') !== '' ? $override : (($this->getConfig()->get("providers.{$provider}")['embedding_model'] ?? NULL) ?: self::DEFAULT_EMBEDDING_MODEL);
  }

  /**
   * Sends chat with one parameter repair, independent of transient retries.
   */
  protected function sendChatRequest(string $endpoint, array $headers, array $payload, array $options, string $provider, string $model): array {
    $adapted = FALSE;
    return $this->executeWithRetry(function () use ($endpoint, $headers, &$payload, $options, $provider, $model, &$adapted) {
      try {
        $response = $this->sendRequest('POST', $endpoint, $headers, $payload, $options);
      }
      catch (\Exception $e) {
        if ($adapted || $e->getCode() !== 400 || !($e instanceof ProviderRequestException) || !$this->adaptRejectedParameter($payload, $e->rejectedParameters, $provider, $model)) {
          throw $e;
        }
        $adapted = TRUE;
        $response = $this->sendRequest('POST', $endpoint, $headers, $payload, $options);
      }
      $content = $response['choices'][0]['message']['content'] ?? '';
      $exhausted = ($response['choices'][0]['finish_reason'] ?? '') === 'length';
      if ($provider === 'anthropic') {
        $content = '';
        foreach ($response['content'] ?? [] as $block) {
          if (($block['type'] ?? '') === 'text') {
            $content .= $block['text'] ?? '';
          }
        }
        $exhausted = ($response['stop_reason'] ?? '') === 'max_tokens';
      }
      // Every answer the provider returned consumed tokens, including
      // refusals and token-exhausted answers: book it before anything else.
      $this->bookUsage($provider, $model, $options, 'chat', $response, $payload, is_string($content) ? $content : '');
      if ($exhausted && (!is_string($content) || trim($content) === '')) {
        $message = "Token budget exhausted for {$provider}/{$model}; increase providers.{$provider}.max_tokens_min.";
        $this->logger->error('@message', ['@message' => $message]);
        throw new \RuntimeException($message);
      }
      return $response;
    }, max(1, min(3, (int) ($options['max_attempts'] ?? 3))));
  }

  /**
   * Repairs a named rejected parameter, without inferring model capabilities.
   */
  protected function adaptRejectedParameter(array &$payload, array $rejected, string $provider, string $model): bool {
    foreach ($rejected as $parameter) {
      if (!array_key_exists($parameter, $payload)) {
        continue;
      }
      $key = match ($parameter) {
        'temperature' => 'send_temperature=false',
        'top_p' => 'top_p (omit from caller options; no provider policy key)',
        'max_tokens' => 'max_tokens_param=max_completion_tokens',
        default => 'response_format_mode=none',
      };
      if ($parameter === 'max_tokens') {
        // Anthropic requires max_tokens and cannot accept its OpenAI alias.
        if ($provider === 'anthropic') {
          return FALSE;
        }
        $payload['max_completion_tokens'] = $payload[$parameter];
        unset($payload[$parameter]);
      }
      elseif ($parameter === 'response_format' && ($payload[$parameter]['type'] ?? '') === 'json_schema') {
        $payload[$parameter] = ['type' => 'json_object'];
        $key = 'response_format_mode=json_object';
      }
      else {
        unset($payload[$parameter]);
      }
      $setting = $parameter === 'top_p' ? $key : "providers.{$provider}.{$key}";
      $this->logger->warning('Provider @provider model @model rejected @parameter; retried once. Permanent setting: @setting.', [
        '@provider' => $provider,
        '@model' => $model,
        '@parameter' => $parameter,
        '@setting' => $setting,
      ]);
      return TRUE;
    }
    return FALSE;
  }

  /**
   * Generates embeddings for the given text.
   *
   * @param string|array $text
   *   The text to embed. Can be a single string or array of strings.
   * @param array $options
   *   Optional parameters:
   *   - 'model': Override the default embedding model.
   *   - 'dimensions': Number of dimensions for the embedding.
   *   - 'provider': Override the default provider.
   *   - 'operation': Workflow name the token usage is booked under
   *     (default: 'embed').
   *   - 'entity_type', 'entity_id': Optional usage attribution.
   *
   * @return array
   *   The API response containing:
   *   - 'data': Array of embedding objects with 'embedding' vectors.
   *   - 'usage': Token usage information.
   *   - 'model': The model used.
   *
   * @throws \Exception
   *   When the API request fails after all retry attempts.
   */
  public function embed(string|array $text, array $options = []): array {
    // Check token limit before making API call.
    if (!$this->tokenTracking->checkLimit()) {
      throw new \Exception('Daily token limit exceeded. API request blocked.');
    }

    $config = $this->getConfig();
    $provider = SovereignPolicy::provider($options['provider'] ?? $config->get('default_provider') ?? 'openai');
    $provider_config = $config->get("providers.{$provider}") ?? [];
    if ($provider === 'anthropic') {
      throw new \InvalidArgumentException(
        'Anthropic embeddings are not supported by this adapter. Use an OpenAI-compatible provider for embedding workflows.'
      );
    }

    $model = $this->resolveEmbeddingModel($options['model'] ?? NULL, $provider);
    if (SovereignPolicy::enforced()) {
      $provider_config['auth_type'] = 'bearer';
    }
    $endpoint = $this->buildEndpoint($provider, $provider_config, $model, 'embeddings');

    $headers = $this->buildAuthHeaders(
      $provider_config['auth_type'] ?? 'bearer',
      $this->resolveApiKey($provider, $provider_config)
    );

    $payload = [
      'model' => $model,
      'input' => $text,
    ];

    // Add optional dimensions parameter if provided.
    if (isset($options['dimensions'])) {
      $payload['dimensions'] = (int) $options['dimensions'];
    }

    return $this->executeWithRetry(function () use ($endpoint, $headers, $payload, $provider, $model, $options) {
      $response = $this->sendRequest('POST', $endpoint, $headers, $payload);
      $this->bookUsage($provider, $model, $options, 'embed', $response, $payload, '');
      return $response;
    });
  }

  /**
   * Books one provider response against the daily token limit.
   *
   * The only place that records chat and embedding usage. Reads both the
   * OpenAI (prompt/completion) and the Anthropic (input/output) usage shape;
   * an embedding response may report only total_tokens. A response without
   * usable numbers is booked with an estimate and logged, so the limit still
   * advances.
   *
   * @param string $provider
   *   The provider the request went to.
   * @param string $model
   *   The requested (configured) model or deployment.
   * @param array $options
   *   The caller options ('operation', 'entity_type', 'entity_id').
   * @param string $defaultOperation
   *   Operation name when the caller named none.
   * @param array $response
   *   The decoded provider response.
   * @param array $payload
   *   The request payload, used for the estimate only.
   * @param string $outputText
   *   The answer text, used for the estimate only.
   */
  protected function bookUsage(string $provider, string $model, array $options, string $defaultOperation, array $response, array $payload, string $outputText): void {
    $usage = is_array($response['usage'] ?? NULL) ? $response['usage'] : [];
    $input = $usage['prompt_tokens'] ?? $usage['input_tokens'] ?? NULL;
    $output = $usage['completion_tokens'] ?? $usage['output_tokens'] ?? NULL;
    if (!is_numeric($input) && is_numeric($usage['total_tokens'] ?? NULL)) {
      $input = (int) $usage['total_tokens'] - (is_numeric($output) ? (int) $output : 0);
    }

    $operation = is_string($options['operation'] ?? NULL) && $options['operation'] !== '' ? $options['operation'] : $defaultOperation;
    if (!is_numeric($input) && !is_numeric($output)) {
      $input = $this->estimateTokens($payload);
      $output = $this->estimateTokens($outputText);
      $this->logger->notice('Provider @provider returned no token usage for @operation; booked an estimate of @tokens tokens.', [
        '@provider' => $provider,
        '@operation' => $operation,
        '@tokens' => $input + $output,
      ]);
    }

    // Unsaved drafts have no ID yet: book them without an entity reference.
    $entity_id = is_numeric($options['entity_id'] ?? NULL) && (int) $options['entity_id'] > 0 ? (int) $options['entity_id'] : NULL;
    $this->tokenTracking->logUsage(
      $provider,
      // The configured model or deployment name, as callers booked it
      // before: provider-reported names carry version suffixes.
      $model,
      $operation,
      max(0, (int) $input),
      max(0, (int) $output),
      $entity_id !== NULL && is_string($options['entity_type'] ?? NULL) ? $options['entity_type'] : NULL,
      $entity_id,
    );
  }

  /**
   * Accounts for a chat response from a separately configured transport.
   *
   * Vision uses its own endpoint, authentication and parameter repair. It must
   * hand successful responses here before validating their content, rather
   * than interpreting token usage itself. Never use this after chat(), which
   * already accounts for its responses.
   *
   * @param string $provider
   *   The transport's provider name.
   * @param string $model
   *   The configured model or deployment.
   * @param array $options
   *   Attribution: operation, entity_type and entity_id.
   * @param array $response
   *   The unmodified OpenAI-compatible provider response.
   * @param array $payload
   *   The request payload, used only to estimate missing usage.
   */
  public function accountChatResponse(string $provider, string $model, array $options, array $response, array $payload): void {
    $content = $response['choices'][0]['message']['content'] ?? '';
    $this->bookUsage($provider, $model, $options, 'chat', $response, $payload, is_string($content) ? $content : '');
  }

  /**
   * Estimates tokens for text or a request payload (about 4 bytes a token).
   *
   * Images count with a fixed budget instead of their encoded size, so a
   * base64 data URL cannot exhaust the daily limit on its own.
   */
  protected function estimateTokens(mixed $value): int {
    if (is_string($value)) {
      return (int) ceil(strlen($value) / 4);
    }
    if (!is_array($value)) {
      return 0;
    }
    $type = $value['type'] ?? NULL;
    if (in_array($type, ['image_url', 'image', 'input_image'], TRUE)) {
      return self::ESTIMATED_IMAGE_TOKENS;
    }
    $tokens = 0;
    foreach ($value as $key => $item) {
      // Only text-bearing parts; model names and parameters are not prompt.
      if (in_array($key, self::NON_PROMPT_KEYS, TRUE)) {
        continue;
      }
      $tokens += $this->estimateTokens($item);
    }
    return $tokens;
  }

  /**
   * Builds the API endpoint URL based on provider type.
   *
   * For Azure, constructs the deployment-specific URL:
   * {base}/openai/deployments/{model}/{operation}?api-version={version}
   *
   * For OpenAI and others, appends the operation to the base URL:
   * {base}/{operation}
   *
   * @param string $provider
   *   The provider name ('openai', 'azure', etc.).
   * @param array $providerConfig
   *   The provider configuration array.
   * @param string $model
   *   The model/deployment name.
   * @param string $operation
   *   The API operation ('chat/completions' or 'embeddings').
   *
   * @return string
   *   The fully constructed endpoint URL.
   */
  protected function buildEndpoint(string $provider, array $providerConfig, string $model, string $operation): string {
    if (SovereignPolicy::enforced()) {
      return SovereignPolicy::endpoint($this->configFactory, $operation, $this->logger);
    }
    $api_url = rtrim(
      getenv('MARKASPOT_AI_API_URL') ?: $providerConfig['api_url'] ?? 'https://api.openai.com/v1',
      '/'
    );

    if ($provider === 'azure') {
      $api_version = getenv('MARKASPOT_AI_API_VERSION') ?: $providerConfig['api_version'] ?? '2024-12-01-preview';
      return $api_url . '/openai/deployments/' . rawurlencode($model) . '/' . $operation . '?api-version=' . urlencode($api_version);
    }

    return $api_url . '/' . $operation;
  }

  /**
   * Builds authentication headers based on the auth type.
   *
   * @param string $authType
   *   The authentication type: 'bearer', 'api_key_header', or 'none'.
   * @param string $apiKey
   *   The API key to use for authentication.
   *
   * @return array
   *   The headers array including authentication.
   */
  public function buildAuthHeaders(string $authType, string $apiKey): array {
    $headers = [
      'Content-Type' => 'application/json',
      'Accept' => 'application/json',
    ];

    switch ($authType) {
      case 'bearer':
        if (!empty($apiKey)) {
          $headers['Authorization'] = 'Bearer ' . $apiKey;
        }
        break;

      case 'api_key_header':
        if (!empty($apiKey)) {
          $headers['api-key'] = $apiKey;
        }
        break;

      case 'x_api_key':
        if (!empty($apiKey)) {
          $headers['x-api-key'] = $apiKey;
        }
        break;

      case 'none':
      default:
        // No authentication header needed.
        break;
    }

    return $headers;
  }

  /**
   * Executes a callable with retry logic and exponential backoff.
   *
   * @param callable $request
   *   The callable to execute. Should return the result or throw an exception.
   * @param int $maxAttempts
   *   Maximum number of attempts (default: 3).
   *
   * @return mixed
   *   The result of the callable.
   *
   * @throws \Exception
   *   When all retry attempts have been exhausted.
   */
  public function executeWithRetry(callable $request, int $maxAttempts = 3): mixed {
    $attempts = 0;
    $lastException = NULL;

    while ($attempts < $maxAttempts) {
      try {
        return $request();
      }
      catch (\Exception $e) {
        $lastException = $e;
        $attempts++;

        // Check if this is a retryable error.
        $isRetryable = $this->isRetryableError($e);

        if ($isRetryable && $attempts < $maxAttempts) {
          // Exponential backoff: 2^attempt * base_seconds.
          $waitTime = (int) pow(2, $attempts) * 5;

          // Provider error text can quote the prompt (citizen text): log the
          // exception class and code only.
          $this->logger->warning('AI API request failed (attempt @attempt/@max, @class, code @code). Retrying in @wait seconds.', [
            '@attempt' => $attempts,
            '@max' => $maxAttempts,
            '@class' => (new \ReflectionClass($e))->getShortName(),
            '@code' => (int) $e->getCode(),
            '@wait' => $waitTime,
          ]);

          $this->wait($waitTime);
          continue;
        }

        // Non-retryable error or max attempts reached.
        break;
      }
    }

    $this->logger->error('AI API request failed after @attempts attempts (@class, code @code).', [
      '@attempts' => $attempts,
      '@class' => $lastException !== NULL ? (new \ReflectionClass($lastException))->getShortName() : 'unknown',
      '@code' => (int) ($lastException?->getCode() ?? 0),
    ]);

    throw new \Exception(
      'AI API request failed after ' . $attempts . ' attempts: ' . ($lastException?->getMessage() ?? 'Unknown error'),
      0,
      $lastException
    );
  }

  /**
   * Waits for the specified number of seconds.
   *
   * Extracted to allow overriding in tests.
   *
   * @param int $seconds
   *   The number of seconds to wait.
   */
  protected function wait(int $seconds): void {
    sleep($seconds);
  }

  /**
   * Sends an HTTP request to the AI API.
   *
   * @param string $method
   *   The HTTP method (GET, POST, etc.).
   * @param string $url
   *   The full URL to send the request to.
   * @param array $headers
   *   The request headers.
   * @param array|null $payload
   *   The request payload (for POST requests).
   * @param array $requestOptions
   *   Optional timeout and connect_timeout limits.
   *
   * @return array
   *   The decoded JSON response.
   *
   * @throws \Exception
   *   When the request fails or returns an error status.
   */
  protected function sendRequest(string $method, string $url, array $headers, ?array $payload = NULL, array $requestOptions = []): array {
    $timeout = max(1.0, min(120.0, (float) ($requestOptions['timeout'] ?? 120)));
    $options = [
      'headers' => $headers,
      'http_errors' => FALSE,
      'timeout' => $timeout,
      'connect_timeout' => max(1.0, min(30.0, $timeout, (float) ($requestOptions['connect_timeout'] ?? 30))),
    ];

    if ($payload !== NULL) {
      $options['json'] = $payload;
    }

    SovereignPolicy::assertEndpoint($url, $this->logger);
    if (SovereignPolicy::enforced()) {
      $options['allow_redirects'] = FALSE;
    }
    try {
      $response = $this->httpClient->request($method, $url, $options);
    }
    catch (GuzzleException $e) {
      throw new \Exception(mb_substr('HTTP request failed: ' . $e->getMessage(), 0, 300), $e->getCode());
    }

    $statusCode = $response->getStatusCode();
    $body = (string) $response->getBody();

    // Handle rate limiting specifically.
    if ($statusCode === 429) {
      throw new \Exception('Rate limit exceeded (429). Please wait before retrying.', 429);
    }

    // Handle other error status codes.
    if ($statusCode >= 400) {
      $errorMessage = $this->parseErrorMessage($body, $statusCode);
      $decoded_error = json_decode($body, TRUE);
      $rejected = [];
      foreach (['temperature', 'top_p', 'max_tokens', 'response_format'] as $parameter) {
        if (is_array($decoded_error) && ProviderError::rejects($decoded_error, $parameter, isset($headers['anthropic-version']))) {
          $rejected[] = $parameter;
        }
      }
      throw new ProviderRequestException($errorMessage, $statusCode, $rejected);
    }

    $decoded = json_decode($body, TRUE);

    if (json_last_error() !== JSON_ERROR_NONE) {
      throw new \Exception('Failed to decode API response: ' . json_last_error_msg());
    }

    return $decoded;
  }

  /**
   * Sends a chat request to Anthropic's Messages API.
   *
   * Anthropic does not use OpenAI's chat/completions shape. This adapter keeps
   * the public chat() return shape compatible with existing callers.
   */
  protected function chatAnthropic(array $messages, array $providerConfig, string $model, array $options): array {
    $endpoint = rtrim(
      getenv('MARKASPOT_AI_API_URL') ?: $providerConfig['api_url'] ?? 'https://api.anthropic.com/v1',
      '/'
    ) . '/messages';

    $apiVersion = getenv('MARKASPOT_AI_API_VERSION') ?: $providerConfig['api_version'] ?? '2023-06-01';
    $headers = $this->buildAuthHeaders(
      $providerConfig['auth_type'] ?? 'x_api_key',
      $this->resolveApiKey('anthropic', $providerConfig)
    );
    $headers['anthropic-version'] = $apiVersion;

    $system = [];
    $anthropicMessages = [];
    foreach ($messages as $message) {
      $role = $message['role'] ?? 'user';
      $content = $message['content'] ?? '';
      if ($role === 'system') {
        $system[] = is_string($content) ? $content : json_encode($content, JSON_UNESCAPED_SLASHES);
        continue;
      }
      $anthropicMessages[] = [
        'role' => $role === 'assistant' ? 'assistant' : 'user',
        'content' => is_string($content) ? $content : json_encode($content, JSON_UNESCAPED_SLASHES),
      ];
    }

    if ($anthropicMessages === []) {
      $anthropicMessages[] = ['role' => 'user', 'content' => ''];
    }

    $payload = [
      'model' => $model,
      'max_tokens' => max(1, (int) ($options['max_tokens'] ?? 1024), (int) ($providerConfig['max_tokens_min'] ?? 0)),
      'messages' => $anthropicMessages,
    ];
    if ($system !== []) {
      $payload['system'] = implode("\n\n", $system);
    }
    if (isset($options['temperature']) && ($providerConfig['send_temperature'] ?? TRUE)) {
      $payload['temperature'] = (float) $options['temperature'];
    }
    if (isset($options['top_p'])) {
      $payload['top_p'] = (float) $options['top_p'];
    }

    $response = $this->sendChatRequest($endpoint, $headers, $payload, $options, 'anthropic', $model);

    $content = '';
    foreach ($response['content'] ?? [] as $block) {
      if (($block['type'] ?? NULL) === 'text' && isset($block['text'])) {
        $content .= (string) $block['text'];
      }
    }

    return [
      'choices' => [
        ['message' => ['content' => $content]],
      ],
      'usage' => [
        'prompt_tokens' => $response['usage']['input_tokens'] ?? 0,
        'completion_tokens' => $response['usage']['output_tokens'] ?? 0,
      ],
      'model' => $response['model'] ?? $model,
      'raw' => $response,
    ];
  }

  /**
   * Determines if an error is retryable.
   *
   * @param \Exception $exception
   *   The exception to check.
   *
   * @return bool
   *   TRUE if the error is retryable, FALSE otherwise.
   */
  protected function isRetryableError(\Exception $exception): bool {
    $code = $exception->getCode();
    if ($code === 400) {
      return FALSE;
    }

    // Retryable HTTP status codes.
    $retryableCodes = [
    // Rate limited.
      429,
    // Internal server error.
      500,
    // Bad gateway.
      502,
    // Service unavailable.
      503,
    // Gateway timeout.
      504,
    ];

    if (in_array($code, $retryableCodes, TRUE)) {
      return TRUE;
    }

    // Check for connection/timeout errors in the message.
    $message = strtolower($exception->getMessage());
    $retryablePatterns = [
      'timeout',
      'connection reset',
      'connection refused',
      'network is unreachable',
      'temporarily unavailable',
    ];

    foreach ($retryablePatterns as $pattern) {
      if (str_contains($message, $pattern)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Parses error message from API response body.
   *
   * @param string $body
   *   The response body.
   * @param int $statusCode
   *   The HTTP status code.
   *
   * @return string
   *   A formatted error message.
   */
  protected function parseErrorMessage(string $body, int $statusCode): string {
    return ProviderError::message($body, $statusCode);
  }

  /**
   * Resolves the API key from environment variable or config.
   *
   * Three-stage resolution per the canonical schema in #309:
   *   1. Canonical ENV: MARKASPOT_AI_API_KEY (provider-agnostic).
   *   2. Legacy per-provider ENVs (deprecation-logged).
   *   3. providerConfig['api_key'] from markaspot_ai.settings.
   *
   * @param string $provider
   *   The provider name (e.g., 'openai', 'azure').
   * @param array $providerConfig
   *   The provider configuration array.
   *
   * @return string
   *   The resolved API key, or empty string if not found.
   */
  protected function resolveApiKey(string $provider, array $providerConfig): string {
    if (SovereignPolicy::enforced()) {
      return SovereignPolicy::apiKey($this->configFactory);
    }
    // Stage 1: canonical ENV (#309 schema).
    $canonical = getenv('MARKASPOT_AI_API_KEY');
    if (is_string($canonical) && $canonical !== '') {
      return $canonical;
    }

    // Stage 2: legacy per-provider ENV names with deprecation warning.
    $legacy = match ($provider) {
      'openai' => ['OPENAI_API_KEY', 'MARKASPOT_AI_OPENAI_KEY'],
      'azure' => ['AZURE_OPENAI_API_KEY', 'MARKASPOT_AI_AZURE_KEY'],
      'anthropic' => ['ANTHROPIC_API_KEY', 'MARKASPOT_AI_ANTHROPIC_KEY'],
      'ionos' => ['IONOS_AI_API_KEY', 'MARKASPOT_AI_IONOS_KEY'],
      default => ['MARKASPOT_AI_' . strtoupper($provider) . '_KEY'],
    };
    foreach ($legacy as $envVar) {
      $value = getenv($envVar);
      if (is_string($value) && $value !== '') {
        $this->logger->warning('Deprecated ENV @legacy used for provider @provider; migrate to MARKASPOT_AI_API_KEY (see #309).', [
          '@legacy' => $envVar,
          '@provider' => $provider,
        ]);
        return $value;
      }
    }

    // Stage 3: config fallback.
    return $providerConfig['api_key'] ?? '';
  }

  /**
   * Gets the module configuration.
   *
   * @return \Drupal\Core\Config\ImmutableConfig
   *   The configuration object.
   */
  protected function getConfig(): ImmutableConfig {
    return $this->configFactory->get('markaspot_ai.settings');
  }

}
