<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Form;

use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\markaspot_areas\Exception\AreaAccessDeniedException;
use Drupal\markaspot_areas\Exception\AreaConflictException;
use Drupal\markaspot_areas\Exception\AreaValidationException;
use Drupal\markaspot_areas\Geometry\GeoLimits;
use Drupal\markaspot_areas\Model\AreaScope;
use Drupal\markaspot_areas\Model\AreaSetDocument;
use Drupal\markaspot_areas\Model\ImportMapping;
use Drupal\markaspot_areas\Model\ImportValidationResult;
use Drupal\markaspot_areas\Service\AreaImportService;
use Drupal\markaspot_areas\Service\AreaSetManager;
use Drupal\markaspot_areas\Service\AreaTargetValidator;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Private temporary GeoJSON upload, validation diff preview, and draft apply.
 *
 * Security & reliability guarantees:
 * - Protected non-readonly service properties survive Drupal form-state
 *   serialization cleanly.
 * - Uploaded GeoJSON files are staged strictly inside Drupal's private
 *   temporary:// stream, validated up to GeoLimits::$maxBytes, and deleted
 *   immediately in finally with explicit error logging on cleanup failure.
 * - Unknown properties are discarded before persistence.
 * - Preview renders individual new, changed, missing, and affected entries.
 * - Apply verifies signed concurrency expectations against the previewed base.
 */
final class AreaImportForm extends FormBase {

  use AreaConcurrencyTrait;

  /**
   * Maximum individual diff items shown per category in preview.
   */
  private const PREVIEW_LIST_LIMIT = 50;

  /**
   * Import validation service.
   */
  protected AreaImportService $importService;

  /**
   * Area set manager.
   */
  protected AreaSetManager $setManager;

  /**
   * File system service for temporary:// staging and cleanup.
   */
  protected FileSystemInterface $fileSystem;

  /**
   * Target validator for authorized organisation label lookup.
   */
  protected AreaTargetValidator $targetValidator;

