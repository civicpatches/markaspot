<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Component\Utility\Html;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\group\Entity\GroupInterface;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_group\Service\JurisdictionHierarchyResolverInterface;
use Drupal\markaspot_group\Service\WorkspaceVisibilityInterface;
use Drupal\markaspot_nuxt\Service\FeatureScopeResolver;
use Drupal\markaspot_open311\Service\GeoreportProcessorServiceInterface;
use Drupal\markaspot_open311\Service\StatusClassifier;
use Drupal\node\NodeInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Determines report ownership and anonymous access for the agent.
 */
final class AgentReportVisibility {

  /**
   * Constructs the agent's report visibility service.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly JurisdictionHierarchyResolverInterface $hierarchy,
    private readonly JurisdictionHierarchyResolverInterface $publicHierarchy,
    private readonly WorkspaceVisibilityInterface $visibility,
    private readonly GeoreportProcessorServiceInterface $georeport,
    private readonly AccountSwitcherInterface $accountSwitcher,
    private readonly RequestStack $requests,
    private readonly StatusClassifier $statuses,
    private readonly FeatureScopeResolver $features,
  ) {}

  /**
   * Resolves the root of a Drupal jurisdiction from its current parent chain.
   */
  public function rootOfArea(int $area): ?int {
    $groups = $this->loadAreaChains([$area]);
    return isset($groups[$area]) ? $this->hierarchy->getRootJurisdictionId($area) : NULL;
  }

  /**
   * Binds the city and checks the report's visibility.
   *
   * @return array{city: ?int, reason: ?\Drupal\markaspot_agent\Enum\Cause}
   *   The established city, if safe to use, and the visibility failure.
   */
  public function assess(int $report, ?int $city = NULL): array {
    $result = $this->inspect([$report], $city)[$report];
    return ['city' => $result['city'], 'reason' => $result['reason']];
  }

  /**
   * Checks the city's current product setting before text can be sent.
   */
  public function allowsTextProcessing(int $city): bool {
    $groups = $this->loadAreaChains([$city]);
    return isset($groups[$city])
      && $this->hierarchy->getRootJurisdictionId($city) === $city
      && $this->features->isEnabledEffective('aiProcessing', $groups[$city], FALSE);
  }

  /**
   * Reads only the original-language body of a visible, open report.
   *
   * @return array{city: ?int, reason: ?\Drupal\markaspot_agent\Enum\Cause, text: ?string}
   *   The city, failure reason, and text when processing can read it.
   */
  public function readText(int $report, int $city): array {
    $result = $this->inspect([$report], $city)[$report];
    $reason = $result['reason'];
    $node = $result['report'];
    $text = NULL;
    if ($reason === NULL && $node !== NULL) {
      if ($this->isClosedStatus($this->statusId($node))) {
        $reason = Cause::ReportClosed;
      }
      else {
        $text = $this->asAnonymous(static function (AnonymousUserSession $anonymous) use ($node): ?string {
          if (!$node->hasField('body')) {
            return NULL;
          }
          $body = $node->get('body');
          return $body->access('view', $anonymous)
            ? trim(Html::decodeEntities(strip_tags((string) $body->value)))
            : NULL;
        });
        if ($text === NULL) {
          $reason = Cause::NotPublic;
        }
      }
    }
    return ['city' => $result['city'], 'reason' => $reason, 'text' => $text];
  }

  /**
   * Checks visibility and status before delivering an open proposal.
   *
   * @param list<int> $reports
   *   Candidate report IDs from the proposal store.
   * @param int $city
   *   The recorded root jurisdiction.
   *
   * @return array<int, array{report: ?\Drupal\node\NodeInterface, reason: ?\Drupal\markaspot_agent\Enum\Cause}>
   *   Current eligible reports and the applicable visibility or status cause.
   */
  public function assessProposals(array $reports, int $city): array {
    $decisions = [];
    $closedStatuses = [];
    foreach ($this->inspect($reports, $city) as $id => $result) {
      $report = $result['report'];
      if ($result['reason'] !== NULL || $report === NULL) {
        $decisions[$id] = ['report' => NULL, 'reason' => Cause::NoLongerVisible];
        continue;
      }
      $status = $this->statusId($report);
      $closed = $closedStatuses[$status] ??= $this->isClosedStatus($status);
      $decisions[$id] = $closed
        ? ['report' => NULL, 'reason' => Cause::ReportClosed]
        : ['report' => $report, 'reason' => NULL];
    }
    return $decisions;
  }

