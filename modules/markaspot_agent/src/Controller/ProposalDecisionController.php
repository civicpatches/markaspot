<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Controller;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\markaspot_agent\AgentAffiliation;
use Drupal\markaspot_agent\AgentDashboardAccess;
use Drupal\markaspot_agent\AgentRecords;
use Drupal\markaspot_agent\AgentReportVisibility;
use Drupal\markaspot_agent\AgentSettings;
use Drupal\markaspot_agent\Cache\UncachedReads;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\DecisionRefusal;
use Drupal\markaspot_agent\Enum\ProposalEnd;
use Drupal\markaspot_agent\Enum\SystemPath;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\ProposalValidityInterface;
use Drupal\markaspot_agent\Record\ValueSnapshot;
use Drupal\markaspot_agent\SaveActor;
use Drupal\markaspot_dashboard\Service\DuplicateCloser;
use Drupal\node\NodeInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Performs scoped proposal decisions for the dashboard's cookie session.
 */
final class ProposalDecisionController implements EventSubscriberInterface {

  /**
   * Constructs the decision controller.
   */
  public function __construct(
    private readonly SaveActor $actor,
    private readonly ProposalStore $proposals,
    private readonly AgentRecords $records,
    private readonly AgentReportVisibility $visibility,
    private readonly AgentSettings $settings,
    private readonly ProposalValidityInterface $validity,
    private readonly AgentAffiliation $affiliation,
    private readonly AgentDashboardAccess $access,
    private readonly EntityTypeManagerInterface $entities,
    private readonly Connection $database,
    private readonly LockBackendInterface $lock,
    private readonly ?DuplicateCloser $duplicateCloser = NULL,
  ) {}

  /**
   * Ends the proposal without saving the report.
   */
  public function reject(string $city, string $proposal): JsonResponse {
    return $this->decide($city, $proposal, FALSE);
  }

  /**
   * Restores the same proposal if the rejection can still be undone.
   */
  public function undo(string $city, string $proposal): JsonResponse {
    return $this->decide($city, $proposal, TRUE);
  }

