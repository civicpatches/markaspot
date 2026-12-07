<?php

declare(strict_types=1);

namespace Drupal\markaspot_ai\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\content_moderation\ModerationInformationInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\DestructableInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\markaspot_ai\Privacy\NameCandidateFilter;
use Drupal\markaspot_ai\Privacy\NameScreeningResult;
use Drupal\markaspot_ai\Privacy\PiiScreeningHold;
use Drupal\markaspot_ai\Privacy\RetainedPiiOriginal;
use Drupal\markaspot_ai\Utility\SovereignPolicy;
use Drupal\markaspot_group\Service\JurisdictionHierarchyResolverInterface;
use Drupal\markaspot_nuxt\Service\ReviewBeforePublish;
use Drupal\node\NodeInterface;
use Drupal\node\NodeStorageInterface;
use Drupal\paragraphs\ParagraphInterface;
use Psr\Log\LoggerInterface;

/**
 * Screens pending reports at the end of the request or on recovery in cron.
 */
final class PendingNameScreening implements DestructableInterface {

  /**
   * Lock prefix for one report's network attempt and storage transaction.
   */
  public const LOCK_PREFIX = 'markaspot_ai.pending_name_screening:';

  /**
   * Reports selected for screening, with their original-retention flag.
   *
   * @var \WeakMap<\Drupal\node\NodeInterface, bool>
   */
  private \WeakMap $creating;

  /**
   * IDs of pending reports inserted in this request.
   *
   * @var array<int, true>
   */
  private array $inserted = [];

  /**
   * Constructs the screening service.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly LockBackendInterface $lock,
    private readonly TimeInterface $time,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly LoggerInterface $logger,
    private readonly ?ModerationInformationInterface $moderationInformation = NULL,
    private readonly ?ReviewBeforePublish $reviewBeforePublish = NULL,
    private readonly ?JurisdictionHierarchyResolverInterface $hierarchyResolver = NULL,
  ) {
    $this->creating = new \WeakMap();
  }

  /**
   * Marks a new report eligible for name screening during node presave.
   */
  public function noteCreation(NodeInterface $node, bool $original_retained): void {
    $this->creating[$node] = $original_retained;
  }

  /**
   * Records the hold after the publication and body presave decisions.
   */
  public function holdOnCreate(NodeInterface $node): void {
    if (!isset($this->creating[$node])) {
      return;
    }
    PiiScreeningHold::placePending(
      $node,
      $this->bodyHash($node),
      $node->isPublished() && $this->canAutoPublish($node),
      $this->creating[$node],
    );
    unset($this->creating[$node]);
    _markaspot_ai_unpublish_translations($node);
  }

