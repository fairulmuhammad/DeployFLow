# DF-010 handoff + step-by-step

**Use skill:** `@breaking-down-tasks`.  
**Branch:** `feat/DF-010-github-webhooks`, created from updated `origin/main` after **DF-009 PR #5 merged** (`749da34`).  
**Goal:** implement **DF-010 only**, in small verified chunks. No DF-011 repository UI. No `docs/SECURITY.md` / ADR / invariant edits without owner approval. No new production dependencies.

## READ FIRST
`AGENTS.md` → `docs/GLOSSARY.md` → `docs/ARCHITECTURE.md` → `docs/agents/M2.md` → `docs/API.md` §4 webhook → `docs/DATA-MODEL.md` `github_webhook_events` + `outbox_messages` → `docs/SECURITY.md` §6 → `docs/TESTING.md` SEC-05…07 + failure matrix → `docs/ERROR-CODES.md` → ADR-005 + ADR-011. Reuse verified facts; don’t re-call tools.

## Requirements / contracts
- Route: `POST /webhooks/github`, `webhooks.github`, **CSRF-exempt**, **public but HMAC-verified**, size cap before reading/processing full body.
- Reject bodies **> 2 MiB** `413`.
- `X-Hub-Signature-256`: HMAC-SHA256 over **raw body**; `hash_equals`; expected `sha256=<hex>`; **401 `SIGNATURE_INVALID`**; no row on invalid signature.
- `X-GitHub-Event` + `X-GitHub-Delivery`; supported v1 events `push`, `installation`, `installation_repositories`, `repository` (archived/renamed/transferred); unknown event → `202`, no processing; `pull_request` ignored.
- Delivery id unique `X-GitHub-Delivery`; duplicate → `202`, stored `ignored`; duplicate → no second `ProcessGithubWebhook`, no second deployment (deployment paths land later; test processing counter/outbox now).
- Persist `github_webhook_events` then `202`; process asynchronously; transaction + outbox `ProcessGithubWebhook`; consumers idempotent on outbox id; no synchronous GitHub calls in webhook.
- Store `delivery_id`, `event_type`, `action`, `organization_id`, `installation_external_id`, `repository_external_id`, `payload`, `payload_sha256`, `status` `received|processed|ignored|failed`, `error`, `received_at`, `processed_at`.
- `payload` validated + size-capped; raw body never logged; signature headers never logged; errors sanitized; no secrets.
- `installation.id` + `repository.id` must belong to organization’s installation; **never trust repo name**; wrong installation/repo → `ignored`, no deployment (SEC-07); other-org data untouched; `TenantContext` explicitly set after org resolution.
- `installation` / `installation_repositories`: update/revoke access; revoked installation immediately blocks new deployments `REPOSITORY_UNAVAILABLE`; invalidate cached token + cached repo list. `revoke` / `suspend` already exist in DF-009; wire events here.
- `repository`: archived/renamed/transferred update repo metadata / availability; `repository` events not trusting name.
- `push`: persist event; processing later must revalidate installation + repository IDs + commit SHA; don’t create deployments in DF-010 unless contract says; `WebhookDeduplicationTest` duplicate → one row + max one downstream.
- API rate limit `200/min per installation`.
- `docs/ERROR-CODES.md` codes; no new failure codes without checking.

## IMPLEMENTED `[x]`
- Branch created from `origin/main`; DF-009 merged; no inherited uncommitted work.
- **Chunk 1:** `app/Infrastructure/GitHub/WebhookVerifier.php`.
  - `verify(string $rawBody, ?string $signature): bool`.
  - `sha256=` + `hash_hmac('sha256', $rawBody, webhook_secret)`.
  - `hash_equals`; fail closed on missing secret / missing malformed signature / raw-body mismatch.
