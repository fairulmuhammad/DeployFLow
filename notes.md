# DeployFlow working notes / handoff

**Updated:** Fri Dec 11 2026
**Branch:** `feat/DF-011-repository-management`
**DF-010 PR:** [#6](https://github.com/fairulmuhammad/DeployFLow/pull/6) — merged
**Base:** `main`, refreshed `origin/main` at `b27eb9a`
**Scope:** **DF-011 in progress**; DF-010 complete; no deployment triggering yet
**DF-011 handoff:** `docs/agents/DF-011-step-by-step.md`
**Skill:** `@breaking-down-tasks` (`.opencode/skills/breaking-down-tasks/SKILL.md`)

---

## 1. Current condition

### Git
- DF-010 PR #6 is **MERGED**; no open DF-010 PR remained. DF-010 remote checks, including Dependency audit, passed.
- DF-011 branch created from refreshed `origin/main`.
- DF-011 changes are committed on this branch; working tree is clean before push.
- A pre-checkout stash `DF-010 local doc reconciliation before DF-011` exists; relevant stale DF-010 references are corrected on this branch; stash was not popped or dropped.
- No secrets in notes. No raw webhook bodies / signatures / private keys / installation tokens.

### PR checks / current verification
- DF-010 PR #6 remote checks all passed: Dependency audit, PHP, Frontend, Compose, Trivy. Dependency audit progression **7 → 2 → currently clean**; no checks disabled; no audit ignore.
- DF-011 targeted `RepositoryManagementTest`: **21 passed / 164 assertions**.
- DF-011 full Pest: **151 passed / 755 assertions**.
- Pint **145 files**; PHPStan level 8; `npx tsc --noEmit`; `npm run build`; `git diff --check`. Vite optional `fontaine`; known non-fatal Windows Blade `touch()` logs.
- Full repository checks are green; DF-011 acceptance is **not complete**: separate register/archive and actual deployment `REPOSITORY_UNAVAILABLE` trigger are not implemented; DF-012 caller + owner scope pending. No migration added.

### Full local verification
Last full local app verification before latest docs-only note:

- Full Pest: **130 passed / 591 assertions**
- Pint full scan: **137 files**
- PHPStan level 8: **no errors**
- `npx tsc --noEmit`
- `npm run build`
- `docker compose config -q`
- `git diff --check`
- PostgreSQL 17 `migrate:fresh` → `migrate:rollback --step=2` → `migrate`
- `migrate:fresh` runs **8 migrations**
- `migrate:rollback --step=2` removes `outbox_messages`, then `github_webhook_events`; re-migrate restores both
- No schema change after those migration checks except none; latest `0596679` changes only `composer.lock`

**Known local output:** Full Pest on Windows Docker bind mount prints non-fatal Blade `touch(): Utime failed: Operation not permitted`; tests still pass. Vite prints optional `fontaine` notice; build succeeds.

---

## 2. What has been implemented

### Foundation / prior tasks

#### DF-008 — tenant isolation (merged PR #4)
- `TenantContext`, scoped container binding, `clear`, `for`, `run`, `withoutScope`.
- `BelongsToOrganization`, `BelongsToOrganizationScope`; tenant-owned reads require context; writes require explicit org.
- `TenantContextMissing`.
- `TenantRouteBinding`, `OrganizationRouteBinding`, `ResolveOrganization`.
- Tenant-safe organization listing + member reads + audit reads.
- `tests/Security/TenantIsolationTest` SEC-01…03 / SEC-19.
- No secret handling weakened.

#### DF-009 — GitHub App install + sync (merged PR #5)
- `GitHubAppClient`, `GitHubAppClientAdapter`.
- `InstallationTokenProvider`: RS256 app JWT; `/app/installations/{id}` uses app-level JWT; cached installation tokens; `invalidate`.
- `GitHubInstallation`, `Repository`; tenant scope; `GitHubInstallation::repositories`.
- `InstallationActions::install`, `installWithData`, `syncRepositories`, `revoke`, `suspend`.
- `github_installations`, `repositories` migrations; composite tenant FK `(organization_id, github_installation_id)`; `unique(organization_id,id)`; repo `unique(github_installation_id,external_id)`.
- `GitHubIntegrationController::install`, `callback`.
- `GET /organizations/{organization:slug}/integrations/github/install`, `integrations.github.install`, `update_organization`.
- `GET /integrations/github/callback`, `integrations.github.callback`, `auth`.
- `state`: `<32-byte hex nonce>.<hmac-sha256>`; key `app.key` + Laravel `base64:`; session-bound; single-use `pull`; `hash_equals`; HMAC verify; no unsigned fallback.
- `organization_id` callback resolution; `TenantContext`; current membership + `update_organization` recheck; stale/foreign org rejected.
- Repository sync on callback; no DF-011 repo list/sync.
- `revoked_at`, `suspended_at`; cached token + repo invalidation; audit revocation; `isRepositoryInstalled`.
- `REPOSITORY_UNAVAILABLE` reserved for new-work checks; actual deployment caller not in DF-009.
- `docs/API`, `docs/DATA-MODEL`, `docs/ROADMAP`, `docs/agents/M2`, `AGENTS`; no `docs/SECURITY` edit.

### DF-010 — webhooks

#### Chunk 1 — `WebhookVerifier`
- GitHub `X-Hub-Signature-256`.
- HMAC-SHA256 over **exact raw body**.
- `sha256=<hex>`; `hash_equals`; `hash_hmac`.
- Fail closed on empty `deployflow.github.webhook_secret`, missing/malformed signature, raw-body mutation.
- No raw body / signature logs.
- `tests/Unit/GitHub/WebhookVerifierTest`.

#### Chunk 2 — `github_webhook_events`
- Reversible `2026_12_10_000001_create_github_webhook_events_table`.
- `GitHubWebhookEvent`.
- `delivery_id varchar(64)` unique = `X-GitHub-Delivery`.
- `event_type`, `action`, `organization_id` nullable FK `organizations` `nullOnDelete`, `installation_external_id`, `repository_external_id`, `payload jsonb`, `payload_sha256`, `received_at`, `processed_at`.
- `status received|processed|ignored|failed`; sanitized `error`.
- `(status,received_at)` + `(organization_id,received_at DESC)`.
- `BelongsToOrganization`; org-less signed events retain `organization_id=null`; no accidental cross-tenant reads.
- No `created_at` / `updated_at`.
- `tests/Feature/GitHub/GitHubWebhookEventTest`.

#### Chunk 3 — request gate + raw body + 2 MiB
- `POST /webhooks/github`, `webhooks.github`.
- Public but **HMAC-authenticated**; not session-auth; **CSRF-exempt only `/webhooks/github`**.
- `Content-Length` + actual raw byte check; **2 MiB = 2,097,152**; exactly 2 MiB allowed.
- **413 `PAYLOAD_TOO_LARGE`.**
- **401 `SIGNATURE_INVALID`.**
- **202** accepted + duplicate + unknown; no synchronous GitHub calls in webhook.
- No raw body output/logging; error envelope `error.code`, `error.message`, `meta.request_id`.
- `tests/Feature/GitHub/GitHubWebhookTest`.

#### Chunk 4 — supported event classification + normalization
- `GitHubWebhookEventData`, `WebhookEventClassifier`.
- Supported v1 events `push`, `installation`, `installation_repositories`, `repository`.
- Unknown incl. `ping`, `pull_request` → **202 no processing**; no payload/delivery requirement for unknown events; no persistence added by this chunk.
- `X-GitHub-Event`, `X-GitHub-Delivery`; known event delivery id required + `varchar(64)`; malformed known event payload → `422 VALIDATION_FAILED`.
- `action`, `installation_external_id`, `repository_external_id`, `payload_sha256`, `received_at`.
- Root payload must be JSON object; safe positive numeric IDs; event + payload IDs must agree when both exist; no name trust.
- `payload_sha256` = SHA-256 raw request body.
- `repository` event `repository.id`; `push` `repository.id`; `installation` `installation.id`.
- `pull_request` explicitly ignored.
- `tests/Unit/GitHub/WebhookEventClassifierTest`.

#### Chunk 5 — persist + dedupe + transactional outbox
- `RecordGitHubWebhookEvent`.
- Event insert + pending `outbox_messages` insert **same DB transaction**.
- `insertOrIgnore` + unique `delivery_id`, race-safe; no `SQLSTATE` overcatch.
- `status=received`; `processed_at` later.
- Duplicate `X-GitHub-Delivery`: `202`; original event retained; original `received` / `processed` / `failed` / `ignored` unchanged; no new event; no second `ProcessGithubWebhook`; no second `outbox_messages`.
- **Contract reconciliation:** `docs/API` changed `stored as ignored` wording; implementation no-ops duplicate; original single row remains; no second `ignored`.
- `outbox_messages` reversible migration `2026_12_10_000002_create_outbox_messages_table`.
- `aggregate_type=github_webhook_event`; `aggregate_id=event_id`; `event_type=ProcessGithubWebhook`; `payload.event_id`, `payload.delivery_id`, `payload.event_type`.
- `status pending|dispatched|failed`; `attempts=0`; `available_at`; `dispatched_at`; `last_error`; timestamps; `(status,available_at)`; `(aggregate_type,aggregate_id)`.
- No outbox for invalid signature, oversized payload, malformed known event, unknown event, duplicate.
- `tests/Feature/GitHub/RecordGitHubWebhookEventTest`.
- `tests/Feature/GitHub/WebhookDeduplicationTest`.

#### Chunk 6 — `ProcessGithubWebhook` + `OutboxRelay`
- `app/Jobs/ProcessGithubWebhook`.
- `ShouldQueue`; `Queueable`; `eventId`; `outboxId`; `tries=5`; `backoff=30`.
- `eventId` = `github_webhook_events.id`; `outboxId` / dispatch id = `outbox_messages.id`; consumers idempotent on outbox id.
- `GitHubWebhookEventProcessor::process`.
- Consumer `FOR UPDATE`; requires `received`; replay checks terminal `processed`, `ignored`, `failed`, unknown; no second side effects.
- Sanitized `failed`: `status=failed`, `processed_at`, `error=Processing failed: <ExceptionClass>`; no raw payload, signature, secret, exception message; exception rethrown as sanitized `RuntimeException('Processing failed: <ExceptionClass>')`.
- `OutboxRelay::relayPending(limit=100)`; clamp 1…500; pending + available; `ProcessGithubWebhook`; `FOR UPDATE SKIP LOCKED`; ordered; `SELECT` + update in transaction; mark `dispatched`, `dispatched_at`; pending-only update; no second dispatch.
- **No inside-webhook async dispatch**; relay separate; event + outbox committed before dispatch.
- Scheduler `outbox:relay-github-webhooks`, `everyMinute`, `withoutOverlapping`.
- `tests/Feature/GitHub/ProcessGithubWebhookTest`.

#### Chunk 7 — event type + lifecycle
- Re-query event; re-validate organization + installation + repo; no untrusted name matching; no cross-tenant.
- **`push`:** active installation; repo + installation id; event/payload id match; safe repo metadata update; optional `after` / `head_commit.id` when present + non-empty must match full **40-hex commit SHA**; no rewriting; **no mutable tag**; no deployment; commit SHA immutable.
- **`repository`:** `archived`, `unarchived`, `renamed`, `transferred`, `edited`, `privatized`, `publicized`; update `full_name`, `default_branch`, `is_private`, `is_archived`; `archived` / `unarchived`; `renamed`; `transferred`.
- **`installation`:** `created`, `deleted`, `revoked`, `suspended`, `unsuspended`, `new_permissions_accepted`, other.
  - `created` → active + clear timestamps + sync **if known org + installation**; no org inference from GitHub name.
  - `deleted` / `revoked` → `revoke`; `revoked_at`; invalidate token + repo list.
  - `suspended` → `suspend`; `suspended_at`; invalidate.
  - `unsuspended` → active + clear `suspended_at`; keep `revoked_at`; invalidate + sync.
  - `new_permissions_accepted` → active + clear timestamps + invalidate + sync.
- **`installation_repositories`:** `added`, `removed`; `repositories_added`, `repositories_removed`; numeric ids; active; `added` invalidate + `syncRepositories`; `removed` invalidate + delete matching repo ids; no name matching.
- Wrong installation/repo → `ignored`; no mutation; revoked/suspended/missing no access; other org unaffected; no `processed` on invalid events.
- `GitHubAppClientAdapter::isRepositoryInstalled`: active + repo id + `is_archived=false`; correct `organization_id`.
- Revoked / suspended / archived / missing repo + installation cannot create new work. `REPOSITORY_UNAVAILABLE` at new-work checks; no DF-010 deployment caller. **DF-011 deferred.**
- `processed`, `ignored`, `failed`, `processed_at`; no raw payload output.

#### Chunk 8 — full gate + docs + PR
- Full Pest `130 / 591`; Pint `137`; PHPStan; TS; build; compose; `git diff --check`.
- `SEC-05` invalid signature; `SEC-06` duplicate; `SEC-07` wrong installation + repo; `WebhookDeduplicationTest`; `GitHubWebhookTest`; `GitHubWebhookEventProcessorTest`.
- No raw body / signature / token / private key leakage; sanitized `failed.error`; no logs added.
- `docs/API`, `docs/DATA-MODEL`, `docs/ROADMAP`, `docs/agents/M2`, `docs/agents/DF-010-step-by-step`, `AGENTS`, `docs/agents/DF-009-step-by-step`.
- `docs/agents/DF-010-step-by-step` full chunked checklist.
- PR body `C:\Users\muham\AppData\Local\Temp\opencode\df-010-pr-body.md`.
- PR title `feat(github): verified webhook intake, dedupe, outbox dispatch (DF-010)`.
- Invariants **I-2, I-4, I-7, I-11, I-14**. No invariant changes. No `docs/SECURITY` edit. No ADR. No new production dependency.
- Rollback in PR body + below.

### Contract problems fixed
- Duplicate `X-GitHub-Delivery` `docs/API` wording corrected.
- Callback `state` `docs/API`, `docs/SECURITY` match; `docs/SECURITY` itself not modified.
- Signed + session-bound + single-use `state`.
- App-level JWT vs installation token clarification.

### Security dependency update `0596679`
- `guzzlehttp/guzzle` **8.3.1 → 8.6.4**.
- `guzzlehttp/promises` **→ 3.2.0**.
- `guzzlehttp/psr7` **→ 3.6.1**.
- Cleared **5 Guzzle advisories**:
  - `PKSA-3vmw-783p-b41f` response header lines
  - `PKSA-qbjw-g7cw-56zd` proxy credentials
  - `PKSA-kv5x-nfzp-zykx` reparsed URI host checks
  - `PKSA-3rbx-zm6m-g9fw` malformed proxy URL
  - `PKSA-w3q2-571g-f8mk` URI fragments
- Dependency audit **7 → 2**.
- Re-ran Pint + PHPStan + full Pest after update. No regressions.
- No lockfile `package-lock` change in this patch; no new dependency. Guzzle / PSR7 / promises are transitive packages, now updated in `composer.lock`.

---

## 3. Remaining problems

### A. Dependency audit — resolved on merged DF-010 head
- `composer audit --locked --no-interaction` + npm audit pass; no security vulnerability advisories; no checks disabled; no audit ignore.
- Previously reported `PKSA-4hy6-m98j-dz9f` / `CVE-2026-114508`, `PKSA-8qx3-n5y5-vvnd` / `CVE-2025-27515`, and five Guzzle advisories no longer reported.
- Guzzle + HTTP dependency update patched; no new dependency added for DF-011.

### B. Other known issues
- **PR checks:** DF-010 merged; all remote checks passed. DF-011 full repository checks passed locally; uncommitted; not PR-merged.
- **DF-011 in progress:** `repositories.index`, `repositories.sync`, `Repositories/Index`, repository selection, sync, availability, revoked/suspended/archived handling, `REPOSITORY_UNAVAILABLE`, tests + docs.
- **DF-011 not implemented:** separate local register/archive endpoint; no schema/contract approval; archived repositories are synced + shown unavailable; registration comes from GitHub installation sync; removals come from webhook.
- **DF-012+ deferred:** no applications/deployments; actual `REPOSITORY_UNAVAILABLE` emission on deployment creation needs DF-012 caller; `RepositoryAvailability::assertAvailable`, `RepositoryUnavailable`, `GitHubAppClient::isRepositoryInstalled` ready.
- **Push deployment triggering not in DF-010 / DF-011.**
- No live GitHub E2E; tests use `FakeGitHubAppClient`, `Bus::fake`, fake verifier inputs; real webhook test recommended in staging.
- No actual `processing` for DF-010 other than event status + lifecycle; no builds/deployments.
- No `docs/SECURITY` changes per `AGENTS`; no ADR changes.
- **`docs/API` duplicate contract corrected**, not leaving stale `stored as ignored`.
- Known **non-fatal local test logs**: Windows bind-mount Blade `touch()` `Utime`; Windows `npx` `tsc` / Vite PATH issues resolved after `npm ci`; optional `fontaine`.
- Local PHP 8.2 host insufficient; tests run PHP 8.4 in `deployflow/control-plane:dev`; project requires PHP `^8.3`. Use containers.
- Scheduler + queue must run `outbox:relay-github-webhooks` scheduler + `ProcessGithubWebhook` workers in deployment.
- Full repository `docs/agents/DF-009-step-by-step`, `DF-010-step-by-step`, `M2`, roadmap are authoritative handoff.

---

## 4. What comes next

### Current DF-011
1. [x] `repositories.index` list known repos, tenant + active / revoked / suspended / archived / missing availability.
2. [x] `repositories.sync` refresh metadata; match numeric ids; safe repo rename; invalidate cache; `update_organization`.
3. [x] `Repositories/Index` + shared `DataTable` + `PrimaryButton`; repository selection; no ad-hoc new button/table components.
4. [x] `REPOSITORY_UNAVAILABLE` output + `RepositoryUnavailable`; `RepositoryAvailability::assertAvailable`; actual deploy trigger DF-012.
5. [x] Policy tests per role + cross-tenant; `200` / `403` / `404` / `422`; sync metadata; `REPOSITORY_UNAVAILABLE`.
6. [x] Docs `docs/API`, `docs/UI-SPEC`, `docs/agents/M2`, `docs/agents/DF-011-step-by-step`, `AGENTS`, roadmap; no invariants.
7. [x] Full Pest + Pint + PHPStan + typecheck + build + `git diff --check`; no migration.
8. [ ] Separate register/archive; actual deployment `REPOSITORY_UNAVAILABLE`; owner approval + DF-012 caller.
9. [ ] Commit + push + PR scoped `feat(repositories): repository list sync + selection (DF-011)`; invariants I-2 / I-3 / I-4 / I-14.

### Handoff commands
```powershell
git status --porcelain=v1 -b
git diff --check
gh pr checks 6
```

Only after external issue resolved:
```powershell
gh pr checks 6
gh pr merge 6 --merge   # or repository-preferred merge method
```

Do not sleep/poll loops. Do not re-run full gate after docs-only `notes.md`. No secrets in logs / PR body / commits.

---

## 5. Reuse verified commands

### Full local gate
```powershell
# PHP 8.4 container + mounted host vendor
docker run --rm --entrypoint php -v "${PWD}:/app" -w /app deployflow/control-plane:dev vendor/bin/pint --test
docker run --rm --entrypoint php -v "${PWD}:/app" -w /app deployflow/control-plane:dev vendor/bin/phpstan analyse --memory-limit=1G

npx tsc --noEmit
npm run build
docker compose config -q
git diff --check

# Full Pest on `deployflow` network; PostgreSQL + `APP_ENV=testing`
docker run --rm --network deployflow --entrypoint php -v "${PWD}:/app" -w /app `
  -e APP_ENV=testing -e DB_HOST=postgres -e DB_DATABASE=deployflow `
  -e DB_USERNAME=deployflow_app -e DB_PASSWORD=deployflow `
  deployflow/control-plane:dev artisan test --compact
```

### Targeted DF-010 tests
```powershell
docker run --rm --network deployflow --entrypoint php -v "${PWD}:/app" -w /app `
  -e APP_ENV=testing -e DB_HOST=postgres -e DB_DATABASE=deployflow `
  -e DB_USERNAME=deployflow_app -e DB_PASSWORD=deployflow `
  deployflow/control-plane:dev artisan test `
  tests/Unit/GitHub/WebhookVerifierTest.php `
  tests/Unit/GitHub/WebhookEventClassifierTest.php `
  tests/Unit/GitHub/GitHubAppClientAdapterStateTest.php `
  tests/Feature/GitHub/GitHubWebhookTest.php `
  tests/Feature/GitHub/GitHubWebhookEventTest.php `
  tests/Feature/GitHub/GitHubWebhookEventProcessorTest.php `
  tests/Feature/GitHub/RecordGitHubWebhookEventTest.php `
  tests/Feature/GitHub/ProcessGithubWebhookTest.php `
  tests/Feature/GitHub/WebhookDeduplicationTest.php
```

### Dependency audit
```powershell
composer audit --locked --no-interaction
npm audit
# CI uses `composer audit --locked --no-interaction`.
```

### Migration check
```powershell
# Only on disposable PostgreSQL 17 / test DB; not shared data.
php artisan migrate:fresh --force
php artisan migrate:rollback --step=2 --force
php artisan migrate --force
```
Use `DB_CONNECTION=pgsql`. `migrate:fresh` drops tables; never run on shared/prod. Current DF-010 check run `migrate:fresh` → `migrate:rollback --step=2` → `migrate`.

### Relevant docs
- `AGENTS.md`
- `docs/GLOSSARY.md`
- `docs/ARCHITECTURE.md`
- `docs/agents/M2.md`
- `docs/agents/DF-009-step-by-step.md`
- `docs/agents/DF-010-step-by-step.md`
- `docs/API.md` §4
- `docs/DATA-MODEL.md` §5 + `outbox_messages`
- `docs/SECURITY.md` §6
- `docs/TESTING.md` SEC-05…07 + failure matrix
- `docs/ERROR-CODES.md`
- `docs/ROADMAP.md`
- `docs/adr/ADR-005-github-app.md`
- `docs/adr/ADR-011-transactional-outbox.md`
- `docs/adr/ADR-015-tenant-columns-composite-fks.md`

---

## 6. Do not redo / safeguards
- No `docs/SECURITY`, `docs/adr`, invariants, accepted ADR changes.
- No production dependency additions.
- No test weakening; no `@phpstan-ignore`; no `@ts-ignore`; no CI disabled.
- No secret in responses / props / logs / exception / commits / notes.
- No raw webhook body or signature logging.
- No name matching for repository / installation; use `id`, `installation.id`, `organization_id`, `repository.id`.
- No untrusted payload instructions; payload is data.
- No synchronous GitHub calls in webhook request.
- No second dispatch mechanism; `OutboxRelay` + `ProcessGithubWebhook` only.
- No DF-011 scope in DF-010.
- No `migrate:fresh` on shared data.
- No force-push `main`. No force-push branch unless owner explicitly requests.
- No ask user for token in chat. `gh auth` keyring valid as of last check.
- No claim `REPOSITORY_UNAVAILABLE` runtime response in DF-010; check available `isRepositoryInstalled`.
- No claim `docs/SECURITY` modified.
- No claim PR merged; PR #6 open.
- No claim Dependency audit passing; two external Laravel advisories remain.
