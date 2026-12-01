<?php

/**
 * @file
 * Removes reporter and account PII from an imported production dump.
 *
 * Runs via `drush scr` in a local DDEV project after `ddev pull cloud`, before
 * the database is passed on to a shared server. Self-contained on purpose: it
 * does not require markaspot_archive, because enabling that module just to
 * scrub would also switch on its cron archiving (cron_enable: 1) and mutate the
 * dump on its own schedule.
 *
 * Usage:
 *   ddev drush scr web/profiles/contrib/markaspot/scripts/scrub-pii.php
 *
 * Modes:
 *   (default)  dry run, writes nothing
 *   --apply    performs the scrub
 *   --verify   transfer gate, exits 1 while anything personal remains
 *
 * Options:
 *   --keep-usernames        leave account names untouched
 *   --keep-admin            leave uid 1 completely untouched
 *   --keep-body             leave the report description untouched
 *   --accept-uncovered      acknowledge carriers this tool does not scrub
 *   --sweep-only            rewrite field tables directly, skip per-node saves
 *   --allow-unset-mail-mode proceed outside DDEV when no mail mode is declared
 */

use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\markaspot_fastmap\Service\OperatorScrub;
use Drupal\markaspot_fastmap\Service\WorkspaceLifecycle;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;

const SCRUB_REVISION_LOG = 'Reporter contact data removed by dump scrub.';
const SCRUB_MAIL_SUFFIX = '@anonymized.off';
const SCRUB_PHONE_PLACEHOLDER = '+49-0123459995555';
const SCRUB_TOKEN_PATTERN = '^[0-9a-f]{10}$';
const SCRUB_BATCH = 100;
const SCRUB_SAFE_MAIL_MODES = ['mailpit', 'none', 'disabled', 'log', 'test'];

// Used when markaspot_archive.settings is absent, which is the normal case on
// sites that never enabled the module. body is included because reporters
// routinely put names and callback numbers into the description.
const SCRUB_DEFAULT_FIELDS = [
  'field_e_mail',
  'field_first_name',
  'field_last_name',
  'field_phone',
  'field_notification',
  'body',
];

// Tables emptied outright: they hold copies of the same personal data.
const SCRUB_PURGE_TABLES = [
  'watchdog',
  'sessions',
  'flood',
  'key_value_expire',
  'queue',
  'inbound_mail',
  'resubmission_reminder',
  'devel_mail_logger',
  // Mapping of retained unblurred photo originals; the files themselves are
  // removed from private://markaspot_vision/originals below.
  'markaspot_vision_original',
  // Unverified workspace signups: mail address, live verification token and
  // the accepted text versions.
  'markaspot_fastmap_pending',
];

// Where markaspot_vision keeps unblurred photo originals for staff.
const SCRUB_ORIGINALS_DIRECTORY = 'private://markaspot_vision/originals';

// Free-text columns that may hold personal data. Model output can quote the
// description, and the storage sweep below bypasses entity save hooks. The
// rows stay intact. Exact checks also catch text ignored by SQL collations.
const SCRUB_DERIVED_TEXT_COLUMNS = [
  'markaspot_ai_sentiment' => ['columns' => ['reasoning']],
  'markaspot_agent_proposal' => ['columns' => ['reasoning'], 'exact' => TRUE],
  'markaspot_agent_check' => ['columns' => ['result_sentence'], 'exact' => TRUE],
  'markaspot_agent_instruction' => ['columns' => ['instruction'], 'exact' => TRUE, 'replacement' => ''],
];

// Workspace lifecycle record on the jurisdiction group (markaspot_fastmap):
// JSON with the accepting account and, once the map is open, the opening
// account and the operator snapshot. The account references are zeroed, the
// snapshot gets fixed placeholders and the record keeps its shape, so a
// scrubbed copy keeps each workspace under the same rules, open or not.
const SCRUB_LIFECYCLE_FIELD = 'field_lifecycle_record';

// The operator of a workspace with a lifecycle record may be a natural person:
// its address and contact e-mail get the record's fixed placeholders and its
// legal notice, which repeats them, a fixed text, in every revision and
// translation (OperatorScrub decides the values). Workspaces without a record
// keep them.
const SCRUB_OPERATOR_FIELDS = [
  'field_jurisdiction_address' => 'address',
  'field_jurisdiction_e_mail' => 'email',
  'field_legal_notice' => 'legal_notice',
];

// Carriers this tool knowingly does not rewrite. Verify refuses to pass while
// any of them holds rows, unless the operator acknowledges them explicitly.
const SCRUB_UNCOVERED_TABLES = [
  'comment_field_data',
  'webform_submission',
  'paragraphs_item_field_data',
  'file_managed',
];

$args = $extra ?? [];
$apply = in_array('--apply', $args, TRUE);
$verify = in_array('--verify', $args, TRUE);
$keep_usernames = in_array('--keep-usernames', $args, TRUE);
$keep_admin = in_array('--keep-admin', $args, TRUE);
$keep_body = in_array('--keep-body', $args, TRUE);
$accept_uncovered = in_array('--accept-uncovered', $args, TRUE);
$sweep_only = in_array('--sweep-only', $args, TRUE);
$allow_unset_mail = in_array('--allow-unset-mail-mode', $args, TRUE);
$mode = $verify ? 'VERIFY' : ($apply ? 'APPLY' : 'DRY-RUN');

