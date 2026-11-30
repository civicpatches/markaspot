<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Enum;

/**
 * Fixed conflict reasons returned by the proposal decision routes.
 */
enum DecisionRefusal: string {

  case NotOpen = 'not_open';
  case NotRejected = 'not_rejected';
  case NotRejectingActor = 'not_rejecting_actor';
  case ReportChanged = 'report_changed';
  case ReportNotVisible = 'report_not_visible';
  case ReportClosed = 'report_closed';
  case TargetNotProposable = 'target_not_proposable';
  case AnotherProposalOpen = 'another_proposal_open';
  case CityDisabled = 'city_disabled';

}
