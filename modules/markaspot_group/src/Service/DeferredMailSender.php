<?php

declare(strict_types=1);

namespace Drupal\markaspot_group\Service;

use Drupal\Core\DestructableInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Sends notification mails after the response of a web request.
 *
 * A new service request can notify every member of the assigned organisation
 * plus the reporter. Each mail opens its own SMTP connection, so sending them
 * inside the save kept the reporter waiting for all of them and could run into
 * the proxy timeout although the request was already saved.
 *
 * In a web request the mails are queued and sent on the kernel's terminate
 * event, which runs after the response was sent (PHP-FPM finishes the request
 * first), after every save of the request has committed and while the request
 * is still available for rendering. The event dispatcher creates this service
 * for that event if nothing used it before, so a mail triggered by a later
 * step, such as the pending name screening of markaspot_ai publishing a report
 * in its destruct step, finds it terminating and goes out at once, with the
 * same failure isolation. destruct() flushes as well, for a kernel that
 * terminates without the event.
 *
 * Each mail is rendered as it would have been at trigger time: entities are
 * snapshots, and the account that was active then (an ECA account switch, for
 * example) is active again while the mail is built. Once a mail is queued the
 * request keeps running if the client disconnects, as cron does, and a
 * shutdown function sends whatever a broken termination left in the queue.
 *
 * On the command line (cron, drush, queue workers, tests) there is no waiting
 * client, so the mails are sent at once, exactly as before.
 */
final class DeferredMailSender implements DestructableInterface, EventSubscriberInterface {

  /**
   * Mails waiting for the end of the request.
   *
   * @var list<array{module: string, key: string, to: string, langcode: string, params: array<string, mixed>, on_result: (callable(array<string, mixed>): void)|null, reservations: list<string>, account: \Drupal\Core\Session\AccountInterface}>
   */
  private array $pending = [];

  /**
   * Whether mails wait for the end of the request.
   */
  private readonly bool $defer;

  /**
   * Whether the response is out and queued mails have been flushed.
   */
  private bool $terminating = FALSE;

  /**
   * Whether the shutdown fallback is registered.
   */
  private bool $shutdownRegistered = FALSE;

  /**
   * Constructs the sender.
   *
   * @param \Drupal\Core\Mail\MailManagerInterface $mailManager
   *   The mail manager.
   * @param \Psr\Log\LoggerInterface $logger
   *   The markaspot_group logger.
   * @param \Drupal\Core\Session\AccountProxyInterface $currentUser
   *   The current user, captured with each queued mail.
   * @param \Drupal\Core\Session\AccountSwitcherInterface $accountSwitcher
   *   Restores that account while the mail is built.
   * @param bool|null $defer
   *   NULL decides by the PHP SAPI (defer outside the command line). Tests
   *   pass TRUE to exercise the web request path.
   */
  public function __construct(
    private readonly MailManagerInterface $mailManager,
    private readonly LoggerInterface $logger,
    private readonly AccountProxyInterface $currentUser,
    private readonly AccountSwitcherInterface $accountSwitcher,
    ?bool $defer = NULL,
  ) {
    $this->defer = $defer ?? PHP_SAPI !== 'cli';
  }

  /**
   * Sends a mail now or after the response.
   *
   * Callers resolve recipients, language and every guard before they call
   * this; only the transport waits.
   *
   * @param string $module
   *   The module whose hook_mail() builds the mail.
   * @param string $key
   *   The mail key.
   * @param string $to
   *   The recipient.
   * @param string $langcode
   *   The mail language.
   * @param array<string, mixed> $params
   *   The mail parameters.
   * @param (callable(array<string, mixed>): void)|null $onResult
   *   Receives the message array returned by the mail manager, for logging
   *   and bookkeeping that must only happen once the mail was handed over.
   * @param list<string> $reservations
   *   Names the queued mail counts against until it is handed over, such as
   *   a recipient throttle; see pendingReservations().
   */
  public function send(string $module, string $key, string $to, string $langcode, array $params = [], ?callable $onResult = NULL, array $reservations = []): void {
    if (!$this->defer) {
      $result = $this->mailManager->mail($module, $key, $to, $langcode, $params);
      if ($onResult !== NULL) {
        $onResult($result);
      }
      return;
    }

    // The mail is rendered at hand-over. A snapshot of each entity keeps the
    // content it had when the mail was triggered, as with immediate sending,
    // even if the same request changes the entity afterwards.
    foreach ($params as $name => $value) {
      if ($value instanceof ContentEntityInterface) {
        $params[$name] = clone $value;
      }
    }

    $this->pending[] = [
      'module' => $module,
      'key' => $key,
      'to' => $to,
      'langcode' => $langcode,
      'params' => $params,
      'on_result' => $onResult,
      'reservations' => array_values($reservations),
      'account' => $this->currentUser->getAccount(),
    ];

    if (!$this->shutdownRegistered) {
      $this->shutdownRegistered = TRUE;
      // The mail is owed from here on; a client that disconnects before the
      // response must not abort the request before its mails are out.
      ignore_user_abort(TRUE);
      register_shutdown_function([$this, 'flushAtShutdown']);
    }

    // After the response a later step can still trigger a mail. It goes out
    // at once, isolated like the queued ones.
    if ($this->terminating) {
      $this->flush();
    }
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [KernelEvents::TERMINATE => ['onTerminate', 100]];
  }

