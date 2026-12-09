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
 * @phpstan-type DuplicateCard array{proposalId: int, target: array{nid: int, uuid: string, number: ?string}, distanceMeters: ?int, reason: ?string, canConfirm: bool}
 * @phpstan-type DuplicateLine array{target: array{nid: ?int, number: ?string}, end: string, endedAt: string, who: string, reason?: ?string}
 */
final readonly class DashboardProposalPayload implements \JsonSerializable {

  /**
   * Constructs the dashboard document.
   *
   * @param Card|null $card
   *   The open category proposal or NULL.
   * @param Line|null $line
   *   The ended category proposal or NULL.
   * @param DuplicateCard|null $duplicateCard
   *   The open duplicate proposal or NULL.
   * @param DuplicateLine|null $duplicateLine
   *   The ended duplicate proposal or NULL.
   */
  private function __construct(
    public ?array $card = NULL,
    public ?array $line = NULL,
    public ?array $duplicateCard = NULL,
    public ?array $duplicateLine = NULL,
  ) {}

  /**
   * Returns the same empty document for all undisclosed proposal states.
   */
  public static function empty(): self {
    return new self();
  }

  /**
   * Builds a card from an authorized and freshly checked category proposal.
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
   * Attaches an open duplicate card to this document.
   *
   * @param DuplicateCard $duplicateCard
   *   The authorized open duplicate card.
   */
  public function withDuplicateCard(array $duplicateCard): self {
    return new self($this->card, $this->line, $duplicateCard, NULL);
  }

  /**
   * Attaches an ended duplicate audit line to this document.
   *
   * @param DuplicateLine $duplicateLine
   *   The authorized ended duplicate line.
   */
  public function withDuplicateLine(array $duplicateLine): self {
    return new self($this->card, $this->line, NULL, $duplicateLine);
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   JSON payload keeping {card, line} exact when no duplicate data exists.
   */
  public function jsonSerialize(): array {
    $data = [
      'card' => $this->card,
      'line' => $this->line,
    ];
    if ($this->duplicateCard !== NULL) {
      $data['duplicateCard'] = $this->duplicateCard;
    }
    if ($this->duplicateLine !== NULL) {
      $data['duplicateLine'] = $this->duplicateLine;
    }
    return $data;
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
    if ($proposal['proposed_category'] === NULL || $proposal['target_name'] === NULL
      || ($proposal['source_category'] !== NULL && $proposal['source_name'] === NULL)) {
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
