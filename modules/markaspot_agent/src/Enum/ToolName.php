<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Enum;

/**
 * Validated names of the category capability's tools.
 */
enum ToolName: string {

  case ReadReport = 'read_report';
  case ReadCategories = 'read_categories';
  case ProposeCategory = 'propose_category';
  case RecordResult = 'record_result';
  case Unknown = 'unknown';

}
