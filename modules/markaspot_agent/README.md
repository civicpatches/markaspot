# Mark-a-Spot KI-Agent (`markaspot_agent`)

Supervised AI intake assistant for Mark-a-Spot service requests. The agent reviews incoming published reports in the background and surfaces structured, auditable proposals in the dashboard (`KI-Agent` and report edit view). Staff always make the final decision.

## Architecture

- **`markaspot_agent`** (this module, part of the Mark-a-Spot profile): owns scheduling, locks, budgets, PII masking, report visibility, pre-authorized candidate/category selection, tool validation, HTTP dashboard routes, audit events, and central enable/disable controls.
- **`markaspot_agent_loop`** (separate GPL-2.0-or-later module): provides the tagged `AgentLoopInterface` implementations and fixed, versioned system prompts (`CategoryCheckLoop` v2 and `DuplicateCheckLoop` v2).
- **Frontend (`markaspot-ui`)**: renders the `/dashboard/agent` workspace (`Ungeprueft`, `Protokoll`, `Einstellungen`), status/progress strip, and inline proposal banners in `/dashboard/requests/:id/edit` behind the Nitro proxy (`server/api/[...path].ts` + `server/utils/upstream-allowlist.ts`).

## Capabilities

### 1. Category review (`capability = 'category'`)

- Triggered on published open reports when a city is enabled and started.
- Model tools: `read_report`, `read_categories`, `propose_category(category_id, reason)`, `record_result(outcome, reason)`.
- Outcomes: `passt`, `passt nicht, kein Ziel`, or an open category proposal with a 1-sentence German reason (max 200 characters).
- Accepting happens through the normal report edit save path; rejecting and undoing use `/proposals/{proposal}/reject` and `/proposals/{proposal}/undo` and block re-proposing the rejected category on the same report.

### 2. Duplicate assessment (`capability = 'duplicate'`)

- Triggered only when `DuplicateCheckLoop` is registered and at least one eligible nearby candidate exists (zero LLM calls when no candidate exists).
- Candidate selection (`AgentDuplicateCandidates`): uses `markaspot_ai.duplicate_detection` when an embedding is present, with a bounded geo/time fallback (same root jurisdiction, published, open, excluding self, excluding previously decided pairs in `markaspot_agent_decision_block` and `markaspot_ai_duplicate_matches`).
- At most 5 pre-authorized candidates are exposed to the model using run-local handles (`candidate_1`..`candidate_5`); the model cannot search reports or pass raw node IDs.
- Model tools: `read_report`, `read_candidates`, `propose_duplicate(candidate, reason)`, `record_result(outcome: 'kein Duplikat', reason)`.
- Confirmation (`POST /proposals/{proposal}/confirm`) uses the shared `markaspot_dashboard.duplicate_closer` (`DuplicateCloser`) service: keeps the older node (`min(nid, target_nid)`), closes the newer node (`max(nid, target_nid)`), appends the localized duplicate status note paragraph, records the confirmed match in `markaspot_ai_duplicate_matches`, and fires the standard duplicate status notification path.
- **Either/or with legacy `markaspot_ai` duplicates:** When `markaspot_agent` is enabled for a city and `DuplicateCheckLoop` is registered, `_markaspot_ai_is_duplicate_detection_enabled_for_node()` yields (`FALSE`) and the dashboard hides `/dashboard/duplicates` and `SimilarRequestsCard` via `handlesDuplicates: true` on authenticated `activity` reads. Embeddings (`aiProcessing`) stay active as Stage 1 input; running `mas:agent:disable <city>` restores the legacy workflow automatically.

### 3. Photo text context (`read_report.photo_descriptions`)

- Both `category` and `duplicate` runs optionally include `photo_descriptions` inside `read_report` when attached `field_request_media` items have privacy-cleared text descriptions (`field_ai_metadata` or non-generic `field_media_image->alt`).
- Fail-closed privacy checks (`AgentReportVisibility::publicPhotoDescriptions()`):
  - Evaluates media view access via an uncached anonymous read.
  - Excludes unpublished media and any item with `field_ai_privacy_flag`, non-empty `field_ai_privacy_issues`, JSON `privacy_flag`, `privacy_issues`, `privacy_image_flags`, or non-empty malformed `field_ai_metadata` JSON.
  - Bounds output to at most 3 unique descriptions of 500 characters each, passed through `AgentTextMask`.
  - Omitted completely on text-only reports.
- In-flight revocation guard: `AgentTools` binds the issued photo descriptions during `read_report` and re-verifies them under `withReportLock()` before committing a proposal or check result (`ToolRefusal::CheckUnavailable` on any change).
- Post-hoc revocation: unpublishing, flagging, editing metadata, deleting, or detaching media clears derived proposal/result text via `AgentHooks`.

## Security and Isolation Boundaries

