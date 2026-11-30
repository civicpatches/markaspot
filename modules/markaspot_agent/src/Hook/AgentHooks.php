<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Hook;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\markaspot_agent\AgentAffiliation;
use Drupal\markaspot_agent\AgentRecords;
use Drupal\markaspot_agent\Enum\ActorKind;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\ProposalEnd;
use Drupal\markaspot_agent\Enum\SystemPath;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\Record\EventActor;
use Drupal\markaspot_agent\Record\ValueSnapshot;
use Drupal\markaspot_agent\SaveActor;
use Drupal\node\NodeInterface;
use Drupal\node\NodeStorageInterface;
use Drupal\taxonomy\TermInterface;
use Psr\Log\LoggerInterface;

/**
 * Records one category decision after Group reconciles the report.
 */
final class AgentHooks {

  /**
   * Original values and revision for the outer update of each report object.
   *
   * @var \WeakMap<\Drupal\node\NodeInterface, array{before: ?\Drupal\markaspot_agent\Record\ValueSnapshot, offices: list<int>, revision: ?int, actor: \Drupal\markaspot_agent\Record\EventActor, proposal: int, target: int}>
   */
  private \WeakMap $updates;

  /**
   * Constructs the report save hooks.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly SaveActor $actor,
    private readonly ProposalStore $proposals,
    private readonly AgentRecords $records,
    private readonly AgentAffiliation $affiliation,
    private readonly LoggerInterface $logger,
  ) {
    $this->updates = new \WeakMap();
  }

  /**
   * Captures the default values before SQL writes the report.
   */
  #[Hook('entity_presave', order: Order::Last)]
  public function capture(EntityInterface $node): void {
    if (!$node instanceof NodeInterface) {
      return;
    }

    $proposal = NULL;
    try {
      if (_markaspot_group_is_syncing()) {
        return;
      }
      // Replace a snapshot left by an earlier save that failed in another hook.
      unset($this->updates[$node]);
      if ($node->bundle() !== 'service_request' || $node->isNew() || !$node->isDefaultRevision()) {
        return;
      }
      $original = $node->getOriginal();
      $category = $this->category($node);
      if ($original instanceof NodeInterface && $original->isDefaultRevision() && $this->category($original) === $category) {
        return;
      }
      $proposal = $this->proposals->findOpen((int) $node->id(), ProposalStore::CATEGORY_CAPABILITY);
      if ($proposal === NULL) {
        return;
      }
      // During promotion, Drupal's original can be the pending revision.
      if (!$original instanceof NodeInterface || !$original->isDefaultRevision()) {
        $original = $this->entityTypeManager->getStorage('node')->loadUnchanged($node->id());
      }
      if (!$original instanceof NodeInterface || !$original->isDefaultRevision() || $this->category($original) === $category) {
        return;
      }
      // Once the stored category differs from the proposal's origin, only
      // cron can recover the missed save. A later save has a different actor.
      if (($proposal['source_revision'] !== NULL || $proposal['source_category'] !== NULL) && $proposal['source_category'] !== $this->category($original)) {
        return;
      }
      $offices = $this->offices($original);
      $actor = $this->actor->identify();
      $this->updates[$node] = [
        'before' => $this->categorySnapshot($this->category($original), $proposal['source_category_name']),
        'offices' => $offices,
        'revision' => NULL,
        'actor' => $actor instanceof SystemPath
          ? new EventActor(ActorKind::System, path: $actor)
          : $this->affiliation->capture($actor, $original, $proposal['city'], $offices),
        'proposal' => $proposal['id'],
        'target' => $proposal['proposed_category'],
      ];
    }
    catch (\Throwable) {
      // A failed capture leaves the proposal open without affecting the save.
      $this->signalSaveFailure($node, $proposal['id'] ?? NULL);
    }
  }

  /**
   * Records the outer revision once SQL has assigned it.
   */
  #[Hook('node_update', order: Order::First)]
  public function captureRevision(NodeInterface $node): void {
    try {
      if (isset($this->updates[$node]) && !_markaspot_group_is_syncing() && $node->getRevisionId()) {
        $this->updates[$node]['revision'] = (int) $node->getRevisionId();
      }
    }
    catch (\Throwable) {
      $update = $this->updates[$node] ?? NULL;
      unset($this->updates[$node]);
      $this->signalSaveFailure($node, $update['proposal'] ?? NULL, $update['revision'] ?? NULL);
    }
  }

