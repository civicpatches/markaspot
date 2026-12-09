<?php

declare(strict_types=1);

namespace Drupal\markaspot_dashboard\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\markaspot_group\Service\StatusTermScope;
use Drupal\markaspot_mail\Service\DuplicateNotification;
use Drupal\markaspot_mail\Service\MailTextResolver;
use Drupal\markaspot_nuxt\Service\CitizenWordingResolver;
use Drupal\node\NodeInterface;

/**
 * Single close path for confirming a duplicate service request.
 */
final class DuplicateCloser {

  /**
   * Constructs the duplicate closer service.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly TimeInterface $time,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly StatusTermScope $statusTermScope,
    private readonly ?MailTextResolver $mailTextResolver = NULL,
    private readonly ?CitizenWordingResolver $wordingResolver = NULL,
  ) {}

  /**
   * Resolves the selectable closed status term ID for a report's jurisdiction.
   */
  public function resolveClosedStatusTid(NodeInterface $node, ?int $jurisdictionId = NULL): ?int {
    if ($jurisdictionId === NULL && $node->hasField('field_jurisdiction') && !$node->get('field_jurisdiction')->isEmpty()) {
      $jurisdictionId = (int) $node->get('field_jurisdiction')->target_id;
    }
    $terms = $this->statusTermScope->loadByProperties([
      'vid' => 'service_status',
      'status' => 1,
      'field_open311_mapping' => 'closed',
    ], $jurisdictionId);
    if ($terms === []) {
      return NULL;
    }
    $term = reset($terms);
    return (int) $term->id();
  }

  /**
   * Checks whether the report was already closed as a confirmed duplicate.
   */
  public function isAlreadyClosedAsDuplicate(NodeInterface $duplicateNode, int $closedTid): bool {
    if (!$duplicateNode->hasField('field_status') || (int) $duplicateNode->get('field_status')->target_id !== $closedTid) {
      return FALSE;
    }
    if (!$this->database->schema()->tableExists('markaspot_ai_duplicate_matches')) {
      return TRUE;
    }
    $closedNid = (int) $duplicateNode->id();
    $query = $this->database->select('markaspot_ai_duplicate_matches', 'm');
    $closedMatches = $query->orConditionGroup()
      ->condition($query->andConditionGroup()
        ->condition('source_nid', $closedNid)
        ->condition('match_nid', $closedNid, '<'))
      ->condition($query->andConditionGroup()
        ->condition('match_nid', $closedNid)
        ->condition('source_nid', $closedNid, '<'));
    return $query->fields('m', ['id'])
      ->condition('status', 'confirmed')
      ->condition($closedMatches)
      ->range(0, 1)
      ->execute()
      ->fetchField() !== FALSE;
  }

  /**
   * Upserts the confirmed pair in AI duplicate match storage when present.
   */
  public function recordConfirmedMatch(int $keepNid, int $closeNid, int $actorUid, ?int $distanceMeters = NULL): void {
    if (!$this->database->schema()->tableExists('markaspot_ai_duplicate_matches')) {
      return;
    }
    $sourceNid = min($keepNid, $closeNid);
    $matchNid = max($keepNid, $closeNid);
    $now = $this->time->getRequestTime();
    $existing = $this->database->select('markaspot_ai_duplicate_matches', 'm')
      ->fields('m', ['id'])
      ->condition('source_nid', $sourceNid)
      ->condition('match_nid', $matchNid)
      ->execute()
      ->fetchField();
    if ($existing !== FALSE) {
      $this->database->update('markaspot_ai_duplicate_matches')
        ->fields([
          'status' => 'confirmed',
          'reviewed_by' => $actorUid,
          'reviewed_at' => $now,
        ])
        ->condition('id', (int) $existing)
        ->execute();
      return;
    }
    $this->database->insert('markaspot_ai_duplicate_matches')
      ->fields([
        'source_nid' => $sourceNid,
        'match_nid' => $matchNid,
        'similarity_score' => 1.0,
        'distance_meters' => $distanceMeters,
        'status' => 'confirmed',
        'reviewed_by' => $actorUid,
        'reviewed_at' => $now,
        'created' => $now,
      ])
      ->execute();
  }

  /**
   * Adds the localized duplicate status note, closes the report, and notifies.
   */
  public function confirmDuplicate(NodeInterface $duplicateNode, NodeInterface $sourceNode, int $closedTid): void {
    $langcode = $duplicateNode->language()->getId();
    $resolver = $this->mailTextResolver ?? throw new \LogicException('Duplicate review requires the mail text resolver.');
    $noteField = $sourceNode->isPublished() ? 'status_note' : 'private_status_note';
    $noteText = $resolver->resolveField('markaspot_mail.texts', 'status_duplicate', $noteField, $langcode);
    if (trim($noteText) === '') {
      $noteText = $resolver->resolveShippedDuplicateText($noteField, $langcode);
    }
    $wording = $this->wordingResolver ?? new CitizenWordingResolver();
    $groupType = $this->configFactory->get('markaspot_open311.settings')->get('jurisdiction_group_type') ?: 'jur';
    $jurisdiction = $wording->resolveJurisdictionFromNode($duplicateNode, $groupType);
    $noteText = $wording->replaceMailPlaceholders($noteText, $jurisdiction, $langcode);
    if ($sourceNode->isPublished()) {
      $noteText = str_replace('@request_id', $this->serviceRequestId($sourceNode), $noteText);
    }

    $duplicateNode->set('field_status', ['target_id' => $closedTid]);
    $this->addStatusNote($duplicateNode, $noteText);
    DuplicateNotification::save($duplicateNode, $sourceNode);
  }

  /**
   * Returns the human-readable request ID for a service request node.
   */
  public function serviceRequestId(NodeInterface $node): string {
    if ($node->hasField('request_id') && !$node->get('request_id')->isEmpty()) {
      return (string) $node->get('request_id')->value;
    }
    $title = $node->getTitle();
    if (preg_match('/#(\S+)/', $title, $matches)) {
      return $matches[1];
    }
    return (string) $node->id();
  }

  /**
   * Appends a status note paragraph matching the report's current status.
   */
  private function addStatusNote(NodeInterface $node, string $noteText): void {
    $currentStatus = $node->hasField('field_status') ? $node->get('field_status')->target_id : NULL;
    $noteTextHtml = nl2br(Html::escape($noteText), FALSE);

    $paragraph = $this->entityTypeManager->getStorage('paragraph')->create([
      'type' => 'status',
      'langcode' => $node->language()->getId(),
      'field_status_note' => [
        'value' => $noteTextHtml,
        'format' => 'basic_html',
      ],
      'field_status_term' => [
        'target_id' => $currentStatus,
      ],
    ]);
    $paragraph->save();

    $notes = $node->get('field_status_notes')->getValue();
    $notes[] = [
      'target_id' => $paragraph->id(),
      'target_revision_id' => $paragraph->getRevisionId(),
    ];
    $node->set('field_status_notes', $notes);
  }

}