  /**
   * Confirms a duplicate proposal through the shared duplicate close path.
   */
  public function confirm(string $city, string $proposal, Request $request): JsonResponse {
    $account = $this->actor->identify();
    if ($account instanceof SystemPath) {
      return new JsonResponse(['error' => 'forbidden'], 403);
    }

    // Validate request JSON shape before any proposal lookup so malformed
    // bodies cannot probe proposal existence across cities or capabilities.
    $rawContent = trim($request->getContent());
    $body = $rawContent === '' ? [] : json_decode($rawContent, TRUE);
    if (!is_array($body)) {
      return new JsonResponse(['error' => 'invalid_request'], 400);
    }
    $requestedKeep = array_key_exists('keep_nid', $body) ? filter_var($body['keep_nid'], FILTER_VALIDATE_INT) : NULL;
    $requestedClose = array_key_exists('close_nid', $body) ? filter_var($body['close_nid'], FILTER_VALIDATE_INT) : NULL;
    if ($requestedKeep === FALSE || $requestedClose === FALSE) {
      return new JsonResponse(['error' => 'invalid_request'], 400);
    }

    $root = filter_var($city, FILTER_VALIDATE_INT);
    $id = filter_var($proposal, FILTER_VALIDATE_INT);
    $binding = $id === FALSE ? NULL : $this->proposals->decisionInput($id);
    if ($root === FALSE || $id === FALSE || $binding === NULL || $binding['city'] !== $root
      || $binding['capability'] !== ProposalStore::DUPLICATE_CAPABILITY
      || $binding['target_nid'] === NULL) {
      return new JsonResponse(['error' => 'not_found'], 404);
    }

    $nid = $binding['report'];
    $targetNid = $binding['target_nid'];
    $keepNid = min($nid, $targetNid);
    $closeNid = max($nid, $targetNid);

    // Authorize before checking service availability, comparing node IDs, or
    // taking the shared duplicate review lock.
    $authorized = UncachedReads::run(function () use ($nid, $targetNid, $keepNid, $root, $account): bool {
      $assessed = $this->visibility->assessProposalContext([$nid, $targetNid], $root);
      $report = $assessed[$nid]['report'] ?? NULL;
      $targetNode = $assessed[$targetNid]['report'] ?? NULL;
      if ($report === NULL || $targetNode === NULL
        || $assessed[$nid]['city'] !== $root || $assessed[$targetNid]['city'] !== $root) {
        return FALSE;
      }
      $keepNode = $keepNid === $nid ? $report : $targetNode;
      $closeNode = $keepNid === $nid ? $targetNode : $report;
      return $this->access->canReadDuplicateCard($account, $report, $targetNode, $root)
        && $this->access->canConfirmDuplicate($account, $closeNode, $keepNode, $root);
    });
    if (!$authorized) {
      return new JsonResponse(['error' => 'not_found'], 404);
    }
    $duplicateCloser = $this->duplicateCloser;
    if ($duplicateCloser === NULL) {
      return new JsonResponse(['reason' => 'unavailable'], 409);
    }

    $lockName = 'markaspot_duplicate_review_node:' . $closeNid;
    if (!$this->lock->acquire($lockName, 300.0)) {
      return new JsonResponse(['reason' => 'in_progress'], 409);
    }
    try {
      $transaction = $this->database->startTransaction();
      try {
        // Perform locked validation and authorization reads without touching
        // shared caches, then run entity saves outside UncachedReads so Drupal
        // evicts cache_entity and invalidates cache tags normally.
        $prepared = UncachedReads::run(function () use ($root, $id, $nid, $targetNid, $keepNid, $closeNid, $requestedKeep, $requestedClose, $account, $duplicateCloser): JsonResponse|array {
          // Always lock node rows in ascending ID order to avoid deadlocks.
          if (!$this->records->lockReport($keepNid) || !$this->records->lockReport($closeNid)) {
            return new JsonResponse(['error' => 'not_found'], 404);
          }
          $this->settings->lockWorkCities($root);
          $input = $this->proposals->decisionInput($id, lock: TRUE);
          if ($input === NULL || $input['city'] !== $root || $input['capability'] !== ProposalStore::DUPLICATE_CAPABILITY || $input['target_nid'] !== $targetNid) {
            return new JsonResponse(['error' => 'not_found'], 404);
          }
          $assessed = $this->visibility->assessProposalContext([$nid, $targetNid], $root);
          $report = $assessed[$nid]['report'] ?? NULL;
          $targetNode = $assessed[$targetNid]['report'] ?? NULL;
          if ($report === NULL || $targetNode === NULL
            || $assessed[$nid]['city'] !== $root || $assessed[$targetNid]['city'] !== $root) {
            return new JsonResponse(['error' => 'not_found'], 404);
          }
          $keepNode = $keepNid === $nid ? $report : $targetNode;
          $closeNode = $closeNid === $nid ? $report : $targetNode;
          if (!$this->access->canReadDuplicateCard($account, $report, $targetNode, $root)
            || !$this->access->canConfirmDuplicate($account, $closeNode, $keepNode, $root)) {
            return new JsonResponse(['error' => 'not_found'], 404);
          }
          if (($requestedKeep !== NULL && $requestedKeep !== $keepNid)
            || ($requestedClose !== NULL && $requestedClose !== $closeNid)) {
            return $this->conflict(DecisionRefusal::ReportChanged);
          }
          $refusal = match (TRUE) {
            !$input['open'] => DecisionRefusal::NotOpen,
            default => $this->validityRefusal($this->validity->invalidCause($report, $root, $input, $assessed[$nid]['reason'])),
          };
          if ($refusal !== NULL) {
            return $this->conflict($refusal);
          }
          $closedTid = $duplicateCloser->resolveClosedStatusTid($closeNode);
          if ($closedTid === NULL) {
            return new JsonResponse(['reason' => 'no_closed_status'], 409);
          }
          if ($duplicateCloser->isAlreadyClosedAsDuplicate($closeNode, $closedTid)) {
            return $this->conflict(DecisionRefusal::ReportClosed);
          }

          $offices = AgentAffiliation::offices($report);
          $actor = $this->affiliation->capture($account, $report, $root, $offices);
          return [
            'report' => $report,
            'targetNode' => $targetNode,
            'keepNode' => $keepNode,
            'closeNode' => $closeNode,
            'closedTid' => $closedTid,
            'offices' => $offices,
            'actor' => $actor,
            'distance_meters' => $input['distance_meters'],
          ];
        });
        if ($prepared instanceof JsonResponse) {
          return $prepared;
        }

        $report = $prepared['report'];
        $targetNode = $prepared['targetNode'];
        $keepNode = $prepared['keepNode'];
        $closeNode = $prepared['closeNode'];
        $closedTid = $prepared['closedTid'];
        $targetNumber = $duplicateCloser->serviceRequestId($targetNode);
        $decided = $this->records->decideProposal(
          $id,
          ProposalEnd::Accepted,
          $prepared['actor'],
          $prepared['offices'],
          after: new ValueSnapshot($targetNid, '#' . ltrim($targetNumber, '#')),
          lineRevision: (int) $report->getRevisionId(),
        );
        if (!$decided) {
          return $this->conflict(DecisionRefusal::NotOpen);
        }

        $duplicateCloser->recordConfirmedMatch($keepNid, $closeNid, (int) $account->id(), $prepared['distance_meters']);
        $duplicateCloser->confirmDuplicate($closeNode, $keepNode, $closedTid);
        $transaction->commitOrRelease();

        return new JsonResponse([
          'proposal' => $id,
          'state' => ProposalEnd::Accepted->value,
          'kept' => [
            'nid' => $keepNid,
            'request_id' => $duplicateCloser->serviceRequestId($keepNode),
          ],
          'closed' => [
            'nid' => $closeNid,
            'request_id' => $duplicateCloser->serviceRequestId($closeNode),
          ],
        ]);
      }
      catch (\Throwable $exception) {
        $transaction->rollBack();
        $this->entities->getStorage('node')->resetCache([$keepNid, $closeNid]);
        throw $exception;
      }
    }
    finally {
      $this->lock->release($lockName);
    }
  }

