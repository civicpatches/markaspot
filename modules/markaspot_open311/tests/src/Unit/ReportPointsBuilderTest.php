<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_open311\Unit;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\markaspot_open311\Query\ReportReadScope;
use Drupal\markaspot_open311\Service\GeoreportProcessorService;
use Drupal\markaspot_open311\Service\ReportPointsBuilder;
use Drupal\markaspot_open311\Service\SearchApiQueryService;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests how the map points query is assembled.
 */
#[Group('markaspot_open311')]
#[CoversClass(ReportPointsBuilder::class)]
final class ReportPointsBuilderTest extends UnitTestCase {

  /**
   * Every scope operation of the request list runs, in the same order.
   */
  #[DataProvider('providerClaims')]
  public function testAppliesTheScopeOfTheRequestList(bool $unreadable, array $expectedCalls): void {
    $calls = [];
    $conditions = [];
    $ranges = [];
    $query = $this->createStub(QueryInterface::class);
    $query->method('condition')->willReturnCallback(
      static function (mixed $field, mixed $value = NULL, mixed $operator = NULL) use (&$conditions, $query): QueryInterface {
        $conditions[] = [$field, $value, $operator];
        return $query;
      },
    );
    $query->method('exists')->willReturnCallback(
      static function (string $field) use (&$conditions, $query): QueryInterface {
        $conditions[] = [$field, 'exists', NULL];
        return $query;
      },
    );
    $query->method('range')->willReturnCallback(
      static function (?int $start = NULL, ?int $length = NULL) use (&$ranges, $query): QueryInterface {
        $ranges[] = [$start, $length];
        return $query;
      },
    );
    $query->method('execute')->willReturn([]);

    $account = $this->createStub(AccountInterface::class);
    $parameters = ['jurisdiction_id' => 'town', 'langcode' => 'de'];

    $processor = $this->createMock(GeoreportProcessorService::class);
    $processor->expects($this->once())
      ->method('createNodeQuery')
      ->with($parameters, $account, TRUE)
      ->willReturn($query);
    $processor->method('resolveJurisdictionId')->with($parameters)->willReturn(7);
    $processor->expects($this->once())
      ->method('applyRequestListSort')
      ->with($query, ['field' => 'created', 'direction' => 'DESC']);

    $scope = $this->createStub(ReportReadScope::class);
    $scope->method('currentRequestUsesApiKey')->willReturn(TRUE);
    $scope->method('anonymousJurisdictionClaimIsUnreadable')->willReturnCallback(
      static function (array $claim, ?int $id) use (&$calls, $parameters, $unreadable): bool {
        $calls[] = 'unreadable';
        self::assertSame([$parameters, 7], [$claim, $id]);
        return $unreadable;
      },
    );
    foreach (['applyInvalidJurisdictionClaimScope' => 'invalid', 'applyApiKeyJurisdictionReadScope' => 'key'] as $method => $name) {
      $scope->method($method)->willReturnCallback(
        static function (QueryInterface $target, array $claim, ?int $id) use (&$calls, $name, $query, $parameters): void {
          $calls[] = $name;
          self::assertSame([$query, $parameters, 7], [$target, $claim, $id]);
        },
      );
    }
    $scope->method('applyAnonymousWorkspaceReadScope')->willReturnCallback(
      static function (QueryInterface $target) use (&$calls, $query): void {
        $calls[] = 'workspace';
        self::assertSame($query, $target);
      },
    );

    $time = $this->createStub(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(1700000000);

    $builder = new ReportPointsBuilder(
      $processor,
      $scope,
      $account,
      $this->createStub(EntityTypeManagerInterface::class),
      $this->createStub(EntityFieldManagerInterface::class),
      $this->createStub(Connection::class),
      $time,
      $this->getConfigFactoryStub(['markaspot_open311.settings' => ['bundle' => 'service_request']]),
      $this->createStub(SearchApiQueryService::class),
    );
    $result = $builder->build('town', 'de');

    $this->assertSame($expectedCalls, $calls);
    $this->assertSame([[0, 10001]], $ranges);
    $this->assertContains(['status', 1, NULL], $conditions);
    $this->assertContains(['changed', 1700000000, '<'], $conditions);
    $this->assertContains(['type', 'service_request', NULL], $conditions);
    $this->assertSame($unreadable, in_array(['nid', [0], 'IN'], $conditions, TRUE));
    $this->assertSame('{"total":0,"complete":true,"categories":{},"statuses":{},"points":[]}', json_encode($result));
  }

  /**
   * The backend only searches the public texts of the reports in the index.
   */
  public function testSearchIsRestrictedBeforeItsLimit(): void {
    $query = $this->createStub(QueryInterface::class);
    $query->method('range')->willReturnSelf();
    $query->method('condition')->willReturnSelf();
    $query->method('exists')->willReturnSelf();
    $query->method('execute')->willReturn([7 => '7', 3 => '3']);
    $processor = $this->createStub(GeoreportProcessorService::class);
    $processor->method('createNodeQuery')->willReturn($query);
    $account = $this->createStub(AccountInterface::class);

    $service = $this->createMock(SearchApiQueryService::class);
    $service->method('isAvailable')->willReturn(TRUE);
    $service->expects($this->once())
      ->method('search')
      ->with('giraffe', $account, [
        'jurisdiction_nids' => ['7', '3'],
        'fulltext_fields' => ['title', 'body', 'request_id', 'address_line1', 'postal_code'],
        'published_only' => TRUE,
        'require_words' => TRUE,
        'limit' => PHP_INT_MAX,
      ])
      ->willReturn([]);

    $builder = new ReportPointsBuilder(
      $processor,
      $this->createStub(ReportReadScope::class),
      $account,
      $this->createStub(EntityTypeManagerInterface::class),
      $this->createStub(EntityFieldManagerInterface::class),
      $this->createStub(Connection::class),
      $this->createStub(TimeInterface::class),
      $this->getConfigFactoryStub(['markaspot_open311.settings' => []]),
      $service,
    );
    $this->assertSame(0, $builder->build('town', 'de', 'giraffe')['total']);
  }

  /**
   * A readable and an unreadable jurisdiction claim.
   */
  public static function providerClaims(): array {
    return [
      'readable' => [FALSE, ['invalid', 'unreadable', 'key', 'workspace']],
      'unreadable' => [TRUE, ['invalid', 'unreadable', 'workspace']],
    ];
  }

}
