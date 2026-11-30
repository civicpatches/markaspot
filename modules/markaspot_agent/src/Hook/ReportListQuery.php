<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Entity\Query\Sql\Query as SqlQuery;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\ProposalValidityInterface;
use Drupal\markaspot_agent\ReportListRequest;
use Drupal\markaspot_group\Service\JurisdictionHierarchyResolverInterface;
use Drupal\markaspot_nuxt\JsonApi\CandidateEntityQuery;
use Drupal\node\NodeInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Intersects the normal JSON:API collection with decidable proposals.
 */
final class ReportListQuery {

  /**
   * Eligibility is shared by row probes and totals within one request.
   *
   * @var \WeakMap<\Symfony\Component\HttpFoundation\Request, list<int>>
   */
  private \WeakMap $eligible;

  /**
   * Constructs the private collection query hook.
   */
  public function __construct(
    private readonly RequestStack $requests,
    private readonly AccountProxyInterface $account,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly JurisdictionHierarchyResolverInterface $hierarchy,
    private readonly ReportListRequest $listRequest,
    private readonly ProposalStore $proposals,
    private readonly ProposalValidityInterface $validity,
  ) {
    $this->eligible = new \WeakMap();
  }

  /**
   * Narrows the row and count queries, including access-checked clones.
   */
  #[Hook('entity_query_node_alter')]
  public function narrow(QueryInterface $query): void {
    // Appending a condition to an OR group would broaden the query.
    if (!$query instanceof SqlQuery || $query->getMetaData('pager_size') === NULL
      || CandidateEntityQuery::readCondition($query)->getConjunction() !== 'AND') {
      return;
    }
    $request = $this->requests->getCurrentRequest();
    if (!$request instanceof Request || ($root = $this->listRequest->root($request)) === NULL) {
      return;
    }
    $ids = $this->eligible[$request] ??= $this->eligibleIds($root);
    // Zero cannot match a node ID. An empty IN is invalid in SQL.
    $query->condition('nid', $ids ?: [0], 'IN');
  }

  /**
   * Computes the currently decidable proposals for the acting account.
   *
   * @return list<int>
   *   Eligible report IDs.
   */
  private function eligibleIds(int $root): array {
    if ($root === 0 || $this->hierarchy->getRootJurisdictionId($root) !== $root) {
      return [];
    }
    $targets = $this->proposals->openTargets($root);
    if ($targets === []) {
      return [];
    }
    $eligible = [];
    foreach ($this->entityTypeManager->getStorage('node')->loadMultiple(array_keys($targets)) as $id => $report) {
      if ($report instanceof NodeInterface
        && $report->bundle() === 'service_request'
        && $this->hasRoot($report, $root)
        && $report->access('update', $this->account)
        && $report->hasField('field_category')
        && $report->get('field_category')->access('edit', $this->account)
        && $this->validity->isValid($report, $targets[$id])) {
        $eligible[] = (int) $id;
      }
    }
    return $eligible;
  }

  /**
   * Requires all of the report's current jurisdictions to resolve to the root.
   */
  private function hasRoot(NodeInterface $report, int $root): bool {
    if (!$report->hasField('field_jurisdiction') || $report->get('field_jurisdiction')->isEmpty()) {
      return FALSE;
    }
    foreach ($report->get('field_jurisdiction')->getValue() as $reference) {
      if ($this->hierarchy->getRootJurisdictionId((int) $reference['target_id']) !== $root) {
        return FALSE;
      }
    }
    return TRUE;
  }

}