// A DDEV project is a local workstation copy by construction, which is where
// the pulled production dump is scrubbed. Anywhere else the site has to prove
// it cannot deliver mail before anything is rewritten.
$is_ddev = getenv('IS_DDEV_PROJECT') === 'true';
$mail_mode = (string) getenv('MARKASPOT_MAIL_MODE');

if ($is_ddev) {
  print "Local DDEV project detected; mail mode gate not applied.\n";
}
elseif ($mail_mode === '' && $allow_unset_mail) {
  print "MARKASPOT_MAIL_MODE is unset; continuing because --allow-unset-mail-mode was passed.\n";
}
elseif (!in_array($mail_mode, SCRUB_SAFE_MAIL_MODES, TRUE)) {
  throw new \RuntimeException(sprintf(
    'Refusing to scrub: MARKASPOT_MAIL_MODE is "%s". Expected one of: %s. ' .
    'Pass --allow-unset-mail-mode to proceed on a site that declares no mode.',
    $mail_mode === '' ? '(empty)' : $mail_mode,
    implode(', ', SCRUB_SAFE_MAIL_MODES)
  ));
}

$etm = \Drupal::entityTypeManager();
$database = \Drupal::database();
$node_storage = $etm->getStorage('node');

$configured = (array) \Drupal::config('markaspot_archive.settings')->get('anonymize_fields');
$fields = scrub_normalize_fields($configured) ?: SCRUB_DEFAULT_FIELDS;

// A fixed list silently misses sites that renamed their contact fields, so
// every email and telephone field on the bundle is folded in by type.
$discovered = array_values(array_diff(scrub_discover_contact_fields(), $fields));
$fields = array_merge($fields, $discovered);

// The configured list predates this tool and never covers the description, so
// body is added regardless of where the rest of the list came from.
if (!$keep_body && !in_array('body', $fields, TRUE)) {
  $fields[] = 'body';
}
elseif ($keep_body) {
  $fields = array_values(array_diff($fields, ['body']));
}

printf("=== PII scrub [%s] ===\n", $mode);
printf("Reporter fields: %s\n", implode(', ', $fields));
if ($discovered !== []) {
  printf("Additionally discovered by field type: %s\n", implode(', ', $discovered));
}

// Fail closed rather than reporting success over a field nothing can rewrite.
$unsupported = scrub_unsupported_fields($fields);
if ($unsupported !== []) {
  throw new \RuntimeException(sprintf(
    'No safe replacement strategy for: %s. These fields hold values that ' .
    'would survive the scrub, so the run is aborted instead of reporting success.',
    implode(', ', $unsupported)
  ));
}

// --- Verify -----------------------------------------------------------------
// Gate for the transfer: exits non-zero while any recognisable original value
// survives, in current values as well as in revision history.
if ($verify) {
  $residual = 0;

  foreach ($fields as $field_name) {
    foreach (scrub_field_tables($field_name) as $table) {
      $count = scrub_count_unscrubbed($table, $field_name);
      if ($count === NULL) {
        printf("FAIL %s: cannot be verified for %s\n", $table, $field_name);
        $residual++;
        continue;
      }
      if ($count > 0) {
        $residual += $count;
        printf("FAIL %s: %d rows still hold original values\n", $table, $count);
      }
      else {
        printf("ok   %s\n", $table);
      }
    }
  }

  $accounts = scrub_count_unscrubbed_accounts($keep_admin);
  if ($accounts > 0) {
    $residual += $accounts;
    printf("FAIL users_field_data: %d accounts still hold a real mail address\n", $accounts);
  }
  else {
    print "ok   users_field_data\n";
  }

  $residual += scrub_verify_derived_text();

  foreach (scrub_operator_tables() as $table => [$field, $kind]) {
    $rows = scrub_operator_unscrubbed_rows($table, $field, $kind);
    if ($rows === NULL) {
      printf("FAIL %s: operator data cannot be verified without markaspot_fastmap\n", $table);
      $residual++;
    }
    elseif ($rows !== []) {
      $residual += count($rows);
      printf("FAIL %s: %d rows of lifecycle workspaces still hold operator data\n", $table, count($rows));
    }
    else {
      printf("ok   %s\n", $table);
    }
  }

  foreach (scrub_lifecycle_tables() as $table) {
    $count = scrub_lifecycle_count_unscrubbed($table);
    if ($count === NULL) {
      printf("FAIL %s: lifecycle records cannot be verified without markaspot_fastmap\n", $table);
      $residual++;
    }
    elseif ($count > 0) {
      $residual += $count;
      printf("FAIL %s: %d lifecycle records still hold personal data\n", $table, $count);
    }
    else {
      printf("ok   %s\n", $table);
    }
  }

  $originals = scrub_retained_originals();
  if ($originals > 0) {
    $residual += $originals;
    printf("FAIL %s: %d unblurred photo originals remain\n", SCRUB_ORIGINALS_DIRECTORY, $originals);
  }
  elseif ($originals === 0) {
    printf("ok   %s\n", SCRUB_ORIGINALS_DIRECTORY);
  }

  // Every table the apply path empties is checked, so the two cannot drift.
  foreach (SCRUB_PURGE_TABLES as $table) {
    $rows = scrub_table_rows($table);
    if ($rows === NULL) {
      continue;
    }
    if ($rows > 0) {
      $residual += $rows;
      printf("FAIL %s: %d rows remain\n", $table, $rows);
    }
    else {
      printf("ok   %s\n", $table);
    }
  }

  $uncovered = [];
  foreach (SCRUB_UNCOVERED_TABLES as $table) {
    $rows = scrub_table_rows($table);
    if ($rows !== NULL && $rows > 0) {
      $uncovered[] = sprintf('%s (%d rows)', $table, $rows);
    }
  }
  if ($uncovered !== []) {
    printf(
      "\n%s carriers this tool does not scrub: %s\n",
      $accept_uncovered ? 'ACKNOWLEDGED' : 'UNCOVERED',
      implode(', ', $uncovered)
    );
    if (!$accept_uncovered) {
      print "Review them and re-run with --accept-uncovered to take responsibility.\n";
      $residual++;
    }
  }

  if ($residual > 0) {
    printf("\nVERIFY FAILED. Do not transfer this database.\n");
    exit(1);
  }
  print "\nVERIFY PASSED for the carriers this tool covers.\n";
  // No exit(0) here: exit() aborts drush's command lifecycle, which logs
  // "terminated abnormally" and yields a non-zero process exit even on
  // success, breaking automated gates. A plain return ends `drush scr`
  // cleanly with exit code 0. The exit(1) above must stay: a hard non-zero
  // is exactly what the failure path is for.
  return;
}