- **Authentication:** All routes enforce `_auth: ['cookie']` and `no_cache: TRUE`; write routes require `_user_is_logged_in: 'TRUE'` and `_csrf_request_header_token: 'TRUE'`. API keys, bearer tokens, and unknown headers are stripped by the Nitro proxy.
- **Citizen mode:** Blocked at the Nitro proxy (`403`) before reaching Drupal. All agent responses carry `Cache-Control: private, no-store` and `X-Content-Type-Options: nosniff`.
- **Proxy body contract (`server/api/[...path].ts`):**
  - `POST .../settings/instruction`: requires `Content-Type: application/json` and exact `{ text: string }`.
  - `POST .../proposals/{id}/confirm`: allows empty body or `Content-Type: application/json` with only optional positive safe integers `keep_nid` and/or `close_nid`. Non-JSON content types are rejected before reading the body.
  - All other agent `POST` routes require an empty body.
- **Authorization and anti-oracle behavior:**
  - Restricted contractors (`org-contractor`) have no access to duplicate cards, duplicate eligibility lists, reject/undo, or confirm.
  - `ProposalDecisionController::confirm()` validates JSON before proposal lookup and enforces view/confirm access before checking service availability, comparing `keep_nid`/`close_nid`, or acquiring `markaspot_duplicate_review_node:{closeNid}` (uniform `404` for unauthorized callers).
  - Inaccessible or cross-city target reports are redacted in ended duplicate lines, detail proposals, and activity events.
- **Cache safety:** `UncachedReads::run()` is strictly read-only. In `ProposalDecisionController::confirm()`, entity saves (`DuplicateCloser::confirmDuplicate()`) and rollback `resetCache()` execute outside `UncachedReads::run()` while remaining inside the database transaction and node row locks, ensuring `cache_entity`, `entity.memory_cache`, and cache tags invalidate cleanly.

## Permissions

Defined in `markaspot_agent.permissions.yml`:

- `view agent work`: view the KI-Agent activity workspace and per-report agent protocol.
- `configure agent`: start/stop the agent for a city and edit the city-specific instruction.

## HTTP Routes

All routes are scoped to a positive root jurisdiction ID (`{city}`):

| Method | Path | Purpose |
| --- | --- | --- |
| `GET` | `/api/markaspot-agent/{city}/list-signs` | Open proposal badges for report list pages |
| `GET` | `/api/markaspot-agent/{city}/reports/{uuid}/proposal` | Category card/line and duplicate card/line for one report |
| `POST` | `/api/markaspot-agent/{city}/proposals/{proposal}/reject` | Reject open category or duplicate proposal |
| `POST` | `/api/markaspot-agent/{city}/proposals/{proposal}/undo` | Undo rejection of the same proposal |
| `POST` | `/api/markaspot-agent/{city}/proposals/{proposal}/confirm` | Confirm duplicate proposal via `DuplicateCloser` |
| `GET` | `/api/markaspot-agent/{city}/activity` | Open proposals (`needsAttention`), activity log, and today progress summary |
| `GET` | `/api/markaspot-agent/{city}/reports/{uuid}/activity` | Per-report protocol, proposals, and events |
| `GET` | `/api/markaspot-agent/{city}/settings` | City agent status, budget, instruction, and model combination |
| `POST` | `/api/markaspot-agent/{city}/settings/start` | Start agent processing for an enabled city |
| `POST` | `/api/markaspot-agent/{city}/settings/stop` | Pause agent processing without withdrawing open proposals |
| `POST` | `/api/markaspot-agent/{city}/settings/instruction` | Save new versioned city instruction text |

## Operator Drush Commands

Implemented in `src/Drush/Commands/AgentCommands.php`:

```bash
# Enable a city (starts in stopped state) with optional daily budget
drush mas:agent:enable <cityId> [dayLimit]

# Centrally disable a city and withdraw all open category and duplicate proposals
drush mas:agent:disable <cityId>

# Adjust daily budget for an enabled city
drush mas:agent:set-day-limit <cityId> <dayLimit>

# Record tested provider/model/host combination (apiVersion required for Azure)
drush mas:agent:enter-combination <cityId> <provider> <model> <host> [apiVersion]

# Verify configured AI provider connectivity with one synthetic tool call
drush mas:agent:check-connection

# Verify agent report visibility matches anonymous GeoReport on a scrubbed copy
drush mas:agent:compare-georeport <cityId>

# Measure cron work timing without model calls on a scrubbed copy
drush mas:agent:time-cron <cityId> --scrubbed-copy
```

Disabling a city via `mas:agent:disable <cityId>` stops scheduling, withdraws all open proposals, and hides the KI-Agent UI entry and report-form banners so disabled tenants have zero agent impact on edit forms or report lists.

## Database Updates

- `markaspot_agent_update_11001()`: updates `markaspot_agent_proposal` for `capability = 'duplicate'` (makes `proposed_category` nullable and adds `target_nid`, `target_report_number`, `distance_meters`, and the `target_report` index). Run `drush updb -y` when upgrading an existing installation.

## Verification

```bash
# Full isolated PHPUnit suite (Unit + Kernel)
ISOLATED_COMPOSER_LOCK=/path/to/composer.lock scripts/test-isolated.sh \
  --vendor /path/to/site --groups markaspot_agent

# Coding standards and static analysis
vendor/bin/phpcs --standard=Drupal,DrupalPractice modules/markaspot_agent
vendor/bin/phpstan analyse modules/markaspot_agent/src
```
