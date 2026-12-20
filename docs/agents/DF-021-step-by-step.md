# DF-021 — deployment state machine, events, outbox (step by step)

Status: **implemented locally on `feat/DF-021-state-machine` (off `main` @ `5a13711` incl. DF-015…020 + compose wiring), merged #24.**
First commit on this branch is the docs status refresh (M4 complete / M5 in progress).

Read first: `docs/STATE-MACHINES.md` (§1–§9), `docs/DATA-MODEL.md` §deployment_events/§outbox_messages, ADR-011,
ADR-022, ADR-014, `docs/WORKER-CONTRACTS.md` §5/§6/§10.

## 1. Scope (delivered vs deferred)

- **State machine completion:** full §1 table incl. `deploying -> health_checking`, `health_checking -> succeeded`,
  all non-terminal `-> cancelled`, `queued -> failed` (reaper formalized); guards (digest for deploying/succeeded,
  failure_code for failed, `finished_at` stamps); `advanceTo` over the full phase order.
- **Events:** `deployment_events` migration/model; every transition writes its event in the same transaction
  (message `"{from} → {to}"`, metadata `{from,to}` + `failure_code` on failed; creation `"none → queued"`).
  Callers MUST hold the deployment row `FOR UPDATE` (documented on the machine; all current callers comply).
- **Creation:** `CreateDeployment` action — org-coherence + gate inside the env/application locks, active-deployment
  conflict (`DEPLOYMENT_ALREADY_RUNNING` 409), idempotent replay (org-scoped, full-identity compare →
  `IDEMPOTENCY_KEY_REUSED`), attempt-1 step seeding per trigger, creation event + `deployment.queued` outbox +
  audit, atomically. `rollback` trigger rejected until DF-028.
- **Dispatch:** build/deploy payload builders (contract-shaped; deploy `env_keys` names-only) + outbox consumers
  (`HandleDeploymentQueued` / `HandleDeploymentDeployRequested` / `HandleDeploymentCancelRequested`, idempotent
  on outbox id) + generalized `OutboxRelay`. `CompleteJob` writes `deployment.deploy_requested` in the
  transition transaction. Stored payloads carry internal `outbox_id`, stripped by `ClaimJob` at claim time
  (build_jobs' empty `build_args` re-objectified there — JSON round-trip guard).
- **Cancellation:** `CancelDeployment` (queued immediate: cancel queued+leased jobs, skip live steps, machine
  cancel; running: `cancellation_requested_at` + event + outbox, status unchanged; succeeded →
  `CANNOT_CANCEL_AFTER_ACTIVATION`); cancel consumer transitions the deployment when no live job remains;
  `ClaimJob` skips terminal/cancel-requested deployments; worker `CANCELLED` maps to `cancelled` only when
  requested (else DF-018 failed semantics); reaper propagates via machine.
- Deferred: HTTP create/cancel endpoints (DF-026), deploy/rollback step reporting + agent (DF-022/023),
  health gate (DF-024), releases/blue-green (DF-025).

## 2. Tenant scoping

DF-021-owned code establishes `TenantContext` before scoped queries (review round: all `withoutGlobalScope`
bypasses removed from DF-021 files). One discovery-only exception remains and is allow-listed in
`docs/SECURITY.md` §3: `ResolvesDeploymentTenant` reads `organization_id` (payload, then deployments row) solely
to establish context. Idempotency replay is org-scoped and coherence-validated before any return (I-2).

## 3. Verification (lead re-run after integration)

- Suites (container, `APP_ENV=testing`): Unit/Workers **140**, Feature/Workers **141**, Feature/Deployments
  **27** (= 308; agent also reported full Pest **641 passed**). Pint **334 files PASS**; PHPStan L8 clean;
  migration rollback → migrate OK; payload builders schema-validated (build via claim round-trip).
- Independent review round 1: REQUEST CHANGES (3 HIGH incl. build_args claim round-trip breaking every created
  job, unlisted scope bypasses, unscoped idempotency replay; 5 MEDIUM; LOWs) — all fixed; re-review in PR thread.

## 4. Follow-ups

- DF-022: deployment-agent auth groundwork (deploy-type workers already registrable/claimable) + `GET /jobs/{job}/config`
  (lease-guarded, audit `worker.config_access` keys-only) + deploy step reporting generalization.
- DF-023: `workers/deployment-agent` service (Docker runtime adapter over the socket, pull-by-digest only);
  DF-024 health gate; DF-025 blue-green + releases (deploy payload `previous_release` is `null` until then).
- HTTP create/cancel endpoints + `DeploymentPolicy` with DF-026.
