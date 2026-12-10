# DF-009 handoff + step-by-step next steps

**Use skill:** `@breaking-down-tasks` (`.opencode/skills/breaking-down-tasks/SKILL.md`).  
**Goal:** finish DF-009 only, in small verified chunks; save tokens by reusing verified facts.  
**Step 2 already resolved:** defer `repositories.index` / `repositories.sync` / `Repositories/Index` to **DF-011**; do not add them in DF-009.

## READ FIRST
`AGENTS.md` → `docs/GLOSSARY.md` → `docs/ARCHITECTURE.md` → `docs/agents/M2.md` → `docs/API.md` §4 → `docs/DATA-MODEL.md` §5 → `docs/SECURITY.md` §6 → ADR-005.  
Then read this note. Do not re-read/re-call tools for facts already marked verified unless state changed.

---

## IMPLEMENTED `[x]`

### Branch / commits
- Branch `feat/DF-009-github-app`.
- App code HEAD `197ce40`.
- `5dacaa1 feat(github): installation token lifecycle, scoped routes, install tests (DF-009)`.
- `197ce40 fix(github): use app JWT for installation metadata (DF-009)`.
- `5fafe3d docs(agents): add handoff notes and task-breakdown skill (DF-009)`.
- App code was clean after app commits. Handoff + `breaking-down-tasks` skill are docs-only.
- **Pushed** `feat/DF-009-github-app`; `gh auth status` passes (`fairulmuhammad`, `repo`).
- **PR #5 OPEN:** `https://github.com/fairulmuhammad/DeployFLow/pull/5`, base `main`, head `feat/DF-009-github-app`, title `feat(github): installation token lifecycle, scoped routes, install tests (DF-009)`.
- PR `mergeable=MERGEABLE`; `mergeStateStatus=BLOCKED`; CI checks pending at last check; no review recorded. Inspect checks once when ready; no sleep/poll loops.
- PR body: `C:\Users\muham\AppData\Local\Temp\opencode\df-009-pr-body.md`.

### DF-008 (present on branch)
- `TenantContext`, `BelongsToOrganization`, `BelongsToOrganizationScope`, tenant route binding.
- `TenantContext::for(...)` for callback.
- `tests/Security/TenantIsolationTest` SEC-01…03 / SEC-19.
- `organizations.destroy` → `archive_organization`; `useTenant()` restored.

### DF-009
- `GitHubAppClient` + `GitHubAppClientAdapter`.
- `InstallationTokenProvider`: app-level RS256 JWT; app JWT for `/app/installations/{id}`; cached installation token; `invalidate`.
- `InstallationActions`: `install`, `installWithData`, `syncRepositories`, `revoke`, `suspend`.
- `GET /organizations/{organization:slug}/integrations/github/install` `integrations.github.install`, `update_organization`.
- `GET /integrations/github/callback` `integrations.github.callback`, `auth`.
- `state`: 32 random bytes; session-bound; `pull()` single-use; `hash_equals`; **not signed**.
- Callback starts `TenantContext`; rechecks membership + `update_organization`; stale/foreign org → `Organization context lost`.
- No token / private key / Bearer exposure; app private key from mounted secret; key/token never persisted in DB.
- `github_installations` + `repositories` migrations; `unique(organization_id,id)`; composite FK `(organization_id,github_installation_id)`; `unique(github_installation_id,external_id)`; reversible.
- `GitHubInstallation` explicit table `github_installations`; `BelongsToOrganization`; `revoked_at` / `suspended_at` fillable + datetime casts.
- `Repository` `BelongsToOrganization`.
- `GitHubInstallation::repositories()` FK `github_installation_id`.
- `GitHubAppClient` bound in `AppServiceProvider`.
- Revocation/suspension: transaction; after commit `invalidate` token cache + repo cache; `revoked_at` / `suspended_at`; revocation audit `github_installation.revoked`.
- `tests/Feature/GitHub/GitHubInstallationTest` 14 tests / 57 assertions; `tests/Support/FakeGitHubAppClient`; no network.
- `organizations.destroy` permission fix included.

### Docs updated
`AGENTS.md`, `docs/API.md`, `docs/DATA-MODEL.md`, `docs/ROADMAP.md`, `docs/agents/M2.md`, this note. No `docs/SECURITY.md`, ADR, or invariant changes.