  /**
   * Registers the ID once the pending report has been inserted.
   */
  public function noteInsert(int $nid): void {
    $this->inserted[$nid] = TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function destruct(): void {
    if ($this->inserted === [] || $this->database->inTransaction()) {
      return;
    }
    // The creation saves are committed. Let parallel report saves proceed
    // while screening calls the provider, as WaitingReportsNotifier does.
    if (function_exists('_markaspot_fastmap_release_held_tier_limit_locks')) {
      _markaspot_fastmap_release_held_tier_limit_locks();
    }
    $ids = array_keys($this->inserted);
    $this->inserted = [];
    foreach ($ids as $nid) {
      $this->process($nid);
    }
  }

  /**
   * Recovers pending reports left behind by interrupted requests.
   */
  public function retryPending(): void {
    if ($this->database->inTransaction()) {
      return;
    }
    foreach (PiiScreeningHold::pendingIdsBefore($this->time->getCurrentTime() - 300) as $nid) {
      $this->process($nid);
    }
  }

  /**
   * Runs one bounded screening attempt and applies it in a transaction.
   */
  private function process(int $nid): void {
    $lock_name = self::LOCK_PREFIX . $nid;
    // Up to three 15-second attempts with 10 s and 20 s backoff plus the
    // fallback stay well inside the lock.
    // Allow time for database and hook work before the lock can expire.
    if (!$this->lock->acquire($lock_name, 300.0)) {
      return;
    }
    try {
      $storage = $this->entityTypeManager->getStorage('node');
      $node = $this->loadLatest($storage, $nid);
      $hold = $node !== NULL ? PiiScreeningHold::get($node) : NULL;
      if ($node === NULL || ($hold['reason'] ?? NULL) !== PiiScreeningHold::PENDING) {
        return;
      }

      $result = $this->bodyHash($node) === ($hold['body_hash'] ?? NULL)
        ? $this->screen($node)
        : NameScreeningResult::failed(NameScreeningResult::REASON_CHANGED);

      $transaction = $this->database->startTransaction();
      try {
        // Serialize with the node write before reloading its latest revision.
        $exists = $this->database->select('node', 'n')->fields('n', ['nid'])
          ->condition('nid', $nid)->forUpdate()->execute()->fetchField();
        $latest = $exists ? $this->loadLatest($storage, $nid) : NULL;
        if ($latest !== NULL && PiiScreeningHold::get($latest) === $hold) {
          if ($this->bodyHash($latest) !== ($hold['body_hash'] ?? NULL)) {
            $result = NameScreeningResult::failed(NameScreeningResult::REASON_CHANGED);
          }
          if ($result->isFailed()) {
            _markaspot_ai_hold_unscreened_report($latest, (string) $result->reason, 'nid:' . $nid);
            $latest->save();
          }
          else {
            $this->applySuccess($latest, $result, $hold['publish'] ?? FALSE, $hold['original_retained'] ?? FALSE, $storage);
          }
        }
        $transaction->commitOrRelease();
      }
      catch (\Throwable $e) {
        $transaction->rollBack();
        $storage->resetCache([$nid]);
        throw $e;
      }
      finally {
        unset($transaction);
        if (function_exists('_markaspot_fastmap_release_held_tier_limit_locks')) {
          _markaspot_fastmap_release_held_tier_limit_locks();
        }
      }
    }
    catch (\Throwable $e) {
      // Exception messages can carry citizen text; log only the class.
      $this->logger->warning('Personal-name screening interrupted for node @nid (@class); retrying on cron.', [
        '@nid' => $nid,
        '@class' => get_class($e),
      ]);
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Loads the latest saved revision without using a previously loaded entity.
   */
  private function loadLatest(NodeStorageInterface $storage, int $nid): ?NodeInterface {
    $storage->resetCache([$nid]);
    $vid = $storage->getLatestRevisionId($nid);
    $node = $vid !== NULL ? $storage->loadRevisionUnchanged($vid) : NULL;
    return $node instanceof NodeInterface && $node->bundle() === 'service_request' && $node->hasField('body')
      ? $node->getUntranslated()
      : NULL;
  }

  /**
   * Screens the saved description using the existing provider selection.
   */
  private function screen(NodeInterface $node): NameScreeningResult {
    $config = $this->configFactory->get('markaspot_ai.settings');
    if (!$config->get('pii_redaction.enabled') || !_markaspot_ai_is_name_detection_enabled($config)
      || !_markaspot_ai_is_feature_enabled_for_node($node, 'piiRedaction')) {
      return NameScreeningResult::failed(NameScreeningResult::REASON_UNAVAILABLE);
    }
    $provider = SovereignPolicy::provider($config->get('pii_redaction.provider') ?: $config->get('default_provider') ?: 'ionos');
    $api_key = _markaspot_ai_resolve_provider_key($provider, $config->get('providers.' . $provider) ?? []);
    $parts = [];
    foreach (array_keys($node->getTranslationLanguages()) as $langcode) {
      foreach ($node->getTranslation($langcode)->get('body') as $item) {
        foreach ([(string) $item->value, (string) $item->summary] as $text) {
          if (trim($text) !== '') {
            $parts[] = $text;
          }
        }
      }
    }
    return _markaspot_ai_detect_names_via_llm(implode("\n\n", $parts), $provider, $api_key, 'nid:' . $node->id());
  }

  /**
   * Hashes the stored description across translations, including summaries.
   */
  private function bodyHash(NodeInterface $node): string {
    $bodies = [];
    foreach (array_keys($node->getTranslationLanguages()) as $langcode) {
      $bodies[$langcode] = [];
      foreach ($node->getTranslation($langcode)->get('body') as $item) {
        if (!$item->isEmpty()) {
          $bodies[$langcode][] = [(string) $item->value, (string) $item->summary, (string) $item->format];
        }
      }
    }
    ksort($bodies);
    return hash('sha256', serialize($bodies));
  }

  /**
   * Leaves publication of moderated or translated reports to staff.
   */
  private function canAutoPublish(NodeInterface $node): bool {
    return count($node->getTranslationLanguages()) === 1
      && $this->moderationInformation?->getWorkflowForEntity($node) === NULL;
  }

  /**
   * Redacts detected names, releases the hold and honors publication vetoes.
   */
  private function applySuccess(NodeInterface $node, NameScreeningResult $result, bool $publish, bool $original_retained, NodeStorageInterface $storage): void {
    $changed = $result->names !== [] && $this->redactBody($node, $result->names, $original_retained);
    PiiScreeningHold::release($node);
    if ($publish && $node->isDefaultRevision() && $this->canAutoPublish($node)) {
      $this->resetPublicationGroupCache($node);
      $held = $this->reviewBeforePublish?->isHeld($node) ?? FALSE;
      $this->moduleHandler->alter('markaspot_publisher_hold', $held, $node);
      if (!$held) {
        $node->setPublished();
      }
    }
    if ($changed || $node->isPublished()) {
      // Normal storage keeps derived data and the publication gates current.
      $node->save();
    }
    if ($result->names !== []) {
      $this->redactSavedBodies($node, $result->names, $storage);
    }
  }

  /**
   * Reloads jurisdictions and workspace roots on the next publication check.
   */
  private function resetPublicationGroupCache(NodeInterface $node): void {
    $ids = $this->reviewBeforePublish?->jurisdictionIds($node)
      ?? array_filter([_markaspot_ai_get_jurisdiction_id_for_node($node)]);
    if ($ids === []) {
      return;
    }
    $group_ids = $ids;
    foreach ($ids as $id) {
      $root_id = $this->hierarchyResolver?->getRootJurisdictionId($id);
      if ($root_id !== NULL) {
        $group_ids[] = $root_id;
      }
    }
    $this->entityTypeManager->getStorage('group')->resetCache(array_values(array_unique($group_ids)));
  }

  /**
   * Redacts the latest revision and retains its original only once.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The latest report revision.
   * @param string[] $names
   *   The detected names.
   * @param bool $original_retained
   *   Whether intake already saved the submitted original.
   */
  private function redactBody(NodeInterface $node, array $names, bool $original_retained): bool {
    $original = (string) $node->get('body')->value;
    $changed = FALSE;
    foreach (array_keys($node->getTranslationLanguages()) as $langcode) {
      $body = $node->getTranslation($langcode)->get('body');
      foreach ($body as $item) {
        foreach (['value', 'summary'] as $property) {
          $before = $item->get($property)->getValue();
          if (is_string($before) && ($redacted = $this->replaceNames($before, $names)) !== $before) {
            $item->set($property, $redacted);
            $changed = TRUE;
          }
        }
      }
    }
    if ($changed && !$original_retained) {
      foreach ($node->hasField('field_internal_remark') ? $node->get('field_internal_remark')->referencedEntities() : [] as $remark) {
        if ($remark instanceof ParagraphInterface && RetainedPiiOriginal::isPiiOriginal($remark)) {
          return TRUE;
        }
      }
      _markaspot_ai_retain_original($node, $original, 'nid:' . $node->id());
    }
    return $changed;
  }

  /**
   * Scrubs body copies in history in place, preserving revision metadata.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The screened report.
   * @param string[] $names
   *   The detected names.
   * @param \Drupal\node\NodeStorageInterface $storage
   *   The node storage.
   */
  private function redactSavedBodies(NodeInterface $node, array $names, NodeStorageInterface $storage): void {
    // Saving a redacted revision alone leaves the original in node history.
    // Fix the stored field values, including the default body if the latest
    // revision was a draft, without changing revision authors or log entries.
    if (!$storage instanceof SqlContentEntityStorage) {
      throw new \LogicException('Name screening requires SQL node storage.');
    }
    $mapping = $storage->getTableMapping();
    $field = $node->get('body')->getFieldDefinition()->getFieldStorageDefinition();
    $columns = [
      $mapping->getFieldColumnName($field, 'value'),
      $mapping->getFieldColumnName($field, 'summary'),
    ];
    $keys = ['revision_id', 'langcode', 'delta', 'deleted'];
    foreach ([$mapping->getDedicatedRevisionTableName($field), $mapping->getDedicatedDataTableName($field)] as $table) {
      $rows = $this->database->select($table, 'b')->fields('b', [...$keys, ...$columns])
        ->condition('entity_id', $node->id())->execute();
      foreach ($rows as $row) {
        $fields = [];
        foreach ($columns as $column) {
          $before = $row->$column;
          if (is_string($before) && ($redacted = $this->replaceNames($before, $names)) !== $before) {
            $fields[$column] = $redacted;
          }
        }
        if ($fields !== []) {
          $update = $this->database->update($table)->fields($fields)->condition('entity_id', $node->id());
          foreach ($keys as $key) {
            $update->condition($key, $row->$key);
          }
          $update->execute();
        }
      }
    }
    $storage->resetCache([$node->id()]);
  }

  /**
   * Replaces detected names using merged byte spans and marker protection.
   *
   * Merges overlapping candidate spans (for example "Anna", "Anna Maria", and
   * "Maria Schmidt" on "Anna Maria Schmidt") into a single replacement, uses
   * Unicode-aware wrapper stripping so multi-byte UTF-8 letters such as "Ü"
   * are never corrupted, subtracts genuine generated [REDACTED ...] markers so
   * they cannot be damaged while spoofed markers like "[REDACTED Anna]" are
   * still redacted, and throws on PCRE failure so the screening hold stays.
   *
   * @param string $text
   *   The description text.
   * @param string[] $names
   *   The detected names.
   */
  private function replaceNames(string $text, array $names): string {
    $candidates = [];
    foreach ($names as $name) {
      $clean = NameCandidateFilter::stripOuterPunctuation($name);
      if ($clean !== '' && mb_strlen($clean, 'UTF-8') >= 2) {
        $candidates[] = $clean;
      }
    }
    $candidates = array_values(array_unique($candidates));
    if ($candidates === []) {
      return $text;
    }

    $markers = [];
    $marker_result = @preg_match_all('/\[REDACTED (?:IBAN|email|phone|name)\]/', $text, $marker_matches, PREG_OFFSET_CAPTURE);
    if ($marker_result === FALSE) {
      throw new \RuntimeException('Failed to locate existing PII redaction markers.');
    }
    foreach ($marker_matches[0] as [$matched_text, $offset]) {
      $markers[] = [$offset, $offset + strlen($matched_text)];
    }

    $spans = [];
    foreach ($candidates as $candidate) {
      // Lookahead captures overlapping occurrences of the same candidate
      // (for example "Anna Anna" on "Anna Anna Anna.").
      $pattern = '/(?<![\p{L}\p{N}])(?=(' . preg_quote($candidate, '/') . '(?![\p{L}\p{N}])))/iu';
      $match_result = @preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE);
      if ($match_result === FALSE) {
        throw new \RuntimeException('Failed to match detected personal name during redaction.');
      }
      foreach ($matches[1] as [$matched_text, $offset]) {
        $spans[] = [$offset, $offset + strlen($matched_text)];
      }
    }

    if ($spans === []) {
      return $text;
    }

    usort($spans, static fn(array $a, array $b): int => $a[0] <=> $b[0] ?: $b[1] <=> $a[1]);
    $merged = [];
    foreach ($spans as [$start, $end]) {
      $last = array_key_last($merged);
      if ($last !== NULL && $start <= $merged[$last][1]) {
        $merged[$last][1] = max($merged[$last][1], $end);
      }
      else {
        $merged[] = [$start, $end];
      }
    }

    $final_spans = $this->subtractMarkerSpans($merged, $markers, $text);
    if ($final_spans === []) {
      return $text;
    }

    $out = '';
    $cursor = 0;
    foreach ($final_spans as [$start, $end]) {
      $out .= substr($text, $cursor, $start - $cursor) . '[REDACTED name]';
      $cursor = $end;
    }
    return $out . substr($text, $cursor);
  }

  /**
   * Subtracts sorted generated markers from sorted disjoint spans in O(S + K).
   *
   * @param list<array{0: int, 1: int}> $spans
   *   Sorted, disjoint candidate byte intervals.
   * @param list<array{0: int, 1: int}> $markers
   *   Sorted, disjoint byte intervals of genuine [REDACTED ...] markers.
   * @param string $text
   *   The source text being rewritten.
   *
   * @return list<array{0: int, 1: int}>
   *   Non-empty letter-or-digit-bearing byte intervals outside genuine markers.
   */
  private function subtractMarkerSpans(array $spans, array $markers, string $text): array {
    $marker_count = count($markers);
    $marker_index = 0;
    $pieces = [];

    foreach ($spans as [$span_start, $span_end]) {
      while ($marker_index < $marker_count && $markers[$marker_index][1] <= $span_start) {
        $marker_index++;
      }

      $cursor = $span_start;
      $scan = $marker_index;
      while ($scan < $marker_count && $markers[$scan][0] < $span_end) {
        [$marker_start, $marker_end] = $markers[$scan];
        if ($marker_start > $cursor) {
          $pieces[] = [$cursor, $marker_start];
        }
        $cursor = max($cursor, $marker_end);
        if ($cursor >= $span_end) {
          break;
        }
        $scan++;
      }
      if ($cursor < $span_end) {
        $pieces[] = [$cursor, $span_end];
      }
    }

    $result = [];
    foreach ($pieces as [$piece_start, $piece_end]) {
      $segment = substr($text, $piece_start, $piece_end - $piece_start);
      $lead_match = @preg_match('/^\s+/u', $segment, $leading);
      if ($lead_match === FALSE) {
        throw new \RuntimeException('Failed to trim leading whitespace during redaction.');
      }
      if ($lead_match === 1) {
        $piece_start += strlen($leading[0]);
      }
      if ($piece_start >= $piece_end) {
        continue;
      }
      $segment = substr($text, $piece_start, $piece_end - $piece_start);
      $trail_match = @preg_match('/\s+$/u', $segment, $trailing);
      if ($trail_match === FALSE) {
        throw new \RuntimeException('Failed to trim trailing whitespace during redaction.');
      }
      if ($trail_match === 1) {
        $piece_end -= strlen($trailing[0]);
      }
      if ($piece_start >= $piece_end) {
        continue;
      }
      $trimmed = substr($text, $piece_start, $piece_end - $piece_start);
      $alnum_match = @preg_match('/[\p{L}\p{N}]/u', $trimmed);
      if ($alnum_match === FALSE) {
        throw new \RuntimeException('Failed to validate redacted span during redaction.');
      }
      if ($alnum_match === 1) {
        $result[] = [$piece_start, $piece_end];
      }
    }
    return $result;
  }

}