  /**
   * Ends the proposal using the stored category and offices after Group saves.
   */
  #[Hook('node_update', order: Order::Last)]
  public function finish(NodeInterface $node): void {
    $savepoint = NULL;
    $update = NULL;
    $failed = FALSE;
    try {
      // Group can re-save the same node object while changing a relationship.
      if (!isset($this->updates[$node]) || _markaspot_group_is_syncing()) {
        return;
      }
      $update = $this->updates[$node];
      unset($this->updates[$node]);
      if ($update['revision'] === NULL) {
        $failed = TRUE;
        return;
      }

      $savepoint = $this->database->startTransaction();
      $storage = $this->entityTypeManager->getStorage('node');
      $nid = (int) $node->id();
      $storage->resetCache([$nid]);
      try {
        $stored = $storage->load($nid);
      }
      finally {
        // A later product hook may still roll the report transaction back.
        $storage->resetCache([$nid]);
      }
      $category = $stored instanceof NodeInterface ? $this->category($stored) : NULL;
      if ($stored instanceof NodeInterface && $update['before']?->id !== $category) {
        $person = $update['actor']->kind === ActorKind::Person;
        $end = match (TRUE) {
          !$person => ProposalEnd::Obsolete,
          $category === $update['target'] => ProposalEnd::Accepted,
          default => ProposalEnd::SetManually,
        };
        $this->records->decideProposal(
          $update['proposal'], $end, $update['actor'], $update['offices'],
          cause: $person ? NULL : Cause::AutomaticCategoryChange,
          after: $this->categorySnapshot($category), revision: $update['revision'],
          officesAfter: $this->offices($stored), before: $update['before'],
        );
      }
      $savepoint->commitOrRelease();
    }
    catch (\Throwable) {
      // Keep the product save independent of a failed proposal step.
      $failed = TRUE;
      try {
        $savepoint?->rollBack();
      }
      catch (\Throwable) {
        // The database may have already invalidated the savepoint.
      }
    }
    finally {
      try {
        // Drupal also processes an active transaction on destruction.
        unset($savepoint);
      }
      catch (\Throwable) {
        // Savepoint cleanup must not throw from the hook either.
        $failed = TRUE;
      }
      if ($failed) {
        $this->signalSaveFailure($node, $update['proposal'] ?? NULL, $update['revision'] ?? NULL);
      }
    }
  }

  /**
   * Logs one save failure signal using only fixed text and identifiers.
   */
  private function signalSaveFailure(NodeInterface $node, ?int $proposal = NULL, ?int $revision = NULL): void {
    try {
      $this->logger->warning('markaspot_agent.save_step_failed report=@report proposal=@proposal revision=@revision', [
        '@report' => (int) $node->id(),
        '@proposal' => $proposal ?? 0,
        '@revision' => $revision ?? 0,
      ]);
    }
    catch (\Throwable) {
      // The logger must not interrupt the product save either.
    }
  }

  /**
   * Ends open proposals whose stored report no longer has the source category.
   */
  #[Hook('cron')]
  public function recoverCategoryChanges(): void {
    try {
      /** @var \Drupal\node\NodeStorageInterface $storage */
      $storage = $this->entityTypeManager->getStorage('node');
      foreach ($this->proposals->recoveryCandidates(ProposalStore::CATEGORY_CAPABILITY) as $nid) {
        $transaction = NULL;
        try {
          $transaction = $this->database->startTransaction();
          $this->recoverReport($nid, $storage);
          $transaction->commitOrRelease();
          $transaction = NULL;
        }
        catch (\Throwable) {
          if (!$this->rollBackRecovery($transaction)) {
            // A failed rollback leaves the connection's state uncertain.
            return;
          }
        }
      }
    }
    catch (\Throwable) {
      // Setup and candidate enumeration must not interrupt other cron hooks.
    }
  }

  /**
   * Checks and ends one proposal under the report's row lock.
   */
  private function recoverReport(int $nid, NodeStorageInterface $storage): void {
    // Serialize with default revision saves before rereading the proposal.
    $locked = $this->database->select('node', 'node')->fields('node', ['nid'])
      ->condition('nid', $nid)->forUpdate()->execute()->fetchField();
    $proposal = $locked ? $this->proposals->findOpen($nid, ProposalStore::CATEGORY_CAPABILITY) : NULL;
    if ($proposal === NULL || ($proposal['source_revision'] === NULL && $proposal['source_category'] === NULL)) {
      return;
    }
    $stored = $storage->loadUnchanged($nid);
    if (!$stored instanceof NodeInterface || $stored->bundle() !== 'service_request') {
      return;
    }
    [$before, $after] = $this->retainedCategoryChange($storage, $stored, $proposal);
    if ($after === NULL) {
      return;
    }
    $attributed = $before === NULL || $after !== $stored
      ? NULL
      : $this->categoryChangeRevision($stored, $proposal['source_revision']);
    $this->records->decideProposal(
      $proposal['id'], ProposalEnd::Obsolete, new EventActor(ActorKind::System, path: SystemPath::Cron),
      $before === NULL ? NULL : $this->offices($before),
      cause: Cause::LateCategoryChange, after: $this->categorySnapshot($this->category($after)),
      revision: $attributed, officesAfter: $this->offices($after),
      before: $this->categorySnapshot($proposal['source_category'], $proposal['source_category_name']),
    );
  }

