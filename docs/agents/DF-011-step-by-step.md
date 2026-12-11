# DF-011 — repository management

**Branch:** `feat/DF-011-repository-management`
**Base:** refreshed `origin/main` after DF-010 PR #6 merged (`b27eb9a`)
**Scope:** DF-011 repository listing, sync, selection, availability, revoked/suspended/archived handling. No secrets. No new production dependency. No schema change. No `docs/SECURITY` / `docs/adr` / invariant changes.

## Read first
`AGENTS.md` → `docs/GLOSSARY.md` → `docs/ARCHITECTURE.md` → `docs/agents/M2.md` → `docs/TASKS.md` DF-011 → `docs/API.md` §4 → `docs/DATA-MODEL.md` §5 → `docs/UI-SPEC.md` §5.12 + shared components → `docs/ERROR-CODES.md` `REPOSITORY_UNAVAILABLE` → ADR-005 + ADR-015.

## Requirements / contracts
- Tenant-scoped repository list + sync; explicit `organization_id`; current membership + `RepositoryPolicy`.
- Roles: viewer+ list; owner/admin `update_organization` sync. Wrong role `403`; other tenant `404`; invalid `github_installation_id` `422`; page `200`.
- `repositories.index`, `repositories.sync`, `Repositories/Index`; no controller business logic; no secrets in props / logs / responses.
- Sync active installations only. Optional `github_installation_id`. Revoked / suspended / unselected installations not called. Invalidate `github_installation_token_*` + `github_installation_*_repositories`.
- Match numeric `external_id` per `github_installation_id`, not names. Safe `full_name` rename. Refresh `default_branch`, `is_private`, `is_archived`, `full_name`. IDs validated; no cross-tenant ids.
- List repositories from revoked / suspended / inactive / missing installations + archived repositories; mark unavailable. `available=false`, `failure_code=REPOSITORY_UNAVAILABLE`, `unavailable_reason`.
- `RepositoryAvailability::assertAvailable()` throws `RepositoryUnavailable`; render `REPOSITORY_UNAVAILABLE`, HTTP 422, safe reason. `GitHubAppClient::isRepositoryInstalled()` requires active + numeric repo id + `is_archived=false` + current organization. Actual deployment creation caller is DF-012.
- No separate local register / archive endpoint in DF-011. Registration comes from GitHub installation sync; archived repositories remain listed + unavailable; repo removal is handled by webhook `installation_repositories removed`.
- No DF-012 scope.

## IMPLEMENTED `[x]`
### Chunk 1 — repository policy + safe repository listing
- `app/Domain/GitHub/Policies/RepositoryPolicy`: `viewAny`, `sync`.
- `RepositoryPolicy` registered in `AppServiceProvider`.
- `RepositorySummary` safe DTO.
- `ListRepositories` tenant query, eager `installation`, ordered full name, availability fields.
- `RepositoryAvailability`: `available`, `REPOSITORY_UNAVAILABLE`, `unavailable_reason`; `isAvailable`, `assertAvailable`.
- `RepositoryUnavailable` safe `REPOSITORY_UNAVAILABLE`, `reason`.
- `GET /organizations/{organization:slug}/repositories` `repositories.index`.
- Controller membership check; avoids `EnsureRole` 403 for other-tenant; returns `404` when user belongs to another organization and target organization has no current membership; `403` for non-member / wrong role.
- Verification `RepositoryManagementTest` list + archived + revoked + suspended + policy + cross-tenant + secrets.

### Chunk 2 — sync metadata + invalidation
- `SyncRepositories`: active installations only; optional `github_installation_id`; organization filter; invalidate caches; sync via `InstallationActions::syncRepositories`; re-list.
- `InstallationActions::syncRepositories` reused; numeric `external_id`; `updateOrCreate` matching `(github_installation_id, external_id)`; update `full_name`, `default_branch`, `is_private`, `is_archived`.
- `POST /organizations/{organization:slug}/repositories/sync` `repositories.sync`.
- Optional `github_installation_id` `nullable|uuid`.
- Verification rename, numeric id vs name, metadata, cache, revoked/suspended, selected installation, `422`, per-role, other-tenant.

### Chunk 3 — repository selection UI + docs
- `resources/js/Pages/Repositories/Index.tsx`: search, only-available filter, repository selection, available + unavailable table, `REPOSITORY_UNAVAILABLE`, sync button.
- `resources/js/Components/DataTable.tsx` shared table.
- `RepositorySummary` TS type.
- Organization page `View repositories`.
- `docs/API` `repositories.index` / `repositories.sync`; `docs/UI-SPEC` Repositories; `docs/agents/M2`; `AGENTS`.
- `docs/ERROR-CODES` `REPOSITORY_UNAVAILABLE` reused; no new code.
- No schema migration; no production dependency; no secret props.

