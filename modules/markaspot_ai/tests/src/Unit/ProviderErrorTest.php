<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_ai\Unit;

use Drupal\markaspot_ai\Utility\ProviderError;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests ProviderError content-safety refusal classification.
 */
#[CoversClass(ProviderError::class)]
#[Group('markaspot_ai')]
final class ProviderErrorTest extends UnitTestCase {

  /**
   * Recognizes explicit content-safety refusals from vision providers.
   */
  #[DataProvider('contentSafetyRefusalCases')]
  public function testDetectsContentSafetyRefusals(array $decoded, int $status): void {
    self::assertTrue(ProviderError::isContentSafetyRefusal($decoded, $status));
  }

  /**
   * Provider payloads representing genuine content-safety refusals.
   */
  public static function contentSafetyRefusalCases(): array {
    return [
      'openai_image_safety_message' => [
        [
          'error' => [
            'message' => 'Your input image may contain content that is not allowed by our content safety system',
            'type' => 'invalid_request_error',
          ],
        ],
        400,
      ],
      'openai_content_policy_code' => [
        [
          'error' => [
            'code' => 'content_policy_violation',
            'message' => 'Request rejected.',
          ],
        ],
        400,
      ],
      'azure_content_filter_code' => [
        [
          'error' => [
            'code' => 'content_filter',
            'innererror' => ['code' => 'ResponsibleAIPolicyViolation'],
            'message' => 'The response was filtered due to the prompt triggering Azure OpenAI content management policy.',
          ],
        ],
        400,
      ],
      'azure_innererror_only' => [
        [
          'error' => [
            'innererror' => ['code' => 'ResponsibleAIPolicyViolation'],
            'message' => 'Policy violation.',
          ],
        ],
        400,
      ],
      'content_filtering_policy_400' => [
        [
          'error' => [
            'type' => 'invalid_request_error',
            'message' => 'Output blocked by content filtering policy.',
          ],
        ],
        400,
      ],
      'content_policy_code_422' => [
        [
          'error' => [
            'code' => 'content_policy_violation',
            'message' => 'Image rejected.',
          ],
        ],
        422,
      ],
    ];
  }

  /**
   * Leaves server outages, auth errors and malformed requests unclassified.
   */
  #[DataProvider('nonRefusalCases')]
  public function testIgnoresNonRefusalErrors(array $decoded, int $status): void {
    self::assertFalse(ProviderError::isContentSafetyRefusal($decoded, $status));
  }

  /**
   * Payloads that must remain normal provider errors.
   */
  public static function nonRefusalCases(): array {
    return [
      'server_500_with_safety_words' => [
        [
          'error' => [
            'code' => 'content_policy_violation',
            'message' => 'Your input image may contain content that is not allowed by our content safety system',
          ],
        ],
        500,
      ],
      'rate_limit_429' => [
        ['error' => ['code' => 'content_filter', 'message' => 'Rate limited']],
        429,
      ],
      'auth_401' => [
        ['error' => ['message' => 'Invalid API key']],
        401,
      ],
      'bad_parameter_400' => [
        [
          'error' => [
            'code' => 'unsupported_parameter',
            'param' => 'temperature',
            'message' => 'Unsupported parameter: temperature',
          ],
        ],
        400,
      ],
      'malformed_image_400' => [
        ['error' => ['message' => 'Invalid image data provided.']],
        400,
      ],
      'non_array_error' => [
        ['error' => 'content_policy_violation'],
        400,
      ],
    ];
  }

}
