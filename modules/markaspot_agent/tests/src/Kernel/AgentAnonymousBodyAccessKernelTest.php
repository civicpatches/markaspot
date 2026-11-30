<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_agent\Enum\SystemPath;
use Drupal\markaspot_agent\SaveActor;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Proves anonymous access to the original body and caller restoration.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentAnonymousBodyAccessKernelTest extends AgentSaveTriggerTestBase {

  /**
   * Whether the body fixture should deny anonymous view.
   */
  private bool $denyBody = FALSE;

  /**
   * Whether the fixture should throw during anonymous body access.
   */
  private bool $failBodyAccess = FALSE;

  /**
   * Whether the fixture should throw during the anonymous node query.
   */
  private bool $failQuery = FALSE;

  /**
   * Number of anonymous node queries observed during fixture saves.
   */
  private int $anonymousQueries = 0;

  /**
   * Publishing an unrelated draft skips the agent's visibility query.
   */
  public function testPublicationWithoutCityOrPriorWorkSkipsVisibility(): void {
    $report = $this->newReport(['status' => FALSE]);
    $report->save();
    $before = $this->anonymousQueries;
    $report->setPublished()->save();
    $this->assertSame($before, $this->anonymousQueries);
    $this->assertSame([], $this->checks($report));
  }

  /**
   * Finishes a participating publication whose original body is inaccessible.
   */
  public function testPublicationWithHiddenBodyFinishesWithoutFingerprint(): void {
    $this->startCity();
    $report = $this->newReport(['status' => FALSE]);
    $report->save();
    $this->denyBody = TRUE;
    $report->setPublished()->save();

    $checks = $this->checks($report);
    $this->assertCount(1, $checks);
    $this->assertSame('published', $checks[0]['trigger_code']);
    $this->assertSame('not_checked', $checks[0]['state']);
    $this->assertSame('not_checked', $checks[0]['result']);
    $this->assertSame(Cause::NotPublic->value, $checks[0]['reason']);
    $this->assertNull($checks[0]['pending_slot']);
    $this->assertNotNull($checks[0]['finished_at']);
    $this->assertSame(str_repeat('0', 64), $checks[0]['text_fingerprint']);
    $report->setTitle('Unrelated title edit')->save();
    $this->assertSame($checks, $this->checks($report));
  }

  /**
   * Reads original German plain text with the anonymous field grant.
   */
  public function testOriginalLanguagePlainTextAndAnonymousFieldDenial(): void {
    ConfigurableLanguage::createFromLangcode('de')->save();
    FieldConfig::loadByName('node', 'service_request', 'body')->setTranslatable(TRUE)->save();
    $this->createReport([
      'langcode' => 'de',
      'changed' => 1000,
      'title' => 'Original title stays outside the text',
      'body' => [
        'value' => '<p>Ein Baum &amp; ein <strong>Ast</strong>.</p>',
        'format' => 'full_html',
        'summary' => 'Original summary',
      ],
    ], openProposal: FALSE);
    $this->pushFixtureRequest();
    $this->report->addTranslation('en', [
      'title' => 'Translated title',
      'request_id' => $this->report->get('request_id')->value,
      'body' => ['value' => 'Translated text', 'format' => 'plain_text'],
    ])->save();
    $this->assertSame('Translated text', $this->report->getTranslation('en')->get('body')->value);
    $this->container->get('request_stack')->pop();

    $currentUser = $this->container->get('current_user');
    $currentUser->setAccount($this->moderatorA);
    $id = (int) $this->report->id();
    $city = (int) $this->city->id();
    $this->assertSame([
      'city' => $city,
      'reason' => NULL,
      'text' => 'Ein Baum & ein Ast.',
    ], $this->visibility->readText($id, $city));
    $this->assertSame($this->moderatorA, $currentUser->getAccount());

    $this->denyBody = TRUE;
    $this->assertTrue($this->report->get('body')->access('view', $this->moderatorA));
    $this->assertSame(['city' => $city, 'reason' => NULL], $this->visibility->assess($id, $city));
    $this->assertSame([
      'city' => $city,
      'reason' => Cause::NotPublic,
      'text' => NULL,
    ], $this->visibility->readText($id, $city));
    $this->assertSame($this->moderatorA, $currentUser->getAccount());
  }

  /**
   * Preserves literal text in an original-language plain_text body.
   */
  public function testPlainTextIsLiteral(): void {
    ConfigurableLanguage::createFromLangcode('de')->save();
    $literal = '  Defekt am <gate> &amp; daneben.  ';
    $this->createReport([
      'langcode' => 'de',
      'changed' => 1000,
      'body' => ['value' => $literal, 'format' => 'plain_text'],
    ], openProposal: FALSE);
    $this->assertSame($literal, $this->visibility->readText((int) $this->report->id(), (int) $this->city->id())['text']);
  }

  /**
   * Preserves the session and save actor across an outer account switch.
   */
  public function testRestoresAnOuterAccountSwitch(): void {
    $report = $this->report('Report read during an outer switch');
    $this->container->get('request_stack')->pop();
    $this->withCookieAccount(function () use ($report): void {
      $switcher = $this->container->get('account_switcher');
      $sessionHandler = $this->container->get('session_handler.write_safe');
      $currentUser = $this->container->get('current_user');
      $actor = $this->container->get(SaveActor::class);
      $staff = $currentUser->getAccount();
      $request = $this->container->get('request_stack')->getCurrentRequest();
      $this->assertTrue($sessionHandler->isSessionWritable());
      $this->assertSame($staff, $actor->identify());

      $switcher->switchTo($this->moderatorB);
      try {
        $this->assertFalse($sessionHandler->isSessionWritable());
        $this->assertSame(SystemPath::SessionWriteDisabled, $actor->identify());
        $this->assertNull($this->visibility->readText((int) $report->id(), (int) $this->city->id())['reason']);
        $this->assertSame($this->moderatorB, $currentUser->getAccount());
        $this->assertFalse($sessionHandler->isSessionWritable());
        $this->assertSame(SystemPath::SessionWriteDisabled, $actor->identify());
        $this->assertSame($request, $this->container->get('request_stack')->getCurrentRequest());
      }
      finally {
        $switcher->switchBack();
      }

      $this->assertTrue($sessionHandler->isSessionWritable());
      $this->assertSame($staff, $currentUser->getAccount());
      $this->assertSame($staff, $actor->identify());
      $this->assertSame($request, $this->container->get('request_stack')->getCurrentRequest());
    }, $this->moderatorA);
  }

  /**
   * Restores the caller if either anonymous Drupal access operation throws.
   */
  public function testRestoresStaffAccountAfterExceptions(): void {
    $report = $this->report('Report with injected access failures');
    $currentUser = $this->container->get('current_user');
    $currentUser->setAccount($this->moderatorA);
    $id = (int) $report->id();
    $city = (int) $this->city->id();
    $requests = $this->container->get('request_stack');
    $requests->pop();

    $this->failQuery = TRUE;
    try {
      $this->visibility->assess($id, $city);
      $this->fail('The query exception should propagate.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('Fictional query failure.', $exception->getMessage());
    }
    $this->assertSame($this->moderatorA, $currentUser->getAccount());
    $this->assertNull($requests->getCurrentRequest());

    $this->failQuery = FALSE;
    $this->failBodyAccess = TRUE;
    try {
      $this->visibility->readText($id, $city);
      $this->fail('The field access exception should propagate.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('Fictional body access failure.', $exception->getMessage());
    }
    $this->assertSame($this->moderatorA, $currentUser->getAccount());
    $this->assertNull($requests->getCurrentRequest());
  }

  /**
   * Restores the caller when creating the temporary request fails.
   */
  public function testRestoresStaffAccountAfterRequestSetupFails(): void {
    $report = $this->report('Report read without an active request');
    $requests = $this->container->get('request_stack');
    $requests->pop();
    $this->assertNull($requests->getCurrentRequest());
    $currentUser = $this->container->get('current_user');
    $currentUser->setAccount($this->moderatorA);
    $sessionHandler = $this->container->get('session_handler.write_safe');
    $this->assertTrue($sessionHandler->isSessionWritable());
    $failure = new \RuntimeException('Fictional request setup failure.');

    Request::setFactory(static function () use ($failure): never {
      throw $failure;
    });
    try {
      $this->visibility->assess((int) $report->id(), (int) $this->city->id());
      $this->fail('The request setup exception should propagate.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame($failure, $exception);
    }
    finally {
      Request::setFactory(NULL);
    }

    $this->assertSame($this->moderatorA, $currentUser->getAccount());
    $this->assertTrue($sessionHandler->isSessionWritable());
    $this->assertNull($requests->getCurrentRequest());
  }

  /**
   * Exercises the real field access hook with the anonymous account.
   */
  #[Hook('entity_field_access')]
  public function bodyAccess(string $operation, FieldDefinitionInterface $definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResult {
    if ($operation !== 'view' || $definition->getName() !== 'body'
      || $items?->getEntity()->bundle() !== 'service_request' || !$account->isAnonymous()) {
      return AccessResult::neutral();
    }
    $this->assertTrue($this->container->get('current_user')->isAnonymous());
    if ($this->failBodyAccess) {
      throw new \RuntimeException('Fictional body access failure.');
    }
    return $this->denyBody ? AccessResult::forbidden() : AccessResult::neutral();
  }

  /**
   * Injects an exception once the node query runs in the anonymous context.
   */
  #[Hook('entity_query_node_alter')]
  public function failAnonymousQuery(QueryInterface $query): void {
    if ($this->container->get('current_user')->isAnonymous()) {
      $this->anonymousQueries++;
    }
    if ($this->failQuery) {
      $this->assertTrue($this->container->get('current_user')->isAnonymous());
      throw new \RuntimeException('Fictional query failure.');
    }
  }

}
