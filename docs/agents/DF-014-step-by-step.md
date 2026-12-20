# DF-014 — encrypted environment variables

**Branch:** `feat/DF-014-environment-variables` (merged #13)
**Base:** `main` (`99dd4ec`)
**Scope:** DF-014 only. No deployment creation, worker dispatch, runtime config delivery, log-viewer UI, or invariant
changes.
**Skill:** `@breaking-down-tasks`

## Read first
`AGENTS.md` → `docs/GLOSSARY.md` → `docs/ARCHITECTURE.md` → `docs/agents/M3.md` → `docs/TASKS.md` DF-014 →
`docs/DATA-MODEL.md` §6 `environment_variables` → `docs/API.md` §5 Variables → `docs/SECURITY.md` §5 →
`docs/UI-SPEC.md` §5.7 → `docs/WORKER-CONTRACTS.md` §7.

## Requirements / acceptance (`docs/TASKS.md` DF-014)
- Values are encrypted at rest with Laravel's encrypted cast; the plaintext is never stored.
- Values are write-only: no endpoint, Inertia prop, model array/JSON, log record, or audit entry returns them.
- Reads expose key names + `is_secret` + timestamps only; any role with `ReadSecretNames` (viewer+) may read names,
  writes require `WriteSecrets` (developer+).
- Reserved runtime keys (`PATH`, `PORT`, `HOME`, `HOSTNAME`, `LD_*`, `DYLD_*`) and malformed keys are rejected.
- Every create/update/delete writes an audit row with the key and flag only; unchanged upserts write nothing.
- `SEC-13` (value absent) and `SEC-14` (values cannot become build args) are covered by tests; `RedactionTest` covers
  exact values and token/private-key shapes.

## Schema (additive)
`database/migrations/2026_12_16_000001_create_environment_variables_table.php` matches `docs/DATA-MODEL.md` §6:

- `id`, `organization_id`, `environment_id`, `key`, `encrypted_value` (text), `is_secret`, timestamps.
- `unique (environment_id, key)`, `unique (organization_id, id)`. The leading column of the composite unique serves
  `environment_id` lookups, so no separate index is created (reviewer finding).
- Composite FK `(organization_id, environment_id)` → `environments(organization_id, id)` cascade.

`down()` drops only the new table; no existing column changes.

## Tenant + authorization
- `EnvironmentVariable` uses `BelongsToOrganization` and the composite tenant FK; `Environment::variables()` is the
  relation. The existing `EnvironmentRouteBinding` / `ResolveOrganization` paths supply `{environment}` and tenant.
- `EnvironmentVariablePolicy`:
  - `viewAny` / `view` → `ReadSecretNames` (viewer+ names only, `docs/PRD.md` §3).
  - `upsert` / `destroy` → `WriteSecrets` (developer+).
  - Deny by default for non-members; cross-tenant ids render `404` through the environment route binding.
- The API permission table previously said `developer+ (names only)` for `variables.index`; it was reconciled with
  `docs/PRD.md` §3 and `RolePermission::ReadSecretNames`, which grant viewer name-only reads. Values remain unreadable
  by everyone.

## Write semantics
- `PUT /environments/{environment}/variables` accepts 1–100 entries (`key`, `value`, optional `is_secret`, default
  `true`) and upserts per key inside one transaction.
- Values are stored byte-for-byte as submitted: `trimStrings(except: ['variables.*.value'])` in `bootstrap/app.php`
  keeps `TrimStrings` from stripping meaningful whitespace or a trailing newline (e.g. a PEM key). Empty values stay
  rejected (`ConvertEmptyStringsToNull` → `string` rule), so a secret cannot be silently blanked.
- The environment row is locked with `SELECT … FOR UPDATE` before the upsert loop so concurrent writes cannot race the
  `(environment_id, key)` unique index.
- Omitted keys are unchanged. Unchanged value + flag produces no audit row. Duplicate keys in one request and illegal /
  reserved keys return `422 VALIDATION_FAILED`; no value appears in an error message.
- `DELETE …/variables/{key}` validates the key, deletes one row, and returns `404` for an unknown key, `422` for a
  malformed or reserved key.
- JSON requests receive `{data:[…], meta:{request_id}}`; Inertia visits receive a redirect back to `Environments/Show`.
  Inertia visits are XHR, so the controller uses `expectsJson()` plus an explicit `X-Inertia` guard; an Inertia save
  always redirects and validation errors arrive as flashed `page.props.errors`.

## Files
- `app/Domain/Secrets/Models/EnvironmentVariable.php`
- `app/Domain/Secrets/ValueObjects/EnvironmentVariableKey.php`
- `app/Domain/Secrets/Actions/{ListEnvironmentVariables,UpsertEnvironmentVariables,DeleteEnvironmentVariable}.php`
- `app/Domain/Secrets/Policies/EnvironmentVariablePolicy.php`
- `app/Application/DTOs/Secrets/UpsertEnvironmentVariableData.php`
- `app/Http/Requests/Secrets/UpsertEnvironmentVariablesRequest.php`
- `app/Http/Controllers/EnvironmentVariableController.php`
- `app/Infrastructure/Secrets/Redactor.php`
- `database/migrations/2026_12_16_000001_create_environment_variables_table.php`
- `resources/js/Pages/Environments/Show.tsx`, `resources/js/types/index.ts`
- `tests/Feature/Secrets/EnvironmentVariableManagementTest.php`
- `tests/Security/SecretExposureTest.php`
- `tests/Unit/Secrets/EnvironmentVariableKeyTest.php`, `tests/Security/RedactionTest.php`
- `routes/organizations.php`, `app/Providers/AppServiceProvider.php`, `app/Domain/Audit/Enums/AuditAction.php`,
  `bootstrap/app.php`

## Verification
- Targeted (feature/security/unit): **94 passed / 445 assertions**, including the Inertia redirect/error, malformed
  delete, unauthenticated, viewer-before-validation, overlap-redaction, trailing-newline key, byte-for-byte value, and
  SEC-13/14 response, log, exception-trace, audit, Inertia-prop, and validation-error cases.
- Full Pest: **338 passed / 1566 assertions**.
- `pint --test` — 204 files, pass.
- `phpstan analyse` (level 8) — no errors.
- `tsc --noEmit` — pass.
- `npm run build` — pass.
- Migration: `migrate:fresh` → `migrate:rollback --step=1` (only `environment_variables` returns to `Pending`) →
  `migrate` (back to `Ran`), on the Postgres `deployflow_test` database.
- `git diff --check` — clean.
- The suite runs in `deployflow/control-plane:dev` (PHP 8.4, Postgres 17) against `deployflow_test`, with the repo
  bind-mounted and `APP_ENV=testing`, array session/cache, and `VIEW_COMPILED_PATH=/tmp/views` (the Windows bind mount
  rejects Blade's `touch()`). CI must run the same suites on Postgres before merge.
- Negative controls (each applied once, observed to fail, then reverted): removing `dontFlash(['variables'])` fails the
  `_old_input` assertion; logging the plaintext fails the SEC-13 log assertion; dropping the `trimStrings` exception
  fails `stores the value exactly as submitted`. The three tests are therefore able to fail.

## Independent review (DF-014)
Reviewer findings and resolutions:
- **HIGH — plaintext flashed into the session on validation failure.** Fixed with
  `$exceptions->dontFlash(['variables'])` in `bootstrap/app.php`, proved by a negative-control test that also asserts
  unrelated input (`note`) is still flashed. Policy authorization moved into
  `UpsertEnvironmentVariablesRequest::authorize()` so a viewer gets `403` before validation.
- **MEDIUM — slash-escaped `assertDontSee` could miss a leaked DSN.** Added a decoded-payload assertion.
- **MEDIUM — log assertion was vacuous.** Sentinels now prove the listener fires; a negative control proved it catches
  a leak. Log context is flattened (arrays and `Throwable` messages/traces, including previous exceptions); a naive
  `json_encode()` rendered exceptions as `{}` and would have hidden a trace leak.
- **MEDIUM — exception traces were never exercised for SEC-13.** `does not leak the value when the write path fails
  with a server error` forces a `500` from inside the write path (model `creating` hook) and asserts the secret is
  absent from the response body and from every logged record, while proving the listener did capture the forced
  exception message and trace. Removing the value from the assertion made it fail, so it is not vacuous; the hook is
  flushed in a `finally` so it cannot leak into later tests.
- **MEDIUM — `Redactor` order-dependent exact-value masking.** Exact values are deduped and sorted longest-first; new
  `overlapping exact values` test.
- **MEDIUM — global `TrimStrings` silently rewrote secret values.** `variables.*.value` was trimmed before validation,
  so a PEM key's trailing newline or a token's leading space was lost and the stored value differed from the submitted
  one (a silent integrity bug for write-only values). Fixed with `$middleware->trimStrings(except:
  ['variables.*.value'])` in `bootstrap/app.php`; `stores the value exactly as submitted` fails without the exception
  and passes with it. Empty values remain rejected, so a secret cannot be blanked by omission.
- **MEDIUM — session-authenticated JSON surface vs ADR-012.** Documented as the explicit exception in `API.md` §5 and
  `TASKS.md`; reconciling it needs an ADR, which is out of DF-014 scope.
- **LOW** — dropped the redundant `index (environment_id)`; key-error test now asserts the key is not echoed; docs
  reconciled (`DATA-MODEL.md` §6, `SECURITY.md` test map, `ARCHITECTURE.md` module map, delete-audit wording).
- **Hardening (concurrent audit)** — the key regex gained the `D` modifier so a trailing newline is rejected at the
  value-object level (unit regression test); over HTTP `TrimStrings` normalizes keys before validation, so
  `"APP_ENV\n"` is stored as `APP_ENV` (documented, not treated as a defect); the delete route no longer constrains
  `{key}` in routing, so malformed keys return `422` from validation instead of `404`; the list query selects only
  `key`, `is_secret`, timestamps.
- **LOW — delete was not serialized with the upsert lock.** A racing delete could commit between an upsert's read and
  write, leaving an `environment_variable.updated` audit row for an update that matched no rows.
  `DeleteEnvironmentVariable` now takes the same `environments` row lock.
- **LOW — `plainValue()` failed open on narrow selects.** It returned `''` when `encrypted_value` was not selected (the
  list query deliberately omits it), which would silently deliver an empty secret to a future worker. It now throws
  `LogicException`; covered by `EnvironmentVariableModelTest`.
- **LOW — the developer render of `Environments/Show` was untested.** Added a developer `assertInertia` case for
  `can_manage_variables = true`; the viewer case already proves the flag is false.
- **LOW — SEC-14 assertions were decorative.** Both build-arg tests now assert the validation detail names
  `build_args`, so the test proves the intended rejection rather than any 422.
- **UI audit** — variables table moved onto the shared `DataTable` (caption + `scope="col"`), write-only replace flow
  clears plaintext on success/cancel/row-vanish, delete failures surface inline (422 via `onError`, 404 via
  `onHttpException` returning `false`), dates use `<time dateTime>` with an absolute tooltip, and `aria-invalid` /
  `aria-describedby` are wired per field.
- **Accepted, not fixed** — variable lists are unpaginated; SEC-14 is a configuration guard (the runtime build-arg
  path arrives with DF-018); `Redactor` has no production caller until M4/M6; the `auth` (not `verified`) route group
  is pre-existing across DF-012/DF-013; empty values are rejected by both the API (`ConvertEmptyStringsToNull` →
  `string` rule) and the dashboard (`required`), which is the deliberate guard against silently blanking a secret;
  submission whitespace is preserved rather than trimmed; `variables: []` cannot distinguish "none" from "names
  denied" (unreachable today because viewer+ holds `ReadSecretNames`).

## Not in DF-014
- Runtime delivery to a deploy agent, `GET /internal/jobs/{job}/config`, worker-side redaction, job payloads, and log
  viewer masking (DF-015+, M4/M6).
- Environment deletion or variable history/versioning.
- Reveal/copy affordances for values — never in v1.
