<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Hook;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\group\Entity\GroupInterface;
use Drupal\markaspot_agent\AgentAffiliation;
use Drupal\markaspot_agent\AgentCheckSave;
use Drupal\markaspot_agent\AgentDuplicateCandidates;
use Drupal\markaspot_agent\AgentOperatorSignals;
use Drupal\markaspot_agent\AgentRecords;
use Drupal\markaspot_agent\AgentReportVisibility;
use Drupal\markaspot_agent\AgentSettings;
use Drupal\markaspot_agent\Cache\UncachedReads;
use Drupal\markaspot_agent\Enum\ActorKind;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Enum\CheckTrigger;
use Drupal\markaspot_agent\Enum\ProposalEnd;
use Drupal\markaspot_agent\Enum\SystemPath;
use Drupal\markaspot_agent\Loop\AgentLoopRegistry;
use Drupal\markaspot_agent\ProposalCategoryRecovery;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\ProposalValidityInterface;
use Drupal\markaspot_agent\Record\EventActor;
use Drupal\markaspot_agent\Record\ValueSnapshot;
use Drupal\markaspot_agent\SaveActor;
use Drupal\markaspot_mail\Service\DuplicateNotification;
use Drupal\media\MediaInterface;
use Drupal\node\NodeInterface;
use Drupal\node\NodeStorageInterface;
use Drupal\taxonomy\TermInterface;
use Psr\Log\LoggerInterface;

/**
 * Records agent transitions from product report saves.
 *
 * @phpstan-type CapturedSave array{original: ?\Drupal\node\NodeInterface, revision: ?int, proposal: ?int, decision: ?\Drupal\markaspot_agent\Record\EventActor, before: ?\Drupal\markaspot_agent\Record\ValueSnapshot, visible: bool, enabled_city: ?int, relationship: bool}
 */
final class AgentHooks {

