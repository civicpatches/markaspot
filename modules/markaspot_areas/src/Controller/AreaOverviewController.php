<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\markaspot_areas\Service\AreaAccessPolicy;
use Drupal\markaspot_areas\Service\AreaSetManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lists accessible root jurisdictions and their geographic area set status.
 */
final class AreaOverviewController extends ControllerBase {

  /**
   * Constructs an AreaOverviewController.
   *
   * @param \Drupal\markaspot_areas\Service\AreaAccessPolicy $accessPolicy
   *   Area access policy.
   * @param \Drupal\markaspot_areas\Service\AreaSetManager $setManager
   *   Area set manager.
   */
  public function __construct(
    private readonly AreaAccessPolicy $accessPolicy,
    private readonly AreaSetManager $setManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('markaspot_areas.access_policy'),
      $container->get('markaspot_areas.set_manager'),
    );
  }

  /**
   * Renders the overview table of accessible root jurisdictions.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  public function overview(): array {
    $account = $this->currentUser();
    $roots = $this->accessPolicy->loadAccessibleRootJurisdictions($account);

    $rows = [];
    foreach ($roots as $rootId => $group) {
      $areaSet = $this->setManager->loadAreaSet($rootId, $account);
      $activeRev = $areaSet?->getActiveRevisionId();
      $draftRev = $areaSet?->getDraftRevisionId();

      $activeSummary = $this->t('None');
      if ($activeRev !== NULL) {
        $activeDoc = $this->setManager->loadRevisionDocument($rootId, $activeRev, $account);
        $activeSummary = $this->t('Rev #@rev (@areas areas, @rules rules)', [
          '@rev' => $activeRev,
          '@areas' => count($activeDoc->areas),
          '@rules' => count($activeDoc->rules),
        ]);
      }

      $draftSummary = $draftRev !== NULL
        ? $this->t('Rev #@rev', ['@rev' => $draftRev])
        : $this->t('None');

      $ops = [
        Link::fromTextAndUrl($this->t('Manage'), Url::fromRoute('markaspot_areas.manage', ['root_jurisdiction' => $rootId]))->toRenderable(),
      ];
      if ($this->accessPolicy->canEdit($account, $rootId)) {
        $ops[] = ['#plain_text' => ' | '];
        $ops[] = Link::fromTextAndUrl($this->t('Import'), Url::fromRoute('markaspot_areas.import', ['root_jurisdiction' => $rootId]))->toRenderable();
      }
      if ($this->accessPolicy->canView($account, $rootId)) {
        $ops[] = ['#plain_text' => ' | '];
        $ops[] = Link::fromTextAndUrl($this->t('Simulate'), Url::fromRoute('markaspot_areas.simulate', ['root_jurisdiction' => $rootId]))->toRenderable();
      }
      $ops[] = ['#plain_text' => ' | '];
      $ops[] = Link::fromTextAndUrl($this->t('Revisions'), Url::fromRoute('markaspot_areas.revisions', ['root_jurisdiction' => $rootId]))->toRenderable();

      $rows[] = [
        $group->label() . ' (#' . $rootId . ')',
        $activeSummary,
        $draftSummary,
        ['data' => $ops],
      ];
    }

    return [
      '#type' => 'table',
      '#header' => [
        $this->t('Root Jurisdiction'),
        $this->t('Active Version'),
        $this->t('Pending Draft'),
        $this->t('Operations'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No root jurisdictions are accessible for geographic area management.'),
      '#cache' => [
        'contexts' => ['user.permissions', 'user'],
        'tags' => ['group_list', 'group_relationship_list', 'markaspot_area_set_list'],
      ],
    ];
  }

}