  /**
   * Reads the current reports and evaluates the same rule for every candidate.
   *
   * @param list<int> $ids
   *   The candidate report IDs.
   * @param int|null $expectedCity
   *   The Drupal-recorded city to require, or NULL to establish the city.
   *
   * @return array<int, array{city: ?int, reason: ?\Drupal\markaspot_agent\Enum\Cause, report: ?\Drupal\node\NodeInterface}>
   *   The visibility decision and current untranslated report for each ID.
   */
  private function inspect(array $ids, ?int $expectedCity): array {
    if ($ids === []) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('node');
    $storage->resetCache($ids);
    $reports = $storage->loadMultiple($ids);
    $relatedAreas = $this->relatedAreas($ids);

    $areasByReport = [];
    $allAreas = [];
    foreach ($reports as $id => $report) {
      if (!$report instanceof NodeInterface || $report->bundle() !== 'service_request') {
        continue;
      }
      $report = $report->getUntranslated();
      $reports[$id] = $report;
      if (!$report->hasField('field_jurisdiction') || $report->get('field_jurisdiction')->isEmpty()) {
        continue;
      }
      $fieldAreas = array_map('intval', array_column($report->get('field_jurisdiction')->getValue(), 'target_id'));
      $areas = array_values(array_unique([...$fieldAreas, ...($relatedAreas[$id] ?? [])]));
      $areasByReport[$id] = $areas;
      $allAreas += array_fill_keys($areas, TRUE);
    }

    $groups = $this->loadAreaChains(array_keys($allAreas));
    $this->visibility->resetCache();
    $results = [];
    $queryIds = [];
    foreach ($ids as $id) {
      $report = $reports[$id] ?? NULL;
      if (!$report instanceof NodeInterface || $report->bundle() !== 'service_request') {
        $results[$id] = ['city' => NULL, 'reason' => Cause::NotPublic, 'report' => NULL];
        continue;
      }
      $areas = $areasByReport[$id] ?? [];
      $city = NULL;
      $reason = Cause::AmbiguousArea;
      if ($areas !== []) {
        $roots = array_values(array_unique(array_map(
          fn (int $area): ?int => isset($groups[$area]) ? $this->hierarchy->getRootJurisdictionId($area) : NULL,
          $areas,
        )));
        $root = $roots[0] ?? NULL;
        if (count($roots) === 1 && $root !== NULL && ($expectedCity === NULL || $expectedCity === $root)) {
          $city = $root;
          $reason = $this->areaVisibility($report, $areas);
          if ($reason === NULL) {
            $queryIds[$city][] = $id;
          }
        }
      }
      $results[$id] = ['city' => $city, 'reason' => $reason, 'report' => $report];
    }

    if ($queryIds !== []) {
      $this->publicHierarchy->resetCache();
      $visible = $this->asAnonymous(function (AnonymousUserSession $anonymous) use ($queryIds): array {
        $matches = [];
        foreach ($queryIds as $city => $candidates) {
          $found = $this->georeport->createNodeQuery(['jurisdiction_id' => $city], $anonymous)
            ->condition('nid', $candidates, 'IN')->execute();
          // Entity queries can key results by revision ID.
          $matches += array_fill_keys((array) $found, TRUE);
        }
        return $matches;
      });
      foreach ($queryIds as $candidates) {
        foreach ($candidates as $id) {
          if (!isset($visible[$id])) {
            $results[$id]['reason'] = Cause::NotPublic;
          }
        }
      }
    }
    return $results;
  }

