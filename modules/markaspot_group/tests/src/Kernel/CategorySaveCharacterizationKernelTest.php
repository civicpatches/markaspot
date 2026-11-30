<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_group\Kernel;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Pins the outcomes and diagnostics of real report saves.
 */
#[Group('markaspot_group')]
#[RunTestsInSeparateProcesses]
final class CategorySaveCharacterizationKernelTest extends CategoryRoutingTestBase {

  /**
   * Saves each category and checks the field, relations, diagnostics and mail.
   *
   * @param bool $single
   *   Whether to use single-office mode.
   * @param string $category
   *   The proposed category.
   * @param list<string> $before
   *   The report's initial offices.
   * @param list<string> $expected
   *   The expected offices in stored order.
   * @param string|null $office
   *   The category office from the shared case.
   * @param list<string> $logs
   *   The expected save diagnostics.
   */
  #[DataProvider('categoryCases')]
  public function testCategorySave(bool $single, string $category, array $before, array $expected, ?string $office, array $logs): void {
    $report = $this->createReport($single, $before);
    $logCount = count($this->routingLogs());
    $mailCount = count($this->mailRecipients());

    $report->set('field_category', $this->categories[$category]->id())->save();

    $this->assertStoredRouting($report, $category, $expected);
    $this->assertSame($logs, array_slice($this->routingLogs(), $logCount));
    $mail = $office !== NULL && !in_array($office, $before, TRUE) ? [$office . '@example.test'] : [];
    $this->assertSame($mail, array_slice($this->mailRecipients(), $mailCount));
  }

  /**
   * Supplies both modes for each same-save override.
   *
   * @return iterable<string, array{bool, string}>
   *   Assignment mode and the overriding field.
   */
  public static function overrideCases(): iterable {
    yield 'single manual office' => [TRUE, 'field_organisation'];
    yield 'multiple manual office' => [FALSE, 'field_organisation'];
    yield 'single assignee' => [TRUE, 'field_assignee'];
    yield 'multiple assignee' => [FALSE, 'field_assignee'];
  }

  /**
   * A manual assignment or new assignee takes precedence in the same save.
   */
  #[DataProvider('overrideCases')]
  public function testSameSaveOverride(bool $single, string $field): void {
    $report = $this->createReport($single, ['original']);
    $logCount = count($this->routingLogs());
    $report->set('field_category', $this->categories['local']->id());
    $report->set($field, $field === 'field_assignee' ? $this->assignee->id() : $this->offices['manual']->id());
    $report->save();

    $this->assertStoredRouting($report, 'local', ['manual']);
    $this->assertSame([], array_slice($this->routingLogs(), $logCount));
  }

}