- `tests/Unit/GitHub/WebhookVerifierTest.php`: valid; invalid/missing/malformed/stale; raw mutation; no secret. **3 tests / 8 assertions.**
- Targeted Pint + PHPStan + test: green.
- **Chunk 2:** reversible `2026_12_10_000001_create_github_webhook_events_table` + `GitHubWebhookEvent`.
  - Full `github_webhook_events` schema from `DATA-MODEL.md`; `delivery_id` unique; nullable `organization_id`; JSON payload + SHA-256; status/error/timestamps.
  - `(status,received_at)` + `(organization_id,received_at DESC)` indexes; no changes to existing tables.
  - Model `BelongsToOrganization`; payload array + timestamps + integer casts; no `created_at` / `updated_at`.
  - `tests/Feature/GitHub/GitHubWebhookEventTest`: **2 tests / 10 assertions.**
  - PostgreSQL 17 temp DB: `migrate` → `migrate:rollback --step=1` → `migrate`: pass. `migrate:fresh` + targeted test: pass. Full Pint + PHPStan: green.

## NOT IMPLEMENTED / DEFERRED `[ ]`
- Organization + `GitHubInstallation.installation_id` resolution; repository validation; `TenantContext`. Event persistence + `X-GitHub-Delivery` dedupe + transactional `ProcessGithubWebhook` outbox insertion in Chunk 5; event classification + payload normalization in Chunk 4; request intake + size + raw-body HMAC in Chunk 3.
- Deployment triggering itself; `REPOSITORY_UNAVAILABLE` responses when creating new work; DF-011 repository selection. `ProcessGithubWebhook` + outbox relay + replay + `failed` + sanitized `error` in Chunk 6; pending row creation in Chunk 5; event-type processing + `processed` / `ignored` + `processed_at` + lifecycle in Chunk 7.
- `installation` + `installation_repositories` + `repository` + `push` processing; lifecycle; revoked token invalidation.
- SEC-05 invalid sig; SEC-06 duplicate; SEC-07 wrong installation/repo; `WebhookDeduplicationTest`; valid fixtures; invalid/duplicate/wrong-installation; 413; unknown event; CSRF; raw-body logs; secret test. SEC-05 + SEC-06 + invalid/malformed + unknown + CSRF partial checks already in Chunks 1–5.
- DF-011 deferred; no repository list/sync UI.

## NEXT — small verified chunks

### Chunk 1 — webhook verifier `[x]`
- Done. No need to redo; only change if tests expose issue.

### Chunk 2 — `github_webhook_events` migration + model `[x]`
- Added `2026_12_10_000001_create_github_webhook_events_table` + `GitHubWebhookEvent`.
- Reversible; no existing table changes. Schema matches `DATA-MODEL.md`.
- `delivery_id` unique; `organization_id` nullable FK `organizations` `nullOnDelete`; `payload jsonb`; `payload_sha256`; `status`; `error`; `received_at`; `processed_at`.
- Indexes `(status,received_at)`, `(organization_id,received_at DESC)`.
- `BelongsToOrganization`; callers querying tenant events must set `TenantContext`; org-less webhook events retain `organization_id=null`; no accidental cross-tenant reads.
- Verification: targeted `GitHubWebhookEventTest` + `migrate:fresh`; PostgreSQL `migrate` → `migrate:rollback --step=1` → `migrate`; Pint + PHPStan.

### Chunk 3 — request gate + raw body + 2 MiB `[x]`
- Added public `POST /webhooks/github` `webhooks.github`; **only `/webhooks/github`** CSRF-exempt; session/CSRF auth not used.
- `GitHubWebhookController` reads `$request->getContent()` raw after `Content-Length` pre-check; actual raw `strlen` check; limit `2 * 1024 * 1024`; `413 PAYLOAD_TOO_LARGE`.
- Enforce cap before HMAC + JSON parse + persistence. No JSON parsing in this chunk.
- `X-Hub-Signature-256`; missing/invalid → `401 SIGNATURE_INVALID`; no event row; no secrets/body/signature logs.
- Authenticated `202`. Error envelope `error.code`, `error.message`, `meta.request_id`. `413`, `401`, `202`. Duplicate + ignored `202` land with persistence chunks.
- `tests/Feature/GitHub/GitHubWebhookTest`: CSRF; valid raw body; invalid + missing signature + no row; raw mutation; `413` actual + `Content-Length`; exactly 2 MiB; invalid sig no row. **6 tests / 16 assertions.**
- Full Pint + PHPStan + targeted test: green. Docs API already lists `POST /webhooks/github`; update note.

