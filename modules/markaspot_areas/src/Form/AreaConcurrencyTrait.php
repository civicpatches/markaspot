<?php

declare(strict_types=1);

namespace Drupal\markaspot_areas\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Site\Settings;

/**
 * Binds original revision expectations to submitted forms via HMAC.
 *
 * Uses #type => 'hidden' with #default_value (never #value) so an uncached
 * Drupal form rebuild on POST preserves the revision IDs the user actually
 * reviewed rather than silently refreshing them from current database state.
 */
trait AreaConcurrencyTrait {

  /**
   * Attaches signed concurrency expectation hidden fields to a form.
   *
   * @param array<string, mixed> $form
   *   Form render array.
   * @param int $rootId
   *   Root jurisdiction group ID.
   * @param int|null $activeRevId
   *   Active revision ID at form render time.
   * @param int|null $draftRevId
   *   Draft revision ID at form render time.
   */
  protected function addConcurrencyFields(array &$form, int $rootId, ?int $activeRevId, ?int $draftRevId): void {
    $activeStr = $activeRevId !== NULL ? (string) $activeRevId : '';
    $draftStr = $draftRevId !== NULL ? (string) $draftRevId : '';

    $form['expected_active_revision_id'] = [
      '#type' => 'hidden',
      '#default_value' => $activeStr,
    ];
    $form['expected_draft_revision_id'] = [
      '#type' => 'hidden',
      '#default_value' => $draftStr,
    ];
    $form['expected_concurrency_mac'] = [
      '#type' => 'hidden',
      '#default_value' => $this->computeConcurrencyMac($rootId, $activeRevId, $draftRevId),
    ];
  }

  /**
   * Extracts and cryptographically verifies posted revision expectations.
   *
   * Reads strictly from raw posted user input ($form_state->getUserInput()) so
   * omitted hidden fields in POST cannot silently fall back to freshly rebuilt
   * #default_value tokens from current database state.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   Submitted form state.
   * @param int $rootId
   *   Root jurisdiction group ID.
   *
   * @return array{active: ?int, draft: ?int}|null
   *   Verified revision expectations, or NULL if state is missing or invalid.
   */
  protected function extractVerifiedConcurrency(FormStateInterface $form_state, int $rootId): ?array {
    $userInput = $form_state->getUserInput();
    if (!is_array($userInput)
      || !array_key_exists('expected_active_revision_id', $userInput)
      || !array_key_exists('expected_draft_revision_id', $userInput)
      || !array_key_exists('expected_concurrency_mac', $userInput)) {
      $this->messenger()->addError($this->t('Concurrency token is missing or expired. Please reload the page and review the current state.'));
      return NULL;
    }

    $rawActive = $userInput['expected_active_revision_id'];
    $rawDraft = $userInput['expected_draft_revision_id'];
    $postedMac = $userInput['expected_concurrency_mac'];

    if (!is_string($postedMac) || $postedMac === ''
      || !is_string($rawActive)
      || !is_string($rawDraft)) {
      $this->messenger()->addError($this->t('Concurrency token is missing or invalid. Please reload the page and review the current state.'));
      return NULL;
    }

    $activeStr = $rawActive;
    $draftStr = $rawDraft;
    if (($activeStr !== '' && !ctype_digit($activeStr))
      || ($draftStr !== '' && !ctype_digit($draftStr))) {
      $this->messenger()->addError($this->t('Concurrency revision expectation is malformed. Please reload the page and review the current state.'));
      return NULL;
    }

    $active = $activeStr !== '' ? (int) $activeStr : NULL;
    $draft = $draftStr !== '' ? (int) $draftStr : NULL;
    if (($active !== NULL && $active <= 0) || ($draft !== NULL && $draft <= 0)) {
      $this->messenger()->addError($this->t('Concurrency revision expectation is invalid. Please reload the page and review the current state.'));
      return NULL;
    }

    $expectedMac = $this->computeConcurrencyMac($rootId, $active, $draft);
    if (!hash_equals($expectedMac, $postedMac)) {
      $this->messenger()->addError($this->t('Concurrency token verification failed. Please reload the page and review the current state.'));
      return NULL;
    }

    return ['active' => $active, 'draft' => $draft];
  }

  /**
   * Clears posted concurrency inputs before rebuild so fresh defaults render.
   */
  protected function clearConcurrencyUserInput(FormStateInterface $form_state): void {
    $input = $form_state->getUserInput();
    if (!is_array($input)) {
      return;
    }
    unset(
      $input['expected_active_revision_id'],
      $input['expected_draft_revision_id'],
      $input['expected_concurrency_mac'],
    );
    $form_state->setUserInput($input);
  }

  /**
   * Computes a per-form HMAC over (form_id, root_id, active_rev, draft_rev).
   */
  protected function computeConcurrencyMac(int $rootId, ?int $activeRevId, ?int $draftRevId): string {
    $salt = Settings::getHashSalt();
    $payload = implode('|', [
      $this->getFormId(),
      (string) $rootId,
      $activeRevId !== NULL ? (string) $activeRevId : 'null',
      $draftRevId !== NULL ? (string) $draftRevId : 'null',
    ]);
    return hash_hmac('sha256', $payload, $salt);
  }

}
