<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Form;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\markaspot_areas\Exception\AreaAccessDeniedException;
use Drupal\markaspot_areas\Exception\AreaConflictException;
use Drupal\markaspot_areas\Exception\AreaValidationException;
use Drupal\markaspot_areas\Model\AreaRule;
use Drupal\markaspot_areas\Model\AreaScope;
use Drupal\markaspot_areas\Model\AreaSetDocument;
use Drupal\markaspot_areas\Service\AreaAccessPolicy;
use Drupal\markaspot_areas\Service\AreaSetManager;
use Drupal\markaspot_areas\Service\AreaTargetValidator;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Manages areas, assign_org rules, draft edits, and publishing for one root.
 *
 * Uses protected non-readonly injected service properties so Drupal's
 * DependencySerializationTrait serializes and restores cached forms cleanly
 *, signed hidden concurrency fields, and lightweight GET checks
 * with on-demand full geometry validation.
 */
final class AreaSetManageForm extends FormBase {

  use AreaConcurrencyTrait;

  /**
   * Area set manager.
   */
  protected AreaSetManager $setManager;

  /**
   * Area access policy.
   */
  protected AreaAccessPolicy $accessPolicy;

  /**
   * Target validator.
   */
  protected AreaTargetValidator $targetValidator;

  /**
   * Entity type manager.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * UUID generator.
   */
  protected UuidInterface $uuidGenerator;

