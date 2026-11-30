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
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Proves anonymous access to the original body and caller restoration.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentAnonymousBodyAccessKernelTest extends AgentVisibilityTestBase {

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
   * Reads original German plain text with the anonymous field grant.
   */
  public function testOriginalLanguagePlainTextAndAnonymousFieldDenial(): void {
    ConfigurableLanguage::createFromLangcode('de')->save();
    FieldConfig::loadByName('node', 'service_request', 'body')->setTranslatable(TRUE)->save();
    $this->createReport([
      'langcode' => 'de',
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
    if ($this->failQuery) {
      $this->assertTrue($this->container->get('current_user')->isAnonymous());
      throw new \RuntimeException('Fictional query failure.');
    }
  }

}
