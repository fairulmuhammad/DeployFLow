# DF-018 — isolated build worker + build-phase control plane (step by step)

Status: **implemented in the working tree on `feat/DF-017-leasing`** (not committed or pushed; the repo owner asked
for no commits/pushes during this pass). Stacked on top of the DF-017 branch / PR #16.

Read first: `docs/WORKER-CONTRACTS.md` §1–5, §8, §10–12; `docs/STATE-MACHINES.md` §1 (transition table); `docs/ERROR-CODES.md`
§2–3; `docs/DATA-MODEL.md` §7 `deployment_steps`; `docs/DEPLOYMENT.md` §6.1; ADR-006, ADR-013.

## 1. Scope (what DF-018 delivered vs deferred)

The `docs/TASKS.md` entry splits DF-018 into five sub-PRs (workspace + clone, rootless build, build-arg/Dockerfile
validation, timeout/cancel kill, step reporting). This pass delivered the full vertical slice across all five:

- **Control plane** (owned by backend): `deployment_steps` table, partial `DeploymentStateMachine`, shared
  `LeaseGuard`, and `POST /internal/jobs/{job}/start`, `/step`, `/fail`.
- **Build worker** (`workers/build-worker`, owned by general): Node 22 ESM service with zero npm dependencies,
  workspace lifecycle, safe clone at exact SHA, rootless BuildKit build with validation and limits, process-group
  timeout/cancel kill, step reporting, heartbeat, Dockerfile and README.
- **UI** (owned by frontend): homepage overview now shows M0–M4 milestone/task status and next steps.
- **Docs/CI** (owned by lead): `docs/API.md` §7, `docs/WORKER-CONTRACTS.md` §4/§8/§10, `docs/STATE-MACHINES.md` §8,
  `docs/SECURITY.md` §3 (`LeaseGuard` row), `docs/DEPLOYMENT.md` §6.1, `docs/ROADMAP.md`, `docs/TASKS.md`,
  `AGENTS.md` §11, and a `worker` job in `.github/workflows/ci.yml` (`node --check` + `node --test`).

Deferred (owner named): registry push + digest capture + `POST /complete` (DF-019), log chunk upload + redaction
(DF-020), full state machine + `deployment_events` + outbox/I-7 (DF-021), deployment agent auth/config (DF-022/023).
The default build-worker runner therefore stops after the `build` step succeeds: the job remains `building`, no
`complete` or `fail` is called, and the workspace is still removed in `finally`. DF-019 plugs in the `afterBuild` hook.

## 2. Control plane (as implemented)

- `database/migrations/2026_12_18_000003_create_deployment_steps_table.php`: DATA-MODEL §7 columns, unique
  `(deployment_id, name, attempt)`, index `(deployment_id, status)`, CHECK constraints for the documented name and
  status enums. Additive and reversible.
- `App\Domain\Deployments\Models\DeploymentStep` + `DeploymentStepName` / `DeploymentStepStatus` enums +
  `DeploymentStepFactory`; `Deployment::steps()`.
- `App\Domain\Deployments\StateMachine\DeploymentStateMachine`: build-phase transitions only
  (`queued -> cloning`, `cloning -> building`, `building -> pushing`, `cloning|building|pushing -> failed`),
  same-state no-op, terminal states immutable, `failed` requires a non-null failure code, `IllegalDeploymentTransition`
  renders `409 STATE_CONFLICT`.
- `App\Domain\Workers\Support\LeaseGuard`: platform-scoped (`withoutGlobalScope(BelongsToOrganizationScope::class)`)
  lock of job + deployment inside the transaction; ownership by worker id + `hash_equals` lease token + live
  status + unexpired lease; every mismatch is the uniform `409 LEASE_LOST`. This is the fourth platform bypass,
  allow-listed in `docs/SECURITY.md` §3.
- `StartJob` / `POST /internal/jobs/{job}/start`: body `{"lease_token": "..."}`; build jobs only; job `leased ->
  running`; deployment `queued -> cloning` (idempotent when already cloning for the live lease); seeds
  `clone` running (started_at), `build`/`push` queued for `job.attempts`. `204`.
