# DF-012 — application CRUD + build/health validation

**Branch:** `feat/DF-012-application-management`
**Base:** refreshed `origin/main` after DF-011 PR #7 merged (`256376c`)
**Scope:** DF-012 only. No DF-013 environments, DF-014 variables, DF-015+ worker contracts beyond matching docs, DF-011 leftovers, deployment execution, secrets, or invariant changes.
**Skill:** `@breaking-down-tasks`

## Read first
`AGENTS.md` → `docs/GLOSSARY.md` → `docs/ARCHITECTURE.md` → `docs/agents/M3.md` → `docs/TASKS.md` DF-012 → `docs/DATA-MODEL.md` §6 applications → `docs/API.md` §5 → `docs/UI-SPEC.md` §5.2–§5.4 + shared components → `docs/WORKER-CONTRACTS.md` §5 + application build configuration → `docs/ERROR-CODES.md` `APPLICATION_ARCHIVED`, `REPOSITORY_UNAVAILABLE`, `VALIDATION_FAILED`, `NOT_FOUND` → relevant ADRs (ADR-005 + ADR-012 + ADR-015 if present).

## Requirements / acceptance
- CRUD for applications: list/show/create/update; **archive + restore**; no hard delete. `applications.index`, `applications.show`, `applications.store`, `applications.update`, `applications.archive`, `applications.restore`.
- Organization-scoped; `BelongsToOrganization`; explicit `organization_id`; composite `(organization_id, repository_id)` FK to `repositories(organization_id,id)`; repository `restrict`; created_by `restrict`; organization cascade.
- `name` max120; `slug` lowercase `^[a-z0-9-]+$`, max80; slug uniqueness per organization incl archived apps; per-org slug collision check + DB `unique(organization_id,slug)`; auto-suggest + numeric suffix when slug omitted; duplicate explicit slug `VALIDATION_FAILED`; invalid `422`; other tenant `404`; malformed id `422`; unknown id `404`.
- Application bound to exactly one repository; `repository_id` UUID; repository in current organization; match numeric GitHub ids at repository layer, never names; repository + created_by immutable; description nullable; framework nullable max40.
- Repository must be `RepositoryAvailability::assertAvailable()`; active installation; not revoked / suspended / inactive / missing; repository not `is_archived`; `REPOSITORY_UNAVAILABLE`. `GitHubAppClient::isRepositoryInstalled()` also checks current organization + numeric id + active + unarchived. `applications.store` + `applications.restore`. Revoked repo + revoked installation `REPOSITORY_UNAVAILABLE`.
- `archive`: `archived_at`, preserve history; no hard delete; confirmation UI. **archived apps block new work** `APPLICATION_ARCHIVED`. `ApplicationDeploymentGate::assertCanCreateWork()` checks `APPLICATION_ARCHIVED` first + `REPOSITORY_UNAVAILABLE`; future deployment caller. `applications.update` rejects `APPLICATION_ARCHIVED`. `applications.restore` clears `archived_at` only when repo available. `ApplicationArchived` renders `APPLICATION_ARCHIVED` 409 JSON + `error` flash; `RepositoryUnavailable` renders `REPOSITORY_UNAVAILABLE` 422 JSON + `error` flash.
- Archive exit test uses `ApplicationDeploymentGate`, `APPLICATION_ARCHIVED`; repository unavailable test uses `REPOSITORY_UNAVAILABLE`; no actual deployment endpoint in DF-012. No `REPOSITORY_UNAVAILABLE` on already archived app unless repo check would apply; `APPLICATION_ARCHIVED` first for new work.
- Build configuration validation (`ApplicationBuildConfiguration`), only `dockerfile_path`, `context`, `container_port`. No `build_args`, secrets, environment-derived values, shell, absolute paths, `..`, backslash separators, unknown fields. `dockerfile_path`: non-empty repo-relative; `.` rejected. `context`: repo-relative; `.` allowed. `container_port`: int 1..65535. Empty `{}` allowed. No build-arg injection. No secret returned.
- Health validation: `health_check_path` default `/health`; safe absolute URL path starts `/`; no `..`, query, fragment, whitespace, backslash, NUL/control. `health_check_port` nullable int1..65535. Application `health_check_port` overrides health port; no environment health override in DF-012.
- Form Requests `StoreApplicationRequest`, `UpdateApplicationRequest`. Controllers thin; `ApplicationPolicy`. Actions `ListApplications`, `CreateApplication`, `UpdateApplication`, `ArchiveApplication`, `RestoreApplication`, `ApplicationDeploymentGate`. `ApplicationSummary` + `RepositorySummary`. No controller business logic.
- `ApplicationRouteBinding` resolves only inside organizations user belongs to; `ResolveOrganization` retains app tenant; missing / malformed / other tenant `404`, never `403`. `RepositoryRoute` not relevant. `organization` route binding `OrganizationRouteBinding`.
- `RepositoryPolicy` not reused; `ApplicationPolicy`: viewer+ `viewAny` / `view`; `manage_applications` `create` / `update`; admin+ `archive` / `restore`. Owner / admin / developer create+update; owner+admin archive+restore; viewer read only. Per-role + cross-tenant tests. No new `RolePermission` cases; `ManageApplications`. `ensure.role` not used on application routes; policy rechecked in controller.
- `applications.index`, `applications.show`, `applications.store`, `applications.update`, `applications.archive`, `applications.restore`. No `applications.destroy`. `GET /applications/{application}`; PATCH; DELETE archive; POST restore.
- UI `Applications/Index`, `Applications/Show`; shared `DataTable`, `PrimaryButton`, `FormField`, `TextInput`; organization page links. Active + archived list; create form repository picker; safe fields; server validation; `REPOSITORY_UNAVAILABLE`, `APPLICATION_ARCHIVED`. No ad-hoc components added; no `any`; no secrets. Full wizard + environments + last deployment deferred DF-013+ / deployment milestones. No client-side secret.
- No schema changes except additive `applications` migration `2026_12_11_000001_create_applications_table`. No existing table column type / rename / drop. Add `repositories_organization_id_id_unique` on `repositories(organization_id,id)`, which is safe because `id` is already globally unique; docs schema lists it. `applications` `unique(organization_id,slug)`, `unique(organization_id,id)`, `index(repository_id)`. `jsonb build_configuration default {}`. `timestamptz`. Reversible `down` drop apps then drop repositories unique. Backward compatible expand; no contract removal.
- Docs `docs/API`, `docs/DATA-MODEL`, `docs/UI-SPEC`, `docs/WORKER-CONTRACTS`, `docs/agents/M3`, `docs/ROADMAP`, `AGENTS`. No `docs/SECURITY`, `docs/adr`, invariant edits. Matching contract updates in same PR.