### Chunk 4 — `X-GitHub-Event` + `X-GitHub-Delivery` + payload normalization `[x]`
- Added `GitHubWebhookEventData` + `WebhookEventClassifier`.
- Supported v1 events `push`, `installation`, `installation_repositories`, `repository`; unknown incl. `pull_request` / `ping` → `202`, no processing; no JSON parsing for unknown events.
- `X-GitHub-Event`; `X-GitHub-Delivery` required + `varchar(64)`; `action`; `installation.id`; `repository.id`; `payload_sha256 = hash('sha256', rawBody)`; `received_at`.
- `X-GitHub-Event` matching + payload root JSON object validation; safe positive integer IDs; `repository.id` when present; no name trust; payload is data, never instructions.
- `X-GitHub-Delivery` uniqueness / duplicate handling + `ignored` persistence remain Chunk 5; `repository` / `installation` lifecycle remains Chunk 7; `repository_external_id` for `installation_repositories` lists remains Chunk 7.
- `payload_sha256` computed over raw body. No raw payload output.
- Known event missing/malformed `X-GitHub-Delivery` → `422 VALIDATION_FAILED`; malformed supported payload → `422`. Unknown events don’t require payload/delivery processing.
- Verification: unit per supported event; unknown; `pull_request`; invalid JSON; JSON list; `action`; IDs; SHA; raw mutation covered in verifier; controller event + delivery + size + CSRF + auth tests. **16 targeted tests / 59 assertions.** Full Pint + PHPStan + targeted test.

### Chunk 5 — persist + dedupe + `202` `[x]`
- Added reversible `outbox_messages` migration per `DATA-MODEL`; `RecordGitHubWebhookEvent`.
- Supported event first delivery insert `received`; pending `ProcessGithubWebhook` outbox row same transaction; event `payload`, `payload_sha256`, `received_at`, etc.; `X-GitHub-Delivery` unique `delivery_id`.
- `organization_id`, `installation_external_id`, `repository_external_id` nullable pending processing; `organization_id=null`; don’t mark wrong-installation `processed`.
- Race-safe `insertOrIgnore` + DB unique; don’t catch all DB errors as duplicate. Duplicate → `202`, no change to original, no new event / outbox / `ProcessGithubWebhook`; original `received` / `processed` / `failed` / `ignored` retained. No raw body / signature logs.
- **Contract check resolved:** `API.md` matches implementation. Duplicate → `202`; original event retained; no new event + no second `ProcessGithubWebhook`; original `received` / `processed` / `failed` / `ignored` retained. No second `ignored` row can exist under unique `delivery_id`.
- `X-GitHub-Event` unknown events remain no persistence + no processing; malformed supported payload no event + no outbox.
- Verification: `GitHubWebhookTest` SEC-06 duplicate + no second dispatch; `RecordGitHubWebhookEventTest` event + outbox atomic shape + duplicate + processed duplicate; controller invalid sig / oversized / malformed no event; unknown no outbox. Full Pest + Pint + PHPStan.
- `WebhookDeduplicationTest` naming can alias `GitHubWebhookTest` / `RecordGitHubWebhookEventTest`; `WebhookDeduplicationTest` duplicate + one downstream proof lands when relay + `ProcessGithubWebhook` in Chunk 6.