  /**
   * Original values and revision for each tracked report save.
   *
   * @var \WeakMap<\Drupal\node\NodeInterface, CapturedSave|array{failed_body: string, relationship: false}>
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
    private readonly AgentOperatorSignals $signals,
    private readonly AgentCheckSave $checkSave,
    private readonly AgentReportVisibility $visibility,
    private readonly AgentSettings $settings,
    private readonly ProposalValidityInterface $validity,
    private readonly ProposalCategoryRecovery $recovery,
    private readonly AgentLoopRegistry $loops,
    private readonly AgentDuplicateCandidates $candidates,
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
    $originalBody = NULL;
    try {
      $syncing = _markaspot_group_is_syncing();
      if ($syncing) {
        // Group can load another copy of a report during its outer save.
        foreach ($this->updates as $saving => $update) {
          if (!$update['relationship'] && $saving->id() === $node->id()) {
            return;
          }
        }
      }
      // Replace a snapshot left by an earlier save that failed in another hook.
      unset($this->updates[$node]);
      if ($node->bundle() !== 'service_request' || !$node->isDefaultRevision()) {
        return;
      }
      UncachedReads::run(function () use ($node, $syncing, &$proposal, &$originalBody): void {
        $original = NULL;
        $decision = $before = NULL;
        $visible = FALSE;
        $enabledCity = $syncing ? NULL : $this->settings->enabledWorkCity();
        $workCities = [$enabledCity];
        $check = NULL;
        $duplicateProposal = NULL;
        $duplicateCheck = NULL;
        $nid = (int) $node->id();
        if (!$node->isNew()) {
          // Acquire the node row before sampling the state used for decisions.
          $this->records->lockReport($nid);
          $proposal = $this->proposals->findOpen($nid, ProposalStore::CATEGORY_CAPABILITY);
          $duplicateProposal = $this->proposals->findOpen($nid, ProposalStore::DUPLICATE_CAPABILITY);
          $workCities[] = $proposal['city'] ?? NULL;
          $workCities[] = $duplicateProposal['city'] ?? NULL;
          if (!$syncing) {
            $check = $this->records->latestCheckForSave($nid, ProposalStore::CATEGORY_CAPABILITY);
            $duplicateCheck = $this->records->latestCheckForSave($nid, ProposalStore::DUPLICATE_CAPABILITY);
            $workCities[] = $check['city'] ?? NULL;
            $workCities[] = $duplicateCheck['city'] ?? NULL;
          }
          elseif ($proposal === NULL && $duplicateProposal === NULL
            && !$this->proposals->hasFieldLine($nid, ProposalStore::CATEGORY_CAPABILITY)
            && !$this->proposals->hasFieldLine($nid, ProposalStore::DUPLICATE_CAPABILITY)) {
            return;
          }
        }
        elseif ($syncing) {
          return;
        }
        // Take every city lock before any agent entity or jurisdiction reload.
        // Only the enabled city sampled here can receive new work in this save.
        $enablement = $this->settings->lockWorkCities(...array_values(array_filter($workCities)));
        $enabledCity = $enabledCity !== NULL && $enablement[$enabledCity] ? $enabledCity : NULL;
        if (!$node->isNew()) {
          $original = $node->getOriginal();
          // During promotion, Drupal's original can be the pending revision.
          if (!$original instanceof NodeInterface || !$original->isDefaultRevision()) {
            $original = $this->entityTypeManager->getStorage('node')->load($node->id());
          }
          if (!$original instanceof NodeInterface || !$original->isDefaultRevision()) {
            $this->discardUnverifiedSaveText($node);
            return;
          }
          $original = $original->getUntranslated();
        }
        if (!$syncing) {
          // A later hook can abort the save before finish removes the snapshot.
          $updates = $this->updates;
          $saving = \WeakReference::create($node);
          $this->database->transactionManager()->addPostTransactionCallback(static function () use ($updates, $saving): void {
            $report = $saving->get();
            if ($report !== NULL) {
              unset($updates[$report]);
            }
          });
        }
        if ($original !== NULL && !$syncing) {
          $originalBody = AgentReportVisibility::bodyText($original);
          $submitted = $node->getUntranslated();
          $hasPrior = $proposal !== NULL || $check !== NULL || $duplicateProposal !== NULL || $duplicateCheck !== NULL
            || $this->proposals->hasStoredReason((int) $node->id());
          $category = $this->category($original);
          $categoryChanged = $category !== $this->category($submitted);
          if ($proposal !== NULL && $categoryChanged && $category === $proposal['source_category']) {
            $before = $this->categorySnapshot($category, $proposal['source_category_name']);
            $decision = $this->categoryActor($original, $proposal['city'], AgentAffiliation::offices($original));
          }
          $marked = !$hasPrior && $this->checkSave->publicationCity((int) $node->id()) !== NULL;
          if (!$hasPrior) {
            $unpublication = $marked && !$submitted->isPublished();
            $mayTrigger = $submitted->isPublished() && ($marked || !$original->isPublished());
            if (!$unpublication && (!$mayTrigger || $enabledCity === NULL)
              && !$this->proposals->hasFieldLine($nid, ProposalStore::CATEGORY_CAPABILITY)
              && !$this->proposals->hasFieldLine($nid, ProposalStore::DUPLICATE_CAPABILITY)) {
              return;
            }
          }
          if (($hasPrior || $marked) && (!$categoryChanged || $duplicateProposal !== NULL || $duplicateCheck !== NULL) && $original->isPublished()) {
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
          'enabled_city' => $enabledCity,
          'relationship' => $syncing,
        ];
      });
    }
    catch (\Throwable) {
      // A failed capture leaves the proposal open without affecting the save.
      if ($originalBody === NULL) {
        $this->discardUnverifiedSaveText($node);
      }
      else {
        $this->updates[$node] = ['failed_body' => $originalBody, 'relationship' => FALSE];
      }
      $this->signalSaveFailure($node, $proposal['id'] ?? NULL);
    }
  }

  /**
   * Records the tracked revision once SQL has assigned it.
   */
  #[Hook('node_insert', order: Order::First)]
  #[Hook('node_update', order: Order::First)]
  public function captureRevision(NodeInterface $node): void {
    try {
      if (isset($this->updates[$node])
        && !isset($this->updates[$node]['failed_body'])
        && $this->updates[$node]['relationship'] === _markaspot_group_is_syncing() && $node->getRevisionId()) {
        $this->updates[$node]['revision'] = (int) $node->getRevisionId();
      }
    }
    catch (\Throwable) {
      $update = $this->updates[$node] ?? NULL;
      unset($this->updates[$node]);
      $this->discardUnverifiedSaveText($node);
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
    $captureFailed = FALSE;
    $clearText = TRUE;
    try {
      // Group can re-save the same node object while changing a relationship.
      if (!isset($this->updates[$node]) || $this->updates[$node]['relationship'] !== _markaspot_group_is_syncing()) {
        return;
      }
      $update = $this->updates[$node];
      unset($this->updates[$node]);
      $captureFailed = isset($update['failed_body']);
      if (!$captureFailed && $update['revision'] === NULL) {
        $failed = TRUE;
        return;
      }

      $savepoint = $this->database->startTransaction();
      $storage = $this->entityTypeManager->getStorage('node');
      $nid = (int) $node->id();
      UncachedReads::run(function () use ($storage, $nid, $update, &$clearText): void {
        // A later product hook may still roll the report transaction back.
        $stored = $storage->load($nid);
        if (!$stored instanceof NodeInterface) {
          throw new \UnexpectedValueException('The saved default report could not be loaded.');
        }
        $report = $stored->getUntranslated();
        if (isset($update['failed_body'])) {
          $clearText = $update['failed_body'] !== AgentReportVisibility::bodyText($report);
          return;
        }
        $clearText = $update['original'] !== NULL
          && AgentReportVisibility::bodyText($update['original']) !== AgentReportVisibility::bodyText($report);
        $this->applySave($report, $update, $update['revision'], $clearText);
      });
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
      if ($failed || $captureFailed) {
        $this->discardUnverifiedSaveText($node, $clearText);
      }
      if ($failed && !$captureFailed) {
        $this->signalSaveFailure($node, $update['proposal'] ?? NULL, $update['revision'] ?? NULL);
      }
    }
  }

  /**
   * Retains a rejection's invalidation even if an agent event write failed.
   */
  #[Hook('node_update', order: Order::Last)]
  public function trackRejectionEdit(NodeInterface $node): void {
    if ($node->bundle() !== 'service_request' || !$node->isDefaultRevision() || _markaspot_group_is_syncing()) {
      return;
    }
    try {
      // The product save already holds the node row. Rejected rows are only
      // changed by a writer holding that row, so no city lock is required.
      $this->records->markRejectionsChanged((int) $node->id());
    }
    catch (\Throwable) {
      $this->signalSaveFailure($node, revision: (int) $node->getRevisionId());
    }
  }

  /**
   * Retains lost revision evidence for cron recovery of an open proposal.
   */
  #[Hook('node_revision_delete')]
  public function trackRevisionDeletion(NodeInterface $node): void {
    if ($node->bundle() === 'service_request') {
      try {
        $this->proposals->recordRevisionDeletion((int) $node->id(), (int) $node->getRevisionId());
      }
      catch (\Throwable) {
        $this->signalSaveFailure($node, revision: (int) $node->getRevisionId());
      }
    }
  }

  /**
   * Applies both sets of transitions under the report savepoint.
   *
   * @param \Drupal\node\NodeInterface $report
   *   The untranslated stored report after Group reconciles it.
   * @param CapturedSave $update
   *   The captured report save.
   * @param int $revision
   *   The outer revision responsible for the transition.
   * @param bool $savedTextChanged
   *   Whether the default body differs from the original.
   */
  private function applySave(NodeInterface $report, array $update, int $revision, bool $savedTextChanged): void {
    $nid = (int) $report->id();
    $original = $update['original'];
    $capability = ProposalStore::CATEGORY_CAPABILITY;
    $lineRevision = (int) $report->getRevisionId();
    $category = $this->category($report);
    $previousCategory = $original === NULL ? NULL : $this->category($original);
    $categoryChanged = $original !== NULL && $previousCategory !== $category;
    if ($original !== NULL && ($update['relationship'] || $this->proposals->hasFieldLine($nid, $capability))) {
      if ($categoryChanged || $savedTextChanged) {
        $this->proposals->hideFieldLines($nid, $capability);
      }
      else {
        $this->proposals->verifyFieldLines($nid, $capability, (int) $original->getRevisionId(), $lineRevision);
      }
    }
    if ($original !== NULL && ($update['relationship'] || $this->proposals->hasFieldLine($nid, ProposalStore::DUPLICATE_CAPABILITY))) {
      if ($savedTextChanged) {
        $this->proposals->hideFieldLines($nid, ProposalStore::DUPLICATE_CAPABILITY);
      }
      else {
        $this->proposals->verifyFieldLines($nid, ProposalStore::DUPLICATE_CAPABILITY, (int) $original->getRevisionId(), $lineRevision);
      }
    }
    if ($update['relationship']) {
      if ($savedTextChanged) {
        $this->records->clearResultText($nid);
      }
      return;
    }

    $published = $report->isPublished();
    $wasPublished = $original?->isPublished() ?? FALSE;
    $publicationCity = $wasPublished ? $this->checkSave->publicationCity($nid) : NULL;
    if (!$published && $wasPublished) {
      $this->checkSave->forgetPublication($nid);
    }
    $check = $original === NULL ? NULL : $this->records->latestCheckForSave($nid, $capability);
    $priorProposal = $original === NULL ? NULL : $this->proposals->findOpen($nid, $capability);
    $dupCheck = $original === NULL ? NULL : $this->records->latestCheckForSave($nid, ProposalStore::DUPLICATE_CAPABILITY);
    $priorDupProposal = $original === NULL ? NULL : $this->proposals->findOpen($nid, ProposalStore::DUPLICATE_CAPABILITY);
    $hasPrior = $original !== NULL
      && ($priorProposal !== NULL || $check !== NULL || $priorDupProposal !== NULL || $dupCheck !== NULL || $this->proposals->hasStoredReason($nid));
    if (($original === NULL && !$published) || (!$hasPrior && $update['enabled_city'] === NULL)) {
      return;
    }
    $publication = $published && !$wasPublished;
    $mayTrigger = $published && ($publication || $publicationCity !== NULL);
    // Category changes outrank visibility for category-only work, but duplicate
    // checks/proposals still need fresh visibility and body verification.
    $hasDuplicateWork = $priorDupProposal !== NULL || $dupCheck !== NULL;
    $scope = $categoryChanged && !$mayTrigger && !$hasDuplicateWork
      ? ['city' => NULL, 'reason' => NULL, 'body_denied' => FALSE]
      : $this->visibility->assessSavedReport($report);
    $city = $scope['city'];
    $status = $report->hasField('field_status') ? (int) $report->get('field_status')->target_id : 0;
    $closed = $this->visibility->isClosedStatus($status);
    $markedHere = $publicationCity !== NULL && $publicationCity === $city;
    $lostVisibility = $scope['reason'] !== NULL
      && ($update['visible'] || ($markedHere && ($check['reason'] ?? NULL) !== Cause::NotPublic->value));
    $model = $city !== NULL && $city === $update['enabled_city'] && $published && ($mayTrigger || $hasPrior)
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
        else {
          $bodyHash = hash('sha256', $text);
          if ($check !== NULL && !$check['superseded'] && $check['fingerprint'] !== AgentCheckSave::UNREAD_TEXT) {
            $textChanged = !hash_equals($check['fingerprint'], $bodyHash);
          }
          if (!$textChanged && $dupCheck !== NULL && !$dupCheck['superseded'] && $dupCheck['fingerprint'] !== AgentCheckSave::UNREAD_TEXT) {
            $textChanged = !hash_equals($dupCheck['fingerprint'], $bodyHash);
          }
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
    $officesBefore = $original === NULL ? [] : AgentAffiliation::offices($original);
    $officesAfter = AgentAffiliation::offices($report);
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

    // Schedule or supersede duplicate checks alongside category checks.
    $dupInput = $model !== NULL && $city !== NULL && $trigger !== NULL && !$closed && $text !== NULL && !$notPublic
      && $this->loops->find(ProposalStore::DUPLICATE_CAPABILITY) !== NULL
      && $this->candidates->hasCandidates($report, $city)
      ? $this->checkSave->input($report, $city, $trigger, $model, $category, $status, $officesAfter, $text, ProposalStore::DUPLICATE_CAPABILITY)
      : NULL;
    if ($dupCheck !== NULL && !$dupCheck['superseded']
      && !($dupInput !== NULL && $dupCheck['pending'] && $dupCheck['city'] === $city)) {
      $dupCause = $this->staleCause($dupCheck['city'], $city, $published, $lostVisibility, $closed, $textChanged);
      if ($dupCause !== NULL) {
        $this->records->supersedeCheck($dupCheck['id'], $dupCause, $path, $officesBefore, $revision, $officesAfter);
      }
    }
    if ($dupInput !== NULL) {
      $this->records->createOrReplaceCheck($dupInput, $path, $officesBefore);
    }

    // Inaccessible text or removed photos cannot keep earlier sentences valid.
    $mediaRemoved = $original !== NULL && array_diff(self::mediaIds($original), self::mediaIds($report)) !== [];
    if ($hasPrior && ($savedTextChanged || $textChanged || $mediaRemoved || $text === NULL || !$update['visible'])) {
      $verified = !$savedTextChanged && !$mediaRemoved && !$update['visible'] && $text !== NULL ? hash('sha256', $text) : NULL;
      $this->records->clearResultText($nid, $verified);
    }

    // Resolve any open duplicate proposal on save (closure or stale basis).
    $this->resolveDuplicateProposalOnSave(
      $report, $original, $city, $published, $lostVisibility, $closed, $textChanged,
      $path, $officesBefore, $officesAfter, $revision, $lineRevision,
    );

    // Take the proposal row after any check locks. Read it again in case a
    // hook in this save wrote a proposal on the same connection.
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
        officesAfter: $officesAfter, before: $before, lineRevision: $lineRevision,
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
        lineRevision: $lineRevision,
      );
    }
  }