  /**
   * Applies identity, city and product access before exposing a conflict.
   */
  private function decide(string $city, string $proposal, bool $undo): JsonResponse {
    $account = $this->actor->identify();
    if ($account instanceof SystemPath) {
      return new JsonResponse(['error' => 'forbidden'], 403);
    }
    $root = filter_var($city, FILTER_VALIDATE_INT);
    $id = filter_var($proposal, FILTER_VALIDATE_INT);
    $binding = $id === FALSE ? NULL : $this->proposals->decisionInput($id);
    if ($root === FALSE || $id === FALSE || $binding === NULL || $binding['city'] !== $root) {
      return new JsonResponse(['error' => 'not_found'], 404);
    }

    $nid = $binding['report'];
    return $this->records->withReportLock($nid, function () use ($root, $id, $nid, $account, $undo): JsonResponse {
      // The node row came first. Lock operator enablement before proposal
      // state so a disablement cannot miss a concurrent reopening.
      $enabled = $this->settings->lockWorkCities($root)[$root];
      $input = $this->proposals->decisionInput($id, lock: TRUE);
      $current = $this->visibility->assessProposalContext([$nid], $root)[$nid];
      $report = $current['report'];
      if ($input === NULL || $report === NULL || $current['city'] !== $root) {
        return new JsonResponse(['error' => 'not_found'], 404);
      }
      if ($input['capability'] === ProposalStore::DUPLICATE_CAPABILITY) {
        $targetNode = $input['target_nid'] !== NULL ? $this->entities->getStorage('node')->load($input['target_nid']) : NULL;
        $canAccess = $targetNode instanceof NodeInterface
          ? $this->access->canReadDuplicateCard($account, $report, $targetNode, $root)
          : (!$this->access->isRestrictedContractor($account) && $this->access->canReadCard($account, $report, $root));
        if (!$canAccess) {
          return new JsonResponse(['error' => 'not_found'], 404);
        }
      }
      elseif (!$this->access->canReadCard($account, $report, $root)) {
        return new JsonResponse(['error' => 'not_found'], 404);
      }

      $saveState = $this->proposals->reportSaveState($nid);
      if ($undo) {
        $refusal = match (TRUE) {
          $input['end'] !== ProposalEnd::Rejected->value => DecisionRefusal::NotRejected,
          $input['actor'] !== NULL && $input['actor'] !== (int) $account->id() => DecisionRefusal::NotRejectingActor,
          $input['changed'] || $saveState === NULL || $input['rejection'] !== $saveState => DecisionRefusal::ReportChanged,
          $input['actor'] === NULL => DecisionRefusal::NotRejectingActor,
          !$enabled => DecisionRefusal::CityDisabled,
          default => $this->validityRefusal($this->validity->invalidCause($report, $root, $input, $current['reason'], undo: TRUE)),
        };
        if ($refusal === NULL && $this->proposals->findOpen($nid, $input['capability']) !== NULL) {
          $refusal = DecisionRefusal::AnotherProposalOpen;
        }
      }
      else {
        $refusal = match (TRUE) {
          !$input['open'] => DecisionRefusal::NotOpen,
          $saveState === NULL => DecisionRefusal::ReportChanged,
          default => $this->validityRefusal($this->validity->invalidCause($report, $root, $input, $current['reason'])),
        };
      }

      if ($refusal !== NULL) {
        return $this->conflict($refusal);
      }
      $offices = AgentAffiliation::offices($report);
      $actor = $this->affiliation->capture($account, $report, $root, $offices);
      $changed = $undo
        ? $this->records->undoRejection($id, $actor, $offices)
        : $this->records->decideProposal($id, ProposalEnd::Rejected, $actor, $offices, rejection: $saveState);
      if (!$changed) {
        return $this->conflict($undo ? DecisionRefusal::NotRejected : DecisionRefusal::NotOpen);
      }

      return new JsonResponse(['proposal' => $id, 'state' => $undo ? 'open' : ProposalEnd::Rejected->value]);
    });
  }

