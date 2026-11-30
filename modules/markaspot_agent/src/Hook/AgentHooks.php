<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Hook;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\group\Entity\GroupInterface;
use Drupal\markaspot_agent\AgentAffiliation;
use Drupal\markaspot_agent\AgentCheckSave;
use Drupal\markaspot_agent\AgentRecords;
use Drupal\markaspot_agent\AgentReportVisibility;
use Drupal\markaspot_agent\AgentSettings;
use Drupal\markaspot_agent\Enum\ActorKind;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Enum\CheckTrigger;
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
 * Records the check and proposal transitions of the outer report save.
 */
final class AgentHooks {

  /**
   * Original values and revision for the outer save of each report object.
   *
   * @var \WeakMap<\Drupal\node\NodeInterface, array{original: ?\Drupal\node\NodeInterface, revision: ?int, proposal: ?int, decision: ?\Drupal\markaspot_agent\Record\EventActor, before: ?\Drupal\markaspot_agent\Record\ValueSnapshot, visible: bool}>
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
    private readonly AgentCheckSave $checkSave,
    private readonly AgentReportVisibility $visibility,
    private readonly AgentSettings $settings,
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
      if ($node->bundle() !== 'service_request' || !$node->isDefaultRevision()) {
        return;
      }
      $original = NULL;
      $decision = $before = NULL;
      $visible = FALSE;
      if (!$node->isNew()) {
        $original = $node->getOriginal();
        // During promotion, Drupal's original can be the pending revision.
        if (!$original instanceof NodeInterface || !$original->isDefaultRevision()) {
          $original = $this->entityTypeManager->getStorage('node')->loadUnchanged($node->id());
        }
        if (!$original instanceof NodeInterface || !$original->isDefaultRevision()) {
          return;
        }
        $original = $original->getUntranslated();
        $submitted = $node->getUntranslated();
        $nid = (int) $node->id();
        $proposal = $this->proposals->findOpen($nid, ProposalStore::CATEGORY_CAPABILITY);
        $check = $this->records->latestCheckForSave($nid, ProposalStore::CATEGORY_CAPABILITY);
        $hasPrior = $proposal !== NULL || $check !== NULL || $this->proposals->hasStoredReason($nid);
        $category = $this->category($original);
        $categoryChanged = $category !== $this->category($submitted);
        if ($proposal !== NULL && $categoryChanged && $category === $proposal['source_category']) {
          $before = $this->categorySnapshot($category, $proposal['source_category_name']);
          $decision = $this->categoryActor($original, $proposal['city'], $this->offices($original));
        }
        $marked = !$hasPrior && $this->checkSave->publicationCity($nid) !== NULL;
        if (!$hasPrior) {
          $unpublication = $marked && !$submitted->isPublished();
          $mayTrigger = $submitted->isPublished() && ($marked || !$original->isPublished());
          if (!$unpublication && (!$mayTrigger || !$this->settings->hasEnabledCity())) {
            return;
          }
        }
        if (($hasPrior || $marked) && !$categoryChanged && $original->isPublished()) {
          try {
            // Check the original while its stored relationships and grants
            // still apply. The post-save anonymous query sees the new report.
            $visible = $this->visibility->assessSavedReport($original)['reason'] === NULL;
          }
          catch (\Throwable) {
            // The save can still verify sentence fingerprints afterwards.
          }
        }
      }
      $this->updates[$node] = [
        'original' => $original,
        'revision' => NULL,
        'proposal' => $proposal['id'] ?? NULL,
        'decision' => $decision,
        'before' => $before,
        'visible' => $visible,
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
  #[Hook('node_insert', order: Order::First)]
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
   * Applies agent transitions using the final default report after Group saves.
   */
  #[Hook('node_insert', order: Order::Last)]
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
      if ($stored instanceof NodeInterface) {
        $this->applySave($stored->getUntranslated(), $update, $update['revision']);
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
   * Applies both sets of transitions under the report savepoint.
   *
   * @param \Drupal\node\NodeInterface $report
   *   The untranslated stored report after Group reconciles it.
   * @param array{original: ?\Drupal\node\NodeInterface, revision: ?int, proposal: ?int, decision: ?\Drupal\markaspot_agent\Record\EventActor, before: ?\Drupal\markaspot_agent\Record\ValueSnapshot, visible: bool} $update
   *   The captured outer save.
   * @param int $revision
   *   The outer revision responsible for the transition.
   */
  private function applySave(NodeInterface $report, array $update, int $revision): void {
    $nid = (int) $report->id();
    $original = $update['original'];
    $published = $report->isPublished();
    $wasPublished = $original?->isPublished() ?? FALSE;
    $publicationCity = $wasPublished ? $this->checkSave->publicationCity($nid) : NULL;
    if (!$published && $wasPublished) {
      $this->checkSave->forgetPublication($nid);
    }
    $capability = ProposalStore::CATEGORY_CAPABILITY;
    $check = $original === NULL ? NULL : $this->records->latestCheckForSave($nid, $capability);
    $hasPrior = $original !== NULL
      && ($update['proposal'] !== NULL || $check !== NULL || $this->proposals->hasStoredReason($nid));
    if (($original === NULL && !$published) || (!$hasPrior && !$this->settings->hasEnabledCity())) {
      return;
    }
    $category = $this->category($report);
    $previousCategory = $original === NULL ? NULL : $this->category($original);
    $categoryChanged = $original !== NULL && $previousCategory !== $category;
    $publication = $published && !$wasPublished;
    $mayTrigger = $published && ($publication || $publicationCity !== NULL);
    // A category decision can be settled without a new visibility lookup
    // when this publication cannot trigger another check.
    $scope = $categoryChanged && !$mayTrigger
      ? ['city' => NULL, 'reason' => NULL, 'body_denied' => FALSE]
      : $this->visibility->assessSavedReport($report);
    $city = $scope['city'];
    $status = $report->hasField('field_status') ? (int) $report->get('field_status')->target_id : 0;
    $closed = $this->visibility->isClosedStatus($status);
    $markedHere = $publicationCity !== NULL && $publicationCity === $city;
    $lostVisibility = $scope['reason'] !== NULL
      && ($update['visible'] || ($markedHere && ($check['reason'] ?? NULL) !== Cause::NotPublic->value));
    $model = $city !== NULL && $published && ($mayTrigger || $hasPrior)
      ? $this->settings->checkCreationModel($city) : NULL;
    if ($publication) {
      if ($model !== NULL) {
        $this->checkSave->rememberPublication($nid, $city);
      }
      else {
        $this->checkSave->forgetPublication($nid);
      }
    }
    $text = NULL;
    $textChanged = FALSE;
    if ($published && $city !== NULL && $scope['reason'] === NULL) {
      if ($wasPublished && $original !== NULL && ($hasPrior || ($markedHere && $model !== NULL))) {
        $text = AgentReportVisibility::bodyText($report);
        if ($update['visible']) {
          $textChanged = AgentReportVisibility::bodyText($original) !== $text;
        }
        elseif ($check !== NULL && !$check['superseded'] && $check['fingerprint'] !== AgentCheckSave::UNREAD_TEXT) {
          $textChanged = !hash_equals($check['fingerprint'], hash('sha256', $text));
        }
      }
      elseif ($publication && $model !== NULL) {
        $text = AgentReportVisibility::bodyText($report);
      }
    }
    $trigger = match (TRUE) {
      $publication => CheckTrigger::Published,
      $markedHere && $textChanged => CheckTrigger::TextChanged,
      default => NULL,
    };
    $notPublic = $publication && $scope['body_denied'];
    // Inaccessible text cannot establish that an earlier sentence is current.
    if ($hasPrior && ($textChanged || $text === NULL || !$update['visible'])) {
      $verified = !$update['visible'] && $text !== NULL ? hash('sha256', $text) : NULL;
      $this->records->clearResultText($nid, $verified);
    }
    $officesBefore = $original === NULL ? [] : $this->offices($original);
    $officesAfter = $this->offices($report);
    $input = $model !== NULL && $city !== NULL && $trigger !== NULL && !$closed && ($text !== NULL || $notPublic)
      ? $this->checkSave->input($report, $city, $trigger, $model, $category, $status, $officesAfter, $text)
      : NULL;

    $path = $update['decision']?->path ?? SystemPath::ReportSave;
    if ($check !== NULL && !$check['superseded']
      && !($input !== NULL && $check['pending'] && $check['city'] === $city)) {
      $cause = $categoryChanged ? Cause::CategoryChanged
        : $this->staleCause($check['city'], $city, $published, $lostVisibility, $closed, $textChanged);
      if ($cause !== NULL) {
        $this->records->supersedeCheck($check['id'], $cause, $path, $officesBefore, $revision, $officesAfter);
      }
    }
    if ($input !== NULL) {
      $id = $this->records->createOrReplaceCheck($input, $path, $officesBefore);
      if ($notPublic) {
        $this->records->recordCheckResult($id, CheckState::NotChecked, $officesAfter, Cause::NotPublic);
      }
    }

    // A result may have opened a proposal between presave and the report write.
    // Read it under the current transaction, after taking any check locks.
    $proposal = $this->proposals->findOpen($nid, $capability, lock: TRUE);
    if ($proposal === NULL || $original === NULL || $proposal['source_category'] !== $previousCategory) {
      // A missed category decision belongs to recovery, with its own actor.
      return;
    }
    if ($categoryChanged) {
      $captured = $update['proposal'] === $proposal['id'] && $update['decision'] !== NULL;
      $actor = $captured ? $update['decision'] : $this->categoryActor($original, $proposal['city'], $officesBefore);
      $before = $captured ? $update['before'] : $this->categorySnapshot($previousCategory, $proposal['source_category_name']);
      $person = $actor->kind === ActorKind::Person;
      $end = match (TRUE) {
        !$person => ProposalEnd::Obsolete,
        $category === $proposal['proposed_category'] => ProposalEnd::Accepted,
        default => ProposalEnd::SetManually,
      };
      $this->records->decideProposal(
        $proposal['id'], $end, $actor, $officesBefore,
        cause: $person ? NULL : Cause::AutomaticCategoryChange,
        after: $this->categorySnapshot($category), revision: $revision,
        officesAfter: $officesAfter, before: $before,
      );
      return;
    }
    $cause = $this->staleCause($proposal['city'], $city, $published, $lostVisibility, $closed, $textChanged);
    if ($cause !== NULL) {
      $cityMove = $cause === Cause::DifferentCity && $city !== NULL;
      $this->records->decideProposal(
        $proposal['id'], ProposalEnd::Obsolete, new EventActor(ActorKind::System, path: $path), $officesBefore,
        cause: $cause, after: $cityMove ? $this->citySnapshot($city) : NULL, revision: $revision,
        officesAfter: $officesAfter, before: $cityMove ? $this->citySnapshot($proposal['city']) : NULL,
      );
    }
  }

  /**
   * Attributes a category change using the report's pre-save affiliation.
   *
   * @param \Drupal\node\NodeInterface $original
   *   The default report before the save.
   * @param int $city
   *   The proposal's recorded city.
   * @param list<int> $offices
   *   The report offices in their pre-save order.
   */
  private function categoryActor(NodeInterface $original, int $city, array $offices): EventActor {
    $actor = $this->actor->identify();
    return $actor instanceof SystemPath
      ? new EventActor(ActorKind::System, path: $actor)
      : $this->affiliation->capture($actor, $original, $city, $offices);
  }

  /**
   * Applies the contracted order after the category decision has priority.
   */
  private function staleCause(int $recordedCity, ?int $city, bool $published, bool $lostVisibility, bool $closed, bool $textChanged): ?Cause {
    return match (TRUE) {
      $city !== NULL && $recordedCity !== $city => Cause::DifferentCity,
      !$published => Cause::Unpublished,
      $lostVisibility => Cause::NoLongerVisible,
      $closed => Cause::ReportClosed,
      $textChanged => Cause::TextChanged,
      default => NULL,
    };
  }

  /**
   * Snapshots the named city before recording a city move.
   */
  private function citySnapshot(int $city): ValueSnapshot {
    $group = $this->entityTypeManager->getStorage('group')->load($city);
    if (!$group instanceof GroupInterface) {
      throw new \UnexpectedValueException('The city snapshot is unavailable.');
    }
    return new ValueSnapshot($city, (string) $group->label());
  }

  /**
   * Removes participation bookkeeping when the product deletes the report.
   */
  #[Hook('node_delete')]
  public function forgetDeletedPublication(NodeInterface $node): void {
    if ($node->bundle() === 'service_request') {
      try {
        $this->checkSave->forgetPublication((int) $node->id());
      }
      catch (\Throwable) {
        $this->signalSaveFailure($node);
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
