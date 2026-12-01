<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\markaspot_agent\AgentBudget;
use Drupal\markaspot_agent\AgentRecords;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;

/**
 * Erases retained agent data on account and report lifecycle transitions.
 */
final class AgentErasureHooks {

  /**
   * Constructs the erasure hooks.
   */
  public function __construct(
    private readonly AgentRecords $records,
    private readonly TimeInterface $time,
    private readonly ConfigFactoryInterface $config,
  ) {}

  /**
   * Implements hook_user_cancel().
   */
  #[Hook('user_cancel')]
  public function cancelAccount(array $edit, UserInterface $account, string $method): void {
    $this->deleteAccount($account);
  }

  /**
   * Implements hook_user_predelete().
   */
  #[Hook('user_predelete')]
  public function deleteAccount(UserInterface $account): void {
    $this->records->eraseAccount((int) $account->id());
  }

  /**
   * Recognizes the combined account changes made by member anonymization.
   */
  #[Hook('user_update')]
  public function anonymizeAccount(UserInterface $account): void {
    $original = $account->getOriginal();
    $name = 'anonymized_' . $account->id();
    $mail = $name . '@deleted.invalid';
    if ($original instanceof UserInterface
      && $account->getAccountName() === $name && $account->getEmail() === $mail && $account->isBlocked()
      && ($original->getAccountName() !== $name || $original->getEmail() !== $mail || !$original->isBlocked())) {
      $this->deleteAccount($account);
    }
  }

  /**
   * Implements hook_markaspot_report_anonymized().
   */
  #[Hook('markaspot_report_anonymized')]
  public function anonymizeReport(EntityInterface $entity): void {
    if ($entity instanceof NodeInterface && $entity->bundle() === 'service_request') {
      $this->records->anonymizeReport((int) $entity->id());
    }
  }

  /**
   * Implements hook_markaspot_archive_pending_erasure().
   *
   * @return list<int>
   *   Matching report IDs in ascending order.
   */
  #[Hook('markaspot_archive_pending_erasure')]
  public function pendingReportErasure(SelectInterface $archived_nids, int $after_nid, ?int $limit): array {
    return $this->records->pendingReportErasure($archived_nids, $after_nid, $limit);
  }

  /**
   * Expires old records after local recovery has closed abandoned attempts.
   */
  #[Hook('cron', order: Order::Last)]
  public function expireRecords(): void {
    $cutoff = AgentBudget::localTime($this->config, $this->time->getCurrentTime())
      ->setTime(0, 0)->modify('-90 days')->getTimestamp();
    $this->records->expireRecords($cutoff);
  }

}
