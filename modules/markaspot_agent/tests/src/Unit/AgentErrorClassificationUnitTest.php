<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Unit;

use Drupal\markaspot_agent\AgentErrorClassification;
use Drupal\markaspot_agent\Enum\AttemptError;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_ai\Exception\ToolChatException;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Proves the fixed mapping from Stage 1 reasons to scheduling outcomes.
 */
#[Group('markaspot_agent')]
final class AgentErrorClassificationUnitTest extends UnitTestCase {

  /**
   * Covers the documented reasons and whether they count as attempts.
   */
  #[DataProvider('reasons')]
  public function testProviderReason(string $reason, AttemptError $expected, bool $transient, bool $disruption, bool $releases, ?Cause $cause): void {
    $error = AgentErrorClassification::fromProvider(new ToolChatException($reason));
    $this->assertSame($expected, $error);
    $this->assertSame($transient, $error->isTransient());
    $this->assertSame($disruption, $error->isDisruption());
    $this->assertSame($releases, $error->releasesSlot());
    $this->assertSame($cause, AgentErrorClassification::resultCause($error));
  }

  /**
   * Lists Stage 1's reason vocabulary and fixed scheduling classifications.
   */
  public static function reasons(): iterable {
    yield 'unsupported' => ['provider_unsupported', AttemptError::UnsupportedProvider, FALSE, FALSE, TRUE, NULL];
    yield 'mismatch' => ['target_mismatch', AttemptError::Paused, FALSE, FALSE, TRUE, NULL];
    yield 'sovereign' => ['sovereign_blocked', AttemptError::SovereignBlocked, FALSE, TRUE, TRUE, NULL];
    yield 'missing' => ['key_missing', AttemptError::KeyMissing, FALSE, TRUE, TRUE, NULL];
    yield 'invalid' => ['key_invalid', AttemptError::KeyInvalid, FALSE, TRUE, TRUE, NULL];
    yield 'host' => ['host_mismatch', AttemptError::HostMismatch, FALSE, TRUE, TRUE, NULL];
    yield 'stats' => ['no_stats', AttemptError::NoStats, FALSE, TRUE, TRUE, NULL];
    yield 'unauthorized' => ['http:401', AttemptError::Unauthorized, FALSE, TRUE, TRUE, NULL];
    yield 'forbidden' => ['http:403', AttemptError::Forbidden, FALSE, TRUE, TRUE, NULL];
    yield 'timeout' => [
      'transport:ConnectException:28', AttemptError::Timeout, TRUE, FALSE, FALSE, Cause::ProviderUnavailable,
    ];
    yield 'DNS' => [
      'transport:RequestException:6', AttemptError::Connection, TRUE, FALSE, FALSE, Cause::ProviderUnavailable,
    ];
    yield 'connection' => [
      'transport:ConnectException:0', AttemptError::Connection, TRUE, FALSE, FALSE, Cause::ProviderUnavailable,
    ];
    yield 'empty reply' => [
      'transport:CurlFactory:0', AttemptError::Connection, TRUE, FALSE, FALSE, Cause::ProviderUnavailable,
    ];
    yield 'rewind' => [
      'transport:CurlFactory:65', AttemptError::Unexpected, FALSE, FALSE, FALSE, Cause::UnexpectedError,
    ];
    yield '429' => ['http:429', AttemptError::RateLimited, TRUE, FALSE, FALSE, Cause::ProviderUnavailable];
    yield '500' => ['http:500', AttemptError::ServerError, TRUE, FALSE, FALSE, Cause::ProviderUnavailable];
    yield '599' => ['http:599', AttemptError::ServerError, TRUE, FALSE, FALSE, Cause::ProviderUnavailable];
    yield '400' => ['http:400', AttemptError::Unexpected, FALSE, FALSE, FALSE, Cause::UnexpectedError];
    yield 'other 4xx' => ['http:422', AttemptError::Unexpected, FALSE, FALSE, FALSE, Cause::UnexpectedError];
    yield 'redirect' => ['http:302', AttemptError::Unexpected, FALSE, FALSE, FALSE, Cause::UnexpectedError];
    yield 'no message' => ['no_message', AttemptError::NoResult, FALSE, FALSE, FALSE, Cause::NoResult];
    yield 'other transport' => [
      'transport:RuntimeException:0', AttemptError::Unexpected, FALSE, FALSE, FALSE, Cause::UnexpectedError,
    ];
    yield 'unknown' => ['other', AttemptError::Unexpected, FALSE, FALSE, FALSE, Cause::UnexpectedError];
  }

}