---

## NOT IMPLEMENTED / DEFERRED `[ ]`

- **DF-010** webhooks: raw-body HMAC; 2 MiB; `X-GitHub-Event`; `X-GitHub-Delivery`; `X-Hub-Signature-256`; `github_webhook_events`; dedupe; persist-then-ack 202; outbox; `ProcessGithubWebhook`; installation/repository lifecycle; SEC-05…07. `revoke`/`suspend` have no HTTP caller yet.
- **DF-011** repository management UI/actions: `repositories.index`; `repositories.sync`; repo list/selection; `Repositories/Index`; register/archive; revoked handling; `REPOSITORY_UNAVAILABLE`. `syncRepositories()` stays because callback uses it.
- No live GitHub E2E; tests use `FakeGitHubAppClient`.
- `docs/SECURITY.md` wording not changed.
- **DF-008 PR #4 merged to `main`.** DF-009 branch contains `53cea90 Merge branch 'main' into feat/DF-009-github-app`; DF-010 not started.

---

## NEXT — small verified chunks

### Chunk 1 — confirm no drift `[x]`
- Verified read-only status + `git diff --check`. No unexpected app changes.
- Recommended starting point was HEAD `197ce40`; docs commits followed.

### Chunk 2 — commit handoff + skill (docs-only) `[x]`
- `5fafe3d docs(agents): add handoff notes and task-breakdown skill (DF-009)`.
- Committed `docs/agents/DF-009-step-by-step.md`, `docs/agents/M2.md`, `.opencode/skills/breaking-down-tasks/SKILL.md`.
- **No full gate for docs-only.**

### Chunk 3 — authenticate `gh` `[x]`
- `gh auth status` passes; account `fairulmuhammad`; `repo`, `workflow`, `read:org`, `gist`. No secrets printed.

### Chunk 4 — push `[x]`
- Pushed `origin/feat/DF-009-github-app`. No force-push; no push `main`.
- Local/remote branch match at last check.

### Chunk 5 — PR body once `[x]`
- Wrote `C:\Users\muham\AppData\Local\Temp\opencode\df-009-pr-body.md`. No WSL `/mnt/c`.
- Included DF-009; I-1/I-2/I-3/I-4/I-14; tests; docs; rollback; stacking; scope; no `docs/SECURITY.md`.

### Chunk 6 — open PR `[x]`
- Created **PR #5**: `https://github.com/fairulmuhammad/DeployFLow/pull/5`.
- Base `main`; head `feat/DF-009-github-app`; not draft.
- `mergeable=MERGEABLE`; `mergeStateStatus=BLOCKED`; CI pending; no review recorded.

### Chunk 7 — merge order `[ ]` **next**
1. `[x]` **DF-008** `feat/DF-008-tenant-isolation` PR #4 merged → `main`.
2. `[x]` **DF-009** PR #5 refreshed from `main`; `53cea90` merge commit present.
3. `[ ]` Re-run only affected checks; inspect CI once (no sleep/poll loops). **Currently:** security checks were failing; patched; CI pending.
4. `[ ]` Merge **DF-009** PR #5 after CI + review.
5. `[ ]` Only then branch **DF-010** `feat/DF-010-github-webhooks`.

---

## VERIFIED

Last full green local gate; re-run after Laravel/Carbon + `ws` security patch:

- Pint `--test`: 117 files.
- PHPStan level 8: no errors.
- `npx tsc --noEmit`; `npm run lint`: pass.
- `npm run build`: Vite 8 pass after one `npm ci`.
- Pest: `90 passed, 392 assertions`.
- `GitHubInstallationTest`: `14 passed, 57 assertions`.
- Temp PostgreSQL 17: `migrate:fresh` → `migrate:rollback --step=2` → `migrate`, `DB_CONNECTION=pgsql`: pass.
- `docker compose config -q`: pass.
- `git diff --check`: clean.
- Push/PR checked: `gh auth status`; pushed; PR #5 opened; `mergeable=MERGEABLE`; `mergeStateStatus=BLOCKED`; CI pending at last check.
- Not checked: live GitHub API E2E; DF-010; DF-011.

---

