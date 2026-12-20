# DF-017 — job leasing + reaper

**Branch:** `feat/DF-017-leasing` (merged via #20, stacked on DF-016 branch)
**Base:** `feat/DF-016-worker-registration` (`91938a5`)
**Scope:** DF-017 only. No `start` endpoint (DF-018), no step/log/complete/fail/config endpoints (DF-018e/019/020/
022/023), no deployment creation or state machine (DF-021), no payload builders (DF-021/023).
**Skill:** `@breaking-down-tasks`

## Read first
`AGENTS.md` → `docs/GLOSSARY.md` → `docs/ARCHITECTURE.md` → `docs/agents/M4.md` → `docs/TASKS.md` DF-017 →
`docs/WORKER-CONTRACTS.md` §1, §4, §10, §11 → `docs/STATE-MACHINES.md` §3, §8 → `docs/DATA-MODEL.md` §8
(deployments, worker_jobs) → `docs/adr/ADR-013*` → `docs/TESTING.md` SEC-10/12, FT-11.

## Requirements / acceptance (`docs/TASKS.md` DF-017)
- `FOR UPDATE SKIP LOCKED` claim, lease token, renewal, reaper, backoff, partial unique index.
- Exit: SEC-10/12; FT-11 applied to build jobs.

## Decisions recorded in this PR
- **Deployments substrate pulled forward.** DATA-MODEL requires `worker_jobs.deployment_id` FK + composite FK to
  `deployments(organization_id, id)`, and the §8 reaper table fails deployments on lease exhaustion. Rather than
  deferring FKs (deviation), DF-017 creates `deployments` per DATA-MODEL verbatim (composite FKs to
  applications/environments, partial-unique idempotency index, rollback/finished checks). No lifecycle logic —
  `DeploymentStateMachine` remains DF-021 (I-6 untouched: the reaper's deployment write is the documented §8
  terminal transition only, guarded to non-terminal states). Self-FK is added in a separate `Schema::table`
  (Laravel's grammar emits it before the PK index exists on PostgreSQL).
- **Type matching:** claimable types = declared ∩ worker-eligible (build worker → build; deploy worker →
  deploy/rollback). Empty intersection, draining worker, or exhausted capacity → `204` (claim is a poll, never an
  error).
- **Capacity:** one job per claim call; slots = `min(claim.capacity, workers.max_concurrency) − live leases
  (leased|running)`. Workers loop claim calls to fill capacity.
- **Payload storage:** `worker_jobs.payload` holds job-specific fields only; claim synthesizes the DF-015
  envelope (`job_id`, `job_type`, `contract_version`, `lease_token`, `lease_expires_at`, `deployment_id`,
  `organization_id`, `attempt`, `max_attempts`). Runtime schema validation is test-time only — `opis/json-schema`
  is dev-only (promoting it would need a stop-and-ask decision); builders DF-021/023 must validate at dispatch.
- **Renewal guard:** uniform `409 LEASE_LOST` for unknown job, wrong worker, wrong token, non-live status, or
  expired lease (SEC-10/12; `JOB_NOT_CLAIMABLE` stays reserved/unused). Cancellation comes from
  `deployments.cancellation_requested_at`; deadline = requested + `cancellation_ack_seconds` (120).
- **Reaper:** batch of 100/run, `SKIP LOCKED`, leased+running expiry. Requeue: clear lease, `LEASE_EXPIRED`,
  `available_at = now + min(30·2^(attempts-1), 600)`. Terminal: `failed` + `WORKER_LOST`, deployment →
  `failed`/`WORKER_LOST` (finished_at set only when transitioning from non-terminal). Scheduled
  `everyThirtySeconds()` (STATE-MACHINES §8 cadence); `reaper_interval_seconds` config added for documentation.
- **`start` endpoint deferred to DF-018** (leased → running). Renewal and reaper already accept both `leased`
  and `running`, so DF-018 only adds the transition + schema.
- **Tenant scope:** claim/renew/reap are platform operations — they bypass `BelongsToOrganizationScope`
  explicitly and enforce ownership by `worker_id` + lease token (I-12). User-facing reads stay tenant-scoped.

## Implemented
- Migrations: `deployments` (full DATA-MODEL §8 spec) and `worker_jobs` (composite FK, `(status, available_at)`
  + `(worker_id, status)` indexes, partial unique one-live-lease per `(deployment_id, job_type)`).
- Models `Deployment` + `WorkerJob` (tenant-scoped), enums `DeploymentStatus` (with `isTerminal()`),
  `DeploymentTrigger`, `WorkerJobStatus`, `WorkerJobType` (`defaultMaxAttempts`, `forWorkerType`), factories
  (DeploymentFactory builds the org→installation→repository→application→environment chain).
- `ClaimJob` (transactional SKIP LOCKED claim, envelope synthesis), `RenewLease` (guard + extension +
  cancellation read), `ReapExpiredLeases` (batch requeue/fail + deployment propagation); `LeaseLost` exception
  + central 409 renderer; `POST /internal/jobs/claim` and `POST /internal/jobs/{job}/heartbeat` on the DF-016
  signed-route stack; `Worker::jobs()` relation.
- Config: `workers.reaper_interval_seconds`, `workers.cancellation_ack_seconds` (+ `.env.example`).

## Verification
- Targeted (`tests/Unit/Workers` + `tests/Feature/Workers`): **138 passed / 722 assertions** — includes
  contract-valid claim payload (validated against `claim-response.schema.json` in-test), 204 paths, eligibility,
  capacity, oldest-first, SEC-10 (expired renewal → 409, job recoverable), SEC-12 (other worker / wrong token →
  409), FT-11 full crash→requeue→reclaim→exhaust→`WORKER_LOST` arc under `travelTo`, backoff table.
- Full Pest: **476 passed / 2288 assertions** (DF-016 baseline 446 / 2171).
- Pint **257 files**; PHPStan L8 clean; `tsc --noEmit`; `npm run build`; contract stub 38/38; migrations
  fresh → rollback → migrate on `deployflow_test`; `git diff --check` clean.

## Remaining gaps (deliberate, owners named)
- No `start` endpoint (DF-018); jobs stay `leased` until then and step reporting (DF-018e) will require it.
- No deployment creation, payload builders, or state-machine guards (DF-021/023); tests seed rows via factories.
- Full §8 reconciliation (stuck deployments, active releases, stale outbox) is DF-021; DF-017 reaps leases only.
- Claim does not runtime-validate stored payloads (test-time only; builders must validate at dispatch, DF-021).
- Concurrency proof is sequential-claim + partial-unique-index backstop; a true parallel-transaction race test
  remains a TESTING §7 aspiration (no sleeps used either way).
- DF-016 carry-overs: web-bucket internal routes, no revocation endpoint/audit (DF-022).
