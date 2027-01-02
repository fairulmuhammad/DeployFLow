# Tasks

Executable breakdown of blueprint §12. Each task is independently reviewable and ends in a working, tested increment.

**Rules**
- Do not start a task whose `Depends` are not done.
- One branch per task: `feat/DF-0NN-slug`.
- The "Exit" column names the test/proof that closes the task; a task is not done without it.
- Update this file when scope changes (same PR).

Size: **S** ≤ 1 day, **M** 1–3 days, **L** 3–7 days. Estimates assume one focused developer with working context.

---

## 1. Dependency graph

```mermaid
flowchart LR
  subgraph M0
    DF001 --> DF002 --> DF003 --> DF004
  end
  M0 --> M1
  subgraph M1
    DF005 --> DF006 --> DF007 --> DF008
  end
  M1 --> M2
  subgraph M2
    DF009 --> DF011
    DF010 --> DF011
  end
  M2 --> M3
  subgraph M3
    DF012 --> DF013 --> DF014
  end
  M3 --> M4
  subgraph M4
    DF015 --> DF016 --> DF017 --> DF018 --> DF019 --> DF020
  end
  M4 --> M5
  subgraph M5
    DF021 --> DF022 --> DF023 --> DF024 --> DF025
  end
  M5 --> M6
  subgraph M6
    DF026 --> DF027
    DF026 --> DF028
    DF026 --> DF029
  end
  M6 --> M7
  subgraph M7
    DF030 --> DF031 --> DF032 --> DF033
  end
  M7 --> DF034
  DF010 --> DF035
  DF021 --> DF035
  DF035 --> DF034
  DF036 --> DF037
  DF036 --> DF034
  DF037 --> DF034
  DF038 --> DF034
  DF039 --> DF034
```

---

## 2. Task index

| ID | M | Title | Depends | Size | Exit |
|---|---|---|---|---|---|
| DF-001 | M0 | Initialize Laravel 13 project | — | S | app boots, `/up` returns 200 |
| DF-002 | M0 | PostgreSQL, Redis, S3, registry in compose | DF-001 | S | migrations run, connections verified |
| DF-003 | M0 | Architecture docs + ADRs | DF-001 | S | docs reviewed, ADRs 001–022 present |
| DF-004 | M0 | CI pipeline | DF-001, DF-002 | S | PR shows green `ci.yml` |
| DF-005 | M1 | Authentication | DF-004 | M | auth feature tests (PRD §4) |
| DF-006 | M1 | Organizations + invitations + members | DF-005 | M | membership flow tests |
| DF-007 | M1 | RBAC policies | DF-006 | M | `AuthorizationMatrixTest` |
| DF-008 | M1 | Tenant isolation tests | DF-007 | S | `TenantIsolationTest` (SEC-01…03,19) |
| DF-009 | M2 | GitHub App install + repository sync | DF-008 | M | callback + sync tests |
| DF-010 | M2 | Webhook endpoint + dedupe | DF-009 | M | SEC-05…07 |
| DF-011 | M2 | Repository management UI/actions | DF-009, DF-010 | M | repo list/selection tests |
| DF-012 | M3 | Application CRUD | DF-011 | M | app tests + archive rules |
| DF-013 | M3 | Environment CRUD | DF-012 | M | env tests + branch config |
| DF-014 | M3 | Encrypted environment variables | DF-013 | M | SEC-13,14; `RedactionTest` |
| DF-015 | M4 | Worker contract + schemas | DF-014 | S | contract tests wired |
| DF-016 | M4 | Worker registration + heartbeat | DF-015 | M | register/heartbeat/offline tests |
| DF-017 | M4 | Job leasing + reaper | DF-016 | M | lease tests, SEC-10/12 |
| DF-018 | M4 | Git checkout + isolated build | DF-017 | L | FT-01…05; digest reported |
| DF-019 | M4 | Registry push + digest capture | DF-018 | M | FT-06/07; digest stored |
| DF-020 | M4 | Build log capture + redaction | DF-019 | M | SEC-15; logs in S3 |
| DF-021 | M5 | Deployment state machine | DF-020 | M | `DeploymentStateMachineTest` |
| DF-022 | M5 | Deployment agent auth | DF-021 | M | SEC-11/12 |
| DF-023 | M5 | Container deployment | DF-022 | L | FT-08; digest pull only |
| DF-024 | M5 | Health check + gate | DF-023 | M | FT-09; `HealthGateTest` |
| DF-025 | M5 | Blue-green switch + retention | DF-024 | L | FT-10/12; I-9/I-10 |
| DF-026 | M6 | Deployment history + timeline | DF-025 | M | history tests, tenant scoping |
| DF-027 | M6 | Log viewer (polling, later SSE) | DF-026 | M | SEC-13; pagination tests |
| DF-028 | M6 | Rollback | DF-026 | M | FT-16/17; digest reuse |
| DF-029 | M6 | In-app failure notifications | DF-026 | S | dedupe + read tests |
| DF-030 | M7 | End-to-end idempotency | DF-029 | M | SEC-08/09, FT-13/19/20 |
| DF-031 | M7 | Failure-injection suite | DF-030 | L | FT-01…20 automated |
| DF-032 | M7 | Observability (logs, metrics, alerts) | DF-030 | M | dashboards + metric assertions |
| DF-033 | M7 | Security review | DF-031, DF-032 | L | SEC-01…20 all green |
| DF-034 | M8 | Release + documentation | DF-033, DF-035…DF-039 | M | acceptance script passes; duplicate-webhook + prod evidence recorded |
| DF-035 | M8 | Push webhook auto-deploy (FR-009) | DF-010, DF-021 | M | verified push → one deployment per matching env; duplicate delivery safe; matrix + live rehearsal |
| DF-036 | M8 | Public homepage + product framing | - | M | guest/auth `/` explain product/pipeline/limits; no milestone/task data in runtime; tests + browser check |
| DF-037 | M8 | Organization dashboard + post-login home | DF-036 | M | org-scoped dashboard: in-flight/recent deployments, environments, failures, onboarding; role + tenant tests; no N+1 |
| DF-038 | M8 | Deploy dialog: active release + branch head | DF-026 | M | active release + resolved branch head shown; GitHub failure fallback; feature + browser tests |
| DF-039 | M8 | UI homework: DataTable controls, log download | DF-037 | S | optional DataTable controls wired to server params; download via content proxy; Vitest only if approved |

---

## 3. Current position (2026-12-29)

