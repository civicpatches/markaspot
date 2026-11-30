<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Exercises publication and text triggers through real node and Group saves.
 */
#[Group('markaspot_agent')]
#[RunTestsInSeparateProcesses]
final class AgentCheckTriggerKernelTest extends AgentSaveTriggerTestBase {

  /**
   * Number of product re-saves during the observed report insertion.
   */
  private int $nestedUpdates = 0;

  /**
   * Binds the final Group scope and all check input versions once.
   */
  public function testFirstPublicationAfterGroupAssignments(): void {
    $this->startCity();
    $city = (int) $this->city->id();
    $version = $this->settings->saveInstruction($city, $this->operator, 'First instruction');
    $office = $this->createOffice('Paving team', $this->source);
    $report = $this->newReport(['field_jurisdiction' => NULL]);
    $report->save();
    $this->assertGreaterThan(0, $this->nestedUpdates);
    $stored = $this->stored($report);
    $this->assertSame($city, (int) $stored->get('field_jurisdiction')->target_id);
    $this->assertSame((int) $office->id(), (int) $stored->get('field_organisation')->target_id);
    $checks = $this->checks($stored);
    $this->assertCount(1, $checks);
    $check = $checks[0];
    $this->assertSame('published', $check['trigger_code']);
    $this->assertSame($city, (int) $check['root_jurisdiction']);
    $this->assertSame((int) $stored->getRevisionId(), (int) $check['seen_revision']);
    $this->assertSame((int) $this->source->id(), (int) $check['seen_category']);
    $this->assertSame([(int) $office->id()], json_decode($check['offices'], TRUE, flags: JSON_THROW_ON_ERROR));
    $this->assertSame(hash('sha256', 'Text A'), $check['text_fingerprint']);
    $this->assertSame('save-fixture.invalid', $check['host']);
    $this->assertSame('save-fixture-model', $check['model']);
    $this->assertSame('pending-loop', $check['prompt_version']);
    $this->assertSame($version, (int) $check['instruction_version']);
    $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $check['catalog_version']);