## NOT IMPLEMENTED / DEFERRED `[ ]`
- **Separate register / archive action:** no new local flag or endpoint. Repositories are registered by GitHub installation sync; `is_archived` mirrors GitHub; removals come from `installation_repositories removed`; no GitHub admin permission assumed.
- **Deployment `REPOSITORY_UNAVAILABLE` trigger:** no deployment endpoint in DF-011. Reusable checks + `RepositoryUnavailable` rendering + `failure_code` + `GitHubAppClient::isRepositoryInstalled` are ready; DF-012 must call `RepositoryAvailability::assertAvailable()` / `GitHubAppClient::isRepositoryInstalled()` before creating work and emit `REPOSITORY_UNAVAILABLE`.
- **Complete DF-011 acceptance:** full repository checks are green; separate register/archive + actual deployment `REPOSITORY_UNAVAILABLE` trigger remain unimplemented pending owner scope + DF-012 caller.
- **Repository list pagination:** currently ordered full list; no cursor pagination added. No scope creep.
- **Live GitHub E2E:** `FakeGitHubAppClient`; staging check recommended.

## NEXT — small verified chunks
### Chunk N+1 — verify repository availability before DF-012 deployment
- Objective: DF-012 calls `RepositoryAvailability::assertAvailable()` + `GitHubAppClient::isRepositoryInstalled()` before creating work.
- Preconditions: full DF-011 gate green; repository selected `available=true`.
- Files/touches: `app/Domain/Applications/Actions/*`, `routes`, `docs/API`, `docs/agents`, `tests/Feature/Applications/*`.
- Action: reject revoked / suspended / archived / missing repo + installation; return `REPOSITORY_UNAVAILABLE`.
- Verification: feature test + targeted policy + `REPOSITORY_UNAVAILABLE`.
- Docs update: `docs/API`, `docs/ERROR-CODES`, `docs/agents/M3`, `AGENTS`.
- Stop if: accepted contract conflict / migration required / owner approval required.

### Chunk N+2 — separate register/archive only if owner approves scope
- Objective: add local registered/archived state only after schema + contract approval.
- Preconditions: owner explicitly changes DF-011 scope; migration reversible; no invariant changes without approval.
- Files/touches: additive migration, model, policy, actions, routes, UI, docs.
- Action: implement + test.
- Verification: `migrate` + `migrate:rollback`; per-role + cross-tenant; full `make check`.
- Docs update: `docs/DATA-MODEL`, `docs/API`, `docs/UI-SPEC`, `AGENTS`.
- Stop if: no explicit owner approval.

## VERIFIED
- `RepositoryManagementTest`: **21 passed / 164 assertions** targeted.
- Full Pest: **151 passed / 755 assertions**.
- Pint: **145 files** `--test`.
- PHPStan level 8: **no errors**.
- `npx tsc --noEmit`: **pass**.
- `npm run build`: **pass**; optional `fontaine` notice only.
- `git diff --check`: **pass**.
- No migration added; no docs/SECURITY edit; no ADR edit; no production dependency; no secrets.
- Known non-fatal local test logs: Windows bind-mount Blade `touch(): Utime failed`; Laravel test logs may print handled test exceptions; tests pass.
- No migration added; no docs/SECURITY edit; no ADR edit; no production dependency; no secrets.
- `DF-010 local doc reconciliation before DF-011` stash exists from before checkout; not applied to DF-011; DF-010 current-state references on this branch are updated separately.

## KNOWN ISSUES
- DF-010 root `notes.md` on refreshed `main` may retain stale PR / dependency wording; DF-011 doc tracks current state; root notes not used as implementation contract.
- Real GitHub list pagination is not solved; `GitHubAppClientAdapter::listRepositories` currently requests first page; reconciliation not added. Safe rename + numeric matching verified.
- `repositories.sync` invalid `github_installation_id` UUID shape is `422`; valid UUID not in current organization simply syncs nothing. No cross-tenant data exposed.
- `GitHubAppClientAdapter::listRepositories` caches empty results on GitHub failure in real adapter; `repositories.sync` does not distinguish GitHub API failure from empty accessible repo list. No check weakened.
- `docs/TASKS` says register/archive; DF-011 implemented registered-via-GitHub + archived-from-GitHub handling, not separate local register/archive; owner can approve schema scope if required.