// --- Service requests -------------------------------------------------------
$nids = $node_storage->getQuery()
  ->accessCheck(FALSE)
  ->condition('type', 'service_request')
  ->sort('nid')
  ->execute();
$nids = array_values(array_map('intval', $nids));

$touched = 0;
$clean = 0;

// Saving every node individually keeps the revision history readable, but on a
// large tenant it means tens of thousands of entity saves, each writing cache
// entries inside its own transaction. On a busy database those cache writes
// collide (deadlock 1213, "record has changed" 1020) and a failed rollback then
// aborts the whole run. --sweep-only skips the per-node path entirely and lets
// the storage sweep below rewrite the same values directly in the field and
// revision tables, which is what a shared test copy actually needs.
$node_chunks = $sweep_only ? [] : array_chunk($nids, SCRUB_BATCH);
if ($sweep_only) {
  print "Sweep-only mode: skipping per-node saves, rewriting storage directly.\n";
}

foreach ($node_chunks as $chunk) {
  foreach ($node_storage->loadMultiple($chunk) as $node) {
    if (!$node instanceof NodeInterface) {
      continue;
    }
    if (!scrub_entity_has_values($node, $fields)) {
      $clean++;
      continue;
    }
    $touched++;
    if (!$apply) {
      continue;
    }

    scrub_with_retriable_conflict(function () use ($database, $node, $fields): void {
      $transaction = $database->startTransaction();
      try {
        $node->setNewRevision(TRUE);
        $node->setRevisionLogMessage(SCRUB_REVISION_LOG);
        scrub_anonymize_entity($node, $fields);
        $node->save();
        unset($transaction);
      }
      catch (\Throwable $e) {
        $transaction->rollBack();
        throw $e;
      }
    });
  }
  $node_storage->resetCache($chunk);
  gc_collect_cycles();
}

if ($sweep_only) {
  printf("Service requests: %d total, per-node pass skipped\n", count($nids));
}
else {
  printf(
    "Service requests: %d total, %d with reporter data in the current revision%s, %d already clean\n",
    count($nids),
    $touched,
    $apply ? ' anonymized' : ' would be anonymized',
    $clean
  );
}

// --- Storage sweep ----------------------------------------------------------
// Rewrites every remaining value directly in the field tables. This is what
// catches history: a node whose current revision is already empty is skipped
// above, but its older revisions can still hold the original contact data.
foreach ($fields as $field_name) {
  foreach (scrub_field_tables($field_name) as $table) {
    $count = scrub_count_unscrubbed($table, $field_name);
    if ($count === NULL || $count === 0) {
      continue;
    }
    if ($apply) {
      scrub_sweep_table($table, $field_name);
    }
    printf(
      "  Sweep %s: %d rows%s\n",
      $table,
      $count,
      $apply ? ' rewritten' : ' would be rewritten'
    );
  }
}

// --- Derived free text ------------------------------------------------------
foreach (SCRUB_DERIVED_TEXT_COLUMNS as $table => ['columns' => $columns]) {
  $rows = scrub_count_derived_text($table, $columns);
  if ($rows === NULL || $rows === 0) {
    continue;
  }
  if ($apply) {
    scrub_clear_derived_text($table, $columns);
  }
  printf(
    "Derived text %s (%s): %d rows%s\n",
    $table,
    implode(', ', $columns),
    $rows,
    $apply ? ' cleared' : ' would be cleared'
  );
}

// --- Operator data of lifecycle workspaces ----------------------------------
// Required order: before the record sweep, which removes undecodable records,
// and the record is what marks a workspace whose operator data are scrubbed.
foreach (scrub_operator_tables() as $table => [$field, $kind]) {
  $rows = scrub_operator_unscrubbed_rows($table, $field, $kind);
  if ($rows === NULL) {
    printf("  Operator %s: markaspot_fastmap is not available, rows left as they are\n", $table);
    continue;
  }
  if ($rows === []) {
    continue;
  }
  if ($apply) {
    scrub_operator_sweep($table, $field, $kind, $rows);
  }
  printf("  Operator %s: %d rows%s\n", $table, count($rows), $apply ? ' rewritten' : ' would be rewritten');
}

