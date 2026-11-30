<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\group\Entity\Group;
use Drupal\markaspot_agent\AgentSettings;
use Drupal\markaspot_agent\Enum\CityState;
use Drupal\services_api_key_auth\Entity\ApiKey;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group as TestGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Response;

/**
 * Proves the private row signs for the ordinary dashboard list.
 */
#[TestGroup('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentListSignKernelTest extends AgentReportListTestBase {

  /**
   * Counts service request loads during the observed signs request.
   */
  private ?int $reportLoads = NULL;

  /**
   * Category reads ignore open proposals for another capability.
   */
  public function testListAndSignsOnlyReadTheCategoryCapability(): void {
    $otherOnly = $this->report('Other capability only', $this->officeA);
    $both = $this->report('Category and other capability', $this->officeA);
    $this->propose($otherOnly, target: $this->third, capability: 'another_capability');
    $this->propose($both);
    $this->propose($both, target: $this->third, capability: 'another_capability');
    $ids = [$otherOnly->uuid(), $both->uuid()];

    $this->assertPage($this->get(self::COLLECTION, $this->narrowing(), $this->moderatorA), [$both], 1);
    $this->assertSigns([$both->uuid() => $this->target->getName()], $this->signs($ids, $this->moderatorA));
  }

  /**
   * Open proposals remain decidable while the enabled city cannot check.
   */
  #[DataProvider('enabledCityStates')]
  public function testOpenProposalReadsInEnabledCity(CityState $state): void {
    $report = $this->report('Open proposal', $this->officeA);
    $withoutProposal = $this->report('Without proposal', $this->officeA);
    $this->propose($report);
    $settings = $this->container->get(AgentSettings::class);
    $city = (int) $this->city->id();

    match ($state) {
      CityState::Stopped => $settings->stop($city, $this->operator),
      CityState::AiOff => $this->database->update('group__field_nuxt_config')
        ->fields(['field_nuxt_config_value' => '{"features":{"aiProcessing":false}}'])
        ->condition('entity_id', $city)->execute(),
      CityState::ProviderWithoutTools => $this->config('markaspot_ai.settings')
        ->set('default_provider', 'anthropic')->save(),
      CityState::DailyLimit => $this->database->update('markaspot_agent_city')
        ->fields(['limit_until' => $this->container->get('datetime.time')->getCurrentTime() + 3600])
        ->condition('gid', $city)->execute(),
      default => $this->fail('Unexpected fixture state.'),
    };
    $this->assertSame($state, $settings->cityState($city)['state']);

    $this->assertPage($this->get(self::COLLECTION, $this->narrowing(), $this->moderatorA), [$report], 1);
    $this->assertSigns(
      [$report->uuid() => $this->target->getName()],
      $this->signs([$report->uuid(), $withoutProposal->uuid()], $this->moderatorA),
    );
  }

  /**
   * Provides enabled states where the agent cannot run a check.
   */
  public static function enabledCityStates(): array {
    return [
      'stopped' => [CityState::Stopped],
      'city AI switched off' => [CityState::AiOff],
      'provider without tools' => [CityState::ProviderWithoutTools],
      'daily limit reached' => [CityState::DailyLimit],
    ];
  }

  /**
   * A disabled city cannot expose a proposal left open in storage.
   */
  public function testDisabledCityExposesNoOpenProposals(): void {
    $settings = $this->container->get(AgentSettings::class);
    $city = (int) $this->city->id();
    $this->assertTrue($settings->disable($city));
    $this->assertSame(CityState::Disabled, $settings->cityState($city)['state']);
    $report = $this->report('Open proposal in disabled city', $this->officeA);
    // Seed an open proposal so withdrawal cannot mask a broken read gate.
    $this->propose($report);

    $this->assertPage($this->get(self::COLLECTION, $this->narrowing(), $this->moderatorA), [], 0);
    [$response, $document] = $this->signs([$report->uuid()], $this->moderatorA);
    $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    $this->assertArrayNotHasKey($report->uuid(), $document);
  }

  /**
   * Restricts signs to requested UUIDs the acting account can decide.
   */
  public function testRequestedSignsRespectOfficeAndCityScope(): void {
    $a = $this->report('Office A', $this->officeA);
    $b = $this->report('Office B', $this->officeB);
    $unrequested = $this->report('Unrequested', $this->officeA);
    $withoutProposal = $this->report('No proposal', $this->officeA);
    $stale = $this->report('Stale target', $this->officeA);
    $moved = $this->report('Moved report', root: $this->otherCity);
    $other = $this->report('Other city', root: $this->otherCity);
    foreach ([$a, $b, $unrequested, $moved] as $report) {
      $this->propose($report);
    }
    $this->propose($other, $this->otherCity);
    $this->propose($stale, target: $this->third);
    $this->third->setUnpublished()->save();

    $ordinary = $this->get(self::COLLECTION, ['page' => ['limit' => 2], 'sort' => 'created'], $this->operator);
    $this->assertPage($ordinary, [$a, $b], 7);
    $visible = array_column($ordinary[1]['data'], 'id');
    $label = $this->target->getName();
    $this->assertSigns([$a->uuid() => $label, $b->uuid() => $label], $this->signs($visible, $this->operator));

    $requested = [
      ...$visible,
      $withoutProposal->uuid(),
      $stale->uuid(),
      $moved->uuid(),
      $other->uuid(),
      $this->container->get('uuid')->generate(),
    ];
    $this->assertSigns([$a->uuid() => $label], $this->signs($requested, $this->moderatorA));
    $this->assertSigns([$b->uuid() => $label], $this->signs($requested, $this->moderatorB));
    $this->assertTrue($a->access('update', $this->contractor));
    $this->assertFalse($a->get('field_category')->access('edit', $this->contractor));
    $this->assertSigns([], $this->signs($requested, $this->contractor));

    [$secondCity] = $this->signs($requested, $this->operator, $this->otherCity);
    $this->assertSame(404, $secondCity->getStatusCode());
    [$foreign] = $this->signs($requested, $this->moderatorA, $this->otherCity);
    $this->assertSame(404, $foreign->getStatusCode());
    [$invalid] = $this->signs($requested, $this->moderatorA, $this->officeA);
    $this->assertSame(404, $invalid->getStatusCode());
  }

  /**
   * Loads only requested reports with an open proposal in the addressed city.
   */
  public function testIneligibleUuidsDoNotLoadReports(): void {
    $local = $this->report('Office A', $this->officeA);
    $this->propose($local);
    $foreign = $this->report('Other city', root: $this->otherCity);
    $this->propose($foreign, $this->otherCity);
    $withoutProposal = $this->report('No proposal', $this->officeA);
    $otherCapability = $this->report('Other capability', $this->officeA);
    $this->propose($otherCapability, capability: 'another_capability');
    $closed = $this->report('Closed proposal', $this->officeA);
    $proposal = $this->propose($closed);
    $this->obsoleteProposal($proposal);
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $uuids = [
      $foreign->uuid(), $withoutProposal->uuid(), $otherCapability->uuid(), $closed->uuid(), $this->container->get('uuid')->generate(),
    ];

    $this->reportLoads = 0;
    $this->assertSigns([], $this->signs($uuids, $this->moderatorA));
    $this->assertSame(0, $this->reportLoads);
    $uuids[] = $local->uuid();
    $this->assertSigns([$local->uuid() => $this->target->getName()], $this->signs($uuids, $this->moderatorA));
    $this->assertSame(1, $this->reportLoads);
  }

  /**
   * Counts service request entities loaded from storage.
   *
   * @param \Drupal\node\NodeInterface[] $nodes
   *   The loaded nodes.
   */
  #[Hook('node_load')]
  public function observeReportLoads(array $nodes): void {
    if ($this->reportLoads === NULL) {
      return;
    }
    foreach ($nodes as $node) {
      if ($node->bundle() === 'service_request') {
        $this->reportLoads++;
      }
    }
  }

  /**
   * Rejects oversized batches and accepts exactly 100 UUIDs.
   */
  public function testUuidLimit(): void {
    $report = $this->report('Office A', $this->officeA);
    $this->propose($report);
    $uuids = array_fill(0, 100, $report->uuid());
    $this->assertSigns([$report->uuid() => $this->target->getName()], $this->signs($uuids, $this->moderatorA));
    $uuids[] = $report->uuid();
    [$response] = $this->signs($uuids, $this->moderatorA);
    $this->assertSame(400, $response->getStatusCode());
    $this->assertSigns([], $this->signs([], $this->moderatorA));
  }

  /**
   * Reads the same URL and session afresh after a proposal ends.
   */
  public function testClosedProposalDisappearsFromWarmRead(): void {
    $report = $this->report('Office A', $this->officeA);
    $proposal = $this->propose($report);
    $requested = [$report->uuid()];
    $expected = [$report->uuid() => $this->target->getName()];
    $this->assertSigns($expected, $this->signs($requested, $this->moderatorA));
    $this->assertSigns($expected, $this->signs($requested, $this->moderatorA));
    $this->obsoleteProposal($proposal);
    $this->assertSigns([], $this->signs($requested, $this->moderatorA));
  }

  /**
   * Rejects anonymous and non-cookie credentials even for eligible reports.
   */
  public function testOnlyCookieAuthenticationCanReadSigns(): void {
    $report = $this->report('Office A', $this->officeA);
    $this->propose($report);
    $requested = [$report->uuid()];

    $key = bin2hex(random_bytes(20));
    ApiKey::create([
      'id' => 'list-sign-fixture',
      'label' => 'Fictional list sign account',
      'key' => $key,
      'user_uuid' => $this->operator->uuid(),
    ])->save();
    $password = bin2hex(random_bytes(20));
    $this->moderatorA->setPassword($password)->save();
    $basic = [
      'PHP_AUTH_USER' => $this->moderatorA->getAccountName(),
      'PHP_AUTH_PW' => $password,
    ];

    $cases = [
      [NULL, []],
      [NULL, ['HTTP_API_KEY' => $key]],
      [NULL, $basic],
      [$this->moderatorA, ['HTTP_API_KEY' => $key]],
      [$this->moderatorA, $basic],
    ];
    foreach ($cases as [$cookie, $headers]) {
      [$response, $document] = $this->signs($requested, $cookie, headers: $headers);
      $this->assertSame(403, $response->getStatusCode());
      $this->assertArrayNotHasKey($report->uuid(), $document);
    }
    $this->assertSigns([$report->uuid() => $this->target->getName()], $this->signs($requested, $this->moderatorA));
  }

  /**
   * Opening a proposal and reading its sign leaves report outputs unchanged.
   */
  public function testReportOutputsAreUnchanged(): void {
    $report = $this->report('Office A', $this->officeA);
    $georeport = '/georeport/v2/requests/' . $report->get('request_id')->value . '.json';
    $reads = [
      [self::COLLECTION . '/' . $report->uuid(), [], $this->moderatorA],
      [self::COLLECTION, [], $this->moderatorA],
      [$georeport, ['_format' => 'json'], NULL],
    ];
    $before = [];
    foreach ($reads as [$path, $params, $actor]) {
      [$response, $document] = $this->get($path, $params, $actor);
      $this->assertSame(200, $response->getStatusCode());
      $before[$path] = $document;
    }
    $this->assertSame('paving', $before[$georeport][0]['service_code']);

    $this->propose($report);
    $this->assertSigns([$report->uuid() => $this->target->getName()], $this->signs([$report->uuid()], $this->moderatorA));
    foreach (['cache.dynamic_page_cache', 'cache.page'] as $bin) {
      $this->container->get($bin)->deleteAll();
    }
    foreach ($reads as [$path, $params, $actor]) {
      [$response, $document] = $this->get($path, $params, $actor);
      $this->assertSame(200, $response->getStatusCode());
      $this->assertSame($before[$path], $document);
    }
  }

  /**
   * Fetches signs on the real route using the same session as the report list.
   *
   * @param list<string> $uuids
   *   The requested UUIDs.
   * @param \Drupal\user\Entity\User|null $actor
   *   The cookie account, if present.
   * @param \Drupal\group\Entity\Group|null $city
   *   The addressed city, defaulting to the first fixture city.
   * @param array<string, string> $headers
   *   Additional server headers.
   *
   * @return array{0: \Symfony\Component\HttpFoundation\Response, 1: array}
   *   The response and decoded signs or error document.
   */
  private function signs(array $uuids, ?User $actor, ?Group $city = NULL, array $headers = []): array {
    $path = '/api/markaspot-agent/' . ($city ?? $this->city)->id() . '/list-signs';
    return $this->get($path, ['uuids' => implode(',', $uuids)], $actor, $headers + ['HTTP_ACCEPT' => 'application/json']);
  }

  /**
   * Asserts the exact object and its private cache headers.
   *
   * @param array<string, string> $expected
   *   The expected UUID-to-category map.
   * @param array{0: \Symfony\Component\HttpFoundation\Response, 1: array} $result
   *   The response and decoded map.
   */
  private function assertSigns(array $expected, array $result): void {
    [$response, $signs] = $result;
    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $this->assertEquals($expected, $signs);
    if ($expected === []) {
      $this->assertSame('{}', $response->getContent());
    }
    $this->assertTrue($response->headers->hasCacheControlDirective('private'));
    $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    $this->assertSame('0', $response->headers->getCacheControlDirective('max-age'));
    $this->assertNotSame('HIT', $response->headers->get('X-Drupal-Dynamic-Cache'));
  }

}
