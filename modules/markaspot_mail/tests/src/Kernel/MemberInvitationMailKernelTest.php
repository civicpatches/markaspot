<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_mail\Kernel;

use Drupal\language\Entity\ConfigurableLanguage;
use PHPUnit\Framework\Attributes\Group as TestGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the member invitation on a SaaS site without Locale.
 */
#[TestGroup('markaspot_mail')]
#[RunTestsInSeparateProcesses]
final class MemberInvitationMailKernelTest extends StaffLinkKernelTestBase {

  /**
   * Subject, text, button and footer are all in the recipient's language.
   */
  public function testInvitationIsFullyTranslatedWithoutLocale(): void {
    $this->assertFalse($this->container->get('module_handler')->moduleExists('locale'));
    ConfigurableLanguage::createFromLangcode('fr')->save();
    // The platform footer with the "Docs" link only exists in SaaS mode.
    $this->setSetting('markaspot_operating_mode', 'saas');
    $this->mailSettings(['frontend_base_url' => 'https://melder.example.org']);
    $this->loadMailTemplatesThroughModuleNamespace();

    $message = [
      'id' => 'markaspot_group_member_invitation',
      'module' => 'markaspot_group',
      'key' => 'member_invitation',
      'to' => 'invitee@example.org',
      'langcode' => 'fr',
      'params' => [
        'group_name' => 'Parcs & Jardins',
        'claim_url' => 'https://melder.example.org/auth/invite?token=abc',
        'site_name' => 'CivicSpot',
      ],
      'subject' => '',
      'body' => [],
      'headers' => [],
    ];
    $this->container->get('module_handler')->alter('mail', $message);

    $this->assertSame('Vous avez été invité à "Parcs & Jardins"', $message['subject']);
    $html = (string) $message['body'][0];
    $this->assertStringContainsString('Parcs &amp; Jardins', $html);
    $this->assertStringContainsString('Documentation</a>', $html);
    $englishTexts = [
      'You have been invited',
      'Accept invitation',
      'Accept your',
      'Click the button',
      'safely ignore',
      '>Docs<',
    ];
    foreach ($englishTexts as $english) {
      $this->assertStringNotContainsString($english, $html);
    }
  }

}