// --- Workspace lifecycle records -------------------------------------------
foreach (scrub_lifecycle_tables() as $table) {
  $count = scrub_lifecycle_count_unscrubbed($table);
  if ($count === NULL) {
    printf("  Lifecycle %s: markaspot_fastmap is not available, rows left as they are\n", $table);
    continue;
  }
  if ($count === 0) {
    continue;
  }
  $left = $apply ? scrub_lifecycle_sweep($table) : 0;
  printf(
    "  Lifecycle %s: %d records%s\n",
    $table,
    $count,
    $apply ? sprintf(' rewritten, %d left (outside the known shape, check by hand)', $left) : ' would be rewritten'
  );
}

// --- User accounts ----------------------------------------------------------
// The Bonn finding was an open user collection, so accounts are scrubbed too.
$user_storage = $etm->getStorage('user');
$query = $user_storage->getQuery()->accessCheck(FALSE)->sort('uid');
if ($keep_admin) {
  $query->condition('uid', 1, '>');
}
else {
  $query->condition('uid', 0, '>');
}
$uids = array_values(array_map('intval', $query->execute()));
$user_fields = ['field_internal_phone', 'field_phone', 'field_mobile'];
$users_done = 0;

foreach (array_chunk($uids, SCRUB_BATCH) as $chunk) {
  foreach ($user_storage->loadMultiple($chunk) as $account) {
    if (!$account instanceof UserInterface) {
      continue;
    }
    $users_done++;
    if (!$apply) {
      continue;
    }
    $is_admin = (int) $account->id() === 1;
    $token = scrub_token();
    $account->setEmail($token . SCRUB_MAIL_SUFFIX);
    $account->set('init', $token . SCRUB_MAIL_SUFFIX);
    // Uid 1 is the operator account, not a citizen; its name stays readable so
    // the scrubbed dump is still usable to log in and work with. The API key
    // owner is a service account that workspace provisioning finds by name;
    // renaming it leaves new workspaces without read access.
    $is_service = $account->hasRole('api_user');
    if (!$keep_usernames && !$is_admin && !$is_service) {
      $account->setUsername('user_' . $account->id() . '_' . $token);
    }
    foreach ($user_fields as $field_name) {
      if ($account->hasField($field_name) && !$account->get($field_name)->isEmpty()) {
        $account->set($field_name, NULL);
      }
    }
    $account->setPassword(bin2hex(random_bytes(16)));
    scrub_with_retriable_conflict(function () use ($account): void {
      $account->save();
    });
  }
  $user_storage->resetCache($chunk);
}

printf(
  "User accounts: %d%s (%s, passwords randomized)\n",
  $users_done,
  $apply ? ' anonymized' : ' would be anonymized',
  $keep_admin ? 'uid 1 untouched' : 'uid 1 included, its name kept'
);

// --- Copies of the same data ------------------------------------------------
foreach (SCRUB_PURGE_TABLES as $table) {
  $rows = scrub_table_rows($table);
  if ($rows === NULL) {
    continue;
  }
  if ($apply) {
    $database->truncate($table)->execute();
  }
  printf("Table %s: %d rows%s\n", $table, $rows, $apply ? ' truncated' : ' would be truncated');
}

// Unblurred photo originals (markaspot_vision) are files, not rows; their
// mapping table is emptied above.
$originals = scrub_retained_originals();
if ($originals !== NULL) {
  if ($apply) {
    \Drupal::service('file_system')->deleteRecursive(SCRUB_ORIGINALS_DIRECTORY);
  }
  printf("Retained photo originals: %d files%s\n", $originals, $apply ? ' deleted' : ' would be deleted');
}

// The search index keeps its own copy of body, title and field_e_mail, which no
// cache rebuild removes.
if (\Drupal::moduleHandler()->moduleExists('search_api')) {
  foreach ($etm->getStorage('search_api_index')->loadMultiple() as $index) {
    if ($apply) {
      $index->clear();
    }
    printf("Search index %s%s\n", $index->id(), $apply ? ' cleared' : ' would be cleared');
  }
}

if ($apply) {
  drupal_flush_all_caches();
  print "Caches rebuilt.\n";
  print "Set an admin password before use: drush upwd admin <new-password>\n";
  print "Then run --verify before passing this database on.\n";
}
else {
  print "\nNothing was written. Re-run with --apply to perform the scrub.\n";
}

/**
 * Runs an operation, retrying briefly on transient storage-engine conflicts.
 *
 * The scrub rewrites tens of thousands of revisions while the tenant keeps
 * serving requests, so its writes collide with concurrent cache and cron
 * writes. MariaDB reports those collisions in more than one shape: 1213
 * deadlocks (SQLSTATE 40001) and 1020 "record has changed since last read"
 * on the Aria cache tables. Both end in "try restarting transaction", which
 * is the marker used here, because a retriable conflict must not kill a run
 * that takes hours. Anything else, or a conflict surviving every attempt,
 * is rethrown.
 */