    $this->settings->saveInstruction($city, $this->operator, 'Second instruction');
    $this->target->setDescription('Updated category description')->save();
    $this->assertSame($checks, $this->checks($stored));
    $stored->set('body', ['value' => 'Text B', 'format' => 'plain_text'])->save();
    $updated = $this->checks($stored);
    $this->assertCount(2, $updated);
    $this->assertSame($version, (int) $updated[0]['instruction_version']);
    $this->assertSame($version + 1, (int) $updated[1]['instruction_version']);
    $this->assertSame(1, (int) $updated[1]['instruction_bound']);
    $this->assertNotSame($check['catalog_version'], $updated[1]['catalog_version']);
    $this->settings->saveInstruction($city, $this->operator, 'Third instruction');
    $this->assertNotNull($this->records->beginAttempt((int) $updated[1]['id']));
    $this->assertSame($version + 1, (int) $this->checks($stored)[1]['instruction_version']);
  }

  /**
   * Counts the real Group re-saves during report insertion.
   */
  #[Hook('node_update')]
  public function countNestedUpdates(NodeInterface $report): void {
    if ($report->bundle() === 'service_request' && _markaspot_group_is_syncing()) {
      $this->nestedUpdates++;
    }
  }

  /**
   * Versions the category catalog by resolved office identity and label.
   */
  public function testCatalogVersionTracksCategoryOffice(): void {
    $this->startCity();
    $office = $this->createOffice('Paving team', $this->target);
    $report = $this->newReport();
    $report->save();

    $this->stored($report)->set('body', ['value' => 'Text B', 'format' => 'plain_text'])->save();
    $office->set('label', 'Street repair team')->save();
    $this->stored($report)->set('body', ['value' => 'Text C', 'format' => 'plain_text'])->save();
    $office->set('field_service_categories', [])->save();
    $this->createOffice('Street repair team', $this->target);
    $this->stored($report)->set('body', ['value' => 'Text D', 'format' => 'plain_text'])->save();

    $versions = array_column($this->checks($report), 'catalog_version');
    $this->assertCount(4, $versions);
    $this->assertSame($versions[0], $versions[1]);
    $this->assertNotSame($versions[1], $versions[2]);
    $this->assertNotSame($versions[2], $versions[3]);
  }

  /**
   * Covers replacement, identical input, and an A/B/A text sequence.
   */
  public function testTextReplacementsAndIdenticalInput(): void {
    $this->startCity();
    $report = $this->newReport();
    $report->save();
    $report = $this->stored($report);
    $report->set('body', ['value' => 'Text B', 'format' => 'plain_text'])->save();
    $report->set('body', ['value' => 'Text A', 'format' => 'plain_text'])->save();
    $checks = $this->checks($report);
    $this->assertCount(3, $checks);
    $this->assertSame(['published', 'text_changed', 'text_changed'], array_column($checks, 'trigger_code'));
    $this->assertSame([NULL, NULL, 1], array_map(static fn (array $check): ?int => isset($check['pending_slot']) ? (int) $check['pending_slot'] : NULL, $checks));
    $this->assertSame(['text_changed', 'text_changed', NULL], array_column($checks, 'superseded_cause'));
    $this->assertSame($checks[0]['text_fingerprint'], $checks[2]['text_fingerprint']);
    $this->assertNotSame($checks[0]['text_fingerprint'], $checks[1]['text_fingerprint']);
    $superseded = array_filter($this->events(), static fn (array $row): bool => $row['kind'] === 'superseded');
    $this->assertSame(['system', 'system'], array_column($superseded, 'actor_kind'));

    $report->set('body', ['value' => '<b>Text A</b>', 'format' => 'restricted_html'])->save();
    $this->assertSame($checks, $this->checks($report));

    // Simulate a writer that saved B without running the agent step. The next
    // save is a trigger, but restores the pending check's exact A input.
    $this->database->update('node__body')->fields([
      'body_value' => 'Text B',
      'body_format' => 'plain_text',
    ])->condition('entity_id', $report->id())->execute();
    $report = $this->stored($report);
    $this->assertSame('Text B', $report->get('body')->value);
    $report->set('body', ['value' => 'Text A', 'format' => 'plain_text'])->save();
    $this->assertSame($checks, $this->checks($report));
  }

  /**
   * Unpublishing closes work. Republishing creates a new check.
   */
  public function testUnpublishRepublishAndReopen(): void {
    $this->startCity();
    $report = $this->newReport(['status' => FALSE]);
    $report->save();
    $this->assertSame([], $this->checks($report));
    $report->setPublished()->save();
    $this->assertCount(1, $this->checks($report));
    $report->setUnpublished()->save();
    $this->assertSame(Cause::Unpublished->value, $this->checks($report)[0]['superseded_cause']);
    $report->setPublished()->save();
    $this->assertSame(['published', 'published'], array_column($this->checks($report), 'trigger_code'));

    $report->set('field_status', $this->productStatus('closed'))->save();
    $this->assertSame(Cause::ReportClosed->value, $this->checks($report)[1]['superseded_cause']);
    $report->set('body', ['value' => 'Closed edit', 'format' => 'plain_text'])->save();
    $report->set('field_status', $this->productStatus('open'))->save();
    $this->assertCount(2, $this->checks($report));
    $report->set('body', ['value' => 'Fresh edit after reopening', 'format' => 'plain_text'])->save();
    $this->assertSame(['published', 'published', 'text_changed'], array_column($this->checks($report), 'trigger_code'));
  }

  /**
   * Saves every excluded edit independently.
   */
  public function testExcludedEdits(): void {
    $this->field('node', 'service_request', 'field_address', 'string');
    $this->field('node', 'service_request', 'field_request_attributes', 'string_long');
    ConfigurableLanguage::createFromLangcode('de')->save();
    $body = $this->container->get('entity_type.manager')->getStorage('field_config')->load('node.service_request.body');
    $body->setTranslatable(TRUE)->save();
    $this->startCity();

    $report = $this->newReport();
    $report->save();
    $previousTitle = $report->label();
    $this->source->setName('Renamed paving')->save();
    $report->save();
    $this->assertNotSame($previousTitle, $this->stored($report)->label());
    $this->assertCount(1, $this->checks($report));
    $edits = [
      'field_address' => 'Fictional address',
      'field_request_attributes' => '{"surface":"paving"}',
      'field_status' => $this->productStatus('initial'),
      'field_category' => $this->target->id(),
    ];
    foreach ($edits as $field => $value) {
      $report = $this->stored($report);
      $report->set($field, $value)->save();
      $this->assertCount(1, $this->checks($report), $field);
    }
    $this->assertSame(Cause::CategoryChanged->value, $this->checks($report)[0]['superseded_cause']);
    $report = $this->stored($report);
    $translation = $report->addTranslation('de', [
      'body' => ['value' => 'Translated fixture', 'format' => 'plain_text'],
      'request_id' => $report->get('request_id')->value,
    ]);
    $translation->save();
    $this->assertCount(1, $this->checks($report));
    $this->assertSame('Text A', $this->stored($report)->get('body')->value);
  }

  /**
   * Reads city state at each save and never catches up skipped publications.
   */
  public function testFreshParticipationAndNoBackfill(): void {
    $old = $this->newReport();
    $old->save();
    $city = (int) $this->city->id();
    $this->assertTrue($this->settings->enable($city, 12345));
    $notStarted = $this->newReport();
    $notStarted->save();
    $this->assertTrue($this->settings->start($city, $this->operator));
    $old->set('body', ['value' => 'Text after enablement', 'format' => 'plain_text'])->save();
    $foreign = $this->newReport(['field_jurisdiction' => $this->otherCity->id()]);
    $foreign->save();

    // Simulate another writer without entity cache invalidation.
    $this->database->update('group__field_nuxt_config')->fields([
      'field_nuxt_config_value' => '{"features":{"aiProcessing":false}}',
    ])->condition('entity_id', $city)->execute();
    $aiOff = $this->newReport();
    $aiOff->save();
    $this->assertSame([], $this->checks());

    // Restore the SQL-edited fixture against its actual stored original.
    $this->container->get('entity_type.manager')->getStorage('group')->resetCache([$city]);
    $this->setCityAi(TRUE);
    $this->config('markaspot_ai.settings')->set('default_provider', 'anthropic')->save();
    $unsupported = $this->newReport();
    $unsupported->save();
    $this->assertSame([], $this->checks());

    $this->config('markaspot_ai.settings')->set('default_provider', 'openai')->save();
    $unchanged = $this->newReport();
    $unchanged->save();
    $edited = $this->newReport();
    $edited->save();
    $this->assertCount(2, $this->checks());

    $this->assertTrue($this->settings->stop($city, $this->operator));
    $duringStop = $this->newReport();
    $duringStop->save();
    $edited->set('body', ['value' => 'Edited during stop', 'format' => 'plain_text'])->save();
    $this->assertSame('text_changed', $this->checks($edited)[0]['superseded_cause']);
    $this->assertTrue($this->settings->resume($city, $this->operator));
    $duringStop->set('body', ['value' => 'Edited after resume', 'format' => 'plain_text'])->save();
    $edited->setTitle('Title after resume')->save();
    $this->assertCount(2, $this->checks());
    $this->assertSame(1, (int) $this->checks($unchanged)[0]['pending_slot']);
    $edited->set('body', ['value' => 'Fresh edit after resume', 'format' => 'plain_text'])->save();
    $this->assertCount(2, $this->checks($edited));
  }

}