### Chunk 6 — `ProcessGithubWebhook` + outbox `[x]`
- Added `app/Jobs/ProcessGithubWebhook` `ShouldQueue`; constructor `eventId` + `outboxId`; dispatch id = `outbox_messages.id`, aggregate id = `github_webhook_events.id`; `tries=5`, `backoff=30`.
- Added `OutboxRelay`. Claims `pending`, available `ProcessGithubWebhook` rows with `FOR UPDATE SKIP LOCKED`; ordered; limited 1…500; dispatch; mark `dispatched` + `dispatched_at`; pending-only update. No second dispatch mechanism. Chunk 5 pending row + atomic event/outbox already in place.
- `OutboxRelay::relayPending()` scheduled `everyMinute`, `withoutOverlapping`, name `outbox:relay-github-webhooks`. No dispatch inside webhook request; relay separate.
- Consumer `handle` atomically `FOR UPDATE` locks event; checks `received`, terminal `processed` / `ignored` / `failed`, unknown; replay-safe. **Event-type processing + revalidation + `processed` / `ignored` transitions + `processed_at` application are Chunk 7.**
- `failed(?Throwable)` marks `received` event `failed`; `processed_at`; sanitized `error = Processing failed: <ExceptionClass>`; no raw payload, signature, secret, or exception message; no payload in exception. `failed` test. No GitHub calls added.
- `ProcessGithubWebhookTest`: relay event/outbox ids + dispatched; duplicate/already dispatched/failed; consumer replay + unknown; sanitized failed. **4 tests / 18 assertions.**
- `schedule:list`; full Pest + Pint + PHPStan + migration not re-run because no schema change.

### Chunk 7 — installation + repository lifecycle `[x]`
- Added `GitHubWebhookEventProcessor`; `ProcessGithubWebhook::handle` delegates. Atomic `FOR UPDATE`; terminal replay no side effects.
- `push`: active installation; `installation.id`; `repository.id`; event + payload IDs cross-check; no name trust; safe `full_name`, `default_branch`, `is_private`, `is_archived` metadata refresh; `organization_id`. Commit `after` / `head_commit.id`, when present + non-empty, must match full 40-char hex SHA; no rewriting; no deployment in DF-010. Commit SHA remains immutable downstream; no mutable tag.
- `repository`: `archived` / `unarchived`, `renamed`, `transferred`, `edited`, `privatized`, `publicized`; `full_name`, `default_branch`, `is_private`, `is_archived`. Match numeric repo id + installation id; name can’t rescue wrong id.
- `installation`: `created` / `deleted` / `revoked`, `suspended` / `unsuspended`, `new_permissions_accepted`, other; `revoke`, `suspend`, `syncRepositories`. `created` requires known organization + installation; `deleted` + `revoked` → revoke; `suspended` → suspended; `unsuspended` → active + clear `suspended_at`, keep `revoked_at`; `created` → active + clear timestamps. `invalidate` cached installation token + repo list. No org inference from GitHub name.
- `installation_repositories`: `added` → invalidate + `syncRepositories`; `removed` → invalidate + delete matching repo by `repositories_removed[].id`; `repositories_added` / `repositories_removed`; installation id; no name trust; active required. No repo list creation from untrusted event fields.
- Wrong installation/repo → `ignored`; no mutation; revoked/suspended/missing → no access; `organization_id` unchanged on ignored; other org unaffected.
- `processed` / `ignored` / `failed`; `processed_at`. `processed` + `ignored` here; `failed` + sanitized `error` in Chunk 6; `REPOSITORY_UNAVAILABLE` emitted when creating new work checks `GitHubAppClient::isRepositoryInstalled`, not inside DF-010. `GitHubAppClientAdapter::isRepositoryInstalled` requires `active` + repo id + `is_archived=false`. Revoked installation + repo archived + repo unavailable `REPOSITORY_UNAVAILABLE`. No DF-011.
- Verification `GitHubWebhookEventProcessorTest` + `ProcessGithubWebhookTest` + `GitHubAppClientAdapter` checks: push; wrong inst/repo; mismatch; name-only; bad SHA; renamed; archived; unarchived; transferred; metadata; created; suspended; unsuspended; deleted/revoked; cache; added; removed; replay; revoked; suspended; repo archived. Full Pint + PHPStan + Pest.

