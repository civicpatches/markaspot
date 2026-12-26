<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_nuxt\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\group\Entity\Group;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group as TestGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The map shows exactly the reports the table shows by paging.
 *
 * For every kind of account the points are compared with a fixed list, with
 * the fully paged table and with entity access of every single report.
 */
#[TestGroup('markaspot_nuxt')]
#[RunTestsInSeparateProcesses]
final class MapPointsVisibilityKernelTest extends MapPointsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['language', 'content_translation'];

  /**
   * Reports keyed by request number.
   *
   * @var array<string, \Drupal\node\NodeInterface>
   */
  private array $reports = [];

  /**
   * Accounts keyed by a readable name.
   *
   * @var array<string, \Drupal\user\UserInterface>
   */
  private array $accounts = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['language']);
    ConfigurableLanguage::createFromLangcode('de')->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'service_request', TRUE);
    FieldStorageConfig::create([
      'field_name' => 'field_jurisdiction',
      'entity_type' => 'taxonomy_term',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'group'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_jurisdiction',
      'entity_type' => 'taxonomy_term',
      'bundle' => 'service_category',
    ])->save();

    $root = $this->rootJurisdiction;
    $child = $this->childJurisdiction;
    $foreign = $this->jurisdiction('Foreign tenant');
    $locked = $this->jurisdiction('Locked area', ['field_visibility' => 'blocked']);
    $form = $this->jurisdiction('Form-only area', ['field_visibility' => 'form_only']);
    $form_unit = Group::create(['type' => 'org', 'label' => 'Form unit', 'field_jurisdiction' => $form->id()]);
    $form_unit->save();
    $locked_category = Term::create(['vid' => 'service_category', 'name' => 'Locked category']);
    $locked_category->save();

    $this->accounts = [
      'member' => $this->account('member', [], [
        [$root, ['jur-member']],
        [$locked, ['jur-member']],
        [$form, ['jur-member']],
      ]),
      'root moderator' => $this->account('root-moderator', ['moderator'], [[$root, ['jur-moderator']]]),
      'child moderator' => $this->account('child-moderator', ['moderator'], [[$child, ['jur-moderator']]]),
      'organisation member' => $this->account('organisation-member', [], [[$this->organisationA, []]]),
      'contractor' => $this->account('contractor', ['contractor'], [[$this->organisationA, []]]),
      'contractor without organisation' => $this->account('idle-contractor', ['contractor']),
      'editor' => $this->account('editor', ['editorial_board'], [
        [$root, ['jur-editorial']],
        [$child, ['jur-editorial']],
        [$locked, ['jur-editorial']],
        [$form, ['jur-editorial']],
      ]),
      'form unit moderator' => $this->account('form-moderator', ['moderator'], [[$form_unit, ['org-moderator']]]),
      'administrator' => $this->account('administrator', ['administrator'], [
        [$root, []],
        [$child, []],
        [$foreign, []],
        [$locked, []],
        [$form, []],
      ]),
      'foreign moderator' => $this->account('foreign-moderator', ['moderator'], [[$foreign, ['jur-moderator']]]),
      'citizen' => $this->account('citizen'),
    ];

    $a = $this->organisationA;
    $b = $this->organisationB;
    $this->container->get('current_user')->setAccount(User::load(1));
    $this->create('root-public', [$root], [$a]);
    $this->create('root-draft', [$root], [], 0);
    $this->create('root-draft-a', [$root], [$a], 0);
    $this->create('root-draft-b', [$root], [$b], 0);
    $this->create('root-draft-a-b', [$root], [$a, $b], 0);
    $this->create('child-public', [$child], []);
    $this->create('child-draft', [$child], [], 0);
    $this->create('child-draft-a', [$child], [$a], 0);
    $this->create('two-areas-draft', [$child, $root], [], 0);
    $this->create('foreign-public', [$foreign], []);
    $this->create('foreign-draft', [$foreign], [], 0);
    $this->create('own-draft', [$foreign], [], 0, ['uid' => $this->accounts['root moderator']->id()]);
    $this->create('locked-public', [$locked], []);
    $this->create('locked-draft', [$locked], [], 0);
    $this->create('half-locked', [$root, $locked], []);
    $this->create('form-public-unit', [$form], [$form_unit]);
    $this->create('form-public', [$form], []);
    $this->create('form-draft', [$form], [], 0);
    $this->create('no-area', [], []);
    $this->create('no-area-locked', [], [], 1, ['field_category' => $locked_category->id()]);
    // Set afterwards: the save hook would route the report by it.
    $locked_category->set('field_jurisdiction', $locked->id())->save();
    $this->create('no-position', [$root], [], 1, ['field_geolocation' => NULL]);
    // The version saved last decides which node grants are written.
    $published = $this->create('translation-draft', [$root], []);
    $published->addTranslation('de', ['title' => 'Entwurf', 'request_id' => 'translation-draft', 'status' => 0]);
    $published->save();
    $this->create('original-draft', [$root], [], 0)
      ->addTranslation('de', ['title' => 'Fassung', 'request_id' => 'original-draft', 'status' => 1])
      ->save();
    $this->container->get('markaspot_group.workspace_visibility')->resetCache();
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();
    // Forget the category as it was before it got its area.
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $this->reports = array_map(static fn(NodeInterface $report): NodeInterface => $storage->load($report->id()), $this->reports);
  }

  /**
   * Points, fixed list, paged table and entity access agree for every account.
   */
  public function testPointsMatchTableAndEntityAccess(): void {
    // What every signed-in account except contractors may read: published
    // reports outside of locked and form-only areas.
    $public = ['child-public', 'foreign-public', 'root-public', 'translation-draft'];
    $expected = [
      'member' => $public,
      'root moderator' => [
        ...$public, 'original-draft', 'root-draft', 'root-draft-a', 'root-draft-a-b', 'root-draft-b',
      ],
      'child moderator' => [...$public, 'child-draft', 'child-draft-a', 'two-areas-draft'],
      'organisation member' => [...$public, 'child-draft-a', 'root-draft-a', 'root-draft-a-b'],
      'contractor' => ['child-draft-a', 'root-draft-a', 'root-draft-a-b', 'root-public'],
      'contractor without organisation' => [],
      'editor' => [
        ...$public, 'child-draft', 'child-draft-a', 'form-draft', 'form-public', 'form-public-unit',
        'half-locked', 'locked-draft', 'locked-public', 'original-draft', 'root-draft', 'root-draft-a',
        'root-draft-a-b', 'root-draft-b', 'two-areas-draft',
      ],
      'form unit moderator' => [...$public, 'form-public-unit'],
      'administrator' => [
        ...$public, 'child-draft', 'child-draft-a', 'foreign-draft', 'form-draft', 'form-public',
        'form-public-unit', 'half-locked', 'locked-draft', 'locked-public', 'original-draft', 'own-draft',
        'root-draft', 'root-draft-a', 'root-draft-a-b', 'root-draft-b', 'two-areas-draft',
      ],
      'foreign moderator' => [...$public, 'foreign-draft', 'own-draft'],
      'citizen' => $public,
    ];
    $expected = array_map(static function (array $numbers): array {
      sort($numbers);
      return $numbers;
    }, $expected);
    $this->assertSame(array_keys($this->accounts), array_keys($expected));

    // Without the default handler of the entity module, the list falls back to
    // Core's published/own subsets. Both must give the same answer.
    $definition = $this->container->get('entity_type.manager')->getDefinition('node');
    foreach (['default handler' => $definition->getHandlerClass('query_access'), 'no handler' => NULL] as $label => $handler) {
      $definition->setHandlerClass('query_access', $handler);
      foreach ($this->filters() as $filter => $query) {
        $actual = [];
        foreach ($this->accounts as $name => $account) {
          $answer = $this->map($query, $account);
          $actual['points'][$name] = $this->numbers($answer);
          $actual['without position'][$name] = $answer['withoutPosition'];
          $this->assertTrue($answer['complete']);
          $this->assertSame(count($answer['points']) + $answer['withoutPosition'], $answer['total']);
          foreach (['table' => $query, 'sorted table' => $query + ['sort' => '-created']] as $mode => $table_query) {
            // Reports without a jurisdiction are the one intended difference.
            $actual[$mode][$name] = $this->withArea($this->table($table_query));
          }
          $actual['access'][$name] = [];
          foreach ($this->reports as $number => $report) {
            if ($number !== 'no-position' && !$report->get('field_jurisdiction')->isEmpty() && $report->access('view', $account)) {
              $actual['access'][$name][] = $number;
            }
          }
          sort($actual['access'][$name]);
        }
        foreach (['points', 'table', 'sorted table', 'access'] as $source) {
          $this->assertSame($expected, $actual[$source], "$source, $filter, $label");
        }
        $this->assertSame(
          array_map(static fn(array $numbers): int => (int) in_array('foreign-public', $numbers, TRUE), $expected),
          $actual['without position'],
          "Reports without a position are counted, $filter, $label",
        );
      }
    }
  }

  /**
   * A filter by organisation keeps its scope and its refusals on the map.
   */
  public function testOrganisationFilterKeepsTheScopeOfTheTable(): void {
    $query = [
      'filter' => [
        'field-organisation' => [
          'condition' => [
            'path' => 'field_organisation.meta.drupal_internal__target_id',
            'operator' => 'IN',
            'value' => [(string) $this->organisationA->id(), (string) $this->organisationB->id()],
          ],
        ],
      ],
    ];
    $points = [];
    foreach ($this->accounts as $name => $account) {
      $table = $this->get($query, $account);
      $map = $this->get(['mapPoints' => '1'] + $query);
      $this->assertSame($table->getStatusCode(), $map->getStatusCode(), $name);
      $points[$name] = $map->getStatusCode();
      if ($map->getStatusCode() === 200) {
        $points[$name] = $this->numbers($this->map($query));
        $this->assertSame($this->table($query), $points[$name], $name);
        $this->assertSame($this->table($query + ['sort' => '-created']), $points[$name], $name);
      }
    }
    // 403: accounts without the field permission, or without any scope.
    $this->assertSame([
      'member' => 403,
      'root moderator' => ['root-draft-a', 'root-draft-a-b', 'root-draft-b', 'root-public'],
      'child moderator' => ['child-draft-a'],
      'organisation member' => 403,
      'contractor' => ['child-draft-a', 'root-draft-a', 'root-draft-a-b', 'root-public'],
      'contractor without organisation' => 403,
      'editor' => ['child-draft-a', 'root-draft-a', 'root-draft-a-b', 'root-draft-b', 'root-public'],
      'form unit moderator' => [],
      'administrator' => ['child-draft-a', 'root-draft-a', 'root-draft-a-b', 'root-draft-b', 'root-public'],
      'foreign moderator' => [],
      'citizen' => 403,
    ], $points);
  }

  /**
   * The map follows the table, not the wider single access of a bypass.
   *
   * An administrator outside of every jurisdiction may open any draft, but the
   * list does not show it, so the map must not either.
   */
  public function testAdministratorWithoutMembershipsSeesTheTable(): void {
    $account = $this->account('outside-administrator', ['administrator']);
    $this->assertTrue($this->reports['root-draft']->access('view', $account));
    $numbers = $this->numbers($this->map([], $account));
    $this->assertNotContains('root-draft', $numbers);
    $this->assertSame($numbers, $this->withArea($this->table(['sort' => '-created'])));
  }

  /**
   * The original decides, whatever language the account reads in.
   */
  public function testTranslationsDoNotChangeThePoints(): void {
    $this->container->get('current_user')->setAccount(User::load(1));
    $states = ['both' => [1, 1], 'original-only' => [1, 0], 'translation-only' => [0, 1]];
    foreach ($states as $number => [$original, $translation]) {
      $report = $this->create($number, [$this->rootJurisdiction], [], $original, [
        'langcode' => 'de',
        'created' => 1600000000,
      ]);
      $report->addTranslation('en', [
        'title' => 'Copy',
        'request_id' => $number,
        'status' => $translation,
        'created' => 1650000000,
      ]);
      $report->save();
    }
    $query = ['filter' => ['created' => '1600000000']];
    $expected = [
      'citizen' => ['both', 'original-only'],
      'root moderator' => ['both', 'original-only', 'translation-only'],
    ];
    foreach ($expected as $name => $numbers) {
      foreach (['de', 'en'] as $langcode) {
        $answer = $this->map([], $this->accounts[$name], ['Accept-Language' => $langcode]);
        $points = array_filter($answer['points'], static fn(array $point): bool => isset($states[$point[0]]));
        $this->assertSame($numbers, $this->numbers(['points' => $points]), "$name, $langcode");
        $this->assertSame([1600000000], array_values(array_unique(array_column($points, 5))), 'Values of the original.');
      }
      // The table in the language of the originals agrees.
      $this->assertSame($numbers, $this->table($query, ['Accept-Language' => 'de']), $name);
    }
  }

  /**
   * Points carry the values of the report, in the agreed order.
   */
  public function testPointValues(): void {
    $answer = $this->map([], $this->accounts['administrator']);
    $points = array_column($answer['points'], NULL, 0);
    $this->assertSame($this->numbers($answer), array_values(array_unique($this->numbers($answer))), 'One point per report.');
    foreach ($points as $number => $point) {
      $report = $this->reports[$number];
      $position = $report->get('field_geolocation');
      $expected = [
        $number,
        (float) $position->lat,
        (float) $position->lng,
        (int) $report->get('field_category')->target_id,
        (int) $report->get('field_status')->target_id,
        (int) $report->getCreatedTime(),
        (int) $report->isPublished(),
      ];
      // A whole number arrives without decimals.
      $point[1] = (float) $point[1];
      $point[2] = (float) $point[2];
      $this->assertSame($expected, $point);
    }
  }

  /**
   * Zero is a position, and a missing term is null.
   */
  public function testUnusualValues(): void {
    $this->create('zero', [$this->rootJurisdiction], [], 1, [
      'field_geolocation' => ['lat' => 0, 'lng' => 0],
      'created' => 1600000000,
    ]);
    $this->database()->delete('node__field_category')->condition('entity_id', $this->reports['zero']->id())->execute();
    $answer = $this->map(['filter' => ['request_id' => 'zero']], $this->accounts['citizen']);
    $this->assertSame(0, $answer['withoutPosition']);
    $this->assertCount(1, $answer['points']);
    $this->assertEquals(['zero', 0, 0, NULL, (int) $this->statusOpen->id(), 1600000000, 1], $answer['points'][0]);
    $this->assertNull($answer['points'][0][3]);
  }

  /**
   * Drops the reports the map has no point for on purpose.
   *
   * @param list<string> $numbers
   *   Request numbers.
   *
   * @return list<string>
   *   Request numbers of reports with a jurisdiction and a position.
   */
  private function withArea(array $numbers): array {
    return array_values(array_diff($numbers, ['no-area', 'no-area-locked', 'no-position']));
  }

  /**
   * Returns filters that match every report, in the shapes the table sends.
   *
   * @return array<string, array<string, mixed>>
   *   Query parameters keyed by a label.
   */
  private function filters(): array {
    $jurisdictions = array_map('strval', array_values(
      $this->container->get('entity_type.manager')->getStorage('group')->getQuery()
        ->accessCheck(FALSE)
        ->condition('type', 'jur')
        ->execute(),
    ));
    return [
      'no filter' => [],
      'status filter' => [
        'filter' => [
          'status-mapping' => [
            'condition' => [
              'path' => 'field_status.field_open311_mapping',
              'operator' => 'IN',
              'value' => ['initial', 'open'],
            ],
          ],
        ],
      ],
      'nested filter' => [
        'filter' => [
          'any' => ['group' => ['conjunction' => 'OR']],
          'areas' => [
            'condition' => [
              'path' => 'field_jurisdiction.meta.drupal_internal__target_id',
              'operator' => 'IN',
              'value' => $jurisdictions,
              'memberOf' => 'any',
            ],
          ],
          'created' => [
            'condition' => [
              'path' => 'created',
              'operator' => '>',
              'value' => '1',
              'memberOf' => 'any',
            ],
          ],
        ],
      ],
    ];
  }

  /**
   * Creates a report and remembers it.
   *
   * @param string $number
   *   Request number.
   * @param list<\Drupal\group\Entity\Group> $jurisdictions
   *   Jurisdictions.
   * @param list<\Drupal\group\Entity\Group> $organisations
   *   Responsible organisations.
   * @param int $status
   *   Published flag, 1 or 0.
   * @param array<string, mixed> $values
   *   Further values.
   */
  private function create(string $number, array $jurisdictions, array $organisations, int $status = 1, array $values = []): NodeInterface {
    $id = static fn(Group $group): string => (string) $group->id();
    return $this->reports[$number] = $this->report($number, $values + [
      'status' => $status,
      'field_jurisdiction' => array_map($id, $jurisdictions),
      'field_organisation' => array_map($id, $organisations),
    ]);
  }

}