  /**
   * Maps revalidation causes to the smaller decision refusal vocabulary.
   */
  private function validityRefusal(?Cause $cause): ?DecisionRefusal {
    return match ($cause) {
      NULL => NULL,
      Cause::TextChanged, Cause::LateCategoryChange => DecisionRefusal::ReportChanged,
      Cause::ReportClosed => DecisionRefusal::ReportClosed,
      Cause::TargetWithoutOffice, Cause::TargetUnavailable => DecisionRefusal::TargetNotProposable,
      default => DecisionRefusal::ReportNotVisible,
    };
  }

  /**
   * Returns a conflict with one reason code.
   */
  private function conflict(DecisionRefusal $refusal): JsonResponse {
    return new JsonResponse(['reason' => $refusal->value], 409);
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      KernelEvents::EXCEPTION => ['accessDenied', 70],
      KernelEvents::RESPONSE => ['preventStorage', -10],
    ];
  }

  /**
   * Returns JSON when access fails before the controller receives the request.
   */
  public function accessDenied(ExceptionEvent $event): void {
    if ($event->getThrowable() instanceof AccessDeniedHttpException && self::isDecisionRequest($event->getRequest())) {
      $event->setResponse(new JsonResponse(['error' => 'forbidden'], 403));
    }
  }

  /**
   * Marks the decision response private, including access-check failures.
   */
  public function preventStorage(ResponseEvent $event): void {
    if (self::isDecisionRequest($event->getRequest())) {
      $event->getResponse()->headers->set('Cache-Control', 'private, no-store');
    }
  }

  /**
   * Identifies the matched decision route, including on routing access denial.
   */
  private static function isDecisionRequest(Request $request): bool {
    return in_array($request->attributes->get('_route'), [
      'markaspot_agent.proposal_reject',
      'markaspot_agent.proposal_undo',
      'markaspot_agent.proposal_confirm',
    ], TRUE);
  }

}