function scrub_with_retriable_conflict(callable $operation, int $attempts = 5): void {
  for ($try = 1; TRUE; $try++) {
    try {
      $operation();
      return;
    }
    catch (\Throwable $e) {
      $message = $e->getMessage();
      $retriable = str_contains($message, 'try restarting transaction')
        || str_contains($message, '40001')
        || str_contains($message, 'Deadlock');
      if (!$retriable || $try >= $attempts) {
        throw $e;
      }
      usleep(250000 * $try);
    }
  }
}

/**
 * Normalizes a configured field list that may be keyed or plain.
 *
 * @param array<mixed, mixed> $fields
 *   Raw configuration value.
 *
 * @return string[]
 *   Field machine names.
 */
function scrub_normalize_fields(array $fields): array {
  $names = [];
  foreach ($fields as $key => $value) {
    $name = is_numeric($key) ? $value : $key;
    if (is_string($name) && $name !== '') {
      $names[$name] = $name;
    }
  }
  return array_values($names);
}

/**
 * Finds email and telephone fields on service_request by type.
 *
 * @return string[]
 *   Field machine names.
 */
function scrub_discover_contact_fields(): array {
  $definitions = \Drupal::service('entity_field.manager')
    ->getFieldDefinitions('node', 'service_request');
  $found = [];
  foreach ($definitions as $field_name => $definition) {
    if (in_array($definition->getType(), ['email', 'telephone'], TRUE)) {
      $found[] = $field_name;
    }
  }
  return $found;
}

/**
 * Lists fields that hold values but have no safe replacement strategy.
 *
 * @param string[] $fields
 *   Field machine names.
 *
 * @return string[]
 *   Field names that cannot be scrubbed.
 */
function scrub_unsupported_fields(array $fields): array {
  $definitions = \Drupal::service('entity_field.manager')
    ->getFieldDefinitions('node', 'service_request');
  $unsupported = [];
  foreach ($fields as $field_name) {
    $definition = $definitions[$field_name] ?? NULL;
    if ($definition === NULL) {
      continue;
    }
    $type = $definition->getType();
    if (scrub_value_for_type($type) === NULL && !in_array($type, ['boolean'], TRUE)) {
      $unsupported[] = sprintf('%s (%s)', $field_name, $type);
    }
  }
  return $unsupported;
}

/**
 * Builds a short opaque replacement token.
 */
function scrub_token(): string {
  return bin2hex(random_bytes(5));
}

/**
 * Returns the replacement value for a field type, or NULL when unsupported.
 *
 * @param string $type
 *   Field type machine name.
 *
 * @return int|string|null
 *   Replacement value.
 */
function scrub_value_for_type(string $type): int|string|null {
  return match ($type) {
    'email' => scrub_token() . SCRUB_MAIL_SUFFIX,
    'telephone' => SCRUB_PHONE_PLACEHOLDER,
    'boolean' => 0,
    'string', 'string_long', 'text', 'text_long', 'text_with_summary' => scrub_token(),
    default => NULL,
  };
}

/**
 * Counts retained photo originals, or NULL when the site cannot hold any.
 *
 * @return int|null
 *   Number of files below SCRUB_ORIGINALS_DIRECTORY.
 */
function scrub_retained_originals(): ?int {
  if (!\Drupal::service('stream_wrapper_manager')->isValidScheme('private') || !is_dir(SCRUB_ORIGINALS_DIRECTORY)) {
    return NULL;
  }
  return count(\Drupal::service('file_system')->scanDirectory(SCRUB_ORIGINALS_DIRECTORY, '/.*/'));
}

/**
 * Returns the row count of a table, or NULL when it does not exist.
 *
 * @param string $table
 *   Table name.
 *
 * @return int|null
 *   Row count.
 */
function scrub_table_rows(string $table): ?int {
  $database = \Drupal::database();
  if (!$database->schema()->tableExists($table)) {
    return NULL;
  }
  return (int) $database->select($table)->countQuery()->execute()->fetchField();
}

/**
 * Checks whether any listed field still holds a value in any translation.
 *
 * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
 *   Entity to inspect.
 * @param string[] $fields
 *   Field machine names.
 *
 * @return bool
 *   TRUE when at least one field has a non-empty value.
 */
function scrub_entity_has_values(FieldableEntityInterface $entity, array $fields): bool {
  foreach ($fields as $field_name) {
    if (!$entity->hasField($field_name)) {
      continue;
    }
    foreach ($entity->getTranslationLanguages() as $language) {
      if (!$entity->getTranslation($language->getId())->get($field_name)->isEmpty()) {
        return TRUE;
      }
    }
  }
  return FALSE;
}

/**
 * Replaces field values on every translation of the default revision.
 *
 * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
 *   Entity to anonymize; not saved here.
 * @param string[] $fields
 *   Field machine names.
 */
function scrub_anonymize_entity(FieldableEntityInterface $entity, array $fields): void {
  foreach ($fields as $field_name) {
    if (!$entity->hasField($field_name)) {
      continue;
    }
    $type = $entity->getFieldDefinition($field_name)->getType();
    $value = scrub_value_for_type($type);
    if ($value === NULL) {
      continue;
    }

    foreach ($entity->getTranslationLanguages() as $language) {
      $items = $entity->getTranslation($language->getId())->get($field_name);
      if ($items->isEmpty()) {
        continue;
      }
      foreach ($items as $item) {
        $item->set('value', $value);
        if ($type === 'text_with_summary') {
          $item->set('summary', $value);
        }
      }
    }
  }
}

