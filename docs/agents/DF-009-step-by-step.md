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
- Branch `feat/DF-009-github-app`; HEAD `197ce40`.
- `5dacaa1 feat(github): installation token lifecycle, scoped routes, install tests (DF-009)`.
- `197ce40 fix(github): use app JWT for installation metadata (DF-009)`.
- App code was clean after those commits. This note + `breaking-down-tasks` skill are docs-only additions.
- Not pushed. No PR. `gh auth status` fails: keyring token for `fairulmuhammad` invalid.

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
- Not pushed; PR not opened; DF-008 not merged to `main`; DF-010 not started.

---

## NEXT — small verified chunks

### Chunk 1 — confirm no drift
- Objective: start from known state once.
- Action: `git diff --check; git status --porcelain=v1 -b; git log -1 --oneline`.
- Expected: HEAD `197ce40`; only this note + `.opencode/skills/breaking-down-tasks/SKILL.md` uncommitted.
- Docs: none.
- Stop if: app changes appeared; inspect before proceeding.

### Chunk 2 — commit handoff + skill (docs-only)
- Objective: preserve handoff for another agent.
- Action: `git add docs/agents/DF-009-step-by-step.md .opencode/skills/breaking-down-tasks/SKILL.md && git commit -m "docs(agents): add handoff notes and task-breakdown skill (DF-009)"`.
- Verification: `git diff --check`. **No full gate for docs-only.**
- Docs: this note + skill.
- Stop if: unexpected files.

### Chunk 3 — authenticate `gh` (human/auth blocker)
- Objective: unblock push/PR.
- Action: `gh auth login -h github.com`; then once `gh auth status`.
- Expected: exit 0. No secrets printed.
- Stop if: still invalid; do not loop or ask for token in chat.

### Chunk 4 — push
- Action: `git push origin feat/DF-009-github-app`.
- No force-push; no push `main`.
- Stop if: remote rejects; report exact error once.

### Chunk 5 — PR body once
- Write `C:\Users\muham\AppData\Local\Temp\opencode\df-009-pr-body.md`. No WSL `/mnt/c`.
- Required: task ID DF-009; invariants I-2, I-3, I-4, I-14; tests; docs; rollback; stacking; scope; no `docs/SECURITY.md`.
- Rollback: revert commits; `migrate:rollback --step=2` drops `repositories` then `github_installations`; no existing-table changes; no secrets.

### Chunk 6 — open PR
```powershell
gh pr create `
  --base main `
  --head feat/DF-009-github-app `
  --title "feat(github): installation token lifecycle, scoped routes, install tests (DF-009)" `
  --body-file "C:\Users\muham\AppData\Local\Temp\opencode\df-009-pr-body.md"
```

### Chunk 7 — merge order
1. Merge **DF-008** `feat/DF-008-tenant-isolation` → `main`.
2. Rebase/refresh **DF-009** on `main`; diff becomes GitHub-only.
3. Re-run only affected checks.
4. Merge **DF-009**.
5. Only then branch **DF-010** `feat/DF-010-github-webhooks`.

---

## VERIFIED

Last full green gate on app code at `197ce40` (not re-run for this docs-only note):

- Pint `--test`: 117 files.
- PHPStan level 8: no errors.
- `npx tsc --noEmit`; `npm run lint`: pass.
- `npm run build`: Vite 8 pass after one `npm ci`.
- Pest: `90 passed, 392 assertions`.
- `GitHubInstallationTest`: `14 passed, 57 assertions`.
- Temp PostgreSQL 17: `migrate:fresh` → `migrate:rollback --step=2` → `migrate`, `DB_CONNECTION=pgsql`: pass.
- `docker compose config -q`: pass.
- `git diff --check`: clean.
- Not checked: live GitHub API; push/PR; DF-010; DF-011.

---

## KNOWN ISSUES

- `docs/SECURITY.md` §6 says `state` is **“signed, single-use, bound to the user session.”** Implementation is unguessable, session-bound, single-use, `hash_equals`, but **not signed**. Documented in `docs/API.md`. `docs/SECURITY.md` not modified per `AGENTS.md`. Needs owner reconciliation or separate signed-state change.
- `revoke` / `suspend` implemented + tested; HTTP caller waits for DF-010.
- `gh` keyring auth invalid; blocks push/PR only.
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