  /**
   * Reads jurisdiction relationships without Group's per-entity cache.
   *
   * @param list<int> $ids
   *   The report IDs.
   *
   * @return array<int, list<int>>
   *   The jurisdiction group IDs for each related report.
   */
  private function relatedAreas(array $ids): array {
    $type = $this->configFactory->get('markaspot_open311.settings')->get('jurisdiction_group_type') ?: 'jur';
    $rows = $this->database->select('group_relationship_field_data', 'relationship')
      ->fields('relationship', ['entity_id', 'gid'])
      ->condition('entity_id', $ids, 'IN')
      ->condition('plugin_id', 'group_node:service_request')
      ->condition('group_type', $type)
      ->distinct()
      ->execute();
    $areas = [];
    foreach ($rows as $row) {
      $areas[(int) $row->entity_id][] = (int) $row->gid;
    }
    return $areas;
  }

  /**
   * Refreshes the starting groups and the parents that the resolvers will use.
   *
   * @param list<int> $ids
   *   The starting jurisdiction IDs.
   *
   * @return array<int, \Drupal\group\Entity\GroupInterface>
   *   The groups loaded from storage for this evaluation.
   */
  private function loadAreaChains(array $ids): array {
    $storage = $this->entityTypeManager->getStorage('group');
    $groups = [];
    $seen = [];
    $ids = array_values(array_unique($ids));
    while ($ids !== []) {
      $seen += array_fill_keys($ids, TRUE);
      // loadUnchanged() can still read the persistent entity cache.
      $storage->resetCache($ids);
      $level = $storage->loadMultiple($ids);
      $ids = [];
      foreach ($level as $id => $group) {
        if (!$group instanceof GroupInterface) {
          continue;
        }
        $groups[$id] = $group;
        if ($group->hasField('field_parent_jurisdiction') && !$group->get('field_parent_jurisdiction')->isEmpty()) {
          $parent = (int) $group->get('field_parent_jurisdiction')->target_id;
          if (!isset($seen[$parent])) {
            $ids[$parent] = $parent;
          }
        }
      }
    }
    $this->hierarchy->resetCache();
    return $groups;
  }

  /**
   * Checks publication and every workspace on each established path.
   *
   * @param \Drupal\node\NodeInterface $report
   *   The report.
   * @param list<int> $areas
   *   The report's areas with known paths to its city.
   */
  private function areaVisibility(NodeInterface $report, array $areas): ?Cause {
    if (!$report->isPublished()) {
      return Cause::NotPublic;
    }
    foreach ($areas as $area) {
      foreach ([$area, ...$this->hierarchy->getAncestorIds($area)] as $ancestor) {
        if (!$this->visibility->canAnonymousView($ancestor)) {
          return Cause::RestrictedArea;
        }
      }
    }
    return NULL;
  }

  /**
   * Reads the current product status term ID.
   */
  private function statusId(NodeInterface $report): int {
    return $report->hasField('field_status') ? (int) $report->get('field_status')->target_id : 0;
  }

  /**
   * Applies the product's closed status rule to a freshly loaded term.
   */
  private function isClosedStatus(int $status): bool {
    if ($status === 0) {
      return FALSE;
    }
    $this->entityTypeManager->getStorage('taxonomy_term')->resetCache([$status]);
    return $this->statuses->isClosed($status);
  }

  /**
   * Runs a query or field access check with Drupal's anonymous account.
   *
   * @param callable(\Drupal\Core\Session\AnonymousUserSession): T $callback
   *   The anonymous operation.
   *
   * @return T
   *   The operation's result.
   *
   * @template T
   */
  private function asAnonymous(callable $callback): mixed {
    $anonymous = new AnonymousUserSession();
    $this->accountSwitcher->switchTo($anonymous);
    // Contrib entity query access expects a request, even in a worker.
    $needsRequest = $this->requests->getCurrentRequest() === NULL;
    if ($needsRequest) {
      $this->requests->push(new Request());
    }
    try {
      return $callback($anonymous);
    }
    finally {
      if ($needsRequest) {
        $this->requests->pop();
      }
      $this->accountSwitcher->switchBack();
    }
  }

}