  /**
   * Constructs an AreaSetManageForm.
   */
  public function __construct(
    AreaSetManager $setManager,
    AreaAccessPolicy $accessPolicy,
    AreaTargetValidator $targetValidator,
    EntityTypeManagerInterface $entityTypeManager,
    UuidInterface $uuidGenerator,
  ) {
    $this->setManager = $setManager;
    $this->accessPolicy = $accessPolicy;
    $this->targetValidator = $targetValidator;
    $this->entityTypeManager = $entityTypeManager;
    $this->uuidGenerator = $uuidGenerator;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('markaspot_areas.set_manager'),
      $container->get('markaspot_areas.access_policy'),
      $container->get('markaspot_areas.target_validator'),
      $container->get('entity_type.manager'),
      $container->get('uuid'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'markaspot_areas_manage_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, int|string|null $root_jurisdiction = NULL): array {
    $rootId = (int) $root_jurisdiction;
    $account = $this->currentUser();
    $scope = new AreaScope($rootId);

    $canEdit = $this->accessPolicy->canEdit($account, $rootId);
    $canPublish = $this->accessPolicy->canPublish($account, $rootId);

    $areaSet = $this->setManager->loadAreaSet($rootId, $account);
    $activeRevId = $areaSet?->getActiveRevisionId();
    $draftRevId = $areaSet?->getDraftRevisionId();
    $workingRevId = $draftRevId ?? $activeRevId;
    $document = $workingRevId !== NULL
      ? $this->setManager->loadRevisionDocument($rootId, $workingRevId, $account)
      : AreaSetDocument::empty();

    $form['root_jurisdiction_id'] = ['#type' => 'value', '#value' => $rootId];
    $this->addConcurrencyFields($form, $rootId, $activeRevId, $draftRevId);

    // Status summary.
    $rootGroup = $this->entityTypeManager->getStorage('group')->load($rootId);
    $rootLabel = ($rootGroup !== NULL && $rootGroup->access('view', $account, TRUE)->isAllowed())
      ? (string) $rootGroup->label()
      : (string) $rootId;
    $form['status'] = [
      '#type' => 'details',
      '#title' => $this->t('Status for @name (#@id)', [
        '@name' => $rootLabel,
        '@id' => $rootId,
      ]),
      '#open' => TRUE,
    ];
    $form['status']['summary'] = [
      '#theme' => 'item_list',
      '#items' => [
        $this->t('Active revision: @rev', ['@rev' => $activeRevId !== NULL ? '#' . $activeRevId : $this->t('None')]),
        $this->t('Pending draft revision: @rev', ['@rev' => $draftRevId !== NULL ? '#' . $draftRevId : $this->t('None')]),
        $this->t('Working set: @areas area(s), @rules rule(s)', [
          '@areas' => count($document->areas),
          '@rules' => count($document->rules),
        ]),
      ],
    ];

    // Lightweight readiness check on GET (avoids O(N^2) geometry sweep on page
    // render); full DE-9IM geometry check runs on button click & publish.
    $fullValidation = $form_state->get('full_validation_errors');
    $validationErrors = is_array($fullValidation)
      ? $fullValidation
      : $this->setManager->validateQuickReadiness($scope, $document, $account);

    if ($validationErrors !== []) {
      $errorItems = [];
      foreach ($validationErrors as $err) {
        $errorItems[] = $this->t('[@code] @msg', [
          '@code' => $err['code'],
          '@msg' => $err['message'],
        ]);
      }
      $form['status']['validation'] = [
        '#type' => 'details',
        '#title' => $this->t('Validation findings (@count)', ['@count' => count($validationErrors)]),
        '#open' => TRUE,
        'list' => [
          '#theme' => 'item_list',
          '#items' => $errorItems,
        ],
      ];
    }
    else {
      $form['status']['validation'] = [
        '#type' => 'item',
        '#title' => $this->t('Readiness check'),
        '#plain_text' => is_array($fullValidation)
          ? (string) $this->t('Full geometry and publish check passed (0 blocking errors).')
          : (string) $this->t('Quick reference check passed (0 errors). Full geometry conflict check runs on demand or on publish.'),
      ];
    }

    $form['status']['run_full_check'] = [
      '#type' => 'submit',
      '#value' => $this->t('Run full geometry & publish check'),
      '#limit_validation_errors' => [['root_jurisdiction_id']],
      '#submit' => ['::runFullValidationSubmit'],
    ];

    // Areas overview table.
    $areaRows = [];
    $areaOptions = ['__fallback__' => (string) $this->t('Explicit fallback (no area geometry)')];
    foreach ($document->areas as $area) {
      $areaOptions[$area->uuid] = $area->label . ($area->sourceKey !== NULL ? ' [' . $area->sourceKey . ']' : '');
      $areaRows[] = [
        $area->label,
        $area->sourceKey ?? '-',
        (string) count($area->geometry->polygons),
        (string) $area->geometry->pointCount,
        substr($area->geometry->hash, 0, 12),
      ];
    }

    $form['areas'] = [
      '#type' => 'details',
      '#title' => $this->t('Areas (@count)', ['@count' => count($document->areas)]),
      '#open' => count($document->areas) <= 20,
      'table' => [
        '#type' => 'table',
        '#header' => [
          $this->t('Label'),
          $this->t('Source Key'),
          $this->t('Polygons'),
          $this->t('Vertices'),
          $this->t('Geometry Hash'),
        ],
        '#rows' => $areaRows,
        '#empty' => $this->t('No areas imported yet. Use the Import GeoJSON tab to upload geometries.'),
      ],
    ];

    // Eligible targets for rendering & adding rules (accessCheck(TRUE) + view).
    $eligibleOrgs = $this->targetValidator->loadEligibleOrganisationsForAdmin($rootId, $account);
    $orgOptions = [];
    foreach ($eligibleOrgs as $gid => $org) {
      $orgOptions[$gid] = $org->label() . ' (#' . $gid . ')';
    }

    $eligibleCategories = $this->targetValidator->loadEligibleCategoriesForAdmin($rootId, $account);
    $categoryOptions = [];
    foreach ($eligibleCategories as $tid => $term) {
      $categoryOptions[$tid] = $term->label() . ' (#' . $tid . ')';
    }

    // Existing rules table.
    $ruleRows = [];
    foreach ($document->rules as $rule) {
      if ($rule->isFallback()) {
        $areaLabel = (string) $this->t('Explicit fallback (no geometry)');
      }
      else {
        $area = $rule->areaUuid !== NULL ? $document->getArea($rule->areaUuid) : NULL;
        $areaLabel = $area !== NULL ? $area->label : (string) $this->t('Missing area (@uuid)', ['@uuid' => $rule->areaUuid]);
      }

      $orgLabel = $orgOptions[$rule->targetOrgGid] ?? (string) $this->t('Restricted or invalid organisation');
      if ($rule->categoryTids === []) {
        $catLabel = (string) $this->t('All categories (general)');
      }
      else {
        $labels = [];
        foreach ($rule->categoryTids as $tid) {
          $labels[] = $categoryOptions[$tid] ?? ('#' . $tid);
        }
        $catLabel = implode(', ', $labels);
      }

      $ruleRows[$rule->uuid] = [
        'area' => $areaLabel,
        'org' => $orgLabel,
        'categories' => $catLabel,
        'rank' => (string) $rule->rank,
      ];
    }

    $form['rules_section'] = [
      '#type' => 'details',
      '#title' => $this->t('Routing Rules (@count)', ['@count' => count($document->rules)]),
      '#open' => TRUE,
    ];

    if ($canEdit && $ruleRows !== []) {
      $form['rules_section']['selected_rules'] = [
        '#type' => 'tableselect',
        '#header' => [
          'area' => $this->t('Area / Fallback'),
          'org' => $this->t('Target Organisation'),
          'categories' => $this->t('Categories'),
          'rank' => $this->t('Rank (1 = highest)'),
        ],
        '#options' => $ruleRows,
        '#empty' => $this->t('No routing rules configured yet.'),
      ];
      $form['rules_section']['remove_rules'] = [
        '#type' => 'submit',
        '#value' => $this->t('Remove selected rules & save draft'),
        '#submit' => ['::removeRulesSubmit'],
      ];
    }
    else {
      $form['rules_section']['table'] = [
        '#type' => 'table',
        '#header' => [
          $this->t('Area / Fallback'),
          $this->t('Target Organisation'),
          $this->t('Categories'),
          $this->t('Rank (1 = highest)'),
        ],
        '#rows' => array_values($ruleRows),
        '#empty' => $this->t('No routing rules configured yet.'),
      ];
    }

    // Add rule sub-form strictly for editors (PERM_EDIT).
    if ($canEdit) {
      $form['add_rule'] = [
        '#type' => 'details',
        '#title' => $this->t('Add routing rule (assign_org)'),
        '#open' => $ruleRows === [],
      ];
      $form['add_rule']['new_rule_area'] = [
        '#type' => 'select',
        '#title' => $this->t('Area or explicit fallback'),
        '#options' => $areaOptions,
      ];
      $form['add_rule']['new_rule_org'] = [
        '#type' => 'select',
        '#title' => $this->t('Target organisation'),
        '#options' => $orgOptions,
        '#empty_option' => $this->t('- Select organisation -'),
      ];
      $form['add_rule']['new_rule_categories'] = [
        '#type' => 'checkboxes',
        '#title' => $this->t('Categories (leave all unchecked for general rule)'),
        '#options' => $categoryOptions,
      ];
      $form['add_rule']['new_rule_rank'] = [
        '#type' => 'number',
        '#title' => $this->t('Priority rank'),
        '#description' => $this->t('Smaller positive integer has higher priority (1 beats 2).'),
        '#default_value' => 1,
        '#min' => 1,
        '#max' => 1000,
      ];
      $form['add_rule']['log_message'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Draft log message'),
        '#maxlength' => 255,
      ];
      $form['add_rule']['add_rule_submit'] = [
        '#type' => 'submit',
        '#value' => $this->t('Add rule & save draft'),
        '#submit' => ['::addRuleSubmit'],
      ];
    }

    // Publish action strictly for publishers (PERM_PUBLISH) when draft exists.
    if ($canPublish && $draftRevId !== NULL) {
      $form['publish_section'] = [
        '#type' => 'details',
        '#title' => $this->t('Publish draft revision #@rev', ['@rev' => $draftRevId]),
        '#open' => $validationErrors === [],
      ];
      $form['publish_section']['publish_log'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Publish log message'),
        '#default_value' => '',
        '#maxlength' => 255,
      ];
      $form['publish_section']['publish_submit'] = [
        '#type' => 'submit',
        '#value' => $this->t('Publish draft'),
        '#button_type' => 'primary',
        '#submit' => ['::publishDraftSubmit'],
      ];
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // Actions dispatch to dedicated submit callbacks.
  }

  /**
   * Runs the full geometry and DE-9IM publish validation on demand.
   */
  public function runFullValidationSubmit(array &$form, FormStateInterface $form_state): void {
    $rootId = (int) $form_state->getValue('root_jurisdiction_id');
    $account = $this->currentUser();
    $areaSet = $this->setManager->loadAreaSet($rootId, $account);
    $workingRevId = $areaSet?->getDraftRevisionId() ?? $areaSet?->getActiveRevisionId();
    $document = $workingRevId !== NULL
      ? $this->setManager->loadRevisionDocument($rootId, $workingRevId, $account)
      : AreaSetDocument::empty();

    $errors = $this->setManager->validateForPublish(new AreaScope($rootId), $document, $account);
    $form_state->set('full_validation_errors', $errors);
    $this->clearConcurrencyUserInput($form_state);
    $form_state->setRebuild(TRUE);
  }

  /**
   * Adds a new assign_org rule to the draft.
   */
  public function addRuleSubmit(array &$form, FormStateInterface $form_state): void {
    $rootId = (int) $form_state->getValue('root_jurisdiction_id');
    $expected = $this->extractVerifiedConcurrency($form_state, $rootId);
    if ($expected === NULL) {
      return;
    }

    $orgGid = (int) $form_state->getValue('new_rule_org');
    if ($orgGid <= 0) {
      $this->messenger()->addError($this->t('Please select a target organisation.'));
      return;
    }

    $orgGroup = $this->entityTypeManager->getStorage('group')->load($orgGid);
    if ($orgGroup === NULL || !$orgGroup->access('view', $this->currentUser(), TRUE)->isAllowed()) {
      $this->messenger()->addError($this->t('Selected organisation was not found or is not accessible.'));
      return;
    }

    $areaValue = (string) $form_state->getValue('new_rule_area');
    $areaUuid = $areaValue === '__fallback__' ? NULL : $areaValue;

    $rawCategories = $form_state->getValue('new_rule_categories');
    $categoryTids = [];
    if (is_array($rawCategories)) {
      foreach ($rawCategories as $tid => $checked) {
        if ($checked) {
          $categoryTids[] = (int) $tid;
        }
      }
    }

    $rank = max(1, (int) $form_state->getValue('new_rule_rank'));
    $log = trim((string) $form_state->getValue('log_message')) ?: 'Added routing rule.';

    $workingRevId = $expected['draft'] ?? $expected['active'];
    $document = $workingRevId !== NULL
      ? $this->setManager->loadRevisionDocument($rootId, $workingRevId, $this->currentUser())
      : AreaSetDocument::empty();

    $newRule = new AreaRule(
      $this->uuidGenerator->generate(),
      AreaRule::EFFECT_ASSIGN_ORG,
      $areaUuid,
      (string) $orgGroup->uuid(),
      $orgGid,
      $categoryTids,
      $rank,
    );

    $updatedDoc = new AreaSetDocument($document->areas, [...$document->rules, $newRule]);
    $this->persistDraft($rootId, $updatedDoc, $expected['draft'], $expected['active'], $log);
  }

  /**
   * Removes selected rules from the draft.
   */
  public function removeRulesSubmit(array &$form, FormStateInterface $form_state): void {
    $rootId = (int) $form_state->getValue('root_jurisdiction_id');
    $expected = $this->extractVerifiedConcurrency($form_state, $rootId);
    if ($expected === NULL) {
      return;
    }

    $selected = $form_state->getValue('selected_rules');
    $toRemove = [];
    if (is_array($selected)) {
      foreach ($selected as $uuid => $checked) {
        if ($checked) {
          $toRemove[(string) $uuid] = TRUE;
        }
      }
    }
    if ($toRemove === []) {
      $this->messenger()->addWarning($this->t('No rules were selected for removal.'));
      return;
    }

    $workingRevId = $expected['draft'] ?? $expected['active'];
    $document = $workingRevId !== NULL
      ? $this->setManager->loadRevisionDocument($rootId, $workingRevId, $this->currentUser())
      : AreaSetDocument::empty();

    $remaining = array_values(array_filter(
      $document->rules,
      static fn(AreaRule $rule): bool => !isset($toRemove[$rule->uuid]),
    ));

    $updatedDoc = new AreaSetDocument($document->areas, $remaining);
    $this->persistDraft($rootId, $updatedDoc, $expected['draft'], $expected['active'], sprintf('Removed %d routing rule(s).', count($toRemove)));
  }

  /**
   * Publishes the current draft atomically against the reviewed revision IDs.
   */
  public function publishDraftSubmit(array &$form, FormStateInterface $form_state): void {
    $rootId = (int) $form_state->getValue('root_jurisdiction_id');
    $expected = $this->extractVerifiedConcurrency($form_state, $rootId);
    if ($expected === NULL) {
      return;
    }

    $log = trim((string) $form_state->getValue('publish_log')) ?: 'Published area set.';
    if ($expected['draft'] === NULL) {
      $this->messenger()->addError($this->t('No draft revision is available to publish.'));
      return;
    }

    try {
      $published = $this->setManager->publish(
        new AreaScope($rootId),
        $expected['draft'],
        $expected['active'],
        $this->currentUser(),
        $log,
      );
      $this->messenger()->addStatus($this->t('Published area set revision #@rev.', [
        '@rev' => $published->getActiveRevisionId(),
      ]));
    }
    catch (AreaValidationException $e) {
      $this->messenger()->addError($this->t('Publish blocked due to validation errors:'));
      foreach ($e->getErrors() as $err) {
        $this->messenger()->addError($this->t('[@code] @msg', [
          '@code' => $err['code'],
          '@msg' => $err['message'],
        ]));
      }
    }
    catch (AreaConflictException | AreaAccessDeniedException $e) {
      $this->messenger()->addError($e->getMessage());
    }
  }

  /**
   * Persists a draft document and surfaces typed errors cleanly.
   */
  private function persistDraft(
    int $rootId,
    AreaSetDocument $document,
    ?int $expectedDraft,
    ?int $expectedActive,
    string $logMessage,
  ): void {
    try {
      $saved = $this->setManager->saveDraft(
        new AreaScope($rootId),
        $document,
        $expectedDraft,
        $expectedActive,
        $this->currentUser(),
        $logMessage,
      );
      $this->messenger()->addStatus($this->t('Saved draft revision #@rev.', [
        '@rev' => $saved->getDraftRevisionId(),
      ]));
    }
    catch (AreaConflictException | AreaValidationException | AreaAccessDeniedException $e) {
      $this->messenger()->addError($e->getMessage());
    }
  }

}
