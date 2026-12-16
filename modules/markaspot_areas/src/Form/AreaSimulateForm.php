<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\markaspot_areas\Model\AreaResolutionContext;
use Drupal\markaspot_areas\Model\AreaResolutionResult;
use Drupal\markaspot_areas\Service\AreaResolver;
use Drupal\markaspot_areas\Service\AreaSetManager;
use Drupal\markaspot_areas\Service\AreaTargetValidator;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Side-effect-free simulation form comparing active and draft area routing.
 */
final class AreaSimulateForm extends FormBase {

  /**
   * Area resolver service.
   */
  protected AreaResolver $resolver;

  /**
   * Area set manager.
   */
  protected AreaSetManager $setManager;

  /**
   * Target validator.
   */
  protected AreaTargetValidator $targetValidator;

  /**
   * Entity type manager.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * Constructs an AreaSimulateForm.
   */
  public function __construct(
    AreaResolver $resolver,
    AreaSetManager $setManager,
    AreaTargetValidator $targetValidator,
    EntityTypeManagerInterface $entityTypeManager,
  ) {
    $this->resolver = $resolver;
    $this->setManager = $setManager;
    $this->targetValidator = $targetValidator;
    $this->entityTypeManager = $entityTypeManager;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('markaspot_areas.resolver'),
      $container->get('markaspot_areas.set_manager'),
      $container->get('markaspot_areas.target_validator'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'markaspot_areas_simulate_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, int|string|null $root_jurisdiction = NULL): array {
    $rootId = (int) $root_jurisdiction;
    $account = $this->currentUser();
    $areaSet = $this->setManager->loadAreaSet($rootId, $account);
    $activeRevId = $areaSet?->getActiveRevisionId();
    $draftRevId = $areaSet?->getDraftRevisionId();

    $form['root_jurisdiction_id'] = ['#type' => 'value', '#value' => $rootId];

    $categories = $this->targetValidator->loadEligibleCategoriesForAdmin($rootId, $account);
    $categoryOptions = [];
    foreach ($categories as $tid => $term) {
      $categoryOptions[$tid] = $term->label() . ' (#' . $tid . ')';
    }

    $form['inputs'] = [
      '#type' => 'details',
      '#title' => $this->t('Simulation coordinates & category'),
      '#description' => $this->t('Side-effect-free check: creates no reports, group relationships, decisions, or emails.'),
      '#open' => TRUE,
    ];
    $form['inputs']['lat'] = [
      '#type' => 'number',
      '#title' => $this->t('Latitude (WGS84)'),
      '#step' => 'any',
      '#required' => TRUE,
    ];
    $form['inputs']['lng'] = [
      '#type' => 'number',
      '#title' => $this->t('Longitude (WGS84)'),
      '#step' => 'any',
      '#required' => TRUE,
    ];
    $form['inputs']['category_tid'] = [
      '#type' => 'select',
      '#title' => $this->t('Service category'),
      '#options' => $categoryOptions,
      '#empty_option' => $this->t('- None -'),
    ];
    $form['inputs']['simulate_submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Simulate'),
      '#button_type' => 'primary',
    ];

    /** @var array<string, \Drupal\markaspot_areas\Model\AreaResolutionResult>|null $results */
    $results = $form_state->get('simulation_results');
    if (is_array($results) && $results !== []) {
      $rows = [];
      foreach ($results as $label => $result) {
        if (!$result instanceof AreaResolutionResult) {
          continue;
        }
        $orgDisplay = '-';
        if ($result->orgGid !== NULL) {
          $org = $this->entityTypeManager->getStorage('group')->load($result->orgGid);
          // Only reveal organisation details when the account can view it.
          $orgDisplay = ($org !== NULL && $org->access('view', $account, TRUE)->isAllowed())
            ? $org->label() . ' (#' . $result->orgGid . ')'
            : (string) $this->t('Restricted organisation');
        }
        $rows[] = [
          $label,
          $result->areaSetRevisionId !== NULL ? '#' . $result->areaSetRevisionId : '-',
          $result->outcome,
          $orgDisplay,
          $result->reasonCode,
          $result->winningRuleUuid ?? '-',
          $result->matchedRuleUuids !== [] ? implode(', ', $result->matchedRuleUuids) : '-',
        ];
      }

      $form['results'] = [
        '#type' => 'table',
        '#caption' => $this->t('Simulation results (Active: @active, Draft: @draft)', [
          '@active' => $activeRevId !== NULL ? '#' . $activeRevId : $this->t('none'),
          '@draft' => $draftRevId !== NULL ? '#' . $draftRevId : $this->t('none'),
        ]),
        '#header' => [
          $this->t('Target'),
          $this->t('Revision'),
          $this->t('Outcome'),
          $this->t('Assigned Organisation'),
          $this->t('Reason Code'),
          $this->t('Winning Rule'),
          $this->t('Matched Rules'),
        ],
        '#rows' => $rows,
      ];
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $rootId = (int) $form_state->getValue('root_jurisdiction_id');
    $lat = (float) $form_state->getValue('lat');
    $lng = (float) $form_state->getValue('lng');
    $rawCat = $form_state->getValue('category_tid');
    $categoryTid = ($rawCat !== NULL && $rawCat !== '') ? (int) $rawCat : NULL;

    $account = $this->currentUser();
    $areaSet = $this->setManager->loadAreaSet($rootId, $account);
    $activeRevId = $areaSet?->getActiveRevisionId();
    $draftRevId = $areaSet?->getDraftRevisionId();

    $context = new AreaResolutionContext(
      $rootId,
      $rootId,
      NULL,
      FALSE,
      $categoryTid,
      $lng,
      $lat,
      TRUE,
    );

    $results = [];
    if ($activeRevId !== NULL) {
      $results[(string) $this->t('Active version')] = $this->resolver->resolve($context, $activeRevId, $account);
    }
    if ($draftRevId !== NULL) {
      $results[(string) $this->t('Pending draft')] = $this->resolver->resolve($context, $draftRevId, $account);
    }
    if ($results === []) {
      $results[(string) $this->t('Active version')] = $this->resolver->resolve($context);
    }

    $form_state->set('simulation_results', $results);
    $form_state->setRebuild(TRUE);
  }

}