- `ReportJobStep` / `POST /internal/jobs/{job}/step`: body per `step-report.schema.json` (`lease_token`, `step`,
  `status` in `running|succeeded|failed`, `attempt`, optional `error_code`, `metadata`). Build jobs only accept
  `clone|build|push`; job must be running; `attempt == job.attempts`; predecessor must be succeeded before the next
  step reports; exact `(step, status, attempt)` repeat is a `204` no-op; other conflicts are `409 STATE_CONFLICT`.
  Failed steps require a validated code. Deployment transitions: `build running` -> `building`, `push running` ->
  `pushing`. `metadata` ≤ 4096 encoded bytes, rejects secret-like keys and absolute/traversal paths recursively.
- `FailJob` / `POST /internal/jobs/{job}/fail`: body per `fail.schema.json`. Terminal job of the same worker or a
  terminal deployment returns `204` unchanged (I-6); unknown or out-of-stage code becomes `INTERNAL_ERROR` (logged
  with step + original code only, never the message); worker `retriable` is ignored (retryability is
  `WorkerFailureCode::isRetryable()`). Marks job failed with cleared lease, fails the deployment via
  `DeploymentStateMachine::fail()` (code, redacted reason, `finished_at`), marks the reported step failed and other
  live steps skipped. No events/outbox yet (DF-021).
- Tests: `tests/Feature/Workers/JobStartTest.php`, `JobStepTest.php`, `JobFailureTest.php`;
  `tests/Unit/Workers/DeploymentStateMachineTest.php`, `DeploymentStepModelTest.php`.
- Known gap: `workerWithCredential()` is defined in `tests/Feature/Workers/WorkerHeartbeatTest.php`, so the new
  feature files pass when run as a directory / full suite, not in isolation. Moving the helper to `tests/Pest.php`
  is a clean follow-up (not done here to avoid touching shared helpers mid-slice).

## 3. Build worker (`workers/build-worker/`)

- Zero runtime/dev dependencies: `src/*.js` (ESM + JSDoc), `test/*.test.js` with `node:test`; `node --test` runs
  **80 tests, 80 passed**.
- `src/http-client.js`: canonical string
  `METHOD\nPATH(no leading slash, no query)\nTIMESTAMP\nNONCE\nsha256_hex(RAW_BODY)` + `HMAC_SHA256(secret)` hex,
  headers `X-Worker-Id`, `X-Worker-Timestamp`, `X-Worker-Nonce`, `X-Worker-Signature` — pinned against PHP
  `hash_hmac`. Maps `204`, `409 LEASE_LOST` (`LeaseLostError`), `409 STATE_CONFLICT` (`StateConflictError`), `401`.
- `src/config.js`: fail-closed env validation (`CONTROL_PLANE_URL`, `WORKER_ID`, `WORKER_SECRET`,
  `GITHUB_APP_ID`, `GITHUB_APP_PRIVATE_KEY_PATH`, `BUILDKIT_HOST` rootless `unix://`/`tcp://` only, optional
  `WORKSPACE_ROOT`, `WORKER_MAX_CONCURRENCY`, `HEARTBEAT_INTERVAL_MS`, `LEASE_SECONDS`, `REQUEST_TIMEOUT_MS`).
- `src/workspace.js`: private `mkdtemp` per job under `WORKSPACE_ROOT`, idempotent recursive cleanup (`finally` on
  every path). `src/process.js`: no-shell `spawn`, bounded output buffers, `detached` process group on POSIX,
  `taskkill /T /F` on win32, SIGTERM then SIGKILL on timeout/abort.
- `src/github-token.js`: RS256 GitHub App JWT (node:crypto) + cached installation token; credentials never logged
  or persisted. `src/clone.js`: fixed credential-free remote, per-command `http.https://github.com/.extraHeader`
  auth, `fetch --depth=1 origin <sha>` + `checkout --detach FETCH_HEAD` + `rev-parse HEAD` equality;
  2 retries (5 s / 15 s) for transient failures; auth/404/permission -> `GIT_AUTH_FAILED` (no retry), unknown SHA
  -> `COMMIT_NOT_FOUND`, otherwise `GIT_CLONE_FAILED`.
- `src/build.js`: Dockerfile/context repository-relative validation, platform check, build-arg key/value allowlist
  and reserved-prefix rejection, `.dockerignore` pass-through, `buildctl` rootless build to `<workspace>/image.oci.tar`,
  `DOCKERFILE_MISSING` before invoking buildctl, `BUILD_TIMEOUT` / `BUILD_OOM` / `BUILD_FAILED` classification.
  `cpu` / `memory_mb` / `disk_mb` are validated but enforced by the rootless BuildKit daemon / host quotas, not by
  the worker process itself.
