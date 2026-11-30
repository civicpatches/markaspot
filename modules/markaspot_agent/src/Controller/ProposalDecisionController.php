<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Controller;

use Drupal\markaspot_agent\AgentAffiliation;
use Drupal\markaspot_agent\AgentRecords;
use Drupal\markaspot_agent\AgentReportVisibility;
use Drupal\markaspot_agent\AgentSettings;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\DecisionRefusal;
use Drupal\markaspot_agent\Enum\ProposalEnd;
use Drupal\markaspot_agent\Enum\SystemPath;
use Drupal\markaspot_agent\ProposalRevisionHistory;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\ProposalValidityInterface;
use Drupal\markaspot_agent\ReportProposalEligibility;
use Drupal\markaspot_agent\SaveActor;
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
    private readonly ProposalRevisionHistory $history,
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
      if (!ReportProposalEligibility::canDecide($report, $account)) {
        return new JsonResponse(['error' => 'forbidden'], 403);
      }

      if ($undo) {
        $refusal = match (TRUE) {
          $input['end'] !== ProposalEnd::Rejected->value => DecisionRefusal::NotRejected,
          $input['actor'] !== (int) $account->id() => DecisionRefusal::NotRejectingActor,
          $input['changed'] => DecisionRefusal::ReportChanged,
          !$enabled => DecisionRefusal::CityDisabled,
          default => $this->validityRefusal($this->validity->invalidCause($report, $root, $input, $current['reason'], undo: TRUE)),
        };
        if ($refusal === NULL) {
          $refusal = match (TRUE) {
            !$this->history->retainsRejectionBasis($report, $input['rejection'], $input['ended_at']) => DecisionRefusal::ReportChanged,
            $this->proposals->findOpen($nid, ProposalStore::CATEGORY_CAPABILITY) !== NULL => DecisionRefusal::AnotherProposalOpen,
            default => NULL,
          };
        }
      }
      else {
        $refusal = !$input['open'] ? DecisionRefusal::NotOpen
          : $this->validityRefusal($this->validity->invalidCause($report, $root, $input, $current['reason']));
      }

      if ($refusal !== NULL) {
        return $this->conflict($refusal);
      }
      $offices = AgentAffiliation::offices($report);
      $actor = $this->affiliation->capture($account, $report, $root, $offices);
      $changed = $undo
        ? $this->records->undoRejection($id, $actor, $offices)
        : $this->records->decideProposal($id, ProposalEnd::Rejected, $actor, $offices, rejection: ProposalRevisionHistory::rejectionBasis($report));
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
    ], TRUE);
  }

}