M0–M7 are complete and merged. M8 (DF-034) is in progress: **v1.0.0 is released** (GHCR images + GitHub
Release, demo repo `fairulmuhammad/deployflow-demo`, release notes in `docs/releases/v1.0.0.md`), and the
live staging rehearsal cycle is proven — good deploy → `BROKEN=1` variant rejected at the health gate with
the previous release untouched → second deploy flips slots → rollback restores the earlier digest — including
two activation fixes merged in #57 (Host-header transport in route verification; green-first slot).
Remaining DF-034 exit items are owner-blocked: production inputs/deploy, the duplicate-webhook rehearsal
(needs a public webhook URL), and second-person PRD §10 acceptance. Per-task detail lives in
`docs/agents/DF-0NN-step-by-step.md`; the chronological record is `AGENTS.md` §11.

**FR-009 push webhook auto-deploy (found open 2026-12-29; implemented by DF-035 on
`feat/DF-035-push-auto-deploy`, pending PR/merge):** verified, deduplicated `push` events for active installations
and registered repositories now call `TriggerPushDeployments`, which creates one deployment per matching
`is_auto_deploy` environment through `CreateDeployment` (`trigger_type=webhook`, `triggered_by=null`,
`source_event_id`, deterministic key `webhook:<delivery_id>:<environment_id>`). Tests and verification:
`docs/agents/DF-035-step-by-step.md`; the live duplicate-webhook rehearsal remains in DF-034 acceptance.

### Accepted next sequence (2026-12-29)

Owner accepted the Phase 0 v1-closeout sequence from `docs/POST-V1.md`: finish v1 (FR-009 + product-facing
homepage/dashboard + remaining UI-contract gaps + DF-034 acceptance) before any post-v1 feature. Work starts
2026-12-30. Execution plan: `docs/agents/V1-CLOSEOUT-plan.md`.

| Order | Task | Work | Start rule |
|---:|---|---|---|
| 1 | DF-035 | FR-009 push webhook auto-deploy | Implemented locally, pending PR/merge; unblocks the duplicate-webhook rehearsal |
| 2 | DF-036 | Public homepage + product framing | Can run parallel with DF-035; auto-deploy copy only after DF-035 merges |
| 3 | DF-037 | Organization dashboard + post-login home | After DF-036; update API §8/UI-SPEC §5.1 in the same PR |
| 4 | DF-038 | Deploy dialog active release + branch-head resolution | Parallel with DF-036/037; no file overlap with DF-035 |
| 5 | DF-039 | Remaining UI homework (DataTable, log download) | After DF-037; Vitest helper tests only if approved |
| 6 | DF-034 closeout | Duplicate-webhook rehearsal, production deploy, second-person PRD §10 acceptance | After DF-035 and the closeout tasks; owner inputs |

No post-v1 feature (approvals, canary, previews, multi-host, external notifications) starts before DF-034
closes.

