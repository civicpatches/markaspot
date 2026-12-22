<?php

declare(strict_types=1);

namespace Drupal\markaspot_mail\Mail;

use Drupal\phpmailer_smtp\Plugin\Mail\PhpMailerSmtp;

/**
 * Keeps SMTP debug output out of HTTP responses.
 *
 * The contrib plugin always runs PHPMailer with debug output enabled but only
 * buffers it during smtpSend(). When sending fails, PHPMailer echoes the error
 * once more after that buffer is closed. The text then precedes the JSON body
 * of the request that triggered the mail, so a stored report looks like a
 * failed submission. Failures are still logged by the contrib plugin.
 */
class QuietPhpMailerSmtp extends PhpMailerSmtp {

  /**
   * {@inheritdoc}
   */
  public function smtpInit() {
    parent::smtpInit();
    // An administrator can still switch on debugging in the SMTP settings.
    if (!$this->drupalDebug) {
      $this->SMTPDebug = 0;
    }
  }

  /**
   * Drops PHPMailer's own debug lines, which repeat the thrown exception.
   *
   * They are printed after the contrib plugin has closed its output buffer. The
   * SMTP conversation is written by a separate class and stays available when
   * debugging is enabled.
   *
   * @param string $str
   *   The debug line.
   */
  protected function edebug($str) {}

}
