<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Record;

use Drupal\markaspot_agent\Enum\ProposalEnd;

/**
 * Defines the JSON for the report's agent card or field line.
 *
 * Both top-level keys are always present and at most one is non-null.
 * card: proposalId; source and target category snapshots (id and name);
 * reason; consequence with offices (id and name) and stays (boolean).
 * line: source and target snapshots; end (contract wording); endedAt (UTC
 * ISO 8601); who (display name or affiliation label); reason (editors only).
 * source is null when the report had no category. reason can be null.
 *
 * @phpstan-import-type DashboardProposal from \Drupal\markaspot_agent\ProposalStore
 * @phpstan-type Label array{id: int, name: string}
 * @phpstan-type Consequence array{offices: list<Label>, stays: bool}
 * @phpstan-type Card array{proposalId: int, source: ?Label, target: Label, reason: ?string, consequence: Consequence}
 * @phpstan-type Line array{source: ?Label, target: Label, end: string, endedAt: string, who: string, reason?: ?string}
 */
final readonly class DashboardProposalPayload {

  /**
   * Constructs the dashboard document.
   *
   * @param Card|null $card
   *   The open proposal or NULL.
   * @param Line|null $line
   *   The ended proposal or NULL.
   */
  private function __construct(public ?array $card = NULL, public ?array $line = NULL) {}

  /**
   * Returns the same empty document for all undisclosed proposal states.
   */
  public static function empty(): self {
    return new self();
  }

  /**
   * Builds a card from an authorized and freshly checked proposal.
   *
   * @param DashboardProposal $proposal
   *   The stored proposal.
   * @param Consequence $consequence
   *   The product's prediction for this report.
   */
  public static function forCard(array $proposal, array $consequence): self {
    $categories = self::categories($proposal);
    return $categories === NULL ? self::empty() : new self(card: [
      'proposalId' => $proposal['id'],
      ...$categories,
      'reason' => $proposal['reason'],
      'consequence' => $consequence,
    ]);
  }

  /**
   * Builds a line with a name already filtered for the requesting account.
   *
   * @param DashboardProposal $proposal
   *   The stored proposal.
   * @param string $who
   *   The displayable actor label.
   * @param bool $canEditCategory
   *   Whether the reader may also see the retained reason.
   */
  public static function forLine(array $proposal, string $who, bool $canEditCategory): self {
    $categories = self::categories($proposal);
    $end = ProposalEnd::tryFrom($proposal['end'] ?? '');
    if ($categories === NULL || $end === NULL || $proposal['ended_at'] === NULL) {
      return self::empty();
    }

    $line = [
      ...$categories,
      'end' => $end->label(),
      'endedAt' => gmdate('Y-m-d\TH:i:s\Z', $proposal['ended_at']),
      'who' => $who,
    ];
    if ($canEditCategory) {
      $line['reason'] = $proposal['reason'];
    }
    return new self(line: $line);
  }

  /**
   * Reads complete category snapshots without consulting today's terms.
   *
   * @param DashboardProposal $proposal
   *   The stored proposal.
   *
   * @return array{source: ?Label, target: Label}|null
   *   The category labels, or NULL if a required snapshot is missing.
   */
  private static function categories(array $proposal): ?array {
    if ($proposal['target_name'] === NULL || ($proposal['source_category'] !== NULL && $proposal['source_name'] === NULL)) {
      return NULL;
    }
    return [
      'source' => $proposal['source_category'] === NULL ? NULL : [
        'id' => $proposal['source_category'],
        'name' => $proposal['source_name'],
      ],
      'target' => ['id' => $proposal['proposed_category'], 'name' => $proposal['target_name']],
    ];
  }

}
