<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_mail\Unit\Builder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\markaspot_mail\Enum\MailType;
use Drupal\markaspot_mail\Mail\Builder\GroupMemberInvitationBuilder;
use Drupal\markaspot_mail\Mail\MailContext;
use Drupal\markaspot_mail\Service\MailStringTranslator;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

#[CoversClass(\Drupal\markaspot_mail\Mail\Builder\GroupMemberInvitationBuilder::class)]
#[Group('markaspot_mail')]
final class GroupMemberInvitationBuilderTest extends UnitTestCase {

  public function testGetTypeReturnsEcaGroupInvitation(): void {
    $this->assertSame(MailType::ECA_GROUP_INVITATION, $this->buildBuilder()->getType());
  }

  public function testSupportsOnlyMemberInvitationKey(): void {
    $builder = $this->buildBuilder();
    $this->assertTrue($builder->supports('markaspot_group', 'member_invitation'));
    $this->assertFalse($builder->supports('markaspot_group', 'org_notification'));
    $this->assertFalse($builder->supports('markaspot_group', 'other_key'));
    $this->assertFalse($builder->supports('other_module', 'member_invitation'));
  }

  public function testBuildReturnsNullWhenGroupNameMissing(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('warning');
    $builder = $this->buildBuilder($logger);

    $ctx = $this->buildContext([
      'claim_url' => 'https://example.com/auth/invite?token=abc',
    ]);
    $this->assertNull($builder->build($ctx));
  }

  public function testBuildReturnsNullWhenClaimUrlMissing(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('warning');
    $builder = $this->buildBuilder($logger);

    $ctx = $this->buildContext([
      'group_name' => 'Stadt Amsterdam',
    ]);
    $this->assertNull($builder->build($ctx));
  }

  public function testBuildReturnsNullWhenClaimUrlIsOnlyWhitespace(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('warning');
    $builder = $this->buildBuilder($logger);

    $ctx = $this->buildContext([
      'group_name' => 'Stadt Amsterdam',
      'claim_url' => '   ',
    ]);
    $this->assertNull($builder->build($ctx));
  }

  public function testBuildProducesPlatformMailMessageWithCta(): void {
    $builder = $this->buildBuilder();

    $ctx = $this->buildContext([
      'group_name' => 'Stadt Amsterdam',
      'claim_url' => 'https://example.com/auth/invite?token=xyz789',
      'site_name' => 'CivicSpot',
    ]);
    $msg = $builder->build($ctx);

    $this->assertNotNull($msg);
    $this->assertSame('platform', $msg->mode);
    $this->assertNull($msg->jurisdictionId);
    $this->assertSame('card_transactional', $msg->variant);
    $this->assertStringContainsString('Stadt Amsterdam', $msg->subject);
    $this->assertStringContainsString('Stadt Amsterdam', $msg->content['intro']);
    $this->assertStringContainsString('CivicSpot', $msg->content['intro']);
    $this->assertSame('Accept invitation', $msg->content['cta_label']);
    $this->assertSame('https://example.com/auth/invite?token=xyz789', $msg->content['cta_url']);
    $this->assertCount(2, $msg->content['body_blocks']);
  }

  public function testBuildOmitsSiteNameFromIntroWhenMissing(): void {
    $builder = $this->buildBuilder();

    $ctx = $this->buildContext([
      'group_name' => 'Stadt Amsterdam',
      'claim_url' => 'https://example.com/auth/invite?token=abc',
    ]);
    $msg = $builder->build($ctx);

    $this->assertNotNull($msg);
    // Intro copy should still reference the group when site_name is absent.
    $this->assertStringContainsString('Stadt Amsterdam', $msg->content['intro']);
    // Without site_name the intro reads "invited to join @group." only.
    $this->assertStringNotContainsString(' on ', $msg->content['intro']);
  }

  /**
   * Every shipped language gets a translated invitation without Locale.
   */
  public function testBuildUsesShippedTranslationsWithoutLocale(): void {
    $root = dirname(__DIR__, 5);
    $modules = $this->createMock(ModuleHandlerInterface::class);
    $modules->method('moduleExists')->with('locale')->willReturn(FALSE);
    $modules->method('getModule')->willReturnCallback(
      static fn(string $name): Extension => new Extension($root, 'module', "$name/$name.info.yml"),
    );
    $translator = new MailStringTranslator($modules, $this->getStringTranslationStub(), new NullLogger(), $root);
    $params = [
      'group_name' => 'Parks & <Trees>',
      'claim_url' => 'https://example.com/auth/invite?token=abc',
      'site_name' => 'CivicSpot',
    ];

    $texts = function (string $langcode) use ($translator, $params): array {
      $builder = new GroupMemberInvitationBuilder(new NullLogger(), $translator);
      $builder->setStringTranslation($this->getStringTranslationStub());
      $message = $builder->build($this->buildContext($params, $langcode));
      $this->assertNotNull($message);
      return [
        $message->subject,
        $message->content['preheader'],
        $message->content['headline'],
        $message->content['intro'],
        ...$message->content['body_blocks'],
        $message->content['cta_label'],
      ];
    };

    $english = $texts('en');
    $this->assertSame('Accept invitation', end($english));
    $files = glob($root . '/markaspot_mail/translations/*.po') ?: [];
    $this->assertNotEmpty($files);
    foreach ($files as $file) {
      $langcode = basename($file, '.po');
      $translated = $texts($langcode);
      $this->assertSame([], array_values(array_intersect($english, $translated)), "English text left in $langcode.");
      $this->assertStringContainsString('Parks &amp; &lt;Trees&gt;', $translated[3], "Unescaped group name in $langcode.");
    }
  }

  /**
   * Builds a MailContext pre-populated with sensible test defaults.
   */
  private function buildContext(array $params, string $langcode = 'en'): MailContext {
    return new MailContext(
      module: 'markaspot_group',
      key: 'member_invitation',
      langcode: $langcode,
      params: $params,
      to: 'invitee@example.com',
    );
  }

  /**
   * Builds the subject with an optional custom logger.
   */
  private function buildBuilder(?LoggerInterface $logger = NULL): GroupMemberInvitationBuilder {
    $builder = new GroupMemberInvitationBuilder(
      $logger ?? $this->createMock(LoggerInterface::class),
    );
    $builder->setStringTranslation($this->getStringTranslationStub());
    return $builder;
  }

}
