<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Enum;

/**
 * Validated names of the agent capabilities' tools.
 */
enum ToolName: string {

  case ReadReport = 'read_report';
  case ReadCategories = 'read_categories';
  case ProposeCategory = 'propose_category';
  case ReadCandidates = 'read_candidates';
  case ProposeDuplicate = 'propose_duplicate';
  case RecordResult = 'record_result';
  case Unknown = 'unknown';

}
