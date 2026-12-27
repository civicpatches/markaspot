<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_group\Unit;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\markaspot_group\Service\DeferredMailSender;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Tests that notification mails can wait for the end of the request.
 */
#[CoversClass(DeferredMailSender::class)]
#[Group('markaspot_group')]
final class DeferredMailSenderTest extends UnitTestCase {

  /**
   * Keys handed to the mail manager, in order.
   *
   * @var list<string>
   */
  private array $sent = [];

  /**
   * Without deferral the mail and its callback run at once.
   */
  public function testCommandLineSendsAtOnce(): void {
    $results = [];
    $sender = $this->sender($this->mailManager(), $this->createMock(LoggerInterface::class), FALSE);

    $sender->send('markaspot_group', 'org_notification', 'a@example.test', 'en', [], static function (array $result) use (&$results): void {
      $results[] = $result['result'];
    });

    $this->assertSame(['org_notification'], $this->sent);
    $this->assertSame([TRUE], $results);
    $this->assertSame(0, $sender->pendingCount());
  }

  /**
   * In a web request nothing is sent before destruct(), then all in order.
   */
  public function testWebRequestSendsAfterTheResponseInOrder(): void {
    $results = [];
    $sender = $this->sender($this->mailManager(), $this->createMock(LoggerInterface::class), TRUE);
    $record = static function (array $result) use (&$results): void {
      $results[] = $result['key'];
    };

    $sender->send('markaspot_group', 'org_notification', 'a@example.test', 'en', ['n' => 1], $record);
    $sender->send('markaspot_group', 'org_notification', 'b@example.test', 'en', ['n' => 2], $record);
    $sender->send('markaspot_mail', 'notification_report_confirmation', 'c@example.test', 'de');

    $this->assertSame([], $this->sent);
    $this->assertSame(3, $sender->pendingCount());

    $sender->destruct();

    $this->assertSame(['org_notification', 'org_notification', 'notification_report_confirmation'], $this->sent);
    $this->assertSame(['org_notification', 'org_notification'], $results);
    $this->assertSame(0, $sender->pendingCount());

    // A second destruct() sends nothing again.
    $sender->destruct();
    $this->assertCount(3, $this->sent);
  }

  /**
   * After the kernel destructed the sender, later mails go out at once.
   *
   * A later destruct step, such as the name screening publishing a report,
   * can trigger a notification; nobody would flush a queue after this point.
   */
  public function testMailsAfterDestructAreSentAtOnce(): void {
    $sender = $this->sender($this->mailManager(), $this->createMock(LoggerInterface::class), TRUE);
    $sender->send('markaspot_group', 'org_notification', 'a@example.test', 'en');
    $sender->destruct();
    $this->assertSame(['org_notification'], $this->sent);

    $sender->send('markaspot_mail', 'notification_published', 'b@example.test', 'en');

    $this->assertSame(['org_notification', 'notification_published'], $this->sent);
    $this->assertSame(0, $sender->pendingCount());
  }

  /**
   * The terminate event flushes, and a later failing mail is isolated.
   *
   * A later step, such as the name screening saving a report in its destruct
   * step, must not receive an error from a mail it triggered.
   */
  public function testTerminateFlushesAndIsolatesLaterMails(): void {
    $this->assertSame([KernelEvents::TERMINATE => ['onTerminate', 100]], DeferredMailSender::getSubscribedEvents());

    $mail_manager = $this->createMock(MailManagerInterface::class);
    $mail_manager->method('mail')->willReturnCallback(function (string $module, string $key): array {
      if ($key === 'broken') {
        throw new \Error('render failed');
      }
      $this->sent[] = $key;
      return ['key' => $key, 'result' => TRUE];
    });
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('error');
    $sender = $this->sender($mail_manager, $logger, TRUE);

    $sender->send('markaspot_group', 'org_notification', 'a@example.test', 'en');
    $sender->onTerminate();
    $this->assertSame(['org_notification'], $this->sent);

    $sender->send('markaspot_mail', 'broken', 'b@example.test', 'en');
    $sender->send('markaspot_mail', 'notification_published', 'c@example.test', 'en');

    $this->assertSame(['org_notification', 'notification_published'], $this->sent);
    $this->assertSame(0, $sender->pendingCount());
  }

