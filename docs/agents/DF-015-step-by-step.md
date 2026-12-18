# DF-015 — worker contract + schemas

**Branch:** `feat/DF-015-worker-contracts` (PR pending)
**Base:** `main` (`5ed0e8b`, includes merged DF-014 PR #13)
**Scope:** DF-015 only. No worker registration/heartbeat endpoints (DF-016), no leasing/`worker_jobs` (DF-017), no
build execution (DF-018), no payload builders, no invariant changes.
**Skill:** `@breaking-down-tasks`

## Read first
`AGENTS.md` → `docs/GLOSSARY.md` → `docs/ARCHITECTURE.md` → `docs/agents/M4.md` → `docs/TASKS.md` DF-015 →
`docs/WORKER-CONTRACTS.md` (entire file; §14 is the contract-test spec) → `docs/TESTING.md` §8 →
`docs/ERROR-CODES.md` §2 → `docs/STATE-MACHINES.md`.

## Requirements / acceptance (`docs/TASKS.md` DF-015)
- JSON Schemas for build/deploy/rollback, step report, logs, complete/fail; fixtures; contract test harness.
- Exit: schema validation runs in CI for both sides (worker stub may be used).
- `docs/WORKER-CONTRACTS.md` §14: control plane validates serialized payloads; worker parses fixtures; adding a
  required field fails until both sides update; round-trips cover digest format, step order, error codes.
- `docs/TESTING.md` §8: error codes validated against `ERROR-CODES.md` (enum from a single PHP source); step
  ordering asserted table-driven.

## Decisions recorded in this PR
- **Validator:** `opis/json-schema ^2.4` added as a **dev-only** Composer dependency (user-approved exception to the
  pinned stack, AGENTS.md §3 stop-and-ask; stack table updated). Used by the Pest harness and the worker stub; not
  shipped in production installs.
- **Dialect:** JSON Schema draft 2020-12; portable keyword subset (`$defs`/`$ref`, `enum`, `const`, `pattern`,
  bounds, `propertyNames`, `oneOf`/`anyOf`) so future workers in any language can validate. Cross-file `$ref`s are
  relative filenames resolved against each schema's absolute `$id` base
  (`https://deployflow.internal/contracts/...`); both PHP runners map that prefix to the local `workers/` directory
  via opis `registerProtocolDir`, so validation is offline.
- **Envelope:** register/claim/config/heartbeat-response use `{data, meta}` (meta carries `request_id`); job
  payloads are the claim `data` (`oneOf` build/deploy/rollback); worker→control-plane callbacks
  (step/logs/heartbeat/complete/fail) are bare objects per WORKER-CONTRACTS §5/§8–§10 examples.
- **Strictness:** `additionalProperties: false` on contract objects (open only for `env`, `metadata`, `labels`,
  `capabilities`, `meta`). Additive optional fields still require both sides updated in the same PR; removing or
  renaming a field requires `contract_version: 2`.
- **Step vocabulary:** canonical seven from WORKER-CONTRACTS §8 (`clone, build, push, pull, deploy, health_check,
  activate`). `rollback` exists only as a failure-code stage in ERROR-CODES §2, never as a worker step.
- **Registry host:** fixtures/examples aligned to the config default `registry.local:5000`
  (`config/deployflow.php`); allowlist membership stays a runtime check (DF-019), schemas enforce shape only.
- **Undefined endpoints removed:** `POST /internal/workers/heartbeat` and `POST /internal/jobs/{job}/start` were
  listed in `API.md` §7 with no payload spec anywhere. Removed from contract v1 in this PR; DF-016/DF-017 spec them
  when implemented (I-14 reconciliation).
- **Deploy completion** schema defined from the ARCHITECTURE sequence diagram (`{slot, container_id, health}`);
  DF-023 may refine additively.

## Implemented
- `workers/contracts/*.schema.json` (16): `common` (`$defs`: uuid, timestamp, commitSha, digest, imageUri,
  leaseToken, stepName, stepStatus, failureCode, envKey, meta, health, callback), `registration-request/response`,
  `claim-request/response`, `build-job`, `deploy-job`, `rollback-job`, `build-complete`, `deploy-complete`,
  `step-report`, `log-chunk`, `heartbeat-request/response`, `fail`, `config-response`.
- `workers/contracts/fixtures/manifest.json` — single expectation source (fixture → schema → valid/invalid, plus one
  `stage: "error_codes"` case that passes shape but uses an unknown code). 18 valid + 15 invalid fixtures; fake
  secret values only; negative cases include tag-instead-of-digest (SEC-18), short digest, missing `lease_token`
  (I-12 shape), unknown step/type, negative log sequence, broadening dockerfile traversal, lowercase env key,
  month-13 timestamp (format assertion), rollback job without `rollback_of_deployment_id`.
- `app/Domain/Workers/Enums/WorkerFailureCode.php` — single PHP source for the 30 §2 codes with `stage()`,
  `isAllowedForStep()`, `fromWorkerReport()` (unknown → `INTERNAL_ERROR`), `forStep()`.
- `tests/Unit/Workers/WorkerContractTest.php` — schema well-formedness ($schema/$id/title + loader parse), manifest
  validation both directions, ERROR-CODES §2 sync (Source table + Step mapping table parsed from the doc), step
  vocabulary/order, uri↔digest cross-field agreement, secret-shape assertions (no `env`/`env_keys` in job payloads;
  config keys ⊆ deploy `env_keys`), log content boundary at exactly 65536 (valid) / 65537 (invalid).
- `workers/contracts/bin/validate-fixtures.php` — worker-side stub (plain PHP + autoloader, no Laravel) consuming the
  same manifest; CI step added to the PHP job in `.github/workflows/ci.yml`.
- `workers/contracts/README.md` — layout, evolution rules, runner commands.
- Docs reconciled same PR (I-14): `WORKER-CONTRACTS.md` (host examples, §14 DF-015 status), `API.md` §7,
  `TASKS.md` §3 + DF-014 merged status, `ROADMAP.md` M3 complete / M4 in progress, `AGENTS.md` §5 stack + §11.
- `composer.lock` also patches `guzzlehttp/guzzle` (+`psr7`) for the Dec 17 advisory GHSA-jxpx-53gf-mvvw — separable
  from DF-015, included so `composer audit` (security CI) is green.

## Verification
- Targeted (`tests/Unit/Workers`: contract harness + `WorkerFailureCodeTest`): **61 passed / 416 assertions**.
- Full Pest: **399 passed / 1982 assertions** (DF-014 baseline 338 / 1566; delta is exactly DF-015).
- Pint **208 files**; PHPStan L8 clean (`--memory-limit=1G`); `tsc --noEmit`; `npm run build`;
  `composer audit` clean; stub: 33 cases, 0 mismatches; `git diff --check` clean.

## Independent review (post-implementation)
One review pass (verdict: no CRITICAL; one HIGH merge blocker). All findings addressed in this PR:
- **HIGH — path patterns diverged from the value objects.** `dockerfile_path`/`context`/`health.path` patterns are
  now segment-aware for `..` (complete-segment rejection, `..` substrings allowed), forbid leading `/`, `~`, drive
  letters, backslash and control characters, and allow interior spaces in build paths — mirroring
  `ApplicationBuildConfiguration` / `HealthCheckPath`. New fixtures: absolute/drive dockerfile (invalid), control
  char in health path (invalid), `v1..2` segment edges (valid).
- **MEDIUM — sync proof gaps.** Harness now asserts Source-row counts (no silent duplicate collapse), retryable
  column sync (`isRetryable()`), and exact Step-mapping equality derived from the enum; rollback-code CP-derivation
  and retryable derivation are documented in WORKER-CONTRACTS §10 and the enum docblock; direct enum tests added.
- **MEDIUM — timestamp/`cancel_deadline`.** Pattern range-tightened (month/day/hour/min/sec); `cancel_deadline` is
  now `anyOf: [null, timestamp]` via the common definition.
- **MEDIUM — vacuous-run guards.** Completeness test (schema files on disk == wired list; manifest non-empty,
  unique, files exist); stub fails on zero cases, malformed JSON, malformed `stage`; non-null `error_code` and
  string `cancel_deadline` fixtures added.
- **LOW —** `imageUri` requires a repository component; `envKey` gained `maxLength: 255` (reserved keys remain a
  write-time rule); completion payloads are success-only (`failed` goes through `/fail`); schema count corrected to
  16; stale DF-014/TASKS statuses fixed; `$ref` mechanism wording corrected (relative refs, absolute `$id` bases).
- Also found while fixing: `ERROR-CODES.md` Step-mapping `any` row lacked backticks (the other rows have them);
  added so the sync regex sees it — the equality assertion now guards this.

## Remaining gaps (deliberate, owners named)
- No internal endpoints, registration, HMAC middleware, leasing, or payload builders — DF-016/DF-017 own them; until
  DF-017 the harness's "control plane serializes payloads" check (§14.1) is satisfied by manifest fixtures.
- Real workers must validate in their own runtime from DF-018/DF-023; the PHP stub is the DF-015 stand-in both CI
  sides share.
- Log `content` limit is `maxLength` (characters); the 64 KiB byte limit is enforced server-side in DF-020.
- `build_args` provenance (never env-derived) is a control-plane rule enforced at DF-018 dispatch, not schema;
  schemas constrain shape only.
- Meta-schema validation is loader-parse + structural assertions (opis does not bundle draft meta-schemas offline).
- Review residuals (non-blocking, verified APPROVE): schemas intentionally reject some ASCII control / Unicode
  whitespace paths the byte-oriented VOs accept (no VO-invalid case passes); harness could additionally guard
  duplicate Step-mapping rows, reverse-glob fixture files against the manifest, and derive the well-formedness
  dataset from the completeness list — tracked here rather than silently dropped.