/**
 * Returns the existing data and revision tables backing a field.
 *
 * @param string $field_name
 *   Field machine name.
 *
 * @return string[]
 *   Table names, empty when the field has no dedicated storage.
 */
function scrub_field_tables(string $field_name): array {
  $mapping = \Drupal::entityTypeManager()->getStorage('node')->getTableMapping();
  $definitions = \Drupal::service('entity_field.manager')->getFieldStorageDefinitions('node');
  $definition = $definitions[$field_name] ?? NULL;
  if ($definition === NULL || !$mapping->requiresDedicatedTableStorage($definition)) {
    return [];
  }

  $schema = \Drupal::database()->schema();
  $tables = [];
  foreach ([
    $mapping->getDedicatedDataTableName($definition),
    $mapping->getDedicatedRevisionTableName($definition),
  ] as $table) {
    if ($schema->tableExists($table)) {
      $tables[] = $table;
    }
  }
  return $tables;
}

/**
 * Applies the "value does not look scrubbed" condition to a query.
 *
 * @param \Drupal\Core\Database\Query\ConditionInterface $query
 *   Select or update query.
 * @param string $column
 *   Value column name.
 * @param string $type
 *   Field type machine name.
 *
 * @return bool
 *   TRUE when the type carries a detectable placeholder.
 */
function scrub_apply_unscrubbed_condition($query, string $column, string $type): bool {
  $database = \Drupal::database();
  switch ($type) {
    case 'email':
      $query->condition($column, '%' . $database->escapeLike(SCRUB_MAIL_SUFFIX), 'NOT LIKE');
      return TRUE;

    case 'telephone':
      $query->condition($column, SCRUB_PHONE_PLACEHOLDER, '<>');
      return TRUE;

    case 'string':
    case 'string_long':
    case 'text':
    case 'text_long':
    case 'text_with_summary':
      $query->condition($column, SCRUB_TOKEN_PATTERN, 'NOT REGEXP');
      return TRUE;

    default:
      // Booleans and similar have no value that proves a scrub happened.
      return FALSE;
  }
}

/**
 * Counts rows whose value does not look like a scrub placeholder.
 *
 * @param string $table
 *   Field data or revision table.
 * @param string $field_name
 *   Field machine name.
 *
 * @return int|null
 *   Row count, or NULL when the type carries no detectable placeholder.
 */
function scrub_count_unscrubbed(string $table, string $field_name): ?int {
  $mapping = \Drupal::entityTypeManager()->getStorage('node')->getTableMapping();
  $definitions = \Drupal::service('entity_field.manager')->getFieldStorageDefinitions('node');

  $column = $mapping->getColumnNames($field_name)['value'] ?? NULL;
  $definition = $definitions[$field_name] ?? NULL;
  if ($column === NULL || $definition === NULL) {
    return NULL;
  }
  if (scrub_value_for_type($definition->getType()) === NULL) {
    return NULL;
  }

  $query = \Drupal::database()->select($table, 't');
  $query->isNotNull("t.$column");
  $query->condition("t.$column", '', '<>');
  if (!scrub_apply_unscrubbed_condition($query, "t.$column", $definition->getType())) {
    // Type is writable but not provable, e.g. boolean. Nothing to report.
    return 0;
  }

  return (int) $query->countQuery()->execute()->fetchField();
}

/**
 * Rewrites every remaining value of a field directly in one of its tables.
 *
 * @param string $table
 *   Field data or revision table.
 * @param string $field_name
 *   Field machine name.
 */
function scrub_sweep_table(string $table, string $field_name): void {
  $database = \Drupal::database();
  $mapping = \Drupal::entityTypeManager()->getStorage('node')->getTableMapping();
  $definitions = \Drupal::service('entity_field.manager')->getFieldStorageDefinitions('node');

  $columns = $mapping->getColumnNames($field_name);
  $column = $columns['value'] ?? NULL;
  $definition = $definitions[$field_name] ?? NULL;
  if ($column === NULL || $definition === NULL) {
    return;
  }
  $type = $definition->getType();
  $value = scrub_value_for_type($type);
  if ($value === NULL) {
    return;
  }

  $update = $database->update($table);
  $fields_to_set = [$column => $value];
  if (isset($columns['summary'])) {
    $fields_to_set[$columns['summary']] = $value;
  }
  $update->fields($fields_to_set);
  $update->isNotNull($column);
  $update->condition($column, '', '<>');
  if (!scrub_apply_unscrubbed_condition($update, $column, $type)) {
    return;
  }
  scrub_with_retriable_conflict(function () use ($update): void {
    $update->execute();
  });
}

/**
 * Counts accounts whose mail address is not a scrub placeholder.
 *
 * @param bool $keep_admin
 *   Whether uid 1 is excluded from the scrub.
 *
 * @return int
 *   Account count.
 */
function scrub_count_unscrubbed_accounts(bool $keep_admin): int {
  $database = \Drupal::database();
  $query = $database->select('users_field_data', 'u')
    ->condition('u.uid', $keep_admin ? 1 : 0, '>')
    ->condition('u.mail', '%' . $database->escapeLike(SCRUB_MAIL_SUFFIX), 'NOT LIKE');
  return (int) $query->countQuery()->execute()->fetchField();
}