## SECURITY DEPENDENCY PATCH `[x]` (implemented + pushed; CI pending)
- `composer.lock`: `laravel/framework` v13.40.0 → v13.46.0; `nesbot/carbon` 3.15.1 → 3.15.2. Clears **18 Composer advisories** including CVE-2026-142610 + Carbon CVE-2026-141398 / CVE-2026-140253.
- `package-lock.json`: `ws` 8.22.1 → 8.23.2. Clears CVE-2026-140009.
- `AGENTS.md` stack note Laravel 13.40 → 13.46. No production dependency added; no check disabled. Patch pushed as `fix(security): update vulnerable dependencies (DF-009)`.
- Local re-run green: `composer audit`, `npm audit`, Pint, PHPStan, `npx tsc`, build, full Pest **90 / 392**, `GitHubInstallationTest` **14 / 57**. Full Pest on Windows bind mount prints non-fatal Blade `touch()` logs; tests still pass; CI Linux checks are authoritative.
- Next: inspect **Security / Dependency audit** + **Security / Trivy filesystem scan** once. Then continue Chunk 7. No full gate re-run after docs-only updates.

## KNOWN ISSUES

- `docs/SECURITY.md` §6 says `state` is **“signed, single-use, bound to the user session.”** Implementation is unguessable, session-bound, single-use, `hash_equals`, but **not signed**. Documented in `docs/API.md`. `docs/SECURITY.md` not modified per `AGENTS.md`. Needs owner reconciliation or separate signed-state change.
- `revoke` / `suspend` implemented + tested; HTTP caller waits for DF-010.
- PR #5 merge blocked until CI passes + review requirements satisfied. DF-008 merge ordering satisfied.
- `docs/SECURITY.md`, `docs/adr/`, ADRs, invariants: off-limits without explicit owner approval.

---

## NO-REDO / TOKEN RULES

- No repeated `git status`, `git log`, `gh auth status`, `docker ps`, `npm ci`, `composer install`, full-suite runs, full-file re-reads without changed state.
- No full gate after docs-only edits.
- No sleep/poll loops.
- Reuse exact commands below; one command per chunk; targeted test before full gate.
- No new dependencies; no DF-011 in DF-009; no `docs/SECURITY.md` edits; no secrets in notes/logs/commits.
- `@breaking-down-tasks` for splitting; don’t reload it.

## REUSE COMMANDS (code changes only)

```powershell
# PHP 8.4 container + host vendor
docker run --rm --entrypoint php -v "${PWD}:/app" -w /app deployflow/control-plane:dev vendor/bin/pint --test
docker run --rm --entrypoint php -v "${PWD}:/app" -w /app deployflow/control-plane:dev vendor/bin/phpstan analyse --memory-limit=1G

# TS
npx tsc --noEmit
npm run lint
npm run build

# Full Pest (no secret output; phpunit uses pgsql; APP_ENV=testing required)
$dbPassword = docker exec deployflow-app-1 sh -c 'printf "%s" "$DB_PASSWORD"'
docker run --rm --network deployflow --entrypoint php -v "${PWD}:/app" -w /app `
  -e APP_ENV=testing -e DB_HOST=postgres -e DB_DATABASE=deployflow `
  -e DB_USERNAME=deployflow_app -e DB_PASSWORD=$dbPassword `
  deployflow/control-plane:dev artisan test

# Targeted GitHub
$dbPassword = docker exec deployflow-app-1 sh -c 'printf "%s" "$DB_PASSWORD"'
docker run --rm --network deployflow --entrypoint php -v "${PWD}:/app" -w /app `
  -e APP_ENV=testing -e DB_HOST=postgres -e DB_DATABASE=deployflow `
  -e DB_USERNAME=deployflow_app -e DB_PASSWORD=$dbPassword `
  deployflow/control-plane:dev artisan test tests/Feature/GitHub/GitHubInstallationTest.php

docker compose config -q
```

Temp PostgreSQL migration check uses image `postgres:17-alpine`, `DB_CONNECTION=pgsql`, random unprinted password, `migrate:fresh --force`, `migrate:rollback --step=2 --force`, `migrate --force`, then `docker rm -f deployflow-migration-test`. Not `migrate:fresh` on dev DB.
