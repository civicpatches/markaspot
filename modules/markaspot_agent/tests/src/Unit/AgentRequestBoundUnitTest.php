<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Unit;

use Drupal\markaspot_agent\AgentBudget;
use Drupal\markaspot_agent\AgentRequestBound;
use Drupal\markaspot_agent\Exception\AgentRequestPolicyException;
use Drupal\markaspot_agent\Exception\AgentRequestTooLargeException;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Proves the full serialized byte bound and refusal before transport.
 */
#[Group('markaspot_agent')]
final class AgentRequestBoundUnitTest extends UnitTestCase {

  /**
   * Counts escaped and multibyte values, metadata, and tool definitions.
   */
  public function testExactSerializedSize(): void {
    $text = "Straße 東京 💧\"\\\n/";
    $payload = $this->payload($text);
    $json = json_encode($payload, JSON_THROW_ON_ERROR);
    $this->assertGreaterThan(strlen($text), strlen(json_encode($text, JSON_THROW_ON_ERROR)));
    $this->assertStringContainsString('\\u00df', $json);
    $this->assertStringContainsString('\\/', $json);
    $this->assertSame(strlen($json) + 1_000, AgentRequestBound::check($json));
    $utf8 = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $this->assertSame(strlen($utf8) + 1_000, AgentRequestBound::check($utf8));
    $this->assertGreaterThan(AgentRequestBound::check($utf8), AgentRequestBound::check($json));
  }

  /**
   * Accepts the exact ceiling and refuses one extra encoded byte.
   */
  public function testBoundAtTransport(): void {
    $empty = json_encode($this->payload(''), JSON_THROW_ON_ERROR);
    $padding = AgentBudget::REQUEST_LIMIT - AgentRequestBound::check($empty);
    $body = json_encode($this->payload(str_repeat('x', $padding)), JSON_THROW_ON_ERROR);
    $this->assertSame(AgentBudget::REQUEST_LIMIT, AgentRequestBound::check($body));
    $sent = 0;
    $guard = AgentRequestBound::middleware(static function () use (&$sent): FulfilledPromise {
      $sent++;
      return new FulfilledPromise(new Response());
    });
    $guard(new Request('POST', 'https://fixture.invalid', [], $body), []);
    $bound = NULL;
    try {
      $larger = json_encode($this->payload(str_repeat('x', $padding + 1)), JSON_THROW_ON_ERROR);
      AgentRequestBound::withTransportTimeout(
        20.0,
        static fn (): array => [$guard(new Request('POST', 'https://fixture.invalid', [], $larger), [])],
        recordBound: static function (int $size) use (&$bound): void {
          $bound = $size;
        },
      );
      $this->fail('Transport should never see the oversized body.');
    }
    catch (AgentRequestTooLargeException) {
      $this->assertSame(1, $sent);
      $this->assertSame(AgentBudget::REQUEST_LIMIT + 1, $bound);
    }
  }

  /**
   * Fails closed if provider settings omit or change the completion limit.
   */
  #[DataProvider('unsafeLimits')]
  public function testUnsafeCompletionLimit(array $limit): void {
    $payload = $limit + array_diff_key($this->payload('text'), ['max_tokens' => TRUE]);
    $this->expectException(AgentRequestPolicyException::class);
    AgentRequestBound::check(json_encode($payload, JSON_THROW_ON_ERROR));
  }

  /**
   * Supplies unsafe completion limits.
   */
  public static function unsafeLimits(): iterable {
    yield 'omitted' => [[]];
    yield 'raised' => [['max_tokens' => 2_000]];
    yield 'raised alternate' => [['max_completion_tokens' => 2_000]];
    yield 'ambiguous' => [['max_tokens' => 1_000, 'max_completion_tokens' => 1_000]];
  }

  /**
   * Provides a representative Stage 1 JSON body.
   */
  private function payload(string $text): array {
    return [
      'model' => 'fixture',
      'messages' => [['role' => 'user', 'content' => $text]],
      'tools' => [['type' => 'function', 'function' => ['name' => 'read_report']]],
      'tool_choice' => 'auto',
      'max_tokens' => 1_000,
    ];
  }

}
