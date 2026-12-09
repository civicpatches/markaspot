<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\group\Entity\GroupInterface;
use Drupal\markaspot_agent\AgentActivityDetail;
use Drupal\markaspot_agent\AgentActivityQuery;
use Drupal\markaspot_agent\AgentBudget;
use Drupal\markaspot_agent\AgentDashboardAccess;
use Drupal\markaspot_agent\AgentRecords;
use Drupal\markaspot_agent\AgentReportVisibility;
use Drupal\markaspot_agent\AgentSettings;
use Drupal\markaspot_agent\Cache\UncachedReads;
use Drupal\markaspot_agent\Enum\Affiliation;
use Drupal\markaspot_agent\Enum\CityState;
use Drupal\markaspot_agent\Enum\EventKind;
use Drupal\markaspot_agent\Exception\SettingsConflict;
use Drupal\markaspot_agent\Loop\AgentLoopRegistry;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\Record\ActivityFilter;
use Drupal\markaspot_agent\Record\DashboardActivityPayload;
use Drupal\markaspot_agent\Record\DashboardSettingsPayload;
use Drupal\markaspot_agent\ReportProposalEligibility;
use Drupal\markaspot_agent\SaveActor;
use Drupal\markaspot_group\Service\CategoryRouting;
use Drupal\user\UserInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Serves the city activity, report detail and settings to cookie accounts.
 *
 * @phpstan-import-type OpenProposal from \Drupal\markaspot_agent\ReportProposalEligibility
 */
final class AgentDashboardController implements EventSubscriberInterface {

  private const READS = [
    'markaspot_agent.activity', 'markaspot_agent.activity_detail', 'markaspot_agent.settings',
  ];

  private const WRITES = [
    'markaspot_agent.settings_start', 'markaspot_agent.settings_stop', 'markaspot_agent.settings_instruction',
  ];

  /**
   * Constructs the dashboard controller.
   */
  public function __construct(
    private readonly SaveActor $actor,
    private readonly AgentDashboardAccess $access,
    private readonly AgentSettings $settings,
    private readonly AgentActivityQuery $activity,
    private readonly AgentActivityDetail $detail,
    private readonly ReportProposalEligibility $eligibility,
    private readonly AgentReportVisibility $visibility,
    private readonly EntityTypeManagerInterface $entities,
    private readonly TimeInterface $time,
    private readonly ConfigFactoryInterface $config,
    private readonly CategoryRouting $routing,
    private readonly ?AgentLoopRegistry $loops = NULL,
  ) {}

  /**
   * Returns activity for the addressed city and the supplied filters.
   */
  public function activity(Request $request, string $city): JsonResponse {
    $root = filter_var($city, FILTER_VALIDATE_INT);
    $reader = $this->account($root);
    if ($reader === NULL) {
      return self::failure(404, 'not_found');
    }
    $now = $this->time->getCurrentTime();
    $horizon = AgentRecords::retentionCutoff($this->config, $now);
    $todayStart = AgentBudget::localTime($this->config, $now)->setTime(0, 0);
    try {
      $filter = ActivityFilter::fromRequest($request, $horizon, $todayStart);
    }
    catch (\InvalidArgumentException) {
      return self::failure(400, 'invalid_filter');
    }

    return UncachedReads::run(function () use ($root, $reader, $filter, $horizon, $todayStart): JsonResponse {
      $page = $this->activity->page($root, $filter);
      $ids = array_map('intval', array_filter(array_column($page['rows'], 'nid')));
      $duplicateTargetKinds = [EventKind::Proposed->value, EventKind::Accepted->value];
      foreach ($page['rows'] as $row) {
        if ($row['capability'] === ProposalStore::DUPLICATE_CAPABILITY
          && in_array($row['kind'], $duplicateTargetKinds, TRUE)
          && $row['category_after'] !== NULL) {
          $ids[] = (int) $row['category_after'];
        }
      }
      $ids = array_values(array_unique($ids));
      $current = $this->visibility->assessProposalContext($ids, $root);
      $events = [];
      foreach ($page['rows'] as $row) {
        $context = $current[(int) $row['nid']] ?? NULL;
        $report = $context !== NULL && $context['city'] === $root
          && $context['report']?->access('view', $reader) ? $context['report'] : NULL;
        $targetVisible = TRUE;
        if ($row['capability'] === ProposalStore::DUPLICATE_CAPABILITY
          && in_array($row['kind'], $duplicateTargetKinds, TRUE)) {
          $targetId = isset($row['category_after']) ? (int) $row['category_after'] : NULL;
          $targetContext = $targetId !== NULL ? ($current[$targetId] ?? NULL) : NULL;
          $targetVisible = $report !== NULL && $targetContext !== NULL && $targetContext['city'] === $root
            && (bool) $targetContext['report']?->access('view', $reader);
        }
        $events[] = DashboardActivityPayload::event($row, $report, $targetVisible);
      }
      $events = DashboardActivityPayload::events($events, $page['counts'], $page['cursor'], $horizon->format('Y-m-d'));
      $handlesDuplicates = $this->loops?->find(ProposalStore::DUPLICATE_CAPABILITY) !== NULL
        && $this->settings->isEnabledRoot($root);
      if ($handlesDuplicates) {
        $events['handlesDuplicates'] = TRUE;
      }
      if ($filter->eventsOnly) {
        return new JsonResponse($events);
      }
      $status = $this->settings->cityState($root);
      $stoppedBy = $status['state'] === CityState::Stopped && $status['word'] === CityState::Stopped->word()
        ? $this->stoppedBy($status['account'], $reader)
        : NULL;
      $open = $this->eligibility->forActivity($root, ProposalStore::CATEGORY_CAPABILITY, $reader);
      $openDuplicates = $this->eligibility->forActivity($root, ProposalStore::DUPLICATE_CAPABILITY, $reader);
      return new JsonResponse(DashboardActivityPayload::activity(
        $status, $stoppedBy, $this->activity->waiting($root),
        $open, $this->targetOffices($open, $reader),
        $this->activity->progress($root, $todayStart->getTimestamp()),
        $openDuplicates,
      ) + $events);
    });
  }

