<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Controller;

use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\group\Entity\GroupInterface;
use Drupal\markaspot_agent\AgentDashboardAccess;
use Drupal\markaspot_agent\AgentReportVisibility;
use Drupal\markaspot_agent\Cache\UncachedReads;
use Drupal\markaspot_agent\Enum\ActorKind;
use Drupal\markaspot_agent\Enum\Affiliation;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\ProposalEnd;
use Drupal\markaspot_agent\Enum\SystemPath;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\ProposalValidityInterface;
use Drupal\markaspot_agent\Record\DashboardProposalPayload;
use Drupal\markaspot_agent\SaveActor;
use Drupal\markaspot_group\Service\CategoryRouting;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Delivers the authorized proposal projection for one dashboard report.
 *
 * @phpstan-import-type DashboardProposal from \Drupal\markaspot_agent\ProposalStore
 * @phpstan-import-type Consequence from \Drupal\markaspot_agent\Record\DashboardProposalPayload
 */
final class ReportProposalController implements EventSubscriberInterface {

  private const ROUTE = 'markaspot_agent.report_proposal';

  /**
   * Constructs the per-report read controller.
   */
  public function __construct(
    private readonly SaveActor $actor,
    private readonly EntityTypeManagerInterface $entities,
    private readonly AgentReportVisibility $visibility,
    private readonly ProposalStore $proposals,
    private readonly ProposalValidityInterface $validity,
    private readonly AgentDashboardAccess $access,
    private readonly CategoryRouting $routing,
  ) {}

  /**
   * Returns a private card, field line or empty document.
   */
  public function read(string $city, string $uuid): JsonResponse {
    $account = $this->actor->identify();
    if ($account instanceof SystemPath) {
      return new JsonResponse(['error' => 'forbidden'], 403);
    }
    $root = filter_var($city, FILTER_VALIDATE_INT);
    if ($root === FALSE || !Uuid::isValid($uuid)) {
      return new JsonResponse(['error' => 'not_found'], 404);
    }
    $payload = UncachedReads::run(fn () => $this->projectReport($root, $uuid, $account));
    return $payload === NULL
      ? new JsonResponse(['error' => 'not_found'], 404)
      : new JsonResponse($payload);
  }

  /**
   * Authorizes the read before using any proposal data in the response.
   */
  private function projectReport(int $root, string $uuid, AccountInterface $account): ?DashboardProposalPayload {
    // Product view and update access are checked below with node context.
    $matches = $this->entities->getStorage('node')->loadByProperties(['uuid' => $uuid, 'type' => 'service_request']);
    $nid = (int) array_key_first($matches);
    if ($nid === 0) {
      return NULL;
    }
    $current = $this->visibility->assessProposalContext([$nid], $root)[$nid];
    $report = $current['report'];
    if ($report === NULL || $current['city'] !== $root) {
      return NULL;
    }

    $canEdit = $this->access->canReadCard($account, $report, $root);
    $canReadLine = $this->access->canReadLine($account, $report, $root, $canEdit);
    if (!$canEdit && !$canReadLine) {
      return NULL;
    }
    $empty = $canReadLine ? DashboardProposalPayload::empty() : NULL;
    $document = $this->projectCategory($report, $nid, $root, $account, $current['reason'], $canEdit, $canReadLine) ?? $empty;
    $duplicate = $this->proposals->dashboardProposal($nid, $root, ProposalStore::DUPLICATE_CAPABILITY);
    if ($duplicate === NULL) {
      return $document;
    }
    if ($duplicate['open']) {
      if ($duplicate['target_nid'] !== NULL
        && $this->validity->invalidCause($report, $root, $duplicate, $current['reason']) === NULL) {
        $targetContext = $this->visibility->assessProposalContext([$duplicate['target_nid']], $root)[$duplicate['target_nid']];
        $targetNode = $targetContext['city'] === $root ? $targetContext['report'] : NULL;
        if ($targetNode instanceof NodeInterface && $this->access->canReadDuplicateCard($account, $report, $targetNode, $root)) {
          $keepNode = (int) $report->id() < (int) $targetNode->id() ? $report : $targetNode;
          $closeNode = (int) $report->id() < (int) $targetNode->id() ? $targetNode : $report;
          $targetNumber = $targetNode->hasField('request_id') && !$targetNode->get('request_id')->isEmpty()
            ? (string) $targetNode->get('request_id')->value
            : $duplicate['target_report_number'];
          $base = $document ?? DashboardProposalPayload::empty();
          return $base->withDuplicateCard([
            'proposalId' => $duplicate['id'],
            'target' => [
              'nid' => (int) $targetNode->id(),
              'uuid' => $targetNode->uuid(),
              'number' => $targetNumber,
            ],
            'distanceMeters' => $duplicate['distance_meters'],
            'reason' => $duplicate['reason'],
            'canConfirm' => $this->access->canConfirmDuplicate($account, $closeNode, $keepNode, $root),
          ]);
        }
      }
      return $document;
    }
    if ($canReadLine && $duplicate['line_revision'] !== NULL
      && $duplicate['line_revision'] === (int) $report->getRevisionId()
      && $duplicate['actor_kind'] !== NULL
      && $duplicate['ended_at'] !== NULL) {
      $end = ProposalEnd::tryFrom($duplicate['end'] ?? '');
      if ($end !== NULL) {
        $targetContext = $duplicate['target_nid'] !== NULL
          ? $this->visibility->assessProposalContext([$duplicate['target_nid']], $root)[$duplicate['target_nid']]
          : NULL;
        $targetVisible = $targetContext !== NULL
          && $targetContext['report'] !== NULL
          && $targetContext['city'] === $root
          && $targetContext['report']->access('view', $account);
        $line = [
          'target' => $targetVisible
            ? ['nid' => $duplicate['target_nid'], 'number' => $duplicate['target_report_number']]
            : ['nid' => NULL, 'number' => NULL],
          'end' => $end->label(),
          'endedAt' => gmdate('Y-m-d\TH:i:s\Z', $duplicate['ended_at']),
          'who' => $this->who($duplicate, $report, $account),
        ];
        if ($targetVisible && $canEdit) {
          $line['reason'] = $duplicate['reason'];
        }
        return ($document ?? DashboardProposalPayload::empty())->withDuplicateLine($line);
      }
    }
    return $document;
  }