/**
 * Reports residue in registered text columns and returns its row count.
 */
function scrub_verify_derived_text(): int {
  $residual = 0;
  foreach (SCRUB_DERIVED_TEXT_COLUMNS as $table => ['columns' => $columns]) {
    $rows = scrub_count_derived_text($table, $columns);
    if ($rows === NULL) {
      continue;
    }
    if ($rows > 0) {
      $residual += $rows;
      printf("FAIL %s: %d rows still hold derived text in %s\n", $table, $rows, implode(', ', $columns));
    }
    else {
      printf("ok   %s\n", $table);
    }
  }
  return $residual;
}

/**
 * Counts rows that still hold derived text in any of the given columns.
 *
 * @return int|null
 *   The row count, or NULL when the table does not exist on this site.
 */
function scrub_count_derived_text(string $table, array $columns): ?int {
  $database = \Drupal::database();
  if (!$database->schema()->tableExists($table)) {
    return NULL;
  }
  $query = $database->select($table, 't');
  $any = $query->orConditionGroup();
  $exact = SCRUB_DERIVED_TEXT_COLUMNS[$table]['exact'] ?? FALSE;
  foreach ($columns as $column) {
    $present = $database->condition('AND')->isNotNull($column);
    if ($exact) {
      $present->where('LENGTH(t.' . $database->escapeField($column) . ') > 0');
    }
    else {
      $present->condition($column, '', '<>');
    }
    $any->condition($present);
  }
  return (int) $query->condition($any)->countQuery()->execute()->fetchField();
}

/**
 * Clears the given derived-text columns in every row.
 */
function scrub_clear_derived_text(string $table, array $columns): void {
  $database = \Drupal::database();
  $replacement = SCRUB_DERIVED_TEXT_COLUMNS[$table]['replacement'] ?? NULL;
  foreach ($columns as $column) {
    $database->update($table)
      ->fields([$column => $replacement])
      ->isNotNull($column)
      ->execute();
  }
}

/**
 * Returns the existing data and revision tables of the lifecycle record.
 *
 * @return string[]
 *   Table names, empty when the site has no such field.
 */
function scrub_lifecycle_tables(): array {
  $etm = \Drupal::entityTypeManager();
  if (!$etm->hasDefinition('group')) {
    return [];
  }
  $definitions = \Drupal::service('entity_field.manager')->getFieldStorageDefinitions('group');
  $definition = $definitions[SCRUB_LIFECYCLE_FIELD] ?? NULL;
  $mapping = $etm->getStorage('group')->getTableMapping();
  if ($definition === NULL || !$mapping->requiresDedicatedTableStorage($definition)) {
    return [];
  }
  $schema = \Drupal::database()->schema();
  $tables = [];
  foreach ([
    $mapping->getDedicatedDataTableName($definition),
    $mapping->getDedicatedRevisionTableName($definition),
  ] as $table) {
    if ($schema->tableExists($table) && !in_array($table, $tables, TRUE)) {
      $tables[] = $table;
    }
  }
  return $tables;
}

/**
 * Loads the rows of a lifecycle record table that still hold personal data.
 *
 * @return array|null
 *   Rows with their key columns and "value"; NULL when the record format is
 *   unknown because markaspot_fastmap is not loaded.
 */
function scrub_lifecycle_unscrubbed_rows(string $table): ?array {
  if (!class_exists(WorkspaceLifecycle::class)) {
    return scrub_table_rows($table) > 0 ? NULL : [];
  }
  $column = SCRUB_LIFECYCLE_FIELD . '_value';
  $database = \Drupal::database();
  $key_columns = array_values(array_filter(
    ['entity_id', 'revision_id', 'langcode', 'delta', 'deleted'],
    static fn(string $key): bool => $database->schema()->fieldExists($table, $key),
  ));
  $query = $database->select($table, 't')
    ->fields('t', $key_columns);
  $query->addField('t', $column, 'value');
  $rows = [];
  foreach ($query->execute()->fetchAll(\PDO::FETCH_ASSOC) as $row) {
    $record = is_string($row['value']) ? json_decode($row['value'], TRUE) : NULL;
    if (!WorkspaceLifecycle::isScrubbed($record)) {
      $rows[] = $row;
    }
  }
  return $rows;
}

/**
 * Counts lifecycle records that still hold personal data.
 *
 * @return int|null
 *   Row count, or NULL when they cannot be judged.
 */
function scrub_lifecycle_count_unscrubbed(string $table): ?int {
  $rows = scrub_lifecycle_unscrubbed_rows($table);
  return $rows === NULL ? NULL : count($rows);
}

/**
 * Rewrites the lifecycle records of one table.
 *
 * A record that does not decode is removed: its content is unknown. A
 * record outside the known shape (an extra key, a malformed opening, an
 * invalid value) stays as it is, because this version cannot rebuild it;
 * verify then fails. An opening keeps its time and revision and gets fixed
 * placeholders for the operator's name, address and e-mail.
 *
 * @return int
 *   Records left unscrubbed.
 */
