# DF-022 — deployment-agent auth groundwork + runtime config (step by step)

Status: **implemented locally on `feat/DF-022-agent-auth` (off `main` @ `63da57d`), PR pending.**

Read first: `docs/WORKER-CONTRACTS.md` §6–§8/§10, `docs/STATE-MACHINES.md` §1/§3/§4, ADR-013.

## 1. Scope (delivered vs deferred)

- **Config endpoint** `GET /internal/jobs/{job}/config`: deploy/rollback only, live-lease holder check
  (signature worker id + `worker_id` + live window; uniform `409 LEASE_LOST`), fail-closed `env_keys` filtering,
  decrypted values to the holder only, `Cache-Control: no-store`, audit `worker.config_access` (keys + worker id,
  never values) in the same transaction. Malformed payload health/port → `409 STATE_CONFLICT` before audit.
- **Deploy job lifecycle server-side:** `StartJob` generalized (deploy/rollback: advance to `deploying`, seed/
  promote `pull`); `ReportJobStep` generalized to the deploy sequence with `deploying -> health_checking` on
  `health_check` running; `FailJob` generalized (per-type sequences, next-non-succeeded). `queued -> deploying`
  machine edge is rollback-only (plain deploy on `queued` rejected at start and at step report).
- Deferred: the agent itself (DF-023), deploy-job `complete` semantics (DF-023/025 — still `409` build-only),
  health gate (DF-024), releases/blue-green (DF-025). Deploy-type registration + claim eligibility already
  existed (DF-016/017) and are exercised by the new tests.

## 2. Verification (lead re-run after integration)

- Feature/Workers: **162 passed** (incl. `ConfigAccessTest` 5, `DeployJobStepTest` 7); Pint **338 files PASS**;
  PHPStan L8 clean. (One transient shared-test-DB flake observed locally; CI fresh DB is authoritative.)
- Independent review: REQUEST CHANGES (3 MEDIUM: fail-open env filter, unscoped `queued -> deploying`,
  doc updates; LOWs) — fixed; re-review verdict in PR thread.

## 3. Follow-ups

- DF-023: `workers/deployment-agent` (Node service like the build worker): claim deploy/rollback jobs, fetch
  config, pull by digest only, create container via Docker runtime adapter, report steps, fail/complete.
- DF-024: health gate semantics in agent + `health_checking -> succeeded` completion guards.
- DF-025: releases table, slot allocation, Traefik switch + verification, rollback completion.
