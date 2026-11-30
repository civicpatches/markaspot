<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Hook;

use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Entity\Query\Sql\Query as SqlQuery;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\ReportListRequest;
use Drupal\markaspot_agent\ReportProposalEligibility;
use Drupal\markaspot_nuxt\JsonApi\CandidateEntityQuery;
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
    private readonly ReportListRequest $listRequest,
    private readonly ReportProposalEligibility $eligibility,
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
    $ids = $this->eligible[$request] ??= array_keys($this->eligibility->eligibleProposals($root, ProposalStore::CATEGORY_CAPABILITY, $this->account));
    // Zero cannot match a node ID. An empty IN is invalid in SQL.
    $query->condition('nid', $ids ?: [0], 'IN');
  }

}