  /**
   * A failing mail or callback is logged and does not stop the others.
   */
  public function testOneFailureDoesNotStopTheRest(): void {
    $mail_manager = $this->createMock(MailManagerInterface::class);
    $mail_manager->method('mail')->willReturnCallback(function (string $module, string $key): array {
      if ($key === 'broken') {
        throw new \RuntimeException('SMTP connect() failed for someone@example.test');
      }
      $this->sent[] = $key;
      return ['key' => $key, 'result' => TRUE];
    });
    $logger = $this->createMock(LoggerInterface::class);
    $logged = [];
    $logger->method('error')->willReturnCallback(static function (string $message, array $context) use (&$logged): void {
      $logged[] = $context;
    });
    $sender = $this->sender($mail_manager, $logger, TRUE);

    $sender->send('markaspot_group', 'broken', 'a@example.test', 'en');
    $sender->send('markaspot_group', 'callback_fails', 'b@example.test', 'en', [], static function (): void {
      throw new \LogicException('bookkeeping failed');
    });
    $sender->send('markaspot_group', 'org_notification', 'c@example.test', 'en');
    $sender->destruct();

    $this->assertSame(['callback_fails', 'org_notification'], $this->sent);
    $this->assertCount(2, $logged);
    $this->assertSame('broken', $logged[0]['@key']);
    $this->assertSame(\RuntimeException::class, $logged[0]['@exception']);
    $this->assertSame('callback_fails', $logged[1]['@key']);
    // The log names the exception class only, never its message, which can
    // carry a recipient address.
    $this->assertStringNotContainsString('example.test', implode(' ', $logged[0]));
  }

  /**
   * A failing log backend does not stop the remaining mails.
   */
  public function testFailingLoggerDoesNotStopTheRest(): void {
    $mail_manager = $this->createMock(MailManagerInterface::class);
    $mail_manager->method('mail')->willReturnCallback(function (string $module, string $key): array {
      if ($key === 'broken') {
        throw new \RuntimeException('SMTP connect() failed');
      }
      $this->sent[] = $key;
      return ['key' => $key, 'result' => TRUE];
    });
    $logger = $this->createMock(LoggerInterface::class);
    $logger->method('error')->willThrowException(new \RuntimeException('log backend down'));
    $sender = $this->sender($mail_manager, $logger, TRUE);

    $sender->send('markaspot_group', 'broken', 'a@example.test', 'en');
    $sender->send('markaspot_group', 'org_notification', 'b@example.test', 'en');
    $sender->destruct();

    $this->assertSame(['org_notification'], $this->sent);
    $this->assertSame(0, $sender->pendingCount());
  }

  /**
   * Queued entities are snapshots taken when the mail was triggered.
   */
  public function testQueuedEntitiesAreSnapshots(): void {
    $node = $this->createStub(ContentEntityInterface::class);
    $received = [];
    $mail_manager = $this->createMock(MailManagerInterface::class);
    $mail_manager->method('mail')->willReturnCallback(static function (string $module, string $key, string $to, string $langcode, array $params) use (&$received): array {
      $received[] = $params;
      return ['result' => TRUE];
    });

    $deferred = $this->sender($mail_manager, $this->createMock(LoggerInterface::class), TRUE);
    $deferred->send('markaspot_group', 'org_notification', 'a@example.test', 'en', ['node' => $node, 'subject' => 'S']);
    $deferred->destruct();

    $this->assertNotSame($node, $received[0]['node']);
    $this->assertInstanceOf(ContentEntityInterface::class, $received[0]['node']);
    $this->assertSame('S', $received[0]['subject']);

    // Sending at once passes the entity itself, as before.
    $inline = $this->sender($mail_manager, $this->createMock(LoggerInterface::class), FALSE);
    $inline->send('markaspot_group', 'org_notification', 'a@example.test', 'en', ['node' => $node]);
    $this->assertSame($node, $received[1]['node']);
  }

  /**
   * A reservation counts while its mail waits and ends at hand-over.
   */
  public function testReservationsCountUntilHandOver(): void {
    $sender = $this->sender($this->mailManager(), $this->createMock(LoggerInterface::class), TRUE);
    $seen_during_callback = NULL;
    $sender->send('markaspot_mail', 'notification_a', 'a@example.test', 'en', [], function () use ($sender, &$seen_during_callback): void {
      $seen_during_callback = $sender->pendingReservations('throttle:a');
    }, ['throttle:a']);
    $sender->send('markaspot_mail', 'notification_b', 'a@example.test', 'en', [], NULL, ['throttle:a', 'throttle:b']);
    $sender->send('markaspot_group', 'org_notification', 'c@example.test', 'en');

    $this->assertSame(2, $sender->pendingReservations('throttle:a'));
    $this->assertSame(1, $sender->pendingReservations('throttle:b'));
    $this->assertSame(0, $sender->pendingReservations('throttle:c'));

    $sender->destruct();

    // The first mail had left the queue when its callback ran.
    $this->assertSame(1, $seen_during_callback);
    $this->assertSame(0, $sender->pendingReservations('throttle:a'));
  }

