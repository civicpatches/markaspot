<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Cache\MemoryBackend;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Proves exact totals after warming ordinary and narrowed report reads.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentReportListCountKernelTest extends AgentReportListTestBase {

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->getDefinition('cache.default')
      ->setFactory(NULL)
      ->setClass(AgentReportListCountFixtureCache::class)
      ->setArguments([new Reference('datetime.time')]);
  }

  /**
   * Verifies page size, active filters and eligibility changes independently.
   */
  public function testWarmCountsStayFreshAndPerAccount(): void {
    $first = $this->report('Match', $this->officeA);
    $second = $this->report('Match', $this->officeA);
    $different = $this->report('Different category', $this->officeA, category: $this->third);
    $ordinaryOnly = $this->report('Match', $this->officeA);
    $other = $this->report('Match', $this->officeB);
    $otherAgain = $this->report('Match', $this->officeB);
    $closed = $this->propose($first);
    foreach ([$second, $different, $other, $otherAgain] as $report) {
      $this->propose($report);
    }

    $base = ['sort' => 'created', 'page' => ['limit' => 1]];
    $filter = ['field_category.meta.drupal_internal__target_id' => (string) $this->source->id()];
    $active = $base + ['filter' => $filter];
    $this->assertPage($this->get(self::COLLECTION, $base, $this->operator), [$first], 6);
    $cache = $this->container->get('cache.default');
    $this->assertInstanceOf(AgentReportListCountFixtureCache::class, $cache);
    $this->assertSame([6], $cache->reportTotals());
    $this->assertPage($this->get(self::COLLECTION, $base, $this->operator), [$first], 6);
    $full = $this->narrowing() + $base;
    $result = $this->get(self::COLLECTION, $full, $this->operator);
    $this->assertNotSame('HIT', $result[0]->headers->get('X-Drupal-Dynamic-Cache'));
    $this->assertTrue($result[0]->headers->hasCacheControlDirective('no-store'));
    $this->assertPage($result, [$first], 5);
    $this->assertPage($this->get(self::COLLECTION, $this->narrowing() + $active, $this->operator), [$first], 4);

    $moderated = $this->narrowing() + $active;
    $this->assertPage($this->get(self::COLLECTION, $moderated, $this->moderatorA), [$first], 2);
    $this->database->update('markaspot_agent_proposal')
      ->fields(['open_slot' => NULL, 'end_kind' => 'obsolete'])
      ->condition('id', $closed)->execute();

    $result = $this->get(self::COLLECTION, $full, $this->operator);
    $this->assertPage($result, [$second], 4);
    $this->assertTrue($result[0]->headers->hasCacheControlDirective('no-store'));
    $this->assertNotSame('HIT', $result[0]->headers->get('X-Drupal-Dynamic-Cache'));
    $this->assertPage($this->get(self::COLLECTION, $moderated, $this->moderatorA), [$second], 1);
    $this->assertPage($this->get(self::COLLECTION, $moderated, $this->moderatorB), [$other], 2);
    $this->assertSame([6], $cache->reportTotals());
    $this->assertPage($this->get(self::COLLECTION, $base, $this->operator), [$first], 6);
    $ordinary = ['filter' => $filter, 'sort' => 'created'];
    $ordinaryRows = [$first, $second, $ordinaryOnly, $other, $otherAgain];
    $this->assertPage($this->get(self::COLLECTION, $ordinary, $this->operator), $ordinaryRows, 5);
  }

}

/**
 * Inspects the in-memory count cache backing the requests in this test.
 */
final class AgentReportListCountFixtureCache extends MemoryBackend {

  /**
   * Returns the live entries written by the shipped count wrapper.
   *
   * @return list<int>
   *   Cached report totals.
   */
  public function reportTotals(): array {
    $totals = [];
    foreach (array_keys($this->cache) as $cid) {
      if (str_starts_with($cid, 'markaspot_nuxt:jsonapi_count:node--service_request:') && ($item = $this->get($cid))) {
        $totals[] = (int) $item->data;
      }
    }
    return $totals;
  }

}
