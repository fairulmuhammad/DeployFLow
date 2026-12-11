# DF-013 — environment CRUD + routing/disabled behavior

**Branch:** `feat/DF-013-environments`
**Base:** `feat/DF-012-application-management` (stacked; DF-012 merges first)
**Scope:** DF-013 only. No DF-014 variables, no deployment execution, no worker dispatch, no secrets, no invariant changes.
**Skill:** `@breaking-down-tasks`

## Read first
`AGENTS.md` → `docs/GLOSSARY.md` → `docs/ARCHITECTURE.md` → `docs/agents/M3.md` → `docs/TASKS.md` DF-013 →
`docs/DATA-MODEL.md` §6 environments → `docs/API.md` §5 → `docs/UI-SPEC.md` §5.2–§5.5 → `docs/CONFIGURATION.md`
`DEPLOY_BASE_DOMAIN` → `docs/ERROR-CODES.md` `ENVIRONMENT_DISABLED`, `APPLICATION_ARCHIVED`, `VALIDATION_FAILED`, `NOT_FOUND`.

## Requirements / acceptance (`docs/TASKS.md` DF-013)
- CRUD for environments: `environments.index`, `environments.store`, `environments.show`, `environments.update`;
  **no delete and no archive** (deployments keep history; disabling is the supported "off" switch).
- `name`: lowercase `^[a-z][a-z0-9-]*$`, max 40, **unique per application** (`VALIDATION_FAILED` on duplicate).
- `branch`: required, max 255, valid git ref (no leading `-`/`/`, no `..`, `//`, `.lock`, control chars, ref syntax).
- `is_auto_deploy`: boolean, default `false`.
- `deployment_strategy`: **fixed `blue_green`**, not caller-controlled; an explicit non-`blue_green` value is rejected.
- `status`: `active|disabled`; created `active`, `disabled` is set only on update.
- `public_host`: nullable, globally **unique** (routing authority), lowercase DNS labels under
  `config('deployflow.deploy.base_domain')`; derived as `<name>.<application.slug>.<base>` when omitted.
- `health_check_path` / `health_check_port`: nullable overrides of the application; safe path + port range validation.
- Creating an environment on an archived application → `APPLICATION_ARCHIVED` (409).
- `EnvironmentDeploymentGate` runs application checks first (`APPLICATION_ARCHIVED`, `REPOSITORY_UNAVAILABLE`) then
  raises `ENVIRONMENT_DISABLED` (409) when disabled. No deployment caller yet — the gate is the shared guard.

## Tenant + authorization
- `environments.organization_id` is denormalized (I-2); `Environment` uses `BelongsToOrganization` + composite tenant FK
  `(organization_id, application_id) → applications(organization_id, id)`.
- `EnvironmentRouteBinding` resolves `{environment}` only inside the caller's organizations; missing, malformed, and
  other-tenant ids render `404`, never `403`.
- `ResolveOrganization` starts the tenant from `{environment}` on the environment-only routes.
- `EnvironmentPolicy`: viewer+ reads (`viewAny`, `view`), `manage_environments` (developer+) writes (`create`, `update`).
  Archived applications hide create in the UI and fail at the action with `APPLICATION_ARCHIVED`.

## Schema (additive)
`database/migrations/2026_12_11_000002_create_environments_table.php` — matches `docs/DATA-MODEL.md` §6. No existing
column changed; `down()` drops only the new table. `public_host` unique allows multiple `NULL`s (Postgres).

## Delivery chunks
1. Migration, `EnvironmentStatus` / `DeploymentStrategy` enums, value objects (`EnvironmentName`, `EnvironmentBranch`,
   `PublicHost`), `EnvironmentDisabled`.
2. `Environment` model (+ `Application::environments()`), `EnvironmentPolicy`, policy registration.
3. DTOs + `CreateEnvironment`, `UpdateEnvironment`, `ListEnvironments`, `EnvironmentDeploymentGate`.
4. Form Requests, controller, routes, `EnvironmentRouteBinding`, `ResolveOrganization` environment branch, central 409
   renderer for `EnvironmentDisabled`.
5. Inertia `Environments/Index` + `Environments/Show`; environments section on `Applications/Show`; environment count on
   `Applications/Index`; `EnvironmentSummary` type.
6. Feature tests: list, create (derived host + fixed strategy), duplicate name, duplicate/out-of-domain host, invalid
   fields, update/disable, rename collision, role matrix (owner/admin/developer/viewer), cross-tenant 404, archived
   application, gate ordering + `ENVIRONMENT_DISABLED`.

## Verification
- Targeted `EnvironmentManagementTest`, then full Pest, Pint, PHPStan L8, `tsc --noEmit`, `npm run build`.
- `migrate:fresh` → `migrate:rollback --step=2` (applications + environments) → `migrate`.
- `git diff --check`.

## Not in DF-013
- Variables (DF-014), deployments list/deploy action, release/digest display, worker dispatch, Traefik file writes.
- Deleting environments or reassigning `application_id` / `organization_id`.