  /**
   * Projects the category capability's card or field line.
   */
  private function projectCategory(
    NodeInterface $report,
    int $nid,
    int $root,
    AccountInterface $account,
    ?Cause $visibilityReason,
    bool $canEdit,
    bool $canReadLine,
  ): ?DashboardProposalPayload {
    $proposal = $this->proposals->dashboardProposal($nid, $root);
    if ($proposal === NULL) {
      return NULL;
    }
    if ($proposal['open']) {
      if (!$canEdit || $proposal['proposed_category'] === NULL
        || $this->validity->invalidCause($report, $root, $proposal, $visibilityReason) !== NULL) {
        return NULL;
      }
      $consequence = $this->consequence($report, $proposal['proposed_category']);
      return $consequence === NULL ? NULL : DashboardProposalPayload::forCard($proposal, $consequence);
    }
    // Product saves create new revisions. An in-place override can bypass
    // this check if the save also fails to record that the line expired.
    if (!$canReadLine || $proposal['line_revision'] === NULL
      || $proposal['line_revision'] !== (int) $report->getRevisionId() || $proposal['actor_kind'] === NULL) {
      return NULL;
    }
    return DashboardProposalPayload::forLine($proposal, $this->who($proposal, $report, $account), $canEdit);
  }

  /**
   * Resolves the exact office consequence through the product's cloned save.
   *
   * @return Consequence|null
   *   The office labels and whether their membership stays the same.
   */
  private function consequence(NodeInterface $report, int $target): ?array {
    $routing = $this->routing->forCategory($report, $target);
    $after = $routing['after'];
    if ($after === NULL || $after === []) {
      return NULL;
    }
    $groups = $this->entities->getStorage('group')->loadMultiple($after);
    $offices = [];
    foreach ($after as $id) {
      $office = $groups[$id] ?? NULL;
      if (!$office instanceof GroupInterface) {
        return NULL;
      }
      $offices[] = ['id' => $id, 'name' => (string) $office->label()];
    }
    return [
      'offices' => $offices,
      'stays' => !array_diff($routing['before'], $after) && !array_diff($after, $routing['before']),
    ];
  }

  /**
   * Resolves the actor under the product's field and name rules.
   *
   * @param DashboardProposal $proposal
   *   The stored proposal end and affiliation.
   * @param \Drupal\node\NodeInterface $report
   *   The report on which the actor is displayed.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The authenticated reader.
   */
  private function who(array $proposal, NodeInterface $report, AccountInterface $account): string {
    if ($proposal['actor_kind'] !== ActorKind::Person->value) {
      return $proposal['actor_kind'] === ActorKind::Operator->value ? 'Betreiber' : 'System';
    }
    $id = $proposal['actor_id'];
    $person = $id === NULL || $id <= 0 ? NULL : $this->entities->getStorage('user')->load($id);
    if (!$person instanceof UserInterface) {
      return 'ehemaliges Konto';
    }
    if ($report->hasField('field_assignee') && $report->get('field_assignee')->access('view', $account)
      && $person->access('view label', $account) && $this->sharesArea($person, $account)) {
      $name = (string) $person->getDisplayName();
      if ($name !== '' && !str_contains($name, '@')) {
        return $name;
      }
    }
    return match ($proposal['affiliation']) {
      Affiliation::Office->value => $proposal['office_name'] ?? 'andere',
      Affiliation::CityAdministration->value => 'Mandanten-Verwaltung',
      Affiliation::Editorial->value => 'Redaktion',
      default => 'andere',
    };
  }

  /**
   * Requires shared product jurisdiction scope in a multi-area installation.
   */
  private function sharesArea(UserInterface $person, AccountInterface $reader): bool {
    return _markaspot_group_jurisdiction_group_count() <= 1 || (bool) array_intersect(
      _markaspot_group_private_field_scope_jurisdiction_ids($reader),
      _markaspot_group_private_field_scope_jurisdiction_ids($person),
    );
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
   * Returns the same denial when Drupal rejects alternative authentication.
   */
  public function accessDenied(ExceptionEvent $event): void {
    if ($event->getRequest()->attributes->get('_route') === self::ROUTE
      && $event->getThrowable() instanceof AccessDeniedHttpException) {
      $event->setResponse(new JsonResponse(['error' => 'forbidden'], 403));
    }
  }

  /**
   * Prevents storing both successful and rejected reads.
   */
  public function preventStorage(ResponseEvent $event): void {
    if ($event->getRequest()->attributes->get('_route') === self::ROUTE) {
      $event->getResponse()->headers->set('Cache-Control', 'private, no-store');
    }
  }

}
