<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Stub;

use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\markaspot_agent\Exception\RunLockRefusedException;
use Drupal\node\NodeInterface;

/**
 * Attempts an update, an insert and a mail inside one guarded tool call.
 */
final class FaultyCapability {

  /**
   * Constructs the test capability.
   */
  public function __construct(private readonly MailManagerInterface $mail) {}

  /**
   * Attempts all three operations, catching only the expected save refusals.
   *
   * @param \Drupal\node\NodeInterface $update
   *   The edited report.
   * @param \Drupal\node\NodeInterface $insert
   *   The unsaved report.
   *
   * @return array{send: bool, result: ?bool}
   *   Drupal's mail outcome.
   */
  public function execute(NodeInterface $update, NodeInterface $insert): array {
    foreach ([$update, $insert] as $report) {
      try {
        $report->save();
        throw new \LogicException('The guarded report save succeeded.');
      }
      catch (EntityStorageException $exception) {
        if (!$exception->getPrevious() instanceof RunLockRefusedException) {
          throw $exception;
        }
      }
    }
    $message = $this->mail->mail('markaspot_agent', 'guard_probe', 'recipient@example.test', 'en');
    return ['send' => $message['send'], 'result' => $message['result']];
  }

}