  /**
   * Constructs an AreaImportForm.
   */
  public function __construct(
    AreaImportService $importService,
    AreaSetManager $setManager,
    FileSystemInterface $fileSystem,
    LoggerChannelFactoryInterface $loggerFactory,
    AreaTargetValidator $targetValidator,
  ) {
    $this->importService = $importService;
    $this->setManager = $setManager;
    $this->fileSystem = $fileSystem;
    $this->targetValidator = $targetValidator;
    $this->setLoggerFactory($loggerFactory);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('markaspot_areas.import'),
      $container->get('markaspot_areas.set_manager'),
      $container->get('file_system'),
      $container->get('logger.factory'),
      $container->get('markaspot_areas.target_validator'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'markaspot_areas_import_form';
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

    $form['#attributes']['enctype'] = 'multipart/form-data';
    $form['root_jurisdiction_id'] = ['#type' => 'value', '#value' => $rootId];

    // Pin concurrency pointers from the previewed revision state when present.
    $pinnedActive = $form_state->has('pinned_active_rev') ? $form_state->get('pinned_active_rev') : $activeRevId;
    $pinnedDraft = $form_state->has('pinned_draft_rev') ? $form_state->get('pinned_draft_rev') : $draftRevId;
    $this->addConcurrencyFields(
      $form,
      $rootId,
      $pinnedActive !== NULL ? (int) $pinnedActive : NULL,
      $pinnedDraft !== NULL ? (int) $pinnedDraft : NULL,
    );

    $limits = new GeoLimits();
    $form['upload'] = [
      '#type' => 'details',
      '#title' => $this->t('Upload GeoJSON FeatureCollection'),
      '#open' => TRUE,
    ];
    $form['upload']['geojson_file'] = [
      '#type' => 'file',
      '#title' => $this->t('GeoJSON file (.geojson or .json)'),
      '#description' => $this->t('Accepted CRS: WGS84 (EPSG:4326 / CRS84), EPSG:25832, or EPSG:25833. Max size: @mib MiB. Files are processed privately in temporary:// and deleted immediately after validation.', [
        '@mib' => round($limits->maxBytes / (1024 * 1024), 1),
      ]),
    ];
    $form['upload']['source_key_property'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Source key property name'),
      '#description' => $this->t('Feature property identifying each area across re-imports (required for idempotent updates).'),
      '#required' => TRUE,
      '#maxlength' => 128,
    ];
    $form['upload']['label_property'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Label property name (optional)'),
      '#description' => $this->t('Feature property used as display label. Defaults to source key if empty. All other properties are discarded.'),
      '#maxlength' => 128,
    ];
    $form['upload']['remove_missing'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Remove existing areas missing from this file'),
      '#description' => $this->t('Leave unchecked to retain existing areas that are absent from the upload.'),
      '#default_value' => FALSE,
    ];
    $form['upload']['preview_submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Validate & preview diff'),
      '#submit' => ['::previewSubmit'],
    ];

    /** @var \Drupal\markaspot_areas\Model\ImportValidationResult|null $preview */
    $preview = $form_state->get('import_preview');
    if ($preview instanceof ImportValidationResult) {
      $form['preview'] = [
        '#type' => 'details',
        '#title' => $this->t('Import Preview (CRS: @crs)', ['@crs' => $preview->crs !== '' ? $preview->crs : $this->t('unknown')]),
        '#open' => TRUE,
      ];
      $form['preview']['counts'] = [
        '#theme' => 'item_list',
        '#items' => [
          $this->t('New areas: @count', ['@count' => count($preview->newAreas)]),
          $this->t('Changed areas: @count', ['@count' => count($preview->changedAreas)]),
          $this->t('Unchanged areas: @count', ['@count' => count($preview->unchangedAreas)]),
          $this->t('Missing from upload: @count', ['@count' => count($preview->missingAreas)]),
          $this->t('Affected existing rules: @count', ['@count' => count($preview->affectedRules)]),
        ],
      ];

      $this->attachAreaDiffList($form['preview'], 'new_list', $this->t('New areas'), $preview->newAreas);
      $this->attachAreaDiffList($form['preview'], 'changed_list', $this->t('Changed areas'), $preview->changedAreas);
      $this->attachAreaDiffList($form['preview'], 'missing_list', $this->t('Missing areas'), $preview->missingAreas);

      if ($preview->affectedRules !== []) {
        $eligibleOrgs = $this->targetValidator->loadEligibleOrganisationsForAdmin($rootId, $this->currentUser());
        $ruleItems = [];
        foreach (array_slice($preview->affectedRules, 0, self::PREVIEW_LIST_LIMIT) as $rule) {
          $orgGroup = $eligibleOrgs[$rule->targetOrgGid] ?? NULL;
          $orgLabel = $orgGroup !== NULL
            ? $orgGroup->label()
            : (string) $this->t('Restricted organisation');
          $ruleItems[] = $this->t('Rule @uuid -> @org (rank @rank)', [
            '@uuid' => $rule->uuid,
            '@org' => $orgLabel,
            '@rank' => $rule->rank,
          ]);
        }
        if (count($preview->affectedRules) > self::PREVIEW_LIST_LIMIT) {
          $ruleItems[] = $this->t('...and @more more.', [
            '@more' => count($preview->affectedRules) - self::PREVIEW_LIST_LIMIT,
          ]);
        }
        $form['preview']['affected_rules_list'] = [
          '#type' => 'details',
          '#title' => $this->t('Affected existing rules (@count)', ['@count' => count($preview->affectedRules)]),
          '#open' => TRUE,
          'list' => ['#theme' => 'item_list', '#items' => $ruleItems],
        ];
      }

      if ($preview->warnings !== []) {
        $warnItems = [];
        foreach ($preview->warnings as $warn) {
          $warnItems[] = $this->t('[@code] @msg', ['@code' => $warn['code'], '@msg' => $warn['message']]);
        }
        $form['preview']['warnings'] = [
          '#type' => 'details',
          '#title' => $this->t('Warnings (@count)', ['@count' => count($preview->warnings)]),
          '#open' => TRUE,
          'list' => ['#theme' => 'item_list', '#items' => $warnItems],
        ];
      }

      if ($preview->errors !== []) {
        $errItems = [];
        foreach ($preview->errors as $err) {
          $errItems[] = $this->t('[@code] @msg', ['@code' => $err['code'], '@msg' => $err['message']]);
        }
        $form['preview']['errors'] = [
          '#type' => 'details',
          '#title' => $this->t('Blocking errors (@count)', ['@count' => count($preview->errors)]),
          '#open' => TRUE,
          'list' => ['#theme' => 'item_list', '#items' => $errItems],
        ];
      }
      else {
        $form['preview']['apply_log'] = [
          '#type' => 'textfield',
          '#title' => $this->t('Draft log message'),
          '#default_value' => (string) $this->t('Imported GeoJSON (@crs).', ['@crs' => $preview->crs]),
          '#maxlength' => 255,
        ];
        $form['preview']['apply_submit'] = [
          '#type' => 'submit',
          '#value' => $this->t('Apply import to draft'),
          '#button_type' => 'primary',
          '#limit_validation_errors' => [
            ['root_jurisdiction_id'],
            ['expected_active_revision_id'],
            ['expected_draft_revision_id'],
            ['expected_concurrency_mac'],
            ['apply_log'],
          ],
          '#submit' => ['::applySubmit'],
        ];
      }
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // Dispatched via dedicated submit callbacks.
  }

  /**
   * Validates the uploaded GeoJSON privately and renders the diff preview.
   */
  public function previewSubmit(array &$form, FormStateInterface $form_state): void {
    $rootId = (int) $form_state->getValue('root_jurisdiction_id');
    $account = $this->currentUser();
    $rawGeoJson = $this->readAndDeleteUploadedGeoJson();
    if ($rawGeoJson === NULL) {
      $this->messenger()->addError($this->t('Please upload a valid GeoJSON file within the size limit.'));
      return;
    }

    $sourceKey = trim((string) $form_state->getValue('source_key_property'));
    $labelProp = trim((string) $form_state->getValue('label_property'));
    $removeMissing = (bool) $form_state->getValue('remove_missing');
    $mapping = new ImportMapping($sourceKey, $labelProp !== '' ? $labelProp : NULL, $removeMissing);

    $areaSet = $this->setManager->loadAreaSet($rootId, $account);
    $activeRevId = $areaSet?->getActiveRevisionId();
    $draftRevId = $areaSet?->getDraftRevisionId();
    $baseRevId = $draftRevId ?? $activeRevId;

    try {
      $result = $this->importService->validateImport(
        new AreaScope($rootId),
        $rawGeoJson,
        $mapping,
        $baseRevId,
        $account,
      );
    }
    catch (AreaAccessDeniedException $e) {
      $this->messenger()->addError($e->getMessage());
      return;
    }

    $form_state->set('import_preview', $result);
    $form_state->set('import_mapping', $mapping);
    $form_state->set('pinned_active_rev', $activeRevId);
    $form_state->set('pinned_draft_rev', $draftRevId);

    if ($result->isValid()) {
      $baseDoc = $baseRevId !== NULL
        ? $this->setManager->loadRevisionDocument($rootId, $baseRevId, $account)
        : AreaSetDocument::empty();
      $merged = $this->importService->applyValidatedImport($baseDoc, $result, $mapping);
      $form_state->set('import_candidate_json', $merged->toJson());
    }
    else {
      $form_state->set('import_candidate_json', NULL);
    }

    $this->clearConcurrencyUserInput($form_state);
    $form_state->setRebuild(TRUE);
  }

  /**
   * Persists the previously validated import candidate as a new draft revision.
   */
  public function applySubmit(array &$form, FormStateInterface $form_state): void {
    $rootId = (int) $form_state->getValue('root_jurisdiction_id');
    $expected = $this->extractVerifiedConcurrency($form_state, $rootId);
    if ($expected === NULL) {
      return;
    }

    $candidateJson = $form_state->get('import_candidate_json');
    if (!is_string($candidateJson) || $candidateJson === '') {
      $this->messenger()->addError($this->t('No valid import preview is available. Please validate a file first.'));
      return;
    }

    $pinnedActiveRaw = $form_state->get('pinned_active_rev');
    $pinnedDraftRaw = $form_state->get('pinned_draft_rev');
    $pinnedActive = $pinnedActiveRaw !== NULL ? (int) $pinnedActiveRaw : NULL;
    $pinnedDraft = $pinnedDraftRaw !== NULL ? (int) $pinnedDraftRaw : NULL;
    if ($expected['active'] !== $pinnedActive || $expected['draft'] !== $pinnedDraft) {
      $this->messenger()->addError($this->t('Import preview concurrency mismatch. Please re-validate your upload.'));
      return;
    }

    $log = trim((string) $form_state->getValue('apply_log')) ?: 'Imported GeoJSON into draft.';

    try {
      $saved = $this->setManager->saveDraft(
        new AreaScope($rootId),
        AreaSetDocument::fromJson($candidateJson),
        $expected['draft'],
        $expected['active'],
        $this->currentUser(),
        $log,
      );
      $this->messenger()->addStatus($this->t('Imported areas into draft revision #@rev.', [
        '@rev' => $saved->getDraftRevisionId(),
      ]));
      $form_state->setRedirect('markaspot_areas.manage', ['root_jurisdiction' => $rootId]);
    }
    catch (AreaConflictException | AreaValidationException | AreaAccessDeniedException $e) {
      $this->messenger()->addError($e->getMessage());
    }
  }

  /**
   * Stages the upload in Drupal temporary://, reads it, and deletes both files.
   *
   * @return string|null
   *   Raw GeoJSON string, or NULL if absent/invalid/oversized.
   */
  private function readAndDeleteUploadedGeoJson(): ?string {
    $allFiles = $this->getRequest()->files->all();
    $uploaded = $allFiles['files']['geojson_file'] ?? ($allFiles['geojson_file'] ?? NULL);
    if (!$uploaded instanceof UploadedFile || !$uploaded->isValid()) {
      return NULL;
    }

    $sourcePath = $uploaded->getPathname();
    $limits = new GeoLimits();
    $tempUri = NULL;
    try {
      $size = $uploaded->getSize();
      if ($size === FALSE || $size <= 0 || $size > $limits->maxBytes) {
        return NULL;
      }

      $tempDir = 'temporary://markaspot_areas';
      $this->fileSystem->prepareDirectory($tempDir, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
      $tempUri = $tempDir . '/import_' . bin2hex(random_bytes(16)) . '.geojson';
      $stagedUri = $this->fileSystem->copy($sourcePath, $tempUri, FileExists::Replace);
      $contents = file_get_contents($stagedUri);
      return is_string($contents) && $contents !== '' ? $contents : NULL;
    }
    catch (\Throwable $e) {
      $this->logger('markaspot_areas')->error('Failed staging GeoJSON upload in temporary://: @msg', ['@msg' => $e->getMessage()]);
      return NULL;
    }
    finally {
      if ($tempUri !== NULL) {
        try {
          $this->fileSystem->delete($tempUri);
        }
        catch (\Throwable $e) {
          $this->logger('markaspot_areas')->error('Failed deleting temporary GeoJSON upload @uri: @msg', [
            '@uri' => $tempUri,
            '@msg' => $e->getMessage(),
          ]);
        }
      }
      if ($sourcePath !== '' && is_file($sourcePath)) {
        if (!unlink($sourcePath)) {
          $this->logger('markaspot_areas')->warning('Failed removing uploaded temporary file @path.', ['@path' => $sourcePath]);
        }
      }
    }
  }

  /**
   * Attaches a concise list of individual area entries to the preview section.
   *
   * @param array<string, mixed> $container
   *   Preview render container.
   * @param string $key
   *   Render element key.
   * @param mixed $title
   *   Section title.
   * @param \Drupal\markaspot_areas\Model\AreaDefinition[] $areas
   *   Areas to display.
   */
  private function attachAreaDiffList(array &$container, string $key, mixed $title, array $areas): void {
    if ($areas === []) {
      return;
    }

    $items = [];
    foreach (array_slice($areas, 0, self::PREVIEW_LIST_LIMIT) as $area) {
      $items[] = $area->sourceKey !== NULL
        ? $this->t('@label [@key]', ['@label' => $area->label, '@key' => $area->sourceKey])
        : $area->label;
    }
    if (count($areas) > self::PREVIEW_LIST_LIMIT) {
      $items[] = $this->t('...and @more more.', ['@more' => count($areas) - self::PREVIEW_LIST_LIMIT]);
    }

    $container[$key] = [
      '#type' => 'details',
      '#title' => $this->t('@title (@count)', ['@title' => $title, '@count' => count($areas)]),
      '#open' => count($areas) <= 15,
      'list' => ['#theme' => 'item_list', '#items' => $items],
    ];
  }

}