| Milestone | Status | Key merges |
|---|---|---|
| M0 Foundation | Complete | CI green since PR #5 |
| M1 Identity & tenancy | Complete | DF-005…DF-008 |
| M2 GitHub integration | Complete | DF-009…DF-011 (#5–#7), fail-closed fix #10 |
| M3 Applications | Complete | DF-012 (#8), DF-013 (#9), DF-014 (#13) |
| M4 Build pipeline | Complete | DF-015…DF-020 (#14, #20–#23) |
| M5 Deployment engine | Complete | DF-021…DF-025 (#24–#28) |
| M6 Visibility & recovery | Complete | DF-026…DF-029 (#30–#33) |
| M7 Security & reliability | Complete | DF-030…DF-033 (#36–#39), sweep #40 |
| M8 Release | In progress | v1.0.0 released (#44–#47, #55–#57); DF-035 implemented pending PR; prod + acceptance pending |

### 3.1 Carry-over notes

These are deliberate gaps, not bugs. Each names the task that owns it so nothing silently disappears.

**DF-011 — repositories**
- Repository *registration* and *archive* are not separate endpoints: selection happens through `repositories.sync`
  and the selected repository is bound to an application. Revisit only if a task needs independent lifecycle control.
- Nothing emits `REPOSITORY_UNAVAILABLE` on deployment creation yet because no deployment caller exists. The exception
  and its renderer are in place; the caller (DF-023 / DF-025) must invoke `RepositoryAvailability` first.
- `installation_token_failed` is mapped to `REPOSITORY_UNAVAILABLE`; there is no retry/backoff around token requests
  yet because sync is user-triggered, not queued.

**DF-012 — applications**
- Build configuration is validated against `WORKER-CONTRACTS.md` §5 but never sent to a worker (no dispatch until M4).
- No variables, no deployment caller. `ApplicationDeploymentGate` is written and tested but has no HTTP caller.

**DF-013 — environments**
- No delete/archive by design: `status = disabled` is the off switch, and disabling blocks new work with
  `ENVIRONMENT_DISABLED` (409). If an environment ever needs hard removal, that is a new task plus an ADR.
- `is_auto_deploy` is consumed by the push webhook path since DF-035 (`TriggerPushDeployments` matches only
  environments with `is_auto_deploy = true` and the pushed branch).
- `public_host` is allocated and unique, but Traefik file-provider routing is not written until DF-025. Until then the
  host is metadata only.
- `EnvironmentDeploymentGate` has no production caller yet; DF-023/DF-025 must run it before creating a deployment.

**DF-014 — variables (merged, PR #13)**
- Implemented on `feat/DF-014-environment-variables`: encrypted cast, write-only API, reserved-key rejection, key-only
  audit rows, `RedactionTest`, and the `Environments/Show` variables table.
- Gate: targeted Pest **94 / 445**, full Pest **338 / 1566**, Pint **204 files**, PHPStan L8, `tsc --noEmit`,
  `npm run build`, migration rollback → migrate, `git diff --check`.
- Remaining gap is deliberate: nothing delivers values to a deploy agent or writes them into a container until the
  M4/M5 worker contract (`WORKER-CONTRACTS.md` §7) and the M6 log-viewer redaction land.
- Contract note: the session-authenticated JSON variables endpoints in `API.md` §5 are the documented exception to
  ADR-012's Inertia-first transport; reconcile in an ADR before broadening the public API.
- Known gaps: `Redactor` has no production caller until M4/M6; variable lists are unpaginated; SEC-14 is a
  configuration guard, not a runtime build-arg proof (DF-018).

**DF-015 — worker contract + schemas**
- Implemented on `feat/DF-015-worker-contracts`: draft 2020-12 schemas in `workers/contracts/` (`common`,
  registration, claim, build/deploy/rollback jobs, build/deploy complete, step, logs, job heartbeat, fail, config),
  manifest fixtures (18 valid / 15 invalid, fake secrets only), `WorkerFailureCode` enum synced to `ERROR-CODES.md`
  §2, Pest harness `tests/Unit/Workers/WorkerContractTest.php`, worker-side stub
  `workers/contracts/bin/validate-fixtures.php` + CI step. `opis/json-schema` added dev-only (approved exception to
  the pinned stack; `AGENTS.md` §5 updated). Also patched `guzzlehttp/guzzle` in `composer.lock` (Dec 17 advisory;
  separable from DF-015).
- Gate: targeted Pest **61 / 416**, full Pest **399 / 1982**, Pint **208 files**, PHPStan L8, `tsc --noEmit`,
  `npm run build`, contract stub 33 cases / 0 mismatches, `composer audit` clean, `git diff --check`.
- Deliberate gaps: no payload builders or internal endpoints yet (DF-016/017) — the harness validates manifest
  fixtures in their place; `POST /internal/jobs/{job}/start` was removed from `API.md` §7 until DF-017 specs its
  payload (`workers/heartbeat` was specced by DF-016); the log `content` limit is character-based in schema
  (byte limit enforced in DF-020); digest/uri cross-field equality is asserted by the harness, not schema.

**DF-016 — worker registration + heartbeat**
- Implemented on `feat/DF-016-worker-registration`: `workers` + `worker_credentials` migration (DATA-MODEL);
  `RegisterWorker` (bootstrap token fail-closed, 32-byte secret returned once and stored encrypted, rotation only
  after revocation/expiry, `type` immutable, duplicate active name → `WORKER_NAME_TAKEN` 409);
  `VerifyWorkerSignature` HMAC middleware (canonical string pinned by test, signature verified before nonce
  consumption, per-worker nonce cache, generic `401 WORKER_UNAUTHORIZED`); `POST /internal/workers/heartbeat` +
  schemas (offline-revival exempt from the status check, `draining` preserved); `MarkOfflineWorkers` sweep
  scheduled every minute; registration throttled 5/min/IP, signed API 600/min/worker post-auth.
- Gate: targeted Pest **108 / 605**, full Pest **446 / 2171**, Pint **233 files**, PHPStan L8, `tsc --noEmit`,
  `npm run build`, contract stub 38/38, migration fresh → rollback → migrate, `git diff --check`.
- Deliberate gaps: no revocation endpoint yet (operator action deferred; middleware honors `revoked_at` and
  rotation is tested via seeded revocation); registration/heartbeat not audited (`AuditRecorder` requires an
  organization — platform audit lands with DF-022); the sweep transitions only `online` → `offline` (DF-017 owns
  lease reaping and full state reconciliation).

**DF-017 — job leasing + reaper**
- Implemented on `feat/DF-017-leasing`: `deployments` substrate pulled forward per DATA-MODEL (full columns,
  composite FKs, partial-unique idempotency, checks; state machine remains DF-021) + `worker_jobs` (composite FK,
  partial unique one-live-lease per `(deployment_id, job_type)`); `POST /internal/jobs/claim`
  (`FOR UPDATE SKIP LOCKED`, worker-type eligibility ∩ declared types, capacity = min(claim, max_concurrency) −
  live leases, draining → 204, envelope synthesized from stored payload); `POST /internal/jobs/{job}/heartbeat`
  renewal (uniform `409 LEASE_LOST`, cancellation from `deployments.cancellation_requested_at`);
  `ReapExpiredLeases` every 30 s (requeue + backoff `min(30·2^(attempts-1),600)` with `LEASE_EXPIRED`, else
  `failed` + `WORKER_LOST` incl. deployment propagation).
- Gate: targeted Pest **138 / 722**, full Pest **476 / 2288**, Pint **257 files**, PHPStan L8, `tsc --noEmit`,
  `npm run build`, contract stub 38/38, migration fresh → rollback → migrate, `git diff --check`.
- Deliberate gaps: no `start` endpoint (leased → running lands in DF-018; renewal/reaper already accept both
  states); payload builders and deployment creation are DF-021/023 (tests seed `worker_jobs` rows directly);
  claim-time schema validation is test-time only (`opis/json-schema` is dev-only — runtime validation would need
  it promoted); full §8 reconciliation table is DF-021.

**DF-018 — build worker + build-phase control plane (merged via #20)**
- Control plane: `deployment_steps` migration (DATA-MODEL §7, CHECKs, unique `(deployment_id, name, attempt)`),
  `DeploymentStep` model/enums/factory + `Deployment::steps()`, partial `DeploymentStateMachine` (build-phase
  transitions, terminal immutability, failure-code guard, `IllegalDeploymentTransition` → 409), shared `LeaseGuard`
  (platform-scoped lock + uniform `409 LEASE_LOST`), and `POST /internal/jobs/{job}/start`, `/step`, `/fail` on the
  DF-016 signed-route stack. `/step` enforces build-job steps `clone|build|push`, `attempt == job.attempts`,
  predecessor-succeeded ordering, idempotent `(step,status,attempt)` repeats, metadata secret/path validation;
  `/fail` maps unknown/out-of-stage codes to `INTERNAL_ERROR`, ignores the advisory `retriable` flag, fails the
  deployment via the state machine, marks the reported step failed and other live steps skipped, and is idempotent
  for terminal jobs/deployments.
- Build worker (`workers/build-worker`, Node 22 ESM, zero dependencies, `node --test`): config validation, HMAC
  signed HTTP client matching `WorkerRequestVerifier` byte-for-byte (pinned vector), JSON logger with redaction,
  no-shell process runner with process-group kill on timeout/abort, mkdtemp workspace removed in `finally`, safe
  clone at exact `commit_sha` (per-command auth header, never persisted/logged; 2 retries with 5/15 s backoff,
  `GIT_AUTH_FAILED`/`COMMIT_NOT_FOUND`/`GIT_CLONE_FAILED`), Dockerfile/context/build-arg validation,
  `buildctl` rootless BuildKit build to an OCI tar (`DOCKERFILE_MISSING`/`BUILD_TIMEOUT`/`BUILD_OOM`/`BUILD_FAILED`),
  runner with 30 s heartbeat, cancel (`CANCELLED`), `LEASE_LOST` discard, step reporting, graceful SIGTERM/SIGINT.
  DF-018 stops after `build` succeeds (job stays `building`; push/digest/`complete` is DF-019, logs DF-020).
- Homepage overview (`HomeController` + `Home.tsx`) refreshed to show milestones/tasks (M4 in progress, PRs #14–#16
  open, DF-018 in progress).
- Gate: targeted (`tests/Feature/Workers` + `tests/Unit/Workers`) **198 / 1275**, full Pest **537 / 2898**, Pint
  **284 files**, PHPStan L8 clean, `tsc --noEmit`, `npm run build`, contract stub 38/38, worker **84 / 84**,
  migration fresh → rollback → migrate on `deployflow_test`.
- Review: initial REQUEST CHANGES (2 HIGH, 3 MEDIUM, 2 LOW), all fixed: retry resume (`advanceTo` never moves the
  deployment backwards, attempt-2 test), installation token moved from git argv to child-env `GIT_CONFIG_*`,
  `CANCELLED` recorded as terminal `failed`/`CANCELLED` until DF-021 (documented + tested), `/fail` never downgrades
  a succeeded step, segment-aware metadata traversal check, `max:64` failure codes, README/DEPLOYMENT corrections.
- Deliberate gaps: no `complete`/logs/config endpoints (DF-019/020/022–023); `DeploymentStateMachine` is a partial
  build-phase slice (DF-021 owns the full table, events, and I-7 outbox); no retry semantics or reaper integration
  for worker-reported failures; `workerWithCredential()` helper still lives in `WorkerHeartbeatTest.php` so the
  new feature files need the directory/full suite run.

**DF-019 — registry push + digest capture (merged #20/#21)**
- Control plane: `RegistryGateway` (`app/Infrastructure/Registry/`) with `RegistryReference` parsing (allowlisted
  host checked before any network call), `LocalRegistry` (`registry:2` HTTP API, digest from
  `Docker-Content-Digest` or sha256 of the manifest body), `GhcrRegistry` (token flow + manifest GET), and
  `FakeRegistryGateway` for tests; bound by `deployflow.registry.driver`. `POST /internal/jobs/{job}/complete`:
  422 `REGISTRY_NOT_ALLOWED` / `IMAGE_REFERENCE_INVALID` with no state change; registry verification outside the
  transaction, applied only inside the lease-validated one — verified completes the job, persists
  `image_uri`/`image_digest`, and transitions `pushing -> deploying` (state machine guard requires the digest);
  missing/mismatched/auth/unavailable fails job + push step + deployment
  (`DIGEST_MISMATCH`/`REGISTRY_AUTH_FAILED`/`REGISTRY_UNAVAILABLE`), no deploy job. Idempotent replay → `204`.
  No events/outbox (DF-021, I-7). No migration: digest columns exist since DF-017.
- Build worker: default post-build is now push + `/complete` (the DF-018 stop-after-build default is removed;
  `deps.afterBuild` still overrides in tests). Re-runs the same `buildctl` inputs with
  `type=image,name=<host>/<repo>:<tag>,push=true`; credentials only via a per-job `DOCKER_CONFIG` dir (0700/0600,
  deleted in `finally`), never argv/logs. Digest read back from the registry and compared with the OCI tar's local
  manifest digest (`index.json`, minimal ustar reader). 600 s timeout; retriable failures retry 3 times after the
  first attempt (5/15/45 s backoff); auth/digest failures never retry. Config: `REGISTRY_HOST` (required, must
  equal payload registry), `REGISTRY_SCHEME`, optional credentials/prefix/timeout/retries.
- Gate (lead-run): workers feature+unit **262 passed** (incl. `JobCompleteTest`, `RegistryGatewayTest`,
  contract harness), worker **113 / 113**, Pint **299 files**, PHPStan L8 clean. Reviewer REQUEST CHANGES
  (CRITICAL: docker-config inside the build context could bake registry creds into the image; HIGH: worker GHCR
  read-back lacked the Bearer flow, `GhcrRegistry` didn't bind the URI host, `/complete` didn't bind the reported
  image to the job payload; MEDIUM/LOW: lease-before-registry ordering, CP verification retry, read-back
  timeout/body cap, streamed tar reads, classification regexes, redirect/scheme hardening, pushing-status assert)
  — all fixed in a second round and re-verified. Full-suite note: on this host's
  container mount, unrelated pre-existing failures (e.g. `TenantIsolationTest`) reproduce identically on clean
  DF-018 HEAD — environment artifact, not DF-019.
- Deliberate gaps: no `/logs` (DF-020), no events/outbox/deploy dispatch (DF-021), no `ghcr` credentials required
  in dev (anonymous token attempt only when unconfigured).

**DF-020 — build logs + redaction (merged #23)**
- Control plane: `deployment_logs` migration (DATA-MODEL §7 exactly; no `organization_id`, no `updated_at`),
  `DeploymentLog` model/factory, `LogStore` (`S3LogStore` over `logs.disk`/`LOG_DISK`, `FakeLogStore` for tests),
  `POST /internal/jobs/{job}/logs` (lease-guarded; redacts before storage; 64 KiB byte limit → 422; step must
  exist for the attempt → 409; identical duplicate → 204, conflicting reuse → `409 LOG_SEQUENCE_CONFLICT`;
  unique-race re-read + orphan cleanup; content never logged), `PruneOldDeploymentLogs` daily (objects+rows,
  `logs.retention_days` default 30), read path `GET /deployments/{deployment}/logs` (tenant-scoped binding →
  cross-tenant 404, cursor = sequence, signed URLs, 120/min throttle).
- Build worker: `LogStreamer` (per-step/stream buffers, UTF-8-safe ≤ 64 KiB slicing, monotonic sequence per
  job run, redaction at emit, transient-only retries then drop — never fails the job, 4 MiB buffer cap with
  `truncated` flags); runner flushes at clone/build/push boundaries (push flushed before `/complete`).
- Gate (lead-run): PHP targeted **14 passed**; workers+deployments **280 passed**; worker **150 / 150** (Node 24
  + Node 22 docker); Pint **316 files**; PHPStan L8; migration rollback → migrate OK.
- Deliberate gaps: no log viewer UI (DF-027; read API delivered), build jobs only (deploy-job logs DF-022+),
  `stream` validated but not indexed, secret split across a chunk boundary may evade pattern redaction (v1
  limitation, documented), no `DeploymentPolicy` yet (binding-only tenancy; policy with DF-026).
- **M4 exit now demonstrable:** authorized repo → image in local registry → verified digest recorded, with
  redacted logs stored and retrievable by cursor (full `/complete` round-trip with a claimed job needs DF-021
  payload builders; legs proven separately incl. live compose E2E for push+verify).

**DF-021 — state machine + events + outbox (merged #24)**
- `DeploymentStateMachine` completed: full §1 table (incl. `deploying -> health_checking`,
  `health_checking -> succeeded`, all `-> cancelled`, `queued -> failed`), guards (digest for
  deploying/succeeded, failure_code for failed, `finished_at` stamps), exhaustive 81-pair tests.
- `deployment_events` (migration/model/factory): every transition writes its event in the same transaction
  (`status_changed`, `{from,to}` metadata); creation event `none → queued`. Callers must hold the deployment
  row lock (documented; all comply).
- `CreateDeployment`: tenant-coherent, gate inside env/app locks, active-deployment 409, org-scoped idempotent
  replay (full-identity compare), attempt-1 step seeding per trigger, `deployment.queued` outbox + audit in one
  tx. `rollback` trigger rejected until DF-028.
- Payload builders (build/deploy, contract-validated; deploy `env_keys` names-only) + outbox consumers
  (idempotent on outbox id) + generalized relay. `CompleteJob` writes `deployment.deploy_requested` atomically.
  Claim strips internal `outbox_id` and re-objectifies empty `build_args` (JSONB round-trip guard).
- Cancellation (ADR-022): queued immediate (jobs cancelled, steps skipped); running stamps
  `cancellation_requested_at` + event + outbox and completes via worker `CANCELLED` (requested-only mapping;
  unrequested stays failed/CANCELLED); consumer transitions when no live job remains; claim skips
  terminal/cancel-requested deployments; reaper propagates via machine.
- Gate (lead-run): Unit/Workers **140** + Feature/Workers **141** + Feature/Deployments **27** passed;
  Pint **334 files**; PHPStan L8. Review round 1 REQUEST CHANGES (3 HIGH/5 MEDIUM/3 LOW) → fixed.
- Deliberate gaps: no HTTP create/cancel endpoints (DF-026), no deploy step reporting/agent (DF-022/023),
  `previous_release: null` until releases (DF-025), `ResolvesDeploymentTenant` discovery reads allow-listed in
  `SECURITY.md` §3.

**M6 — visibility & recovery (merged #30–#33)**
- DF-026 history: `DeploymentPolicy` (viewer+ read, developer+ create/cancel), paginated/filtered index
  (N+1-pinned), detail with latest-attempt steps + events timeline, store 202 (required `Idempotency-Key`,
  replay header) + cancel 202, API §6 throttles; Inertia pages with deploy dialog and 2 s polling.
  `commit_sha` required until GitHub branch-head resolution exists (deviation documented in API §5).
- DF-027 log viewer: same-origin content proxy (dedicated 600/min limiter, byte-exact passthrough) + viewer
  with cursor pagination, step filter, follow polling with terminal catch-up, render caps, signed-URL API unchanged.
- DF-028 rollback: creation unblocked (digest copied from target release, no rebuild — FT-16), rollback job
  via consumer, endpoint with default/explicit target selection, `ROLLBACK_FAILED` derivation in FailJob and
  the reaper (FT-17), dialog UI. `rollback_of_deployment_id` stores the TARGET deployment (ADR-014).
- DF-029 notifications: table + failure funnel (all members, deduped per deployment, savepoint-isolated
  inserts, class-only failure logging), list/read endpoints, unread-count shared prop + bell UI.
- Exit: failed deployment diagnosable from logs alone (detail + viewer); rollback restores previous digest
  through health gate + activation; audit rows for create/cancel/rollback/succeed paths.
- DF-030 idempotency (M7, on `feat/DF-030-idempotency`): stored `request_hash` per ADR-016 (legacy
  field-equality fallback), `Idempotency-Key` limit aligned to the 128-char column (was 255 → 500 bug),
  `HandleDeploymentQueued` null-outbox dedupe, crash/concurrency injection tests (SEC-08/09, FT-13/19/20)
  in `DeploymentIdempotencyTest` + `DeploymentOutboxTest`. Exit: SEC-08/09, FT-13/19/20 green.
  See `docs/agents/DF-030-step-by-step.md`.
- DF-031 failure injection (M7, on `feat/DF-031-failure-injection`): `tests/FailureInjection/` suite
  (FT-03/04 integrated, FT-14 CP chain, FT-18 CP bogus-connection injection), FT-02 `deployment.failed`
  audit in all three failure funnels, build-worker FT-18 callback retry (transient 5xx/status-0/429,
  never definitive 4xx), FT-05/08/09/12 worker clause tests, FT-15/16 release-unchanged assertions,
  FT-16 matrix reconciled (tenant-safe 404/409), `workerWithCredential()` extracted to `Pest.php`.
  Exit: FT-01…20 each have automated evidence (`TESTING.md` §7). See `docs/agents/DF-031-step-by-step.md`.
- DF-032 observability (M7, on `feat/DF-032-observability`): JSON stderr logs + `request_id` log
  context, worker `base`/`child` log binding (`worker_id`/`job_id`/`deployment_id`), scrape-time
  Prometheus `/metrics` (token-gated, fail-closed; queue depth, deployment counts/failures/duration
  histogram, heartbeat age, outbox pending age, failed jobs), `horizon:snapshot` scheduled +
  `LongWaitDetected` structured warning, `infrastructure/monitoring/` (9 alert rules, Prometheus +
  Grafana under `--profile monitoring`, dashboard JSON), staged drill executed.
  Exit: metric assertions in tests; drill output recorded. See `docs/agents/DF-032-step-by-step.md`.
- DF-033 security review (M7, on `feat/DF-033-security-review`): SEC-13 surface sweep, SEC-15
  straddle characterization, SEC-18 explicit tag case, SEC-20 live CSRF smoke (419 proven),
  I-1 `ContainerSurfaceTest`, §14 audit completion (application/environment lifecycle, deployment
  cancellation, installation suspend, login success/failure, worker registration; recorder now
  org-nullable), CI migration rollback step, `SECURITY.md` §8 limitations + §16 real test paths.
  Residuals: GitHub Actions SHA pinning (network-blocked, documented), Trivy CI-only evidence,
  worker-revocation audit (no endpoint), admin-export audit (no exporter).
  Exit: SEC-01…20 evidenced (SEC-20 live smoke; SEC-15 straddle accepted limitation). See
  `docs/agents/DF-033-step-by-step.md`.

**DF-035 - FR-009 push webhook auto-deploy (implemented locally on `feat/DF-035-push-auto-deploy`, pending PR/merge)**
- Verified, deduplicated `push` events for an active installation and registered repository validate
  `refs/heads/<branch>` (same rules as `EnvironmentBranch`) and a 40-hex commit SHA (`after`, with
  `head_commit.id` fallback only when `after` is absent/non-string), normalize the SHA to lowercase, refresh
  bounded repository metadata, and call `TriggerPushDeployments`.
- Candidates are environments in the event's organization with `is_auto_deploy = true`, matching branch, and an
  application pointing at the pushed repository, ordered by application id then environment id. Each is created through
  `CreateDeployment` (`trigger_type=webhook`, `triggered_by=null`, `source_event_id`,
  `idempotency_key=webhook:<delivery_id>:<environment_id>`) in the event transaction (savepoint per candidate).
  `request_hash` keeps its v1 field list (source event/delivery excluded); `deployment.created` audit metadata gains
  `source_event_id` + `webhook_delivery_id`.
- Disabled environment, archived application, unavailable repository, active deployment, and a deterministic key
  already used by a different request are per-environment skips (`ENVIRONMENT_DISABLED`, `APPLICATION_ARCHIVED`,
  `REPOSITORY_UNAVAILABLE` + reason, `DEPLOYMENT_ALREADY_RUNNING` + deployment id, `IDEMPOTENCY_KEY_REUSED`); any
  other error rolls back the whole event and retries. Unusable pushes are `ignored` with a coded reason; usable
  pushes are `processed` even with zero candidates.
- Post-commit structured logs: `webhook.push.ignored` / `processed` / `deployed` / `skipped` (safe IDs, branch, SHA,
  outcome codes only). No migration, new dependency, new audit action, new metric, or frontend change.
- Tests: `tests/Feature/GitHub/PushAutoDeployTest` (19 cases incl. duplicate delivery through outbox relay, forked
  concurrent pushes, crash/retry rollback, key collision, oversized metadata, cross-tenant, secret sentinel) plus
  `CreateDeploymentTest`, `DeploymentIdempotencyTest`, `GitHubWebhookEventProcessorTest` additions. Review:
  independent security review APPROVE; the independent code-review subagent hit the provider free-usage limit and
  could not run, so lead review applied. Handoff with exact outputs: `docs/agents/DF-035-step-by-step.md`.
- Exit remaining: PR review/merge; then DF-034 duplicate-webhook live rehearsal.

**UI polish (frontend-only follow-ups, `docs/agents/UI-POLISH-step-by-step.md`; DF-038 and DF-039)**
- Deploy dialog does not show the active release or resolved branch head yet (UI-SPEC §5.5); `Environments/Show` lacks
  those props and branch-head resolution. Commit SHA entry is client-validated instead. (DF-038)
- `DataTable` sort/pagination controls and loading skeleton (UI-SPEC §3) need backend list params/props before wiring;
  current lists remain server-rendered Inertia props. (DF-039)
- Log viewer download (UI-SPEC §3) is deferred until it can stream through the same-origin content proxy within the
  render caps. (DF-039)
- Pure frontend helpers (`logViewer.ts`, `jsonPost.ts`, `dates.ts`, `deployments.ts`, `failureActions.ts`) have no unit
  tests because the repo has no frontend test runner; adding Vitest needs owner approval under `AGENTS.md` §3.
  (DF-039; helper tests only if approved)
- Toast channel is single-slot (new toast replaces the current one); manual visual QA only for shared components.

**Cross-cutting**
- GitHub Actions SHA pinning is complete (#42); all workflows pin actions by commit SHA. (Stale note corrected
  2026-12-29.)
- `DatabaseSeeder` still uses Faker (a dev-only dependency), so plain `php artisan db:seed` cannot run inside the
  production image. Use `--class=DemoSeeder` for local fixtures; do not add Faker to production dependencies.

### 3.2 Local development notes

- **Tests use a separate database.** `phpunit.xml` forces `DB_DATABASE=deployflow_test` through both `<env>` and
  `<server>` (Laravel reads `$_SERVER` first, so `<env force>` alone is not enough). `RefreshDatabase` therefore never
  truncates the stack database. The local stack creates `deployflow_test` on first volume init; if your volume predates
  `infrastructure/compose/postgres/init/02-testing-database.sh`, run that script once:
  `docker compose exec -T postgres sh /docker-entrypoint-initdb.d/02-testing-database.sh`.
  CI creates the same database in the PHP job before running Pest.
- **Demo data is reproducible.** `make demo` (or `docker compose exec -T app php artisan db:seed --class=DemoSeeder`)
  creates owner `demo@deployflow.test` / `DemoPassword123!`, organization `acme`, a fake installation + `acme/api`
  repository, application `acme-api`, and environments `staging` (auto-deploy), `production`, `preview` (disabled). It is
  idempotent and covered by `tests/Feature/DemoSeederTest`.
- The seeder lives in the image, so rebuild after changing it: `docker compose build app` then
  `docker compose up -d app queue horizon scheduler`.
- "Sync repositories" against the fake installation is expected to answer `INTEGRATION_NOT_CONFIGURED` (HTTP 422 /
  Inertia flash) until real App credentials are mounted. That is the fail-closed path from PR #10, not an error.
- `make` is not installed on this Windows host and Docker integration for WSL is disabled, so run the underlying
  `docker compose …` command directly; the Make targets still apply on a normal Linux/macOS setup.

---

## 4. Detailed tasks

### M0 — Foundation

**DF-001 — Initialize Laravel 13 project**
- `laravel/laravel ^13`, PHP 8.4, strict types, app skeleton.
- `git init` already done; keep `main` protected once the remote is live.
- `.env.example` with every key from `CONFIGURATION.md`; no real values.
- `/up` health route; `/healthz` for infra (DB + Redis ping, no secrets).
- `make setup/dev/test/lint/analyse/check` targets; `README` quickstart.
- Exit: `make setup && make check` green on a clean clone.

**DF-002 — Infrastructure compose**
- `docker-compose.yml` services: `postgres:17`, `redis:7`, `s3mock`, `registry:2`, `traefik:3`.
- App + queue + horizon profiles; no Docker socket in any app service.
- DB roles: app, migrate, readonly. Volumes + healthchecks.
- Exit: `docker compose config` valid; migrations run; `make dev` boots all dependencies.

**DF-003 — Architecture and ADRs**
- Commit `docs/` (this set) and ADRs 001–022.
- ADR template; every ADR has Context/Problem/Decision/Alternatives/Consequences/Security.
- Exit: docs link-checked; no unresolved "TBD" in contracts.

**DF-004 — CI**
- `.github/workflows/ci.yml`: composer validate, pint, phpstan, pest (with postgres+redis services), frontend build, `docker compose config`.
- `security.yml`: composer audit, npm audit, secret scan, Trivy fs.
- Pin actions by SHA before public release.
- Exit: PR shows required checks; branch protection documented.

### M1 — Identity and tenancy

**DF-005 — Authentication**
- Laravel session auth, verification, reset, profile; rate limits from `API.md` §6.
- Exit: `tests/Feature/Auth/*`.

**DF-006 — Organizations**
- Create/update/soft-delete, slug rules, owner invariant, invitations (expiry, token hash, email match), member role changes, owner transfer.
- Exit: `tests/Feature/Organizations/*`, exactly-one-owner test.

**DF-007 — RBAC**
- Policies for every model; `RolePermission` enum/truth table; middleware `ResolveOrganization`, `EnsureRole`.
- Exit: `AuthorizationMatrixTest` covers role × action twice (allow + deny).

**DF-008 — Tenant isolation**
- Global scope + `TenantContext`; route binding scoped; cross-tenant tests for applications, environments, deployments, variables, logs, invitations.
- Exit: SEC-01…03, SEC-19.

### M2 — GitHub

**DF-009 — GitHub App**
- `GitHubAppClient` interface + real adapter; JWT → installation token cache; callback `state` validation; installation + repository sync.
- Permissions: contents read, metadata read, packages write (if GHCR push via installation token), webhooks.
- Exit: valid/invalid state tests; token never returned to the browser.

**DF-010 — Webhooks**
- Raw-body HMAC verification, 2 MiB cap, delivery dedupe, persist-then-ack, async processing, installation/repo validation.
- Exit: SEC-05…07, `WebhookDeduplicationTest` (duplicate → one row, one deployment).

**DF-011 — Repositories**
- List accessible repos, register/archive, sync metadata, revoked installation handling.
- Exit: repo tests + `REPOSITORY_UNAVAILABLE` on deploy.

### M3 — Applications

**DF-012 — Applications**
- CRUD, slug uniqueness per org, archive/restore, build config validation (`WORKER-CONTRACTS.md` §5), health path validation.
- Exit: app feature tests; archive blocks deploy (`APPLICATION_ARCHIVED`).

**DF-013 — Environments**
- CRUD, branch, auto-deploy, strategy fixed `blue_green`, `public_host` allocation/validation, disabled behavior.
- Exit: env tests; duplicate name rejected; disabled env returns `ENVIRONMENT_DISABLED`.

**DF-014 — Variables**
- Encrypted cast, write-only API, reserved key rejection, audit on write (keys only), UI masking.
- Exit: SEC-13/14; value absent from response/log/exception-trace/audit.

### M4 — Build engine

**DF-015 — Contract**
- JSON Schemas for build/deploy/rollback, step report, logs, complete/fail; fixtures; contract test harness.
- Exit: schema validation runs in CI for both sides (worker stub may be used).

**DF-016 — Workers**
- Registration (bootstrap token, secret once), HMAC middleware, heartbeat, offline detection, capabilities/labels.
- Exit: registration/heartbeat/offline tests; replay rejected.

**DF-017 — Leasing**
- `FOR UPDATE SKIP LOCKED` claim, lease token, renewal, reaper, backoff, partial unique index.
- Exit: SEC-10/12; FT-11 applied to build jobs.

**DF-018 — Build (split into 5 PRs)**
- 018a: workspace lifecycle + safe clone at commit SHA (no shell interpolation, timeout, cleanup).
- 018b: rootless BuildKit runner + image build with limits.
- 018c: build args allowlist + Dockerfile path/context validation + `.dockerignore` handling.
- 018d: timeout/cancel/process-group kill + workspace sweep.
- 018e: step reporting + log streaming to the control plane.
- Exit: FT-01…05; workspace removed in all paths.

**DF-019 — Registry (merged #20/#21)**
- `RegistryGateway` (local registry, GHCR), push by tag, read digest from registry, allowlist, bounded retries.
- Exit: FT-06/07; digest stored and validated. See §3 DF-019 snapshot and `docs/agents/DF-019-step-by-step.md`.

**DF-020 — Logs (merged #23)**
- Chunk upload, sequence/idempotency, S3 write, index row, double redaction, retention job.
- Exit: SEC-15; log retrieval by cursor; oversized chunk rejected. See §3 DF-020 snapshot and
  `docs/agents/DF-020-step-by-step.md`.

### M5 — Deployment engine

**DF-021 — State machine (merged #24)**
- All transitions from `STATE-MACHINES.md`; guards; event rows; outbox writes; terminal immutability.
- Exit: exhaustive transition tests; illegal transitions return 409. See §3 DF-021 snapshot and
  `docs/agents/DF-021-step-by-step.md`.

**DF-022 — Agent auth (merged #25)**
- Same HMAC scheme, deploy-scoped credentials, lease ownership, config endpoint audit.
- Exit: SEC-11/12; config access with no lease denied. See `docs/agents/DF-022-step-by-step.md`.

**DF-023 — Container deployment (merged #26)**
- 023a: pull by digest only + registry allowlist.
- 023b: container create with limits/caps/user/network; env file on tmpfs.
- 023c: failure cleanup + idempotent reporting.
- 023d: runtime adapter fakes for tests.
- Exit: FT-08; no tag pull path exists. Delivered as one PR (agent + fake runtime + compose service); the
  `activate` step reports running then fails `TRAFFIC_SWITCH_FAILED` until DF-025. See
  `docs/agents/DF-023-step-by-step.md`.

**DF-024 — Health gate (merged #27)**
- Path/port validation, retries/timeouts/grace, success status set, failure blocks activation.
- Exit: FT-09; SEC-16 (path injection rejected). See `docs/agents/DF-024-step-by-step.md`.

**DF-025 — Blue-green (merged #28)**
- 025a: slot allocation, naming/labels/network contract.
- 025b: Traefik file-provider render + atomic switch + route verification + revert.
- 025c: retention/reaper for the previous slot; activation transaction with one-active-release index.
- Exit: FT-10/12; I-9/I-10 proven; rollback path available. Delivered as one PR (backend activation + agent
  switching); see `docs/agents/DF-025-step-by-step.md` for the live-E2E caveat.

### M6 — Visibility and recovery

**DF-026 — History (merged #30)**
- Paginated list, detail with steps/timeline, filters (status, env), tenant scoping.
- Exit: history tests; no N+1 (assert query count). See `docs/agents/DF-026-step-by-step.md`.

**DF-027 — Log viewer (merged #31)**
- Cursor pagination, signed URLs, step filter, follow mode; SSE in a later PR.
- Exit: SEC-13; pagination + tenant denial. See `docs/agents/DF-027-step-by-step.md`.

**DF-028 — Rollback (merged #32)**
- Target selection, permission, new deployment record, digest reuse, health gate, audit.
- Exit: FT-16/17; no rebuild occurs. See `docs/agents/DF-028-step-by-step.md`.

**DF-029 — Notifications (merged #33)**
- In-app failure notifications, dedupe per deployment, read state.
- Exit: one notification per failed deployment; delivery failure recorded. See
  `docs/agents/DF-029-step-by-step.md`.

### M7 — Hardening

Status: **complete** (DF-030…DF-033 merged #36–#39; docs sweep #40).
Exit proof: SEC-01…20 evidenced, FT-01…20 automated, alerts drill executed (DF-032 handoff).

**DF-030 — Idempotency**
- Deployment keys (scope + body hash), webhook dedupe, outbox consumer dedupe, worker callback replay, concurrency tests.
- Exit: SEC-08/09, FT-13/19/20.

**DF-031 — Failure injection**
- Harness + all FT-01…20 automated or scripted with reproducible evidence.
- Exit: every case has a passing automated test or a documented manual script with output.

**DF-032 — Observability**
- Structured JSON logs with correlation fields; metrics for queue depth, deployment duration/success, worker heartbeat age, registry failures; alerts from `OPERATIONS.md`.
- Exit: metric assertions in tests; dashboard screenshots in the PR.

**DF-033 — Security review**
- SEC-01…20 green; compose surface assertion (no socket); secret scan clean; Trivy policy; dependency review; build isolation limitations documented.
- Exit: review checklist signed in the PR; ADRs updated with any changes.

**DF-034 - Release**
- Staging + prod deploy of the control plane, worker images, smoke tests, docs, demo repo, release notes, screenshots.
- Exit: PRD §10 acceptance script executed by someone other than the author; duplicate-webhook and production evidence recorded.
- Status: **in progress** - v1.0.0 released and the staging rehearsal cycle proven (#43-#57; see
  `docs/agents/DF-034-step-by-step.md`); production deploy and second-person acceptance pending owner inputs.
  Closes last, after DF-035…DF-039 and the duplicate-webhook rehearsal (which needs DF-035).

### v1 closeout - Phase 0 (accepted 2026-12-29)

Execution plan: `docs/agents/V1-CLOSEOUT-plan.md`. Starts 2026-12-30; no post-v1 feature before DF-034 closes.
Definition of v1 complete and per-task verification are in the plan document.

**DF-035 - Push webhook auto-deploy (FR-009)**
- Verified, deduplicated `push` → matching active `is_auto_deploy` environments in the event's organization;
  `CreateDeployment` with `trigger_type=webhook`, `source_event_id`, deterministic idempotency key; skip/record
  disabled, archived, unavailable, or busy environments; `triggered_by = null`; audit + structured log outcome.
- Exit: full test matrix (branch mismatch, auto-deploy off, disabled env, archived app, unavailable repo,
  duplicate delivery, concurrent pushes, multi-env, tag/deleted ref, malformed payload, replay); `TESTING.md`
  SEC-06 updated; duplicate-webhook rehearsal unblocked. Details: `docs/agents/V1-CLOSEOUT-plan.md` §DF-035.
- Status: **implemented locally on `feat/DF-035-push-auto-deploy`, pending PR/merge** — see
  `docs/agents/DF-035-step-by-step.md` for the matrix, gates, security review, and remaining items.

**DF-036 - Public homepage + product framing**
- Replace the milestone/task status page at `/` with a product homepage using existing components/tokens: what
  DeployFlow is, for whom, pipeline, guarantees, honest v1 limits, how to start (install/docs/GitHub App),
  sign-in/register CTAs. No development-status data in runtime props; copy must match shipped behavior
  (auto-deploy copy only after DF-035).
- Exit: guest/auth feature tests, `tsc --noEmit`, Vite build, browser check; `docs/UI-SPEC.md` updated.

**DF-037 - Organization dashboard + post-login home**
- `/organizations/{slug}/dashboard` (org-scoped for tenant safety); `/dashboard` resolves to the user's only org
  dashboard or the organizations picker; post-login/verification redirects updated. Cards/recent deployments/
  environments needing attention/failures/onboarding empty state/quick actions; no charts; worker counts only
  for platform admins (or omitted in v1); policy + tenant tests; no N+1. Update API §8 + UI-SPEC §5.1 in the
  same PR (I-14), including replacing/aliasing the current `/dashboard` row.
- Exit: role + cross-tenant tests, query-count assertion, `tsc --noEmit`, Vite build, browser check.

**DF-038 - Deploy dialog: active release + resolved branch head**
- Add active release + branch-head props/endpoint (GitHub client adapter, bounded timeout/rate-limit fallback);
  render above the editable 40-char SHA; keep idempotency key, 409 link, toast. See UI-SPEC §5.5 and
  `docs/agents/UI-POLISH-step-by-step.md` Homework 1.
- Exit: feature tests (incl. 403/404/422 if an endpoint is added), GitHub-unavailable fallback, tsc/build/browser.

**DF-039 - Remaining UI homework**
- Optional `DataTable` sort/pagination/loading wired only where server params exist; log download through the
  same-origin content proxy within render caps; frontend helper unit tests only if Vitest is approved (AGENTS §3).
- Exit: tsc/build/browser/keyboard check; deferred items recorded if approval is withheld.

**DF-034 closeout (finishes last)**
- Duplicate-webhook rehearsal (after DF-035), production deploy with real inputs, second-person PRD §10
  acceptance; evidence in `docs/agents/DF-034-step-by-step.md` + release notes; then update status here,
  `ROADMAP.md`, and `AGENTS.md` §11.

---

## 5. Not in v1 (do not implement without an ADR)

Post-v1 direction, review response, and sequencing live in [`POST-V1.md`](POST-V1.md). The owner accepted Phase 0
(v1 closeout) on 2026-12-29: DF-035…DF-039 and the remaining DF-034 acceptance are tracked in §2/§4 and
`docs/agents/V1-CLOSEOUT-plan.md`. Phases 1-2 remain draft; nothing there authorizes implementation. Scope
additions still require an ADR and a `PRD.md` update first (see Sequencing rule 6 in `ROADMAP.md`). Post-v1
candidates (IDs assigned when accepted):

- Original candidates: buildpacks, custom domains/TLS, per-application metrics dashboards, multi-host agents,
  public API tokens, SSO, 2FA, billing, multi-region, PR previews, scheduled deploys, canary strategies.
- Added by the post-v1 review: deployment approvals, release/migration hooks, external notifications, prebuilt-digest
  deployments, progressive delivery.

FR-009 (push webhook auto-deploy) is **not** in this section: it is a v1 requirement implemented by DF-035 on
`feat/DF-035-push-auto-deploy` (pending merge); homepage (DF-036), dashboard (DF-037), deploy dialog/branch head
(DF-038), and remaining UI homework (DF-039) are v1 closeout too. Kubernetes stays out of the roadmap (see `POST-V1.md`).
