<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\group\Entity\GroupRole;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\taxonomy\Entity\Term;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the city and anonymous visibility rule against product access.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentVisibilityKernelTest extends AgentVisibilityTestBase {

  /**
   * Requires all areas and area relationships to agree on one root.
   */
  public function testBindsOneCityAndRejectsAmbiguousAreas(): void {
    $city = (int) $this->city->id();
    $other = (int) $this->otherCity->id();
    $child = $this->area('District', $this->city);
    $local = $this->report('Local', $this->officeA);
    $id = (int) $local->id();
    $this->assertSame(['city' => $city, 'reason' => NULL], $this->visibility->assess($id));

    $empty = $this->report('Empty area');
    $this->database->delete('node__field_jurisdiction')->condition('entity_id', $empty->id())->execute();
    $ambiguous = ['city' => NULL, 'reason' => Cause::AmbiguousArea];
    $this->assertSame($ambiguous, $this->visibility->assess((int) $empty->id(), $city));
    $this->assertSame($ambiguous, $this->visibility->assess((int) $empty->id()));

    // Add a second field item after the product has synchronized the report.
    $this->database->insert('node__field_jurisdiction')->fields([
      'bundle' => 'service_request',
      'entity_id' => $id,
      'revision_id' => $local->getRevisionId(),
      'langcode' => $local->language()->getId(),
      'delta' => 1,
      'field_jurisdiction_target_id' => $child->id(),
    ])->execute();
    $this->assertSame(['city' => $city, 'reason' => NULL], $this->visibility->assess($id, $city));
    $this->database->update('node__field_jurisdiction')->fields(['field_jurisdiction_target_id' => $other])
      ->condition('entity_id', $id)->condition('delta', 1)->execute();
    $this->assertSame($ambiguous, $this->visibility->assess($id, $city));
    $this->assertSame($ambiguous, $this->visibility->assess($id));
    $this->assertSame(['report' => NULL, 'reason' => Cause::NoLongerVisible], $this->visibility->assessProposals([$id], $city)[$id]);

    $foreignRelation = $this->report('Foreign relationship');
    $donor = $this->report('Foreign relationship origin', root: $this->otherCity);
    $this->moveAreaRelationship($donor, $foreignRelation);
    $this->assertSame($ambiguous, $this->visibility->assess((int) $foreignRelation->id(), $city));
    $this->assertSame($ambiguous, $this->visibility->assess((int) $foreignRelation->id()));

    $foreign = $this->report('Foreign report', root: $this->otherCity);
    $this->assertSame(['city' => $other, 'reason' => NULL], $this->visibility->assess((int) $foreign->id()));
    $this->assertSame($ambiguous, $this->visibility->assess((int) $foreign->id(), $city));
  }

  /**
   * Reports the specific proposal cause in contract order.
   */
  public function testProposalCauseForMoveAndUnpublication(): void {
    $city = (int) $this->city->id();
    $report = $this->report('Moved proposal');
    $id = (int) $report->id();
    $this->assertNull($this->visibility->assessProposals([$id], $city)[$id]['reason']);

    $report->setUnpublished()->save();
    $this->assertSame(['report' => NULL, 'reason' => Cause::Unpublished], $this->visibility->assessProposals([$id], $city)[$id]);

    $report->set('field_jurisdiction', $this->otherCity->id())->save();
    $moved = ['report' => NULL, 'reason' => Cause::DifferentCity];
    $this->assertSame($moved, $this->visibility->assessProposals([$id], $city)[$id]);

    $report->setPublished()->save();
    $this->assertSame($moved, $this->visibility->assessProposals([$id], $city)[$id]);
  }

  /**
   * Requires publication and public visibility of each area and ancestor.
   */
  public function testRequiresPublicationAndPublicAncestors(): void {
    $city = (int) $this->city->id();
    $parent = $this->area('District', $this->city);
    $leaf = $this->area('Ward', $parent);
    $report = $this->report('Child report', root: $leaf);
    $id = (int) $report->id();
    $this->assertSame(['city' => $city, 'reason' => NULL], $this->visibility->assess($id, $city));

    $restricted = ['city' => $city, 'reason' => Cause::RestrictedArea];
    $leaf->set('field_visibility', 'submission_only')->save();
    $this->assertSame($restricted, $this->visibility->assess($id, $city));
    $leaf->set('field_visibility', 'public')->save();
    $parent->set('field_visibility', 'authenticated')->save();
    $this->assertSame($restricted, $this->visibility->assess($id, $city));
    $this->assertSame(['report' => NULL, 'reason' => Cause::NoLongerVisible], $this->visibility->assessProposals([$id], $city)[$id]);
    $parent->set('field_visibility', 'public')->save();
    $this->city->set('field_visibility', 'form_only')->save();
    $this->assertSame($restricted, $this->visibility->assess($id, $city));
    $this->city->set('field_visibility', 'public')->save();

    $fromRelationship = $this->report('Local with restricted relation');
    $this->moveAreaRelationship($report, $fromRelationship);
    $parent->set('field_visibility', 'authenticated')->save();
    $this->assertSame($restricted, $this->visibility->assess((int) $fromRelationship->id(), $city));
    $parent->set('field_visibility', 'public')->save();

    $report->setUnpublished()->save();
    $this->assertSame(['city' => $city, 'reason' => Cause::NotPublic], $this->visibility->assess($id, $city));
  }

  /**
   * Requires the actual anonymous Group grant even for a public report.
   */
  public function testRequiresAnAnonymousAccessCheckedQuery(): void {
    $role = GroupRole::load('jur-anonymous');
    $this->assertInstanceOf(GroupRole::class, $role);
    $role->revokePermission('view group_node:service_request entity')->save();
    $city = (int) $this->city->id();
    $report = $this->report('Published without Group view grant');
    $id = (int) $report->id();
    $this->assertTrue($report->access('view', $this->operator));
    $requests = $this->container->get('request_stack');
    $requests->pop();
    $this->assertSame(['city' => $city, 'reason' => Cause::NotPublic], $this->visibility->assess($id, $city));
    $this->assertSame($this->operator, $this->container->get('current_user')->getAccount());
    $this->assertNull($requests->getCurrentRequest());
  }

  /**
   * Closes processing and proposal delivery while retaining public visibility.
   */
  public function testClosedStatusAtProcessingBoundary(): void {
    $city = (int) $this->city->id();
    $term = Term::create(['vid' => 'service_status', 'name' => 'Finished', 'field_open311_mapping' => 'closed']);
    $term->save();
    $report = $this->report('Public but finished');
    $report->set('field_status', $term->id())->setChangedTime(1001)->save();
    $id = (int) $report->id();

    $this->assertSame(['city' => $city, 'reason' => NULL], $this->visibility->assess($id, $city));
    $this->assertSame(['city' => $city, 'reason' => Cause::ReportClosed, 'text' => NULL], $this->visibility->readText($id, $city));
    $this->assertSame(['report' => NULL, 'reason' => Cause::ReportClosed], $this->visibility->assessProposals([$id], $city)[$id]);
  }

  /**
   * Compares a fixture set with the product's anonymous GeoReport query.
   */
  public function testVisibleReportsAreSubsetOfAnonymousGeoReport(): void {
    $city = (int) $this->city->id();
    $public = $this->report('Public local');
    $child = $this->area('District', $this->city);
    $within = $this->report('Public descendant', root: $child);
    $ambiguous = $this->report('Local field but foreign relationship');
    $other = $this->report('Other city', root: $this->otherCity);
    $this->moveAreaRelationship($other, $ambiguous);
    $ids = array_map('intval', [$public->id(), $within->id(), $ambiguous->id(), $other->id()]);

    [$response, $geoReport] = $this->get('/georeport/v2/requests.json', [
      '_format' => 'json',
      'jurisdiction_id' => $city,
    ]);
    $this->assertSame(200, $response->getStatusCode());
    $publicNumbers = array_column($geoReport, 'service_request_id');
    $agentIds = array_keys(array_filter($this->visibility->assessProposals($ids, $city), static fn (array $decision): bool => $decision['reason'] === NULL));
    $this->assertSame(array_slice($ids, 0, 2), $agentIds);
    $this->assertContains($public->get('request_id')->value, $publicNumbers);
    $this->assertContains($within->get('request_id')->value, $publicNumbers);
    $this->assertContains($ambiguous->get('request_id')->value, $publicNumbers);
    $this->assertNotContains($other->get('request_id')->value, $publicNumbers);
  }

  /**
   * Denies reports if the anonymous list route is inaccessible.
   */
  public function testAnonymousRouteGrantIsRequired(): void {
    $city = (int) $this->city->id();
    $report = $this->report('Report behind a denied route');
    $id = (int) $report->id();
    $this->assertNull($this->visibility->assess($id, $city)['reason']);

    Role::load('anonymous')->revokePermission('restful get georeport_request_index_resource')->save();
    [$response] = $this->get('/georeport/v2/requests.json', ['jurisdiction_id' => $city, '_format' => 'json']);
    $this->assertSame(403, $response->getStatusCode());
    $this->assertSame(['city' => $city, 'reason' => Cause::NotPublic], $this->visibility->assess($id, $city));
  }

  /**
   * Excludes reports changed in the same second as the list request.
   */
  public function testCurrentSecondIsExcludedFromBothReads(): void {
    $city = (int) $this->city->id();
    $report = $this->report('Report changed this second');
    $id = (int) $report->id();
    $time = $this->container->get('datetime.time')->getRequestTime();
    $this->database->update('node_field_data')->fields(['changed' => $time])->condition('nid', $id)->execute();

    [$response, $geoReport] = $this->get('/georeport/v2/requests.json', [
      'jurisdiction_id' => $city,
      '_format' => 'json',
    ], headers: ['REQUEST_TIME' => $time]);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertNotContains($report->get('request_id')->value, array_column($geoReport, 'service_request_id'));
    $this->assertSame(['city' => $city, 'reason' => Cause::NotPublic], $this->visibility->assess($id, $city));
  }

  /**
   * Requires the configured bundle even if the base query finds the report.
   */
  public function testConfiguredBundleIsRequired(): void {
    $city = (int) $this->city->id();
    $report = $this->report('Report outside the configured bundle');
    $id = (int) $report->id();
    $this->assertNull($this->visibility->assess($id, $city)['reason']);

    $this->config('markaspot_open311.settings')->set('bundle', 'page')->save();
    [$response, $geoReport] = $this->get('/georeport/v2/requests.json', [
      'jurisdiction_id' => $city,
      '_format' => 'json',
    ]);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertNotContains($report->get('request_id')->value, array_column($geoReport, 'service_request_id'));
    $this->assertSame(['city' => $city, 'reason' => Cause::NotPublic], $this->visibility->assess($id, $city));
  }

  /**
   * Omits proposals from both agent addresses when an ancestor is restricted.
   */
  public function testProposalAddressesRecheckVisibility(): void {
    $child = $this->area('District', $this->city);
    $report = $this->report('Local proposal', root: $child);
    $this->propose($report);
    $requests = $this->container->get('request_stack');
    $requests->pop();
    $signs = '/api/markaspot-agent/' . $this->city->id() . '/list-signs';
    $params = ['uuids' => $report->uuid()];
    $headers = ['HTTP_ACCEPT' => 'application/json'];
    [$response, $document] = $this->get($signs, $params, $this->operator, $headers);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame([$report->uuid() => $this->target->getName()], $document);
    $this->assertPage($this->get(self::COLLECTION, $this->narrowing(), $this->operator), [$report], 1);

    $this->pushFixtureRequest();
    $this->container->get('current_user')->setAccount($this->operator);
    try {
      $this->city->set('field_visibility', 'authenticated')->save();
    }
    finally {
      $requests->pop();
    }
    [$response, $document] = $this->get($signs, $params, $this->operator, $headers);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame([], $document);
    $this->assertPage($this->get(self::COLLECTION, $this->narrowing(), $this->operator), [], 0);
  }

}
