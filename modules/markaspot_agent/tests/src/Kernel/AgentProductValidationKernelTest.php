<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Session\AnonymousUserSession;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exercises ordinary report validation before the agent save hooks run.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentProductValidationKernelTest extends AgentSaveTriggerTestBase {

  protected const ALLOW_JSONAPI_WRITES = TRUE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->field('node', 'service_request', 'field_geolocation', 'geolocation');
    $this->field('group', 'jur', 'field_boundary', 'string_long');
    $this->startCity();
  }

  /**
   * Rejects the same oversized title even with valid trigger edits present.
   */
  public function testCoreValidationRejectsTheSave(): void {
    $this->createOpenProposal();
    $checks = $this->checks($this->report);
    $attempted = $this->patch($this->operator, ['title' => str_repeat('a', 256)]);
    $this->assertSame(422, $attempted->getStatusCode());
    $error = json_decode((string) $attempted->getContent(), TRUE, flags: JSON_THROW_ON_ERROR)['errors'][0];
    $this->assertSame('/data/attributes/title/value', $error['source']['pointer']);
    $this->assertRejected($checks);
  }

  /**
   * Rejects a real product duplicate on the geolocation field.
   */
  public function testDuplicateValidationRejectsTheSave(): void {
    $this->config('markaspot_validation.settings')
      ->set('duplicate_check', TRUE)->set('hint', FALSE)->set('radius', 50)
      ->set('unit', 'meters')->set('days', 3)->save();
    Role::load('moderator')->revokePermission('bypass mas validation')->save();
    $this->moderatorA = $this->container->get('entity_type.manager')->getStorage('user')->loadUnchanged($this->moderatorA->id());
    $coordinates = ['lat' => 52.52, 'lng' => 13.41];
    $then = $this->container->get('datetime.time')->getRequestTime() - 60;
    $duplicate = $this->newReport([
      'created' => $then,
      'changed' => $then,
      'field_category' => $this->target->id(),
      'field_geolocation' => $coordinates,
      'field_organisation' => $this->officeA->id(),
    ]);
    $duplicate->save();
    $this->createOpenProposal(['lat' => 52.51, 'lng' => 13.40]);
    $this->assertTrue($this->report->access('update', $this->moderatorA));
    $this->assertFalse($this->moderatorA->hasPermission('bypass mas validation'));
    $checks = $this->checks($this->report);
    $attempted = $this->patch($this->moderatorA, ['field_geolocation' => $coordinates]);
    $this->assertSame(422, $attempted->getStatusCode());
    $error = json_decode((string) $attempted->getContent(), TRUE, flags: JSON_THROW_ON_ERROR)['errors'][0];
    $this->assertStringContainsString('/data/attributes/field_geolocation', $error['source']['pointer']);
    $this->assertSame(FALSE, $error['meta']['duplicate_hint']);
    $this->assertRejected($checks);
  }

  /**
   * Creates an ordinary public report and opens its proposal.
   *
   * @param array<string, float> $coordinates
   *   Any coordinates needed by the product validator.
   */
  private function createOpenProposal(array $coordinates = []): void {
    $this->report = $this->newReport([
      'field_geolocation' => $coordinates,
      'field_organisation' => $this->officeA->id(),
    ]);
    $this->report->save();
    $this->report = $this->stored($this->report);
    $this->proposal = $this->propose($this->report);
  }

  /**
   * Sends an in-process JSON:API PATCH with category and body changes.
   *
   * @param \Drupal\user\UserInterface $account
   *   The cookie-authenticated editor.
   * @param array<string, mixed> $attributes
   *   Additional attributes to validate.
   */
  private function patch(UserInterface $account, array $attributes): Response {
    $data = [
      'type' => 'node--service_request',
      'id' => $this->report->uuid(),
      'attributes' => $attributes + ['body' => ['value' => 'Trigger text', 'format' => 'plain_text']],
      'relationships' => [
        'field_category' => ['data' => ['type' => 'taxonomy_term--service_category', 'id' => $this->target->uuid()]],
      ],
    ];
    $request = Request::create('http://localhost' . self::COLLECTION . '/' . $this->report->uuid(), 'PATCH', content: json_encode(['data' => $data], JSON_THROW_ON_ERROR));
    $this->attachCookie($request, $account);
    $this->container->get('session_manager.metadata_bag')->setCsrfTokenSeed('save-validation-fixture');
    $request->headers->add([
      'Accept' => 'application/vnd.api+json',
      'Content-Type' => 'application/vnd.api+json',
      'X-CSRF-Token' => $this->container->get('csrf_token')->get('X-CSRF-Token request header'),
    ]);
    $stack = $this->container->get('request_stack');
    $fixture = $stack->pop();
    $this->container->get('router.request_context')->fromRequest($request);
    $this->container->get('current_route_match')->resetRouteMatch();
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    try {
      return $this->container->get('http_kernel')->handle($request);
    }
    finally {
      if ($fixture !== NULL) {
        $stack->push($fixture);
      }
    }
  }

  /**
   * Verifies the product rejection left the report and agent work untouched.
   *
   * @param list<array<string, mixed>> $checks
   *   The original check snapshots.
   */
  private function assertRejected(array $checks): void {
    $this->assertStoredCategory($this->source);
    $this->assertSame('Text A', $this->stored($this->report)->get('body')->value);
    $this->assertSame($checks, $this->checks($this->report));
    $this->assertSame([], $this->decisionEvents());
    $this->assertOpen();
  }

}