### Chunk 8 — full DF-010 gate + docs + PR `[x]` (local gate green; PR #6 opened)
- `vendor/bin/pint --test`; `phpstan`; `npx tsc`; `npm run build`; full Pest incl `WebhookDeduplicationTest`, SEC-05…07; migration rollback; `docker compose config -q`; `git diff --check`.
- `vendor/bin/pint --test`: **137 files**. PHPStan level 8: **no errors**. `npx tsc --noEmit`; build; compose; `git diff --check`: pass. `npm` output reports optional `fontaine` only, not a test failure.
- Full Pest: **130 passed / 591 assertions**. Previous full Pest at Chunk 7: 127 / 580. Added `GitHubAppClientAdapterStateTest`; duplicate contract correction; HMAC `state`. Chunk8 tests.
- Migration `migrate:fresh` → `migrate:rollback --step=2` → `migrate` on PostgreSQL 17: pass. `migrate:fresh` runs **8** migrations; rollback removes `outbox_messages` + `github_webhook_events`; re-migrate restores. No schema change in Chunks 7–8 beyond Chunks 1–5; no `migrate:rollback` on shared data.
- Docs marked DF-010 `[x]`; PR ordering; verification counts; rollback; no `docs/SECURITY.md` unless approved. No new `docs/SECURITY` wording required because `state` is signed + session + single-use and webhook requirements match.
- Contract reconciliation: `docs/API` duplicate `X-GitHub-Delivery` corrected: original event retained; no `ignored` second row; original status unchanged; no second dispatch. `state` contract corrected: HMAC-signed + session-bound + single-use + `hash_equals`.
- Secret test: invalid sig no event; payload + signature not logged/returned; exception messages sanitized; webhook secret / app key / GitHub private key / installation token not stored/returned; no `docs/SECURITY` edits. `SEC-05…07` + `WebhookDeduplicationTest`.
- PR scoped `feat(github): verified webhook intake, dedupe, outbox dispatch (DF-010)`; invariants I-2/I-4/I-7/I-11/I-14; note DF-011 deferred. Pushed `feat/DF-010-github-webhooks`. **PR #6 OPEN:** `https://github.com/fairulmuhammad/DeployFLow/pull/6`, base `main`, `mergeable=MERGEABLE`, `mergeStateStatus=BLOCKED`. **Dependency audit FAIL:** 2 Laravel advisories `PKSA-4hy6-m98j-dz9f` / CVE-2026-114508 + `PKSA-8qx3-n5y5-vvnd` / CVE-2025-27515; all other checks pass; no review recorded. Guzzle + HTTP dependencies updated (`guzzlehttp/guzzle` 8.6.4, promises 3.2.0, psr7 3.6.1); Dependency audit **7 → 2**. Only merge DF-010 after external advisory reconciliation + checks + review, then DF-011. Full standalone handoff: `notes.md`.

## NO-REDO / TOKEN RULES
Same `@breaking-down-tasks` rules: read once, reuse verified facts, one chunk at a time, targeted test before full gate, no polling/sleep, no repeated full scans, no new dependencies, no disabled tests, no secrets. For any failed check twice, change assumption/method/input/scope or stop.

## KNOWN ISSUES
- Callback `state` contract satisfied: session-bound + HMAC-signed + single-use + `hash_equals`; `docs/API.md` updated. `docs/SECURITY.md` already requires signed + single-use + session-bound; no `docs/SECURITY.md` edit needed.
- `docs/API` calls auth `auth` + `verified`, but current DF-009 install uses `auth` + `ensure.role`, callback `auth`; not DF-010 unless required.
- `app/Jobs`, `app/Domain/GitHub/Actions`, `app/Infrastructure/Queue` now contain `ProcessGithubWebhook`, `GitHubWebhookEventProcessor`, `OutboxRelay`, `RecordGitHubWebhookEvent`; no second dispatch.
- `GitHubAppClient` has no webhook verifier binding conflict; `WebhookVerifier` can be injected.
- Remote CI for DF-009 passed merge; DF-009 PR #5 merged.
