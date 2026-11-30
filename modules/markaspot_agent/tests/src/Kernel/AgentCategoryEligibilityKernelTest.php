<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\markaspot_agent\AgentCategoryCatalog;
use Drupal\markaspot_agent\AgentTools;
use Drupal\markaspot_agent\Enum\ActorKind;
use Drupal\markaspot_agent\Enum\Affiliation;
use Drupal\markaspot_agent\Enum\ProposalEnd;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\Record\EventActor;
use Drupal\markaspot_agent\Record\ModelIdentity;
use Drupal\markaspot_agent\ReportProposalEligibility;
use Drupal\taxonomy\Entity\Term;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Proves that only currently routable, unblocked leaves can be proposed.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentCategoryEligibilityKernelTest extends AgentSaveTriggerTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['media', 'markaspot_vision'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->field('node', 'service_request', 'field_request_media', 'entity_reference', 'media', -1);
  }

  /**
   * Compares leaves with the product and applies Drupal's other target rules.
   */
  public function testCatalogMatchesProductLeavesAndAdditionalEligibility(): void {
    $this->startCity();
    $city = (int) $this->city->id();
    $this->field('group', 'jur', 'field_service_categories', 'entity_reference', 'taxonomy_term', -1);
    $this->city = $this->container->get('entity_type.manager')->getStorage('group')->loadUnchanged($city);
    $this->third->set('parent', $this->target->id())->save();
    $noOffice = $this->term('No routing');
    $blocked = $this->term('Previously rejected');
    $unpublished = $this->term('Unpublished', FALSE);
    $unselected = $this->term('Unselected');
    $eligible = $this->term('Routable leaf');
    $this->city->set('field_service_categories', [
      $this->source->id(), $this->target->id(), $noOffice->id(),
      $blocked->id(), $unpublished->id(), $eligible->id(),
    ])->save();

    $this->officeA->set('field_service_categories', $this->source->id())->save();
    foreach ([$this->target, $this->third, $blocked, $unpublished, $unselected, $eligible] as $term) {
      $this->createOffice('Office for ' . $term->label(), $term);
    }
    $report = $this->newReport(['field_organisation' => $this->officeA->id()]);
    $report->save();
    $report = $this->stored($report);
    $proposal = $this->propose($report, target: $blocked);
    $actor = new EventActor(ActorKind::Person, (int) $this->operator->id(), Affiliation::Other);
    $this->assertTrue($this->records->decideProposal($proposal, ProposalEnd::Rejected, $actor, [(int) $this->officeA->id()]));
    $report->set('body', ['value' => 'Text after rejection', 'format' => 'plain_text'])->save();
    $report = $this->stored($report);

    $routing = $this->container->get('markaspot_group.category_routing')->forCategory($report, (int) $noOffice->id());
    $this->assertSame([(int) $this->officeA->id()], $routing['after']);
    $this->assertNull($routing['category_organisation']);

    $catalog = $this->container->get(AgentCategoryCatalog::class);
    $entries = $catalog->entries($report, $city);
    $leafIds = array_keys(array_filter($entries, static fn (array $entry): bool => $entry['allowed'] && $entry['leaf']));
    $product = $this->container->get('markaspot_vision.image_processing')->getAllCategoriesHierarchical($city);
    $productIds = array_map('intval', array_column($product, 'tid'));
    sort($productIds);
    $this->assertSame($productIds, $leafIds);
    $this->assertNotContains((int) $this->target->id(), $productIds);
    $this->assertTrue($entries[(int) $this->third->id()]['leaf']);
    $this->assertFalse($entries[(int) $this->third->id()]['allowed']);
    $this->assertArrayNotHasKey((int) $unpublished->id(), $entries);
    $proposable = array_keys(array_filter($entries, fn (array $entry, int $id): bool => $catalog->isProposable($report, $id, $entry), ARRAY_FILTER_USE_BOTH));
    $this->assertSame([(int) $eligible->id()], $proposable);
  }

  /**
   * A report with no target finishes before the first request or attempt.
   */
  public function testNoTargetFinishesDuringPreflight(): void {
    $this->startCity();
    $city = (int) $this->city->id();
    $this->settings->enterCombination($city, new ModelIdentity('openai', 'save-fixture-model', 'save-fixture.invalid'));
    $report = $this->newReport(['changed' => 1000]);
    $report->save();
    $check = (int) $this->checks($report)[0]['id'];

    $tools = $this->container->get(AgentTools::class);
    $this->assertNull($tools->prepare($check));
    $row = $this->checks($report)[0];
    $this->assertSame('not_checked', $row['result']);
    $this->assertSame('no_eligible_category', $row['reason']);
    $this->assertSame(0, (int) $row['attempts']);
    $this->assertNull($this->records->beginAttempt($check));
    $this->assertSame(0, (int) $this->database->select('markaspot_agent_attempt', 'attempt')->countQuery()->execute()->fetchField());
  }

  /**
   * The normal proposal read hides a target that loses its responsible office.
   */
  public function testReadValidityRechecksRouting(): void {
    $this->startCity();
    $city = (int) $this->city->id();
    $office = $this->createOffice('Trees team', $this->target);
    $report = $this->newReport(['changed' => 1000]);
    $report->save();
    $this->propose($this->stored($report));
    $id = (int) $report->id();

    $eligibility = $this->container->get(ReportProposalEligibility::class);
    $this->assertArrayHasKey($id, $eligibility->eligibleProposals($city, ProposalStore::CATEGORY_CAPABILITY, $this->operator, [$id]));
    $office->set('status', FALSE)->save();
    $this->assertSame([], $eligibility->eligibleProposals($city, ProposalStore::CATEGORY_CAPABILITY, $this->operator, [$id]));
  }

  /**
   * Creates a fictional service category owned by C.
   */
  private function term(string $name, bool $published = TRUE): Term {
    $term = Term::create([
      'vid' => 'service_category',
      'name' => $name,
      'status' => $published,
      'field_jurisdiction' => $this->city->id(),
    ]);
    $term->save();
    return $term;
  }

}