  /**
   * Resolves the target offices each open proposal would route to.
   *
   * @param array<int, OpenProposal> $open
   *   Eligible open proposals keyed by report ID.
   * @param \Drupal\Core\Session\AccountInterface $reader
   *   The authenticated dashboard reader.
   *
   * @return array<int, list<array{id: int, name: string}>>
   *   Target office labels keyed by report ID.
   */
  private function targetOffices(array $open, AccountInterface $reader): array {
    $idsByReport = [];
    $allGroupIds = [];
    foreach ($open as $reportId => $proposal) {
      $report = $proposal['report'];
      if (!$report->hasField('field_organisation') || !$report->get('field_organisation')->access('view', $reader)) {
        continue;
      }
      if ($proposal['target'] === NULL) {
        continue;
      }
      $after = $this->routing->forCategory($report, $proposal['target'])['after'];
      if ($after === NULL || $after === []) {
        continue;
      }
      $idsByReport[$reportId] = $after;
      foreach ($after as $groupId) {
        $allGroupIds[$groupId] = $groupId;
      }
    }
    if ($allGroupIds === []) {
      return [];
    }
    $groups = $this->entities->getStorage('group')->loadMultiple($allGroupIds);
    $resolved = [];
    foreach ($idsByReport as $reportId => $groupIds) {
      $offices = [];
      foreach ($groupIds as $groupId) {
        $group = $groups[$groupId] ?? NULL;
        if ($group instanceof GroupInterface && $group->access('view', $reader)) {
          $offices[] = ['id' => (int) $group->id(), 'name' => (string) $group->label()];
        }
      }
      $resolved[$reportId] = $offices;
    }
    return $resolved;
  }

  /**
   * Resolves the stopping account's label using the reader's product access.
   */
  private function stoppedBy(?int $id, AccountInterface $reader): string {
    $person = $id > 0 ? $this->entities->getStorage('user')->load($id) : NULL;
    if ($person instanceof UserInterface && $person->access('view label', $reader)) {
      $name = (string) $person->getDisplayName();
      if ($name !== '' && !str_contains($name, '@')) {
        return $name;
      }
    }
    // A stop transition records the actor as city administration.
    return DashboardActivityPayload::affiliation(
      $person instanceof UserInterface ? $id : NULL, Affiliation::CityAdministration->value,
    );
  }

  /**
   * Returns retained audit records for a report currently in the path city.
   */
  public function detail(string $city, string $uuid): JsonResponse {
    $root = filter_var($city, FILTER_VALIDATE_INT);
    $reader = $this->account($root);
    if ($reader === NULL || !Uuid::isValid($uuid)) {
      return self::failure(404, 'not_found');
    }
    return UncachedReads::run(function () use ($root, $uuid, $reader): JsonResponse {
      $reports = $this->entities->getStorage('node')->loadByProperties(['uuid' => $uuid, 'type' => 'service_request']);
      $id = array_key_first($reports);
      if ($id === NULL) {
        return self::failure(404, 'not_found');
      }
      $current = $this->visibility->assessProposalContext([(int) $id], $root)[(int) $id];
      if ($current['report'] === NULL || $current['city'] !== $root || !$current['report']->access('view', $reader)) {
        return self::failure(404, 'not_found');
      }
      $horizon = AgentRecords::retentionCutoff($this->config, $this->time->getCurrentTime());
      return new JsonResponse($this->detail->read($current['report'], $root, $reader, $current['reason'], $horizon));
    });
  }

