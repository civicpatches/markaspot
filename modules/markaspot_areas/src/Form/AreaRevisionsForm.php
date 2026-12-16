<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Form;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\markaspot_areas\Exception\AreaAccessDeniedException;
use Drupal\markaspot_areas\Exception\AreaConflictException;
use Drupal\markaspot_areas\Model\AreaScope;
use Drupal\markaspot_areas\Service\AreaAccessPolicy;
use Drupal\markaspot_areas\Service\AreaSetManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Displays immutable AreaSet revision history and restores revisions as drafts.
 */
final class AreaRevisionsForm extends FormBase {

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
   * Date formatter service.
   */
  protected DateFormatterInterface $dateFormatter;

  /**
   * Constructs an AreaRevisionsForm.
   */
  public function __construct(
    AreaSetManager $setManager,
    AreaAccessPolicy $accessPolicy,
    DateFormatterInterface $dateFormatter,
  ) {
    $this->setManager = $setManager;
    $this->accessPolicy = $accessPolicy;
    $this->dateFormatter = $dateFormatter;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('markaspot_areas.set_manager'),
      $container->get('markaspot_areas.access_policy'),
      $container->get('date.formatter'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'markaspot_areas_revisions_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, int|string|null $root_jurisdiction = NULL): array {
    $rootId = (int) $root_jurisdiction;
    $account = $this->currentUser();
    $canPublish = $this->accessPolicy->canPublish($account, $rootId);

    $areaSet = $this->setManager->loadAreaSet($rootId, $account);
    $form['root_jurisdiction_id'] = ['#type' => 'value', '#value' => $rootId];
    $this->addConcurrencyFields(
      $form,
      $rootId,
      $areaSet?->getActiveRevisionId(),
      $areaSet?->getDraftRevisionId(),
    );

    $revisions = $this->setManager->listRevisions($rootId, $account);

    $form['revisions'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Revision'),
        $this->t('State'),
        $this->t('Base Revision'),
        $this->t('Created'),
        $this->t('Author UID'),
        $this->t('Payload SHA-256'),
        $this->t('Log'),
        $this->t('Operations'),
      ],
      '#empty' => $this->t('No revisions recorded yet.'),
    ];

    foreach ($revisions as $rev) {
      $revId = $rev['revision_id'];
      $badges = [$rev['state']];
      if ($rev['is_active']) {
        $badges[] = (string) $this->t('CURRENT ACTIVE');
      }
      if ($rev['is_draft']) {
        $badges[] = (string) $this->t('CURRENT DRAFT');
      }

      $row = [
        'revision_id' => ['#plain_text' => '#' . $revId],
        'state' => ['#plain_text' => implode(' / ', $badges)],
        'base' => ['#plain_text' => $rev['base_revision_id'] !== NULL ? '#' . $rev['base_revision_id'] : '-'],
        'created' => ['#plain_text' => $rev['created'] > 0 ? $this->dateFormatter->format($rev['created'], 'short') : '-'],
        'uid' => ['#plain_text' => (string) $rev['uid']],
        'hash' => ['#plain_text' => substr($rev['payload_hash'], 0, 12)],
        'log' => ['#plain_text' => $rev['log'] !== '' ? $rev['log'] : '-'],
        'ops' => ['#plain_text' => '-'],
      ];

      if ($canPublish) {
        $row['ops'] = [
          '#type' => 'submit',
          '#name' => 'restore_rev_' . $revId,
          '#value' => $this->t('Restore as draft'),
          '#restore_revision_id' => $revId,
          '#submit' => ['::restoreRevisionSubmit'],
        ];
      }

      $form['revisions'][$revId] = $row;
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // Dispatched via restoreRevisionSubmit.
  }

  /**
   * Restores the chosen historical revision into a new draft (never activates).
   */
  public function restoreRevisionSubmit(array &$form, FormStateInterface $form_state): void {
    $trigger = $form_state->getTriggeringElement();
    $revId = isset($trigger['#restore_revision_id']) ? (int) $trigger['#restore_revision_id'] : 0;
    if ($revId <= 0) {
      $this->messenger()->addError($this->t('Invalid revision selected for restore.'));
      return;
    }

    $rootId = (int) $form_state->getValue('root_jurisdiction_id');
    $expected = $this->extractVerifiedConcurrency($form_state, $rootId);
    if ($expected === NULL) {
      return;
    }

    $account = $this->currentUser();
    $scope = new AreaScope($rootId);

    try {
      $restored = $this->setManager->restore(
        $scope,
        $revId,
        $expected['active'],
        $expected['draft'],
        $account,
      );
      $newDraftRevId = (int) $restored->getDraftRevisionId();
      $this->messenger()->addStatus($this->t('Restored revision #@src as new draft #@draft (active version unchanged).', [
        '@src' => $revId,
        '@draft' => $newDraftRevId,
      ]));

      $restoredDoc = $this->setManager->loadRevisionDocument($rootId, $newDraftRevId, $account);
      $errors = $this->setManager->validateForPublish($scope, $restoredDoc, $account);
      if ($errors !== []) {
        $this->messenger()->addWarning($this->t('Restored draft has @count validation finding(s) that must be resolved before publishing.', [
          '@count' => count($errors),
        ]));
      }

      $form_state->setRedirect('markaspot_areas.manage', ['root_jurisdiction' => $rootId]);
    }
    catch (AreaConflictException | AreaAccessDeniedException | \InvalidArgumentException $e) {
      $this->messenger()->addError($e->getMessage());
    }
  }

}