## IMPLEMENTED `[x]`
### Chunk 1 — schema + model + policy
- Additive `applications` migration; `Application`; `ApplicationPolicy`; service registration.
- Verification: `migrate`, `migrate:rollback`, `migrate`; per-role + cross-tenant; full Pest.

### Chunk 2 — safe validation + create/update/archive/restore
- `ApplicationBuildConfiguration`, `HealthCheckPath`, `CreateApplication`, `UpdateApplication`, `ArchiveApplication`, `RestoreApplication`, `ApplicationDeploymentGate`, `ApplicationArchived`, `RepositoryUnavailable` reuse.
- `CreateApplicationData`, `UpdateApplicationData`.
- `REPOSITORY_UNAVAILABLE`, `APPLICATION_ARCHIVED`.
- `RepositoryAvailability`.
- Targeted `ApplicationManagementTest` **52 / 219**.

### Chunk 3 — routes + controller + list/show output + exceptions
- `ApplicationController`, `StoreApplicationRequest`, `UpdateApplicationRequest`, `ApplicationRouteBinding`, `ResolveOrganization` app tenant.
- Safe `ListApplications::summary`; no secrets; repo availability; `ApplicationSummary`.
- `RepositoryUnavailable` + `ApplicationArchived` renderers; shared `error`.
- Other tenant `404`; wrong role `403`; validation `422`; page `200`; sync etc existing tests unaffected pending full gate.

### Chunk 4 — UI + docs
- `Applications/Index`, `Applications/Show`, `Organizations/Show` link, `Applications` form + list + settings + archive/restore.
- `docs` + this note.
- `npx tsc --noEmit`, `npm run build`, targeted test; full `Pint`, `PHPStan`, Pest, build, migration, `git diff --check`.

## NOT IMPLEMENTED / DEFERRED `[ ]`
- DF-013 environments; DF-014 variables; DF-012 not create staging env. Full UI wizard steps environments + review; last deployment + environments columns not in DF-012 schema/output.
- Actual `applications.archive` checks already-archived no-op; no repository check on archive because no new work.
- No `applications.destroy`; no local repository register/archive; no repository rename action; no GitHub calls in controller; no synchronous external calls added.
- No `REPOSITORY_UNAVAILABLE` emitted by a real deployment route; `ApplicationDeploymentGate` ready. Actual `APPLICATION_ARCHIVED` on a real `deployments.store` route pending future caller; renderer ready. No `DEPLOYMENT` scope in DF-012.
- No duplicate **name** rejection; schema + DF-012 require slug uniqueness per org. M3 shorthand duplicate slug/name not widened.
- No repository list pagination; repo availability derives synced + webhook repository state.
- No audit event added; not required by DF-012 contract. No observability event added unless existing pattern requires; no secret metric. **Definition-of-done observability** needs review before merge.
- No `REPOSITORY_UNAVAILABLE` separate local repo archived flag; GitHub `is_archived` + installation state.
- No migration on shared data; disposable PostgreSQL only. No production dependency; no ADR; no `docs/SECURITY`; no invariant change.
- Existing `DF-010 local doc reconciliation before DF-011` stash remains untouched.

## VERIFIED
Targeted `ApplicationManagementTest`: **52 passed / 219 assertions**.
Full Pest: **203 passed / 974 assertions**.
Pint `--test`: **164 files**.
PHPStan level 8: **no errors**.
`npx tsc --noEmit`: **pass**.
`npm run build`: **pass**; optional `fontaine` only.
Migration `migrate:fresh` → `migrate:rollback --step=1` → `migrate`: **pass**; `migrate` + `migrate:rollback` + `migrate`: **pass**.
`git diff --check`: run after final doc updates.

Known output: Windows Blade `touch(): Utime`; optional `fontaine`; test logs print handled test exceptions; no check disabled.

## NEXT
### Chunk N+1 — full DF-012 gate + migration + review
- Ran `migrate` + `migrate:rollback` + `migrate`; `migrate:fresh` + `migrate:rollback --step=1` + `migrate` on disposable DB. Full Pest; Pint `--test`; PHPStan; `npx tsc`; `npm run build`; `git diff --check`. No `make check` claim unless run.
- Review tenant + policy + validation + migration + docs. Verify no secrets. Confirm no generated output. Commit scoped `feat(applications): application CRUD + build health validation (DF-012)`; invariants I-2 / I-3 / I-4 / I-14. PR body task/invariants/tests/docs/rollback.
- Stop if accepted contract conflict, schema change outside additive, invariant/ADR/docs/SECURITY request, or test regression cannot be fixed safely.