  /**
   * Returns start/stop, instruction and local day budget for administrators.
   */
  public function settings(string $city): JsonResponse {
    $root = filter_var($city, FILTER_VALIDATE_INT);
    return $this->account($root, TRUE) === NULL ? self::failure(404, 'not_found')
      : new JsonResponse(DashboardSettingsPayload::settings($this->settings->dashboardSettings($root)));
  }

  /**
   * Starts or resumes work through the same locked transition.
   */
  public function start(string $city): JsonResponse {
    return $this->changeStop($city, FALSE);
  }

  /**
   * Stops work while retaining pending checks and proposals.
   */
  public function stop(string $city): JsonResponse {
    return $this->changeStop($city, TRUE);
  }

  /**
   * Stores plain JSON string text from a {text} request as a new version.
   */
  public function instruction(Request $request, string $city): JsonResponse {
    $root = filter_var($city, FILTER_VALIDATE_INT);
    $account = $this->account($root, TRUE);
    if ($account === NULL) {
      return self::failure(404, 'not_found');
    }
    try {
      $body = json_decode($request->getContent(), TRUE, flags: JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      return self::failure(400, 'invalid_instruction');
    }
    if (!is_array($body) || !is_string($body['text'] ?? NULL)) {
      return self::failure(400, 'invalid_instruction');
    }
    $text = $body['text'];
    if (mb_strlen($text, 'UTF-8') > AgentSettings::INSTRUCTION_MAX_LENGTH) {
      return self::failure(409, 'instruction_too_long');
    }
    try {
      $version = $this->settings->saveInstruction($root, $account, $text);
    }
    catch (SettingsConflict $conflict) {
      return self::failure(409, $conflict->reason);
    }
    catch (\DomainException) {
      return self::failure(404, 'not_found');
    }
    catch (\InvalidArgumentException) {
      return self::failure(409, 'instruction_invalid_text');
    }
    return new JsonResponse(DashboardSettingsPayload::version($version));
  }

  /**
   * Applies the current city right before changing its stop flag.
   */
  private function changeStop(string $city, bool $stop): JsonResponse {
    $root = filter_var($city, FILTER_VALIDATE_INT);
    $account = $this->account($root, TRUE);
    if ($account === NULL) {
      return self::failure(404, 'not_found');
    }
    try {
      $changed = $stop ? $this->settings->stop($root, $account) : $this->settings->startOrResume($root, $account);
    }
    catch (SettingsConflict $conflict) {
      return self::failure(409, $conflict->reason);
    }
    catch (\DomainException) {
      return self::failure(404, 'not_found');
    }
    return $changed ? new JsonResponse(DashboardSettingsPayload::stopped($stop))
      : self::failure(409, $stop ? 'already_stopped' : 'already_started');
  }

  /**
   * Accepts only current cookie accounts with the required city affiliation.
   */
  private function account(int|false $city, bool $settings = FALSE): ?AccountInterface {
    $account = $this->actor->identify();
    if ($city === FALSE || !$account instanceof AccountInterface) {
      return NULL;
    }
    return UncachedReads::run(fn () => ($settings
      ? $this->access->canConfigure($account, $city)
      : $this->access->canViewWork($account, $city)) ? $account : NULL);
  }

  /**
   * Failure JSON: {error: code} for 400/403/404 or {reason: code} for 409.
   */
  private static function failure(int $status, string $code): JsonResponse {
    return new JsonResponse([$status === 409 ? 'reason' : 'error' => $code], $status);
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
   * Keeps Drupal's early authentication and CSRF refusals private and JSON.
   */
  public function accessDenied(ExceptionEvent $event): void {
    if (!$event->getThrowable() instanceof AccessDeniedHttpException) {
      return;
    }
    $route = $event->getRequest()->attributes->get('_route');
    if (in_array($route, self::READS, TRUE)) {
      $event->setResponse(self::failure(404, 'not_found'));
    }
    elseif (in_array($route, self::WRITES, TRUE)) {
      $event->setResponse(self::failure(403, 'forbidden'));
    }
  }

  /**
   * Prevents storing responses, including access-check refusals.
   */
  public function preventStorage(ResponseEvent $event): void {
    $route = $event->getRequest()->attributes->get('_route');
    if (in_array($route, self::READS, TRUE) || in_array($route, self::WRITES, TRUE)) {
      $event->getResponse()->headers->set('Cache-Control', 'private, no-store');
    }
  }

}
