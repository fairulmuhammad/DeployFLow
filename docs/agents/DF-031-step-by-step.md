# DF-031 — Failure-injection suite (M7 Chunk 2)

Status: **implemented locally on `feat/DF-031-failure-injection` (stacked on DF-030 `e11fe30`), PR pending.**
Plan: `docs/agents/M7-plan.md` Chunk 2. Precondition: DF-030 evidence (FT-13/19/20) reused, not duplicated.

## Inventory outcome

FT tally before: **8 covered / 12 partial / 0 missing**. DF-031 closes every partial clause with
automated evidence in `tests/FailureInjection/` (new; `Pest.php` now binds it) or the worker suites,
plus two product fixes the inventory exposed (FT-02 audit, FT-18 retry).

## Delivered

- **FT-02 product fix:** `deployment.failed` audit — new `AuditAction::DeploymentFailed` +
  `App\Domain\Audit\Actions\AuditDeploymentFailed`, called in all three failure funnels
  (`FailJob` source `worker_fail`, `ReapExpiredLeases` `lease_expired`, `CompleteJob`
  `registry_verification`) inside the failure transaction, next to the DF-029 notify.
  Metadata = ids + failure_code + trigger + source only (never the worker message; sentinel-tested).
  Actor is `system`; worker actor_type tracked for DF-032/033. Assertions added to
  `JobFailureTest` (incl. no-retry-relevant GIT_AUTH_FAILED case), `LeaseReapingTest`, `JobCompleteTest`.
- **FT-18 product fix:** build-worker callbacks (`startJob`, `reportStep`, `failJob`, `completeJob`)
  now retry transient CP failures (status 0/network, 429, 5xx; 3 attempts, 1s/2s backoff, Retry-After
  honored) via a retrying client proxy in `runner.js` — mirroring the agent's /complete retry.
  Definitive 4xx (incl. 409) never retries; heartbeat/log-upload paths unchanged.
  CP handlers are idempotent, so replayed reports are safe (proven CP-side below + DF-030).
- **FT-04/FT-03** (`tests/FailureInjection/BuildFailureTest`): FT-04 seeds an Active blue release,
  uploads a build log, fails the build → deployment `BUILD_FAILED`, release byte-identical
  (status/slot/digest), log still retrievable, no deploy job. FT-03 drives
  clone✓ → build running → build failed `DOCKERFILE_MISSING` → `/fail` end-to-end.
- **FT-18 CP half + FT-14 CP chain** (`tests/FailureInjection/CallbackResilienceTest`):
  FT-18 switches the default DB connection to a bogus host mid-callback (500), restores it, and the
  identical step report then succeeds exactly once. FT-14 cancels through the real `CancelDeployment`
  action, observes `cancel_requested` on the signed job heartbeat, then `/fail CANCELLED` →
  deployment `cancelled` (worker abort + workspace cleanup proven in build-worker suite).
- **FT-15/FT-16 assertions:** seeded Active release asserted unchanged after cancel-after-activation
  409 (`DeploymentHistoryTest`) and after invalid rollback target 404s (`RollbackTest`).
  FT-16 expected result reconciled in `TESTING.md`: tenant-safe 404/409 (422 malformed-only) —
  the implemented contract was deliberate; the matrix row was wrong.
- **FT-05** (build-worker `runner.test.js`): single test — timeout error → `BUILD_TIMEOUT` fail
  payload at `build` → failed step report → workspace empty (partial artifact written then removed).
- **FT-08/FT-09/FT-12** (agent `runner.test.js`): FT-08 create-failure with previous blue seeded
  (blue untouched, no Traefik file); FT-09 health-failure with blue seeded (Traefik file
  byte-identical, blue running, green cleaned, no `/complete`); FT-12 complete retry on
  status-0 network disconnect then 500 (route reconciled to new, no failure path).
- **Helper extraction:** `workerWithCredential()` moved from `WorkerHeartbeatTest.php` to
  `tests/Pest.php` — standalone file runs (e.g. `RollbackTest` alone) now work; ~96 call sites unchanged.

## Verification

- PHP: `tests/FailureInjection` + amended suites **91 passed** (1197 assertions) in the targeted run;
  Deployments+Workers regression (incl. DF-030) re-run at chunk gate.
- Node (host Node 24; CI pins 22): build-worker **160/160**, deployment-agent **165/165**.
- Pint clean on touched PHP; PHPStan L8 (configured paths) clean.
- Local PHP invocation: see DF-030 handoff (compose env overrides required; pristine code fails
  identically without them).

## Review resolutions (independent reviewer, REQUEST CHANGES → addressed)

- **MEDIUM soft-deleted org audit loss:** `AuditDeploymentFailed` used `find()` (null for
  soft-deleted orgs → silent skip). Now `withTrashed()->findOrFail` (fail-closed, mirrors the
  succeeded path) + regression test with a soft-deleted org mid-flight.
- **MEDIUM FT-18 CP vacuity:** test now asserts the clone step is still `running`/unfinished before
  the retry and `succeeded`/finished after (count alone proved nothing); bogus DB endpoint changed
  to `127.0.0.1:1` (immediate connection-refused, no DNS variance).
- **MEDIUM retry branch coverage:** added worker tests for `startJob` retry, `completeJob` retry
  (ambiguous-processed case), status-0 predicate, 429 `Retry-After`, 3-attempt exhaustion, and
  `LeaseLostError` non-retry on `failJob`. `TESTING.md` FT-18 row now matches proven scope.
- LOW: `Retry-After` capped at 60s; the lost-response `lease_lost` cosmetic mislabel documented at
  the wrapper; FT-14 setup no longer bypasses the state machine (cancels during `cloning`);
  FT-04 asserts uri/activated/deactivated too; FT-15/16 assert deployment status / zero rollback
  rows; audit absence asserted on cancelled (FT-14) and deploy-complete (DeployCompleteTest)
  paths, and exactly-one asserted on the replayed `/fail`.

## Not implemented / deferred

- FT-12/FT-14 remain composition proofs across the CP↔worker boundary (no single-process
  CP+Node integration exists); each clause is asserted on its owning side and cross-cited in
  `TESTING.md` §7. A full live-stack drill is DF-032 staging evidence / M-progress residual.
- `AuditLog` actor_type `worker` emission (recorder change) — DF-032/033 chunk, flagged there.
- Build-worker `pushAndComplete` internal registry calls already retry (DF-019); FT-18 wrapper
  covers CP callbacks only, per matrix wording.

## Known issues

- FT-16 matrix deviation (422 → 404/409) is documented in `TESTING.md`; if the owner wants 422
  semantics instead, that is a contract change requiring its own chunk (I-14).
