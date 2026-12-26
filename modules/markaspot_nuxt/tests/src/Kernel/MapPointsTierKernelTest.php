<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_nuxt\Kernel;

use Drupal\Core\Site\Settings;
use Drupal\group\Entity\Group;
use Drupal\markaspot_nuxt\JsonApi\MapPointsBuilder;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group as TestGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Response;

/**
 * The map needs the operations dashboard in every jurisdiction it shows.
 */
#[TestGroup('markaspot_nuxt')]
#[RunTestsInSeparateProcesses]
final class MapPointsTierKernelTest extends MapPointsKernelTestBase {

  /**
   * Workspace on the "pro" tier.
   */
  private Group $pro;

  /**
   * Workspace on the "free" tier.
   */
  private Group $free;

  /**
   * Moderator of both workspaces.
   */
  private UserInterface $moderator;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->pro = $this->jurisdiction('Pro workspace', ['field_tier' => 'pro']);
    $this->free = $this->jurisdiction('Free workspace', ['field_tier' => 'free']);
    $this->report('PRO-1', ['field_jurisdiction' => [$this->pro->id()]]);
    $this->report('PRO-2', ['field_jurisdiction' => [$this->pro->id()], 'status' => 0]);
    $this->report('FREE-1', ['field_jurisdiction' => [$this->free->id()], 'field_geolocation' => NULL]);
    $this->moderator = $this->account('moderator', ['moderator'], [
      [$this->pro, ['jur-moderator']],
      [$this->free, ['jur-moderator']],
    ]);
    $this->container->get('current_user')->setAccount($this->moderator);
    $this->operate('saas');
  }

  /**
   * Every tier in every operating mode, on a root and on its child.
   */
  public function testTierMatrix(): void {
    $this->report('ROOT-1', ['field_jurisdiction' => [$this->rootJurisdiction->id()]]);
    $this->report('CHILD-1', ['field_jurisdiction' => [$this->childJurisdiction->id()]]);
    $matrix = [
      'pro' => ['saas' => 200, 'self_hosted' => 200, 'showcase' => 200],
      'heart' => ['saas' => 200, 'self_hosted' => 200, 'showcase' => 200],
      'premium' => ['saas' => 200, 'self_hosted' => 200, 'showcase' => 200],
      'community' => ['saas' => 200, 'self_hosted' => 200, 'showcase' => 200],
      'free' => ['saas' => 403, 'self_hosted' => 403, 'showcase' => 403],
      'starter' => ['saas' => 403, 'self_hosted' => 403, 'showcase' => 403],
      'no-such-tier' => ['saas' => 403, 'self_hosted' => 403, 'showcase' => 403],
      '' => ['saas' => 403, 'self_hosted' => 200, 'showcase' => 200],
    ];
    $actual = [];
    foreach ($matrix as $tier => $modes) {
      $this->rootJurisdiction->set('field_tier', $tier === '' ? NULL : $tier)->save();
      foreach (array_keys($modes) as $mode) {
        $this->operate($mode === 'self_hosted' ? 'self_hosted' : 'saas', $mode === 'showcase');
        $status = $this->filtered([$this->rootJurisdiction])->getStatusCode();
        $actual[$tier][$mode] = $status;
        // The child has no tier of its own and follows its root.
        $this->assertSame($status, $this->filtered([$this->childJurisdiction])->getStatusCode(), "$tier, $mode, child");
      }
    }
    $this->assertSame($matrix, $actual);
  }

  /**
   * One jurisdiction without the feature is enough, however it was reached.
   */
  public function testEveryJurisdictionAmongTheHitsCounts(): void {
    $this->assertSame(['PRO-1', 'PRO-2'], $this->answered($this->filtered([$this->pro])));
    $this->assertRefused($this->filtered([$this->free]));
    $this->assertRefused($this->filtered([$this->pro, $this->free]));
    $this->assertRefused($this->get(['mapPoints' => '1']));

    // The free workspace hides in a nested group next to a harmless filter.
    $nested = [
      'mapPoints' => '1',
      'filter' => [
        'outer' => ['group' => ['conjunction' => 'OR']],
        'inner' => ['group' => ['conjunction' => 'AND', 'memberOf' => 'outer']],
        'pro' => $this->condition([$this->pro], 'outer'),
        'free' => $this->condition([$this->free], 'inner'),
        'published' => ['condition' => ['path' => 'status', 'value' => '1', 'memberOf' => 'inner']],
      ],
    ];
    $this->assertRefused($this->get($nested));
    // The same filter without a hit in the free workspace is fine.
    $nested['filter']['published']['condition']['value'] = '0';
    $this->assertSame(['PRO-1', 'PRO-2'], $this->answered($this->get($nested)));

    // A report of both workspaces needs both.
    $this->report('SHARED-1', ['field_jurisdiction' => [$this->pro->id(), $this->free->id()]]);
    $shared = ['mapPoints' => '1', 'filter' => ['request_id' => 'SHARED-1']];
    $this->assertRefused($this->get($shared));
    $this->free->set('field_tier', 'heart')->save();
    $this->assertSame(['SHARED-1'], $this->answered($this->get($shared)));
  }

  /**
   * The tier is checked before the answer admits that there are too many.
   */
  public function testTierIsCheckedAboveTheLimit(): void {
    $this->container->set('markaspot_nuxt.map_points_builder', new MapPointsBuilder(
      $this->container->get('entity_type.manager'),
      $this->container->get('entity_field.manager'),
      $this->container->get('database'),
      $this->container->get('current_user'),
      $this->container->get('markaspot_nuxt.feature_scope_resolver'),
      1,
    ));
    $this->report('FREE-2', ['field_jurisdiction' => [$this->free->id()]]);
    $this->assertRefused($this->filtered([$this->free]));
    $response = $this->filtered([$this->pro]);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertFalse(json_decode((string) $response->getContent(), TRUE)['complete']);
  }

  /**
   * Every report counts, also when several queries read them.
   */
  public function testTierIsCheckedForEveryReport(): void {
    // Copies of PRO-1, more than one query reads at a time.
    $this->bulkReports(1500);
    $condition = ['path' => 'request_id', 'operator' => 'STARTS_WITH', 'value' => 'BULK-'];
    $copies = ['filter' => ['copies' => ['condition' => $condition]]];
    $move = fn(int $nid, Group $jurisdiction) => $this->database()->update('node__field_jurisdiction')
      ->fields(['field_jurisdiction_target_id' => $jurisdiction->id()])
      ->condition('entity_id', $nid)
      ->execute();
    foreach (['first' => 100000, 'last' => 101499] as $label => $nid) {
      $this->assertSame(1500, $this->map($copies)['total'], $label);
      $move($nid, $this->free);
      $this->assertRefused($this->get(['mapPoints' => '1'] + $copies));
      $move($nid, $this->pro);
    }
  }

  /**
   * Without a hit there is nothing to check.
   */
  public function testNoHits(): void {
    $empty = ['complete' => TRUE, 'total' => 0, 'withoutPosition' => 0, 'points' => []];
    $this->assertSame($empty, $this->map(['filter' => ['request_id' => 'NONE']]));
  }

  /**
   * Only platform administrators are exempt, as in the dashboard.
   */
  public function testPlatformAdministratorsAreExempt(): void {
    $both = [[$this->pro, []], [$this->free, []]];
    $administrator = $this->account('administrator', ['administrator'], $both);
    foreach ([$administrator, User::load(1)] as $account) {
      $answer = $this->map([], $account);
      $this->assertSame(1, $answer['withoutPosition'], 'The report of the free workspace is among the hits.');
      $this->assertContains('PRO-1', $this->numbers($answer));
    }

    $editors = [[$this->pro, ['jur-editorial']], [$this->free, ['jur-editorial']]];
    $tenant_admins = [[$this->pro, ['jur-tenant_admin']], [$this->free, ['jur-tenant_admin']]];
    foreach ([
      $this->account('editor', ['editorial_board'], $editors),
      $this->account('tenant-admin', [], $tenant_admins),
    ] as $account) {
      $this->container->get('current_user')->setAccount($account);
      $this->assertRefused($this->filtered([$this->free]));
      $this->assertSame(['PRO-1', 'PRO-2'], $this->answered($this->filtered([$this->pro])));
    }
  }

  /**
   * A reference to a deleted jurisdiction proves no tier.
   */
  public function testMissingJurisdictionIsRefused(): void {
    $this->operate('self_hosted');
    $this->report('ROOT-1', ['field_jurisdiction' => [$this->rootJurisdiction->id()]]);
    $query = ['mapPoints' => '1', 'filter' => ['request_id' => 'ROOT-1']];
    $this->assertSame(['ROOT-1'], $this->answered($this->get($query)));
    $this->database()->update('node__field_jurisdiction')
      ->fields(['field_jurisdiction_target_id' => 99999])
      ->condition('field_jurisdiction_target_id', $this->rootJurisdiction->id())
      ->execute();
    $this->assertRefused($this->get($query));
  }

  /**
   * Requests the map filtered by jurisdictions, as the dashboard does.
   *
   * @param list<\Drupal\group\Entity\Group> $jurisdictions
   *   Jurisdictions.
   */
  private function filtered(array $jurisdictions): Response {
    return $this->get(['mapPoints' => '1', 'filter' => ['jurisdiction' => $this->condition($jurisdictions)]]);
  }

  /**
   * Builds a jurisdiction condition of a JSON:API filter.
   *
   * @param list<\Drupal\group\Entity\Group> $jurisdictions
   *   Jurisdictions.
   * @param string|null $member_of
   *   Filter group the condition belongs to.
   *
   * @return array<string, mixed>
   *   The condition.
   */
  private function condition(array $jurisdictions, ?string $member_of = NULL): array {
    return [
      'condition' => array_filter([
        'path' => 'field_jurisdiction.meta.drupal_internal__target_id',
        'operator' => 'IN',
        'value' => array_map(static fn(Group $group): string => (string) $group->id(), $jurisdictions),
        'memberOf' => $member_of,
      ]),
    ];
  }

  /**
   * Returns the request numbers of a successful answer.
   *
   * @return list<string>
   *   Request numbers.
   */
  private function answered(Response $response): array {
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    return $this->numbers(json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR));
  }

  /**
   * Asserts a refusal that carries no point.
   */
  private function assertRefused(Response $response): void {
    $this->assertSame(403, $response->getStatusCode(), (string) $response->getContent());
    $this->assertArrayNotHasKey('points', json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR));
    $this->assertStringContainsString('plan', (string) $response->getContent());
  }

  /**
   * Switches the operating mode and the enterprise showcase.
   */
  private function operate(string $mode, bool $showcase = FALSE): void {
    new Settings(['markaspot_operating_mode' => $mode] + Settings::getAll());
    $this->config('markaspot_nuxt.settings')->set('enterprise_showcase', $showcase ? 'enabled' : NULL)->save();
  }

}
