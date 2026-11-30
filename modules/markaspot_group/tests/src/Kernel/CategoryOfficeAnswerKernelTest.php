<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_group\Kernel;

use Drupal\Core\Cache\NullBackend;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\markaspot_group\Service\CategoryRouting;
use Drupal\node\Entity\Node;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Proves that the category-only answer agrees with the real report save.
 */
#[Group('markaspot_group')]
#[RunTestsInSeparateProcesses]
final class CategoryOfficeAnswerKernelTest extends CategoryRoutingTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['jsonapi', 'serialization'];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->setParameter('install_profile', NULL);
    $container->register('test.jsonapi_resource_cache', NullBackend::class)->setArguments(['jsonapi_resource_types']);
    $container->getDefinition('jsonapi.resource_type.repository')->replaceArgument(3, new Reference('test.jsonapi_resource_cache'));
  }

  /**
   * The answer is quiet and its after list equals the stored offices.
   *
   * @param bool $single
   *   Whether to use single-office mode.
   * @param string $category
   *   The proposed category.
   * @param list<string> $before
   *   The report's initial offices.
   * @param list<string> $expected
   *   The expected offices in stored order.
   * @param string|null $office
   *   The office derived from the proposed category.
   */
  #[DataProvider('categoryCases')]
  public function testAnswerMatchesSave(bool $single, string $category, array $before, array $expected, ?string $office): void {
    $report = $this->createReport($single, $before);
    $answer = $this->assertQuietAnswer($report, $category, $before, $expected, $office);

    $report->set('field_category', $this->categories[$category]->id())->save();

    $this->assertStoredRouting($report, $category, $expected);
    $this->assertSame($answer['after'], _markaspot_group_field_target_ids($this->reloadReport($report), 'field_organisation'));
  }

  /**
   * A same-save manual assignment or assignee takes precedence.
   */
  #[DataProviderExternal(CategorySaveCharacterizationKernelTest::class, 'overrideCases')]
  public function testAnswerScope(bool $single, string $field): void {
    $report = $this->createReport($single, ['original']);
    $answer = $this->assertQuietAnswer($report, 'local', ['original'], ['local'], 'local');

    $report->set('field_category', $this->categories['local']->id());
    $report->set($field, $field === 'field_assignee' ? $this->assignee->id() : $this->offices['manual']->id());
    $report->save();

    $this->assertStoredRouting($report, 'local', ['manual']);
    $this->assertNotSame($answer['after'], _markaspot_group_field_target_ids($this->reloadReport($report), 'field_organisation'));
  }

  /**
   * A category-only JSON:API PATCH stores the predicted office.
   */
  public function testCategoryOnlyJsonApiPatch(): void {
    $report = $this->createReport(TRUE, ['original']);
    $answer = $this->assertQuietAnswer($report, 'root', ['original'], ['root'], 'root');

    $this->installConfig(['jsonapi']);
    $this->config('jsonapi.settings')->set('read_only', FALSE)->save();
    $this->container->get('router.builder')->rebuild();
    $payload = ['data' => [
      'type' => 'node--service_request',
      'id' => $report->uuid(),
      'relationships' => [
        'field_category' => ['data' => [
          'type' => 'taxonomy_term--service_category',
          'id' => $this->categories['root']->uuid(),
        ]],
      ],
    ]];
    $request = Request::create('http://localhost/jsonapi/node/service_request/' . $report->uuid(), 'PATCH', content: json_encode($payload, JSON_THROW_ON_ERROR));
    // Exercise the Drupal cookie provider and JSON:API without a network hop.
    $session = new Session(new MockArraySessionStorage());
    $session->start();
    $session->set('uid', 1);
    $request->setSession($session);
    $name = $this->container->get('session_configuration')->getOptions($request)['name'];
    $request->cookies->set($name, $session->getId());
    $this->container->get('session_manager.metadata_bag')->setCsrfTokenSeed('category-routing-fixture');
    $request->headers->add([
      'Accept' => 'application/vnd.api+json',
      'Content-Type' => 'application/vnd.api+json',
      'X-CSRF-Token' => $this->container->get('csrf_token')->get('X-CSRF-Token request header'),
    ]);
    $this->container->get('router.request_context')->fromRequest($request);
    $this->container->get('current_route_match')->resetRouteMatch();
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());

    $response = $this->container->get('http_kernel')->handle($request);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertStoredRouting($report, 'root', ['root']);
    $this->assertSame($answer['after'], _markaspot_group_field_target_ids($this->reloadReport($report), 'field_organisation'));
  }

  /**
   * Hierarchy integrity warnings stay quiet only during the answer.
   */
  public function testBrokenHierarchyAnswerIsQuiet(): void {
    $report = $this->createReport(TRUE, ['original']);
    $areaId = $this->area->id();
    $database = $this->container->get('database');
    // A group save would reject this legacy integrity problem.
    $database->update('group__field_parent_jurisdiction')
      ->fields(['field_parent_jurisdiction_target_id' => $areaId])
      ->condition('entity_id', $areaId)
      ->execute();
    $this->container->get('entity_type.manager')->getStorage('group')->resetCache([$areaId]);
    $this->container->get('markaspot_group.hierarchy_resolver')->resetCache();

    $answer = $this->assertQuietAnswer($report, 'unmapped', ['original'], ['original'], NULL);
    $warnings = $database->select('watchdog', 'w')
      ->condition('message', 'Circular parent reference detected at jurisdiction @id.')
      ->countQuery();
    $count = (int) $warnings->execute()->fetchField();
    $report->set('field_category', $this->categories['unmapped']->id())->save();

    $this->assertGreaterThan($count, (int) $warnings->execute()->fetchField());
    $this->assertStoredRouting($report, 'unmapped', ['original']);
    $this->assertSame($answer['after'], _markaspot_group_field_target_ids($this->reloadReport($report), 'field_organisation'));
  }

  /**
   * Asserts the three values and that the call changes no report state.
   *
   * @param \Drupal\node\Entity\Node $report
   *   The stored report.
   * @param string $category
   *   The proposed category.
   * @param list<string> $before
   *   Expected offices before the change.
   * @param list<string> $after
   *   Expected offices after the change.
   * @param string|null $office
   *   Expected office derived from the category itself.
   *
   * @return array{before: list<int>, after: list<int>, category_organisation: ?int}
   *   The three values returned by the routing service.
   */
  private function assertQuietAnswer(Node $report, string $category, array $before, array $after, ?string $office): array {
    $this->container->get('queue')->get('category_routing_test')->createItem((int) $report->id());
    $fields = $report->toArray();
    $relations = $this->relationshipRows();
    $counts = $this->sideEffectCounts();

    $routing = $this->container->get('markaspot_group.category_routing');
    $this->assertInstanceOf(CategoryRouting::class, $routing);
    $answer = $routing->forCategory($report, (int) $this->categories[$category]->id());

    $this->assertSame($fields, $report->toArray());
    $this->assertSame($fields, $this->reloadReport($report)->toArray());
    $this->assertSame($relations, $this->relationshipRows());
    $this->assertSame($counts, $this->sideEffectCounts());
    $beforeIds = $this->officeIds($before);
    $afterIds = $this->officeIds($after);
    sort($beforeIds);
    sort($afterIds);
    $this->assertSame([
      'before' => $beforeIds,
      'after' => $afterIds,
      'category_organisation' => $office === NULL ? NULL : (int) $this->offices[$office]->id(),
    ], $answer);
    return $answer;
  }

  /**
   * Returns all stored group relationship rows.
   *
   * @return array
   *   Relationships in ID order.
   */
  private function relationshipRows(): array {
    return $this->container->get('database')->select('group_relationship_field_data', 'r')
      ->fields('r')->orderBy('id')->execute()->fetchAllAssoc('id', FetchAs::Associative);
  }

  /**
   * Counts the persisted records and collected mail before and after a call.
   *
   * @return array<string, int>
   *   Counts keyed by side effect.
   */
  private function sideEffectCounts(): array {
    return [
      'reports' => $this->rowCount('node'),
      'relations' => $this->rowCount('group_relationship'),
      'revisions' => $this->rowCount('node_revision'),
      'mail' => count($this->mailRecipients()),
      'queue' => $this->rowCount('queue'),
      'logs' => $this->rowCount('watchdog'),
    ];
  }

  /**
   * Returns the number of rows in a fixture's database table.
   */
  private function rowCount(string $table): int {
    return (int) $this->container->get('database')->select($table)->countQuery()->execute()->fetchField();
  }

}