  /**
   * Sends the queued mails once the response is out.
   */
  public function onTerminate(): void {
    $this->terminating = TRUE;
    $this->flush();
  }

  /**
   * {@inheritdoc}
   */
  public function destruct(): void {
    $this->terminating = TRUE;
    $this->flush();
  }

  /**
   * Sends what a broken termination left in the queue.
   *
   * A normal request has flushed before; the queue is only filled here if
   * the kernel never terminated, for example after a fatal error.
   */
  public function flushAtShutdown(): void {
    // A mail that a later shutdown callback triggers goes out at once.
    $this->terminating = TRUE;
    if ($this->pending === []) {
      return;
    }
    $this->log('warning', 'Sending @count deferred mails at shutdown: the request did not terminate normally.', [
      '@count' => count($this->pending),
    ]);
    $this->flush();
  }

  /**
   * Sends every queued mail.
   *
   * One failing mail does not stop the others: the kernel calls the
   * destructable services in one loop, and an exception here would also skip
   * every service after this one.
   */
  public function flush(): void {
    while ($this->pending !== []) {
      $mail = array_shift($this->pending);
      $context = [
        '@module' => $mail['module'],
        '@key' => $mail['key'],
      ];
      try {
        $result = $this->handOver($mail['account'], $mail['module'], $mail['key'], $mail['to'], $mail['langcode'], $mail['params']);
      }
      catch (\Throwable $e) {
        $this->log('error', 'Deferred mail "@module/@key" failed after the response (@exception).', $context + ['@exception' => get_debug_type($e)]);
        continue;
      }
      if ($mail['on_result'] === NULL) {
        continue;
      }
      try {
        ($mail['on_result'])($result);
      }
      catch (\Throwable $e) {
        $this->log('error', 'Deferred mail "@module/@key" was handed over, but its follow-up failed (@exception).', $context + ['@exception' => get_debug_type($e)]);
      }
    }
  }

  /**
   * Counts the queued mails that carry a reservation.
   *
   * A mail leaves the queue before it is handed over, so its result callback
   * can register the real hit without the reservation counting twice.
   */
  public function pendingReservations(string $reservation): int {
    $count = 0;
    foreach ($this->pending as $mail) {
      $count += count(array_keys($mail['reservations'], $reservation, TRUE));
    }
    return $count;
  }

  /**
   * Returns the number of queued mails.
   */
  public function pendingCount(): int {
    return count($this->pending);
  }

  /**
   * Builds and sends one mail as the account that triggered it.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account active when the mail was triggered.
   * @param string $module
   *   The module whose hook_mail() builds the mail.
   * @param string $key
   *   The mail key.
   * @param string $to
   *   The recipient.
   * @param string $langcode
   *   The mail language.
   * @param array<string, mixed> $params
   *   The mail parameters.
   *
   * @return array<string, mixed>
   *   The message array returned by the mail manager.
   */
  private function handOver(AccountInterface $account, string $module, string $key, string $to, string $langcode, array $params): array {
    $this->accountSwitcher->switchTo($account);
    try {
      return $this->mailManager->mail($module, $key, $to, $langcode, $params);
    }
    finally {
      $this->accountSwitcher->switchBack();
    }
  }

  /**
   * Logs without letting a failing log backend stop the remaining mails.
   *
   * @param string $level
   *   Either 'warning' or 'error'.
   * @param string $message
   *   The message.
   * @param array<string, mixed> $context
   *   Placeholders; never a recipient address or an exception message.
   */
  private function log(string $level, string $message, array $context): void {
    try {
      if ($level === 'warning') {
        $this->logger->warning($message, $context);
      }
      else {
        $this->logger->error($message, $context);
      }
    }
    catch (\Throwable) {
      // Nothing left to report to.
    }
  }

}