  /**
   * Guards rollback and transaction destruction.
   */
  private function rollBackRecovery(?Transaction &$transaction): bool {
    $rolledBack = TRUE;
    try {
      $transaction?->rollBack();
    }
    catch (\Throwable) {
      $rolledBack = FALSE;
    }
    try {
      $transaction = NULL;
    }
    catch (\Throwable) {
      // Destruction can also throw while Drupal unwinds a transaction.
      $rolledBack = FALSE;
    }
    return $rolledBack;
  }

  /**
   * Locates a retained departure and its preceding default revision.
   *
   * @param \Drupal\node\NodeStorageInterface $storage
   *   The report storage.
   * @param \Drupal\node\NodeInterface $stored
   *   The current default report.
   * @param array{source_category: ?int, source_revision: ?int} $proposal
   *   The category and revision recorded at opening.
   *
   * @return array{?\Drupal\node\NodeInterface, ?\Drupal\node\NodeInterface}
   *   The established predecessor and the observed changed report.
   */
  private function retainedCategoryChange(NodeStorageInterface $storage, NodeInterface $stored, array $proposal): array {
    $sourceCategory = $proposal['source_category'];
    $sourceRevision = $proposal['source_revision'];
    $current = (int) $stored->getRevisionId();
    $onSource = $this->category($stored) === $sourceCategory;
    $after = $onSource ? NULL : $stored;
    $firstChanged = $onSource ? NULL : $current;
    if ($sourceRevision === NULL || (!$onSource && $current <= $sourceRevision)) {
      return [NULL, $after];
    }

    $query = $this->database->select('node_revision', 'revision')->fields('revision', ['vid'])
      ->condition('nid', $stored->id())->condition('revision_default', 1)
      ->condition('vid', $sourceRevision, '>=')->orderBy('vid', 'DESC');
    foreach ($query->execute()->fetchCol() as $id) {
      $id = (int) $id;
      if (!$onSource && $id > $current) {
        return [NULL, $after];
      }
      if ($id === $current) {
        continue;
      }
      $revision = $storage->loadRevisionUnchanged($id);
      if (!$revision instanceof NodeInterface) {
        return [NULL, $after];
      }
      $category = $this->category($revision);
      if ($category === $sourceCategory) {
        if ($firstChanged !== NULL) {
          $before = $this->hasRevisionGap($id, $firstChanged) ? NULL : $revision;
          return [$before, $after];
        }
      }
      elseif ($id > $sourceRevision) {
        // Keep the last changed snapshot, including subsequent Group routing.
        $after ??= $revision;
        $firstChanged = $id;
      }
    }
    return [NULL, $after];
  }

  /**
   * Attributes recovery only to a single newer, unambiguous default revision.
   *
   * @param \Drupal\node\NodeInterface $stored
   *   The report's current default revision.
   * @param int|null $source
   *   The proposal's original revision.
   *
   * @return int|null
   *   The saving revision when it can be attributed.
   */
  private function categoryChangeRevision(NodeInterface $stored, ?int $source): ?int {
    $current = (int) $stored->getRevisionId();
    if ($source === NULL || $source >= $current) {
      return NULL;
    }

    $history = $this->database->select('node_revision', 'revision');
    $otherRevisions = $history->fields('revision', ['vid'])
      ->condition('nid', $stored->id())
      ->condition($history->orConditionGroup()->condition('vid', $source, '>')->condition('revision_default', 0))
      ->range(0, 2)->execute()->fetchCol();
    if (array_map('intval', $otherRevisions) !== [$current]) {
      return NULL;
    }

    return $current;
  }

  /**
   * Checks whether a deleted revision could separate two retained revisions.
   */
  private function hasRevisionGap(int $before, int $after): bool {
    if ($after <= $before + 1) {
      return FALSE;
    }
    $intervening = $this->database->select('node_revision', 'revision')
      ->condition('vid', [$before + 1, $after - 1], 'BETWEEN')
      ->countQuery()->execute()->fetchField();
    return (int) $intervening !== $after - $before - 1;
  }

  /**
   * Returns the report's category ID.
   */
  private function category(NodeInterface $node): ?int {
    return $node->hasField('field_category') && !$node->get('field_category')->isEmpty()
      ? (int) $node->get('field_category')->target_id
      : NULL;
  }

  /**
   * Captures the current product label, or the retained label after deletion.
   */
  private function categorySnapshot(?int $id, ?string $retainedName = NULL): ?ValueSnapshot {
    if ($id === NULL) {
      return NULL;
    }
    $term = $this->entityTypeManager->getStorage('taxonomy_term')->load($id);
    if ($term instanceof TermInterface) {
      return new ValueSnapshot($id, $term->getName());
    }
    if ($retainedName !== NULL) {
      return new ValueSnapshot($id, $retainedName);
    }
    throw new \UnexpectedValueException('The category snapshot is unavailable.');
  }

  /**
   * Returns the report's office IDs.
   *
   * @return list<int>
   *   The IDs in field order.
   */
  private function offices(NodeInterface $node): array {
    return $node->hasField('field_organisation')
      ? array_values(array_map('intval', array_column($node->get('field_organisation')->getValue(), 'target_id')))
      : [];
  }

}
