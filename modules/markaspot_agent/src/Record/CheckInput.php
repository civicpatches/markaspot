<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Record;

use Drupal\markaspot_agent\Enum\CheckTrigger;

/**
 * The input identities and versions seen by a check.
 */
final readonly class CheckInput {

  /**
   * Constructs check inputs using SHA-256 fingerprints and product references.
   *
   * @param int $report
   *   The report ID.
   * @param int $city
   *   The report's root jurisdiction C.
   * @param string $capability
   *   The fixed code of the invoked capability.
   * @param \Drupal\markaspot_agent\Enum\CheckTrigger $trigger
   *   The change that queued the check.
   * @param int|null $category
   *   The current category, if present.
   * @param int|null $status
   *   The current status, if present.
   * @param int $revision
   *   The report revision read at capture.
   * @param string $textFingerprint
   *   The hash of the checked text.
   * @param string $promptVersion
   *   The version of the fixed prompt.
   * @param int $instructionVersion
   *   The city's work instruction version.
   * @param string $catalogVersion
   *   The hash identifying the category list version.
   * @param \Drupal\markaspot_agent\Record\ModelIdentity $model
   *   The resolved model combination.
   * @param list<int> $offices
   *   The report's office IDs at capture.
   * @param bool $instructionBound
   *   Whether the instruction was already bound during the triggering save.
   * @param string|null $categoryName
   *   The name of the category seen at capture.
   * @param string|null $reportNumber
   *   The product report number at capture.
   */
  public function __construct(
    public int $report,
    public int $city,
    public string $capability,
    public CheckTrigger $trigger,
    public ?int $category,
    public ?int $status,
    public int $revision,
    public string $textFingerprint,
    public string $promptVersion,
    public int $instructionVersion,
    public string $catalogVersion,
    public ModelIdentity $model,
    public array $offices,
    public bool $instructionBound = FALSE,
    public ?string $categoryName = NULL,
    public ?string $reportNumber = NULL,
  ) {
    if ($report <= 0 || $city <= 0 || $revision <= 0 || $instructionVersion < 0
      || ($category !== NULL && $category <= 0) || ($status !== NULL && $status <= 0)
      || !preg_match('/\A[a-z][a-z0-9_]{0,47}\z/', $capability)
      || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,47}\z/', $promptVersion)
      || !preg_match('/\A[0-9a-f]{64}\z/', $textFingerprint)
      || !preg_match('/\A[0-9a-f]{64}\z/', $catalogVersion)) {
      throw new \InvalidArgumentException('Invalid check inputs.');
    }
  }

}