- `src/runner.js`: claim (`['build']`, capacity 1), start, 30 s job heartbeat with cancel check, step reporting,
  `LEASE_LOST` -> abort + discard (no fail call), cancel -> kill + fail `CANCELLED`, error -> mapped code and
  sanitized `fail`; `afterBuild` hook reserved for DF-019; workspace removed in `finally`.
- `Dockerfile`: multi-stage (`moby/buildkit:v0.17.1-rootless` supplies `buildctl`), `node:22-alpine` + `git`,
  `ca-certificates`, `tini`, non-root `10001:10001`, entrypoint `tini -- node src/cli.js`, no Docker socket.
- Run: `cd workers/build-worker && node src/cli.js` (or `--once`); test: `node --test`.

## 4. Verification (lead re-run after integration and review fixes)

- Full Pest: **537 passed / 2898 assertions**; targeted workers (`tests/Feature/Workers` + `tests/Unit/Workers`):
  **198 / 1275**.
- Pint `--test`: **284 files PASS**. PHPStan level 8: no errors.
- Contract stub: **38 / 38** fixtures. Worker: **84 / 84** (`node --test`).
- `tsc --noEmit` and `npm run build` clean.
- Migration round-trip on `deployflow_test`: `migrate:fresh` -> `migrate:rollback --step=1` -> `migrate` clean.
- `git diff --check` clean.

## 4.1 Review findings (REQUEST CHANGES -> fixed)

The independent reviewer returned **REQUEST CHANGES**; every finding was fixed and the gate re-run:

- **HIGH — attempt >= 2 retry blocked after deployment left `cloning`.** Added
  `DeploymentStateMachine::advanceTo()` (build-phase order `queued < cloning < building < pushing`; ahead/same is a
  no-op, terminal immutable, otherwise delegates to strict `transition()`). `StartJob` and `ReportJobStep::markRunning`
  use it. Tests: attempt-2 resume feature test (`JobStepTest`) + `advanceTo` unit tests.
- **HIGH — installation token in git argv.** Auth moved to child-env `GIT_CONFIG_COUNT=1`,
  `GIT_CONFIG_KEY_0=http.https://github.com/.extraHeader`, `GIT_CONFIG_VALUE_0=AUTHORIZATION: basic <b64>` (fetch only;
  other git commands get no credential). Runner redacts both raw token and base64 form; logger handles Authorization
  headers. Clone/env/logger/process tests updated to assert argv contains no credential.
- **MEDIUM — `CANCELLED` terminal semantics.** Intentionally recorded as job/deployment terminal `failed` with
  `failure_code = CANCELLED` until DF-021 adds the `cancelled` state; documented in `STATE-MACHINES.md` §8,
  `WORKER-CONTRACTS.md` §10 and `API.md` §7, covered by a feature test.
- **MEDIUM — `/fail` could downgrade a succeeded step.** `FailJob::recordFailedSteps` keeps a succeeded reported step
  succeeded and fails the next non-succeeded build step (running first, else queued); if none exists all succeeded
  steps stay untouched. Runner advances `activeStep` to the next step before the post-report `assertActive()` so a
  late cancellation is attributed to the next step. Feature + worker tests added.
- **MEDIUM — overbroad metadata traversal check.** Replaced substring `..` rejection with segment-aware
  `/(^|[\/\\])\.\.($|[\/\\])/`; `1..2` now accepted, traversal segments still rejected. Request tests added.
- **LOW — unbounded failure code length.** `max:64` on `/fail` `code` and `/step` `error_code`; tests added.
- **LOW — doc corrections.** Worker README no longer calls `/start` pending and documents env-based git auth and
  token caching; `DEPLOYMENT.md` §6.1 says token is cached until 60 s before expiry.

A fresh reviewer pass on GitHub is still recommended once committed.

## 5. Follow-ups for the next pass (when commits are allowed)

1. Commit DF-018 in separable chunks (control plane + UI + docs/CI, then worker runtime if preferred) on a
   `feat/DF-018-build-worker` branch based on `feat/DF-017-leasing`; open PR with base `feat/DF-017-leasing`.
2. Move `workerWithCredential()` to `tests/Pest.php` so new feature files run in isolation.
3. Wire `workers/build-worker` into `docker-compose.yml` (rootless BuildKit sidecar + workspace volume) per
   `docs/DEPLOYMENT.md` §6.1.
4. Start DF-019: registry push, digest read-back from registry (never a tag), `POST /internal/jobs/{job}/complete`,
   `afterBuild` hook, digest stored on the deployment; then DF-020 logs.
