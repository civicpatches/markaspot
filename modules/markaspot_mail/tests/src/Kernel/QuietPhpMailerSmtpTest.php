<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_mail\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\markaspot_mail\Mail\QuietPhpMailerSmtp;
use Drupal\phpmailer_smtp\Plugin\Mail\PhpMailerSmtp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once dirname(__DIR__, 3) . '/markaspot_mail.module';

/**
 * A failing mail server must not write into the HTTP response.
 */
#[Group('markaspot_mail')]
#[RunTestsInSeparateProcesses]
class QuietPhpMailerSmtpTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'phpmailer_smtp'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'phpmailer_smtp']);
    $this->config('phpmailer_smtp.settings')
      ->set('smtp_host', '127.0.0.1')
      // Nothing listens on port 1.
      ->set('smtp_port', '1')
      ->save();
  }

  /**
   * Provides sender addresses and debug levels.
   */
  public static function senderProvider(): array {
    return [
      'sender configured' => ['noreply@example.org', 0],
      'sender missing' => ['', 0],
      'debugging enabled' => ['noreply@example.org', 1],
    ];
  }

  /**
   * Sending fails, but nothing is printed.
   */
  #[DataProvider('senderProvider')]
  public function testFailedDeliveryPrintsNothing(string $from, int $debug): void {
    $this->config('phpmailer_smtp.settings')->set('smtp_debug', $debug)->save();
    $mailer = QuietPhpMailerSmtp::create($this->container, [], 'phpmailer_smtp', []);
    $this->assertInstanceOf(QuietPhpMailerSmtp::class, $mailer);

    ob_start();
    // The contrib plugin warns when the sender is empty.
    $result = @$mailer->mail([
      'id' => 'markaspot_mail_test',
      'from' => $from,
      'to' => 'citizen@example.org',
      'subject' => 'Test',
      'body' => 'Test',
      'headers' => ['Content-Type' => 'text/plain; charset=UTF-8', 'From' => $from],
    ]);
    unset($mailer);
    $output = ob_get_clean();

    $this->assertFalse($result);
    $this->assertSame('', $output);
  }

  /**
   * Debugging stays available for administrators.
   */
  public function testConfiguredDebuggingStaysOn(): void {
    $this->config('phpmailer_smtp.settings')->set('smtp_debug', 1)->save();
    $mailer = QuietPhpMailerSmtp::create($this->container, [], 'phpmailer_smtp', []);
    $mailer->smtpInit();
    $this->assertGreaterThan(0, $mailer->SMTPDebug);
  }

  /**
   * Only the contrib class is replaced.
   */
  public function testAlterReplacesOnlyTheContribClass(): void {
    $info = ['phpmailer_smtp' => ['class' => PhpMailerSmtp::class]];
    markaspot_mail_mail_backend_info_alter($info);
    $this->assertSame(QuietPhpMailerSmtp::class, $info['phpmailer_smtp']['class']);

    $info = ['phpmailer_smtp' => ['class' => 'Drupal\other\Mailer']];
    markaspot_mail_mail_backend_info_alter($info);
    $this->assertSame('Drupal\other\Mailer', $info['phpmailer_smtp']['class']);

    $info = [];
    markaspot_mail_mail_backend_info_alter($info);
    $this->assertSame([], $info);
  }

}