  /**
   * Resolves an open duplicate proposal when the report is closed or changed.
   *
   * @param \Drupal\node\NodeInterface $report
   *   The saved report.
   * @param \Drupal\node\NodeInterface|null $original
   *   The report before the save.
   * @param int|null $city
   *   The current root city.
   * @param bool $published
   *   Whether the saved report is published.
   * @param bool $lostVisibility
   *   Whether anonymous visibility was lost.
   * @param bool $closed
   *   Whether the saved report has a closed status.
   * @param bool $textChanged
   *   Whether the body changed.
   * @param \Drupal\markaspot_agent\Enum\SystemPath $path
   *   The system path performing the save.
   * @param list<int> $officesBefore
   *   Offices before the save.
   * @param list<int> $officesAfter
   *   Offices after the save.
   * @param int $revision
   *   The saving revision ID.
   * @param int $lineRevision
   *   The default revision ID for field lines.
   */
  private function resolveDuplicateProposalOnSave(
    NodeInterface $report,
    ?NodeInterface $original,
    ?int $city,
    bool $published,
    bool $lostVisibility,
    bool $closed,
    bool $textChanged,
    SystemPath $path,
    array $officesBefore,
    array $officesAfter,
    int $revision,
    int $lineRevision,
  ): void {
    $proposal = $this->proposals->findOpen((int) $report->id(), ProposalStore::DUPLICATE_CAPABILITY, lock: TRUE);
    if ($proposal === NULL || $original === NULL) {
      return;
    }
    if ($closed) {
      $kept = class_exists(DuplicateNotification::class) ? DuplicateNotification::keptReport($report) : NULL;
      if ($kept instanceof NodeInterface && (int) $kept->id() === $proposal['target_nid']) {
        $actor = $this->categoryActor($original, $proposal['city'], $officesBefore);
        if ($actor->kind === ActorKind::Person) {
          $targetNumber = $proposal['target_report_number'] ?? (string) $kept->id();
          $this->records->decideProposal(
            $proposal['id'], ProposalEnd::Accepted, $actor, $officesBefore,
            after: new ValueSnapshot((int) $kept->id(), '#' . ltrim($targetNumber, '#')),
            revision: $revision, officesAfter: $officesAfter, lineRevision: $lineRevision,
          );
          return;
        }
      }
    }
    $cause = $this->staleCause($proposal['city'], $city, $published, $lostVisibility, $closed, $textChanged);
    if ($cause !== NULL) {
      $cityMove = $cause === Cause::DifferentCity && $city !== NULL;
      $this->records->decideProposal(
        $proposal['id'], ProposalEnd::Obsolete, new EventActor(ActorKind::System, path: $path), $officesBefore,
        cause: $cause, after: $cityMove ? $this->citySnapshot($city) : NULL, revision: $revision,
        officesAfter: $officesAfter, before: $cityMove ? $this->citySnapshot($proposal['city']) : NULL,
        lineRevision: $lineRevision,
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
   * Removes all agent records and participation bookkeeping with the report.
   */
  #[Hook('node_delete')]
  public function deleteReport(NodeInterface $node): void {
    if ($node->bundle() === 'service_request') {
      $this->cleanupReport((int) $node->id());
    }
  }

  /**
   * Clears derived text on reports when a published photo loses visibility.
   */
  #[Hook('media_update')]
  public function updateMedia(EntityInterface $media): void {
    if (!$media instanceof MediaInterface || !$media->isDefaultRevision()) {
      return;
    }
    $original = $media->getOriginal();
    if (!$original instanceof MediaInterface) {
      return;
    }
    $media = $media->getUntranslated();
    $original = $original->getUntranslated();
    if (!$original->isPublished()) {
      return;
    }
    $metadataChanged = $media->hasField('field_ai_metadata')
      && $original->hasField('field_ai_metadata')
      && (string) $original->get('field_ai_metadata')->value !== (string) $media->get('field_ai_metadata')->value;
    $altChanged = self::mediaAlt($original) !== self::mediaAlt($media);
    if (!$media->isPublished() || AgentReportVisibility::mediaHasPrivacyHold($media) || $metadataChanged || $altChanged) {
      $this->clearReferencingMediaReports((int) $media->id());
    }
  }

  /**
   * Clears derived text on reports when an attached photo is deleted.
   */
  #[Hook('media_delete')]
  public function deleteMedia(EntityInterface $media): void {
    if ($media instanceof MediaInterface) {
      $this->clearReferencingMediaReports((int) $media->id());
    }
  }

  /**
   * Erases derived agent text on reports referencing a changed/deleted photo.
   */
  private function clearReferencingMediaReports(int $mediaId): void {
    if ($mediaId <= 0 || !$this->database->schema()->tableExists('node__field_request_media')) {
      return;
    }
    $savepoint = NULL;
    try {
      $savepoint = $this->database->startTransaction();
      $reportIds = $this->database->select('node__field_request_media', 'm')
        ->fields('m', ['entity_id'])
        ->condition('m.bundle', 'service_request')
        ->condition('m.deleted', 0)
        ->condition('m.field_request_media_target_id', $mediaId)
        ->distinct()
        ->orderBy('m.entity_id')
        ->execute()
        ->fetchCol();
      foreach ($reportIds as $nid) {
        $this->records->clearResultText((int) $nid);
      }
      $savepoint->commitOrRelease();
    }
    catch (\Throwable) {
      $this->rollBackSavepoint($savepoint);
    }
  }

  /**
   * Returns attached media target IDs when field_request_media is a reference.
   *
   * @return list<int>
   *   Media entity IDs attached to the report.
   */
  private static function mediaIds(NodeInterface $report): array {
    if (!$report->hasField('field_request_media')) {
      return [];
    }
    $field = $report->get('field_request_media');
    if (!$field instanceof EntityReferenceFieldItemListInterface || $field->isEmpty()) {
      return [];
    }
    return array_values(array_map('intval', array_filter(array_column($field->getValue(), 'target_id'))));
  }

  /**
   * Returns the first image alt text on a media item, if present.
   */
  private static function mediaAlt(MediaInterface $media): string {
    if (!$media->hasField('field_media_image') || $media->get('field_media_image')->isEmpty()) {
      return '';
    }
    $item = $media->get('field_media_image')->first();
    if ($item === NULL || $item->getDataDefinition()->getPropertyDefinition('alt') === NULL) {
      return '';
    }
    return (string) ($item->get('alt')->getValue() ?? '');
  }

  /**
   * Retries cleanup for reports whose deletion committed without it.
   */
  #[Hook('cron', order: Order::Last)]
  public function cleanupDeletedReports(): void {
    foreach ($this->records->orphanedReports() as $nid) {
      $this->cleanupReport($nid);
    }
  }

  /**
   * Keeps cleanup atomic and isolates failure from the product transaction.
   */
  private function cleanupReport(int $nid): void {
    $savepoint = NULL;
    try {
      $savepoint = $this->database->startTransaction();
      $this->records->deleteReport($nid);
      $this->checkSave->forgetPublication($nid);
      $savepoint->commitOrRelease();
    }
    catch (\Throwable) {
      $this->rollBackSavepoint($savepoint);
      try {
        $this->logger->warning('markaspot_agent.report_cleanup_failed');
      }
      catch (\Throwable) {
        // The logger must not interrupt report deletion either.
      }
    }
  }

  /**
   * Logs one save failure signal using only fixed text and identifiers.
   */
  private function signalSaveFailure(NodeInterface $node, ?int $proposal = NULL, ?int $revision = NULL): void {
    $this->signals->saveStepFailed((int) $node->id(), $proposal ?? 0, $revision ?? 0);
  }

  /**
   * Erases stale text and hides field lines after a failed agent save step.
   */
  private function discardUnverifiedSaveText(NodeInterface $node, bool $clearText = TRUE): void {
    if ($node->isNew() || $node->bundle() !== 'service_request' || !$node->isDefaultRevision()) {
      return;
    }
    $nid = (int) $node->id();
    if ($clearText) {
      try {
        $this->records->withReportLock($nid, fn () => $this->records->clearResultText($nid));
      }
      catch (\Throwable) {
        // Still hide the field lines if the text could not be cleared.
      }
    }
    try {
      foreach (ProposalStore::CAPABILITIES as $capability) {
        $this->proposals->hideFieldLines($nid, $capability);
      }
    }
    catch (\Throwable) {
      // Product saves must succeed independently of the agent's writes.
    }
  }

  /**
   * Revalidates open proposals and reconciles unverified ended lines.
   */
  #[Hook('cron')]
  public function revalidateProposals(): void {
    try {
      /** @var \Drupal\node\NodeStorageInterface $storage */
      $storage = $this->entityTypeManager->getStorage('node');
      $seen = [];
      foreach (ProposalStore::CAPABILITIES as $capability) {
        foreach ($this->proposals->recoveryCandidates($capability) as $nid) {
          if (isset($seen[$nid])) {
            continue;
          }
          $seen[$nid] = TRUE;
          $transaction = NULL;
          try {
            $transaction = $this->database->startTransaction();
            UncachedReads::run(fn () => $this->recoverReport($nid, $storage));
            $transaction->commitOrRelease();
            $transaction = NULL;
          }
          catch (\Throwable) {
            if (!$this->rollBackSavepoint($transaction)) {
              // A failed rollback leaves the connection's state uncertain.
              return;
            }
          }
        }
      }
    }
    catch (\Throwable) {
      // Setup and candidate enumeration must not interrupt other cron hooks.
    }
  }

  /**
   * Reconciles lines and checks open proposals under the report's row lock.
   */
  private function recoverReport(int $nid, NodeStorageInterface $storage): void {
    if (!$this->records->lockReport($nid)) {
      return;
    }
    $open = [];
    $cities = [];
    foreach (ProposalStore::CAPABILITIES as $capability) {
      $proposal = $this->proposals->findOpen($nid, $capability);
      if ($proposal !== NULL) {
        $open[$capability] = $proposal;
        $cities[] = $proposal['city'];
      }
    }
    // For ended-only reports there is no city work to lock. Otherwise keep
    // the same report, city, proposal lock order as a normal save.
    if ($cities !== []) {
      $this->settings->lockWorkCities(...array_values(array_unique($cities)));
    }
    $revision = $this->proposals->defaultRevision($nid);
    foreach (ProposalStore::CAPABILITIES as $capability) {
      if ($this->proposals->hasFieldLine($nid, $capability, $revision)) {
        $basis = $this->proposals->defaultLineBasis($nid);
        $this->records->clearResultText($nid, $basis['fingerprint'] ?? NULL);
        $this->proposals->hideFieldLines($nid, $capability, $revision);
      }
    }
    foreach (array_keys($open) as $capability) {
      $this->recoverOpenProposal($nid, $capability, $storage);
    }
  }

  /**
   * Revalidates a single capability's open proposal under existing locks.
   */
  private function recoverOpenProposal(int $nid, string $capability, NodeStorageInterface $storage): void {
    $proposal = $this->proposals->findOpen($nid, $capability, lock: TRUE);
    if ($proposal === NULL) {
      return;
    }
    $city = $proposal['city'];
    $current = $this->visibility->assessProposalContext([$nid], $city)[$nid];
    $stored = $current['report'];
    // Report deletion removes the proposal with the report.
    if ($stored === NULL) {
      return;
    }
    $cause = $this->validity->invalidCause($stored, $city, $proposal, $current['reason']);
    if ($cause === NULL) {
      return;
    }
    if ($proposal['text_fingerprint'] !== hash('sha256', AgentReportVisibility::bodyText($stored))) {
      $this->records->clearResultText($nid);
    }
    $lineRevision = (int) $stored->getRevisionId();
    $actor = new EventActor(ActorKind::System, path: SystemPath::Cron);
    if ($cause !== Cause::LateCategoryChange) {
      $end = ProposalEnd::Withdrawn->allowsCause($cause) ? ProposalEnd::Withdrawn : ProposalEnd::Obsolete;
      $moved = $cause === Cause::DifferentCity && $current['city'] !== NULL;
      $this->records->decideProposal(
        $proposal['id'], $end, $actor, AgentAffiliation::offices($stored), cause: $cause,
        before: $moved ? $this->citySnapshot($city) : NULL,
        after: $moved ? $this->citySnapshot($current['city']) : NULL,
        lineRevision: $lineRevision,
      );
      return;
    }
    [$before, $after] = $this->recovery->retainedCategoryChange($storage, $stored, $proposal);
    if ($after === NULL) {
      return;
    }
    $attributed = $before === NULL || $after !== $stored
      ? NULL
      : $this->recovery->categoryChangeRevision($stored, $proposal['source_revision']);
    $this->records->decideProposal(
      $proposal['id'], ProposalEnd::Obsolete, $actor,
      $before === NULL ? NULL : AgentAffiliation::offices($before),
      cause: Cause::LateCategoryChange, after: $this->categorySnapshot($this->category($after)),
      revision: $attributed, officesAfter: AgentAffiliation::offices($after),
      before: $this->categorySnapshot($proposal['source_category'], $proposal['source_category_name']),
      lineRevision: $lineRevision,
    );
  }

  /**
   * Guards rollback and transaction destruction.
   */
  private function rollBackSavepoint(?Transaction &$transaction): bool {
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

}