  /**
   * The mail is built as the account that was active when it was triggered.
   *
   * An ECA model can switch to another account before its notification
   * action; tokens in the mail are access checked for the current user.
   */
  public function testMailIsBuiltAsTheTriggeringAccount(): void {
    $triggering = $this->createStub(AccountInterface::class);
    // By the time the mail is sent, the request's own user is current again.
    $current_user = $this->createStub(AccountProxyInterface::class);
    $current_user->method('getAccount')->willReturnOnConsecutiveCalls($triggering, $this->createStub(AccountInterface::class));
    $events = [];
    $switcher = $this->createMock(AccountSwitcherInterface::class);
    $switcher->method('switchTo')->willReturnCallback(function (AccountInterface $account) use (&$events, $triggering, $switcher): AccountSwitcherInterface {
      $events[] = $account === $triggering ? 'switch to triggering account' : 'switch to another account';
      return $switcher;
    });
    $switcher->method('switchBack')->willReturnCallback(function () use (&$events, $switcher): AccountSwitcherInterface {
      $events[] = 'switch back';
      return $switcher;
    });
    $mail_manager = $this->createMock(MailManagerInterface::class);
    $mail_manager->method('mail')->willReturnCallback(static function () use (&$events): array {
      $events[] = 'mail';
      return ['result' => TRUE];
    });

    $sender = new DeferredMailSender($mail_manager, $this->createMock(LoggerInterface::class), $current_user, $switcher, TRUE);
    $sender->send('markaspot_mail', 'notification_report_confirmation', 'a@example.test', 'de');
    $this->assertSame([], $events);
    $sender->onTerminate();

    $this->assertSame(['switch to triggering account', 'mail', 'switch back'], $events);
  }

  /**
   * A failing mail still switches back to the request's account.
   *
   * Otherwise a later step, such as the name screening saving a report,
   * would run as the account an ECA model switched to.
   */
  public function testFailingMailStillSwitchesBack(): void {
    $switched_back = 0;
    $switcher = $this->createMock(AccountSwitcherInterface::class);
    $switcher->method('switchBack')->willReturnCallback(function () use (&$switched_back, $switcher): AccountSwitcherInterface {
      $switched_back++;
      return $switcher;
    });
    $mail_manager = $this->createMock(MailManagerInterface::class);
    $mail_manager->method('mail')->willThrowException(new \RuntimeException('SMTP connect() failed'));
    $current_user = $this->createConfiguredStub(AccountProxyInterface::class, ['getAccount' => $this->createStub(AccountInterface::class)]);

    $sender = new DeferredMailSender($mail_manager, $this->createMock(LoggerInterface::class), $current_user, $switcher, TRUE);
    $sender->send('markaspot_mail', 'notification_report_confirmation', 'a@example.test', 'de');
    $sender->onTerminate();

    $this->assertSame(1, $switched_back);
  }

  /**
   * The shutdown fallback only sends what a broken termination left.
   */
  public function testShutdownSendsWhatTerminationLeft(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('warning')->with($this->stringContains('did not terminate normally'), ['@count' => 1]);
    $sender = $this->sender($this->mailManager(), $logger, TRUE);

    // A normal request: terminate flushed, shutdown has nothing to do.
    $sender->send('markaspot_group', 'org_notification', 'a@example.test', 'en');
    $sender->onTerminate();
    $sender->flushAtShutdown();
    $this->assertSame(['org_notification'], $this->sent);

    // A request that never terminated.
    $broken = $this->sender($this->mailManager(), $logger, TRUE);
    $broken->send('markaspot_mail', 'notification_report_confirmation', 'b@example.test', 'en');
    $broken->flushAtShutdown();
    $this->assertSame(['org_notification', 'notification_report_confirmation'], $this->sent);
    $this->assertSame(0, $broken->pendingCount());
  }

  /**
   * Builds a sender with an anonymous-like current user.
   */
  private function sender(MailManagerInterface $mail_manager, LoggerInterface $logger, bool $defer): DeferredMailSender {
    return new DeferredMailSender(
      $mail_manager,
      $logger,
      $this->createConfiguredStub(AccountProxyInterface::class, ['getAccount' => $this->createStub(AccountInterface::class)]),
      $this->createMock(AccountSwitcherInterface::class),
      $defer,
    );
  }

  /**
   * Builds a mail manager that records the keys it was asked to send.
   */
  private function mailManager(): MailManagerInterface {
    $mail_manager = $this->createMock(MailManagerInterface::class);
    $mail_manager->method('mail')->willReturnCallback(function (string $module, string $key): array {
      $this->sent[] = $key;
      return ['key' => $key, 'result' => TRUE];
    });
    return $mail_manager;
  }

}
