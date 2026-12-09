<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\CheckState;
use Drupal\markaspot_agent\Record\ActivityFilter;

/**
 * Reads city-scoped activity from the retained audit records.
 */
final class AgentActivityQuery {

  /**
   * Constructs the activity query service.
   */
  public function __construct(private readonly Connection $database) {}

  /**
   * Counts distinct reports waiting or deferred and finds the oldest check.
   *
   * @return array{count: int, oldest: ?int}
   *   The waiting count and the time the oldest check was created.
   */
  public function waiting(int $city): array {
    $query = $this->database->select('markaspot_agent_check', 'c')
      ->condition('root_jurisdiction', $city)->condition('pending_slot', 1)
      ->condition('state', [CheckState::Waiting->value, CheckState::Deferred->value], 'IN');
    $query->addExpression('COUNT(DISTINCT nid)', 'total');
    $query->addExpression('MIN(created_at)', 'oldest');
    $row = $query->execute()->fetchAssoc();
    return ['count' => (int) $row['total'], 'oldest' => isset($row['oldest']) ? (int) $row['oldest'] : NULL];
  }

  /**
   * Summarizes today's completed checks and the latest completion timestamp.
   *
   * @param int $city
   *   The root jurisdiction ID.
   * @param int $since
   *   Local midnight Unix timestamp for the current day.
   *
   * @return array{checked: int, proposed: int, matched: int, last_checked: ?int}
   *   Distinct reports checked today, proposal/match counts, and last run time.
   */
  public function progress(int $city, int $since): array {
    $outcomes = [
      CheckState::ProposalOpen->value,
      CheckState::Matches->value,
      CheckState::NoTarget->value,
      CheckState::Failed->value,
    ];
    $today = $this->database->select('markaspot_agent_check', 'c')
      ->condition('c.root_jurisdiction', $city)
      ->condition('c.finished_at', $since, '>=')
      ->condition('c.result', $outcomes, 'IN');
    $today->addExpression('COUNT(DISTINCT c.nid)', 'checked');
    $today->addExpression("COUNT(DISTINCT CASE WHEN c.result = :proposed THEN c.nid END)", 'proposed', [
      ':proposed' => CheckState::ProposalOpen->value,
    ]);
    $today->addExpression("COUNT(DISTINCT CASE WHEN c.result = :matched THEN c.nid END)", 'matched', [
      ':matched' => CheckState::Matches->value,
    ]);
    $counts = $today->execute()->fetchAssoc() ?: [];

    $latest = $this->database->select('markaspot_agent_check', 'c')
      ->condition('c.root_jurisdiction', $city)
      ->isNotNull('c.finished_at')
      ->condition('c.result', $outcomes, 'IN');
    $latest->addExpression('MAX(c.finished_at)', 'last_checked');
    $last = $latest->execute()->fetchField();

    return [
      'checked' => (int) ($counts['checked'] ?? 0),
      'proposed' => (int) ($counts['proposed'] ?? 0),
      'matched' => (int) ($counts['matched'] ?? 0),
      'last_checked' => $last !== FALSE && $last !== NULL ? (int) $last : NULL,
    ];
  }

  /**
   * Pages matching events and counts kinds before applying kind and cursor.
   *
   * @return array{rows: list<array<string, mixed>>, counts: array<string, int>, cursor: ?int}
   *   The events, counts and next exclusive sequence cursor.
   */
  public function page(int $city, ActivityFilter $filter): array {
    $base = $this->events($city, $filter->from)->condition('e.recorded_at', $filter->until, '<');
    if ($filter->report !== NULL) {
      $node = $this->database->select('node', 'n')->fields('n', ['nid'])->condition('n.uuid', $filter->report);
      $base->condition('e.nid', $node, 'IN');
    }
    if ($filter->office !== NULL) {
      $this->filterOffice($base, $filter->office);
    }
    if ($filter->search !== '') {
      $this->filterSearch($base, $filter->search);
    }

    $counts = clone $base;
    $counts->addField('e', 'kind');
    $counts->addExpression('COUNT(*)', 'total');
    $counts = $counts->groupBy('e.kind')->execute()->fetchAllKeyed();

    if ($filter->kind !== NULL) {
      $base->condition('e.kind', $filter->kind->value);
    }
    if ($filter->cursor !== NULL) {
      $base->condition('e.id', $filter->cursor, '<');
    }
    $rows = $base->fields('e')->orderBy('e.id', 'DESC')
      ->range(0, $filter->limit + 1)->execute()->fetchAll(FetchAs::Associative);
    $cursor = NULL;
    if (count($rows) > $filter->limit) {
      array_pop($rows);
      $cursor = (int) end($rows)['id'];
    }
    return ['rows' => $rows, 'counts' => array_map('intval', $counts), 'cursor' => $cursor];
  }

  /**
   * Reads all retained events for a report in the addressed city.
   *
   * @return list<array<string, mixed>>
   *   The event rows in descending sequence order.
   */
  public function reportEvents(int $city, int $report, int $horizon): array {
    return $this->events($city, $horizon)->condition('e.nid', $report)
      ->fields('e')->orderBy('e.id', 'DESC')->execute()->fetchAll(FetchAs::Associative);
  }

  /**
   * Builds the common event scope and retention conditions.
   */
  private function events(int $city, int $horizon): SelectInterface {
    return $this->database->select('markaspot_agent_event', 'e')
      ->condition('e.root_jurisdiction', $city)->condition('e.recorded_at', $horizon, '>=');
  }

  /**
   * Matches the recorded affiliation or an exact office ID in either list.
   */
  private function filterOffice(SelectInterface $query, int $office): void {
    $match = $query->orConditionGroup()->condition('e.affiliation_office_id', $office);
    foreach (['e.offices_before', 'e.offices_after'] as $column) {
      // EventStore encodes compact integer lists. The delimiters prevent
      // matching an ID such as 12 while filtering on office 2.
      foreach (["[$office]", "[$office,%", "%,$office,%", "%,$office]"] as $pattern) {
        $match->condition($column, $pattern, 'LIKE');
      }
    }
    $query->condition($match);
  }

  /**
   * Searches event snapshots and currently retained reasons in their records.
   */
  private function filterSearch(SelectInterface $query, string $search): void {
    $proposal = $query->leftJoin('markaspot_agent_proposal', 'p',
      '%alias.check_id = e.check_id AND %alias.nid = e.nid AND %alias.root_jurisdiction = e.root_jurisdiction');
    $check = $query->leftJoin('markaspot_agent_check', 'c',
      '%alias.id = e.check_id AND %alias.nid = e.nid AND %alias.root_jurisdiction = e.root_jurisdiction');
    $pattern = '%' . $this->database->escapeLike($search) . '%';
    $match = $query->orConditionGroup();
    foreach ([
      'e.report_number', 'e.seen_category_name', "$proposal.source_category_name",
      "$proposal.proposed_category_name",
      "$proposal.reasoning", "$check.result_sentence",
    ] as $field) {
      $match->condition($field, $pattern, 'LIKE');
    }
    $transition = $query->orConditionGroup()
      ->condition('e.value_before_name', $pattern, 'LIKE')->condition('e.value_after_name', $pattern, 'LIKE');
    $category = $query->andConditionGroup()->isNotNull('e.nid')
      ->condition($query->orConditionGroup()->isNull('e.cause')->condition('e.cause', Cause::DifferentCity->value, '<>'))
      ->condition($transition);
    $query->condition($match->condition($category));
  }

}