function scrub_lifecycle_sweep(string $table): int {
  $rows = scrub_lifecycle_unscrubbed_rows($table) ?? [];
  $database = \Drupal::database();
  $column = SCRUB_LIFECYCLE_FIELD . '_value';
  $left = 0;
  foreach ($rows as $row) {
    $record = is_string($row['value']) ? json_decode($row['value'], TRUE) : NULL;
    $keys = $row;
    unset($keys['value']);
    if (!is_array($record)) {
      $delete = $database->delete($table);
      foreach ($keys as $key => $value) {
        $delete->condition($key, $value);
      }
      scrub_with_retriable_conflict(function () use ($delete): void {
        $delete->execute();
      });
      continue;
    }
    $scrubbed = WorkspaceLifecycle::scrub($record);
    if ($scrubbed === NULL) {
      $left++;
      continue;
    }
    $update = $database->update($table)
      ->fields([$column => json_encode($scrubbed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
    foreach ($keys as $key => $value) {
      $update->condition($key, $value);
    }
    scrub_with_retriable_conflict(function () use ($update): void {
      $update->execute();
    });
  }
  return $left;
}

/**
 * Returns the data and revision tables of the operator fields.
 *
 * @return array<string, array{0: string, 1: string}>
 *   Table name => [field name, "address", "email" or "legal_notice"]; empty
 *   without fields.
 */
function scrub_operator_tables(): array {
  $etm = \Drupal::entityTypeManager();
  if (!$etm->hasDefinition('group')) {
    return [];
  }
  $definitions = \Drupal::service('entity_field.manager')->getFieldStorageDefinitions('group');
  $mapping = $etm->getStorage('group')->getTableMapping();
  $schema = \Drupal::database()->schema();
  $tables = [];
  foreach (SCRUB_OPERATOR_FIELDS as $field => $kind) {
    $definition = $definitions[$field] ?? NULL;
    if ($definition === NULL || !$mapping->requiresDedicatedTableStorage($definition)) {
      continue;
    }
    foreach ([$mapping->getDedicatedDataTableName($definition), $mapping->getDedicatedRevisionTableName($definition)] as $table) {
      if ($schema->tableExists($table)) {
        $tables[$table] = [$field, $kind];
      }
    }
  }
  return $tables;
}

/**
 * Returns the IDs of workspaces that carry a lifecycle record.
 *
 * Any revision with a record counts, so a workspace stays covered after the
 * record sweep removed an undecodable value.
 *
 * @return int[]
 *   Group IDs.
 */
function scrub_operator_record_ids(): array {
  $ids = [];
  foreach (scrub_lifecycle_tables() as $table) {
    $column = SCRUB_LIFECYCLE_FIELD . '_value';
    $query = \Drupal::database()->select($table, 't')->distinct();
    $query->addField('t', 'entity_id');
    $query->isNotNull($column);
    foreach ($query->execute()->fetchCol() as $id) {
      $ids[(int) $id] = (int) $id;
    }
  }
  return array_values($ids);
}

/**
 * Loads the rows of lifecycle workspaces whose operator data are not scrubbed.
 *
 * @return array|null
 *   Rows with their key columns and the field's columns keyed by property
 *   (under "values"); NULL when markaspot_fastmap is not loaded.
 */
function scrub_operator_unscrubbed_rows(string $table, string $field, string $kind): ?array {
  $ids = scrub_operator_record_ids();
  if (!class_exists(OperatorScrub::class)) {
    return $ids === [] ? [] : NULL;
  }
  if ($ids === []) {
    return [];
  }
  $database = \Drupal::database();
  $columns = \Drupal::entityTypeManager()->getStorage('group')->getTableMapping()->getColumnNames($field);
  $columns = array_filter($columns, static fn(string $column): bool => $database->schema()->fieldExists($table, $column));
  $keys = array_values(array_filter(
    ['entity_id', 'revision_id', 'langcode', 'delta', 'deleted'],
    static fn(string $key): bool => $database->schema()->fieldExists($table, $key),
  ));
  $query = $database->select($table, 't')->fields('t', array_merge($keys, array_values($columns)));
  $query->condition('t.entity_id', $ids, 'IN');
  $rows = [];
  foreach ($query->execute()->fetchAll(\PDO::FETCH_ASSOC) as $row) {
    $values = [];
    foreach ($columns as $property => $column) {
      $values[$property] = $row[$column];
    }
    $clean = match ($kind) {
      'email' => OperatorScrub::isScrubbedEmail($values['value'] ?? NULL),
      'legal_notice' => OperatorScrub::isScrubbedLegalNotice($values),
      default => OperatorScrub::isScrubbedAddress($values),
    };
    if (!$clean) {
      $rows[] = ['keys' => array_intersect_key($row, array_flip($keys)), 'values' => $values, 'columns' => $columns];
    }
  }
  return $rows;
}

/**
 * Writes the scrubbed operator values into the given rows.
 */
function scrub_operator_sweep(string $table, string $field, string $kind, array $rows): void {
  $database = \Drupal::database();
  foreach ($rows as $row) {
    $values = match ($kind) {
      'email' => ['value' => OperatorScrub::email()],
      'legal_notice' => OperatorScrub::legalNotice($row['values']),
      default => OperatorScrub::address($row['values']),
    };
    $fields = [];
    foreach ($values as $property => $value) {
      $fields[$row['columns'][$property]] = $value;
    }
    $update = $database->update($table)->fields($fields);
    foreach ($row['keys'] as $key => $value) {
      $update->condition($key, $value);
    }
    scrub_with_retriable_conflict(function () use ($update): void {
      $update->execute();
    });
  }
}
