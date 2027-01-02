# AGENTS.md — DeployFlow

Operational contract for AI agents and humans working in this repository.

**Read order:** this file → `docs/GLOSSARY.md` → `docs/ARCHITECTURE.md` → the doc for the module you are touching → relevant ADR.
If two documents disagree, the more specific one wins (`docs/adr/` > module doc > `ARCHITECTURE.md` > `blueprint.md`), and you must open an issue to reconcile them.

`blueprint.md` is the original product specification. It is **not** the implementation contract where it conflicts with
`docs/`. Conflicts are resolved in `docs/adr/`.

---

## 1. Mission

DeployFlow is a self-hosted deployment control plane. It connects GitHub repositories, builds immutable container
images in isolated workers, deploys them blue-green, verifies health, and keeps the previous healthy release available
for rollback.

**v1 is not:** Kubernetes, a PaaS for arbitrary third-party code, a shell-in-the-browser, a billing product, or a
multi-region platform. See `docs/PRD.md` §Non-Goals.

---

## 2. Invariants (never violate)

| # | Invariant |
|---|---|
| I-1 | The control-plane container never runs repository code, never mounts `docker.sock`, and never holds a Docker socket. |
| I-2 | Every tenant-owned read and write is scoped to an organization. Never rely on UUID unguessability. |
| I-3 | Every mutation passes a Laravel policy. Controllers do not contain business logic. |
| I-4 | Secret values are never returned by any endpoint, never logged, never placed in build args, never baked into images. |
| I-5 | Deployments reference an immutable commit SHA and an image **digest**, never a mutable tag alone. |
| I-6 | Deployment status only changes through `DeploymentStateMachine`; terminal states are immutable. |
| I-7 | Every async dispatch is written to `outbox_messages` in the same transaction as the state change. |
| I-8 | Deployment creation is idempotent per `(environment_id, Idempotency-Key)`. |
| I-9 | Traffic is never switched before the new release passes health checks. |
| I-10 | The previous healthy release is never stopped before the new release is verified and activated. |
| I-11 | Webhook events are deduplicated by `X-GitHub-Delivery` and signature-verified against the raw body. |
| I-12 | Workers may only touch jobs they hold a live lease for. No lease, no action. |
| I-13 | Migrations are backward compatible with the previous release (expand → migrate → contract). |
| I-14 | Any change to a contract (API, job payload, state transition, schema) updates the matching doc in the same PR. |

Violating an invariant is a review-blocking defect, even if tests pass.

---

## 3. Stop and ask before

- Changing an accepted ADR or adding an ADR that contradicts `docs/ARCHITECTURE.md`.
- Adding a production dependency (Composer or npm) not listed in `docs/ARCHITECTURE.md` §Stack.
- Altering an existing table's column type, renaming a column, or dropping anything.
- Touching `docs/adr/`, `docs/SECURITY.md`, or the invariants above.
- Weakening a test, skipping a security test, or adding `@phpstan-ignore` / `// @ts-ignore` without a linked issue.
- Introducing a second dispatch mechanism, cache layer, queue driver, or HTTP client abstraction.

---

## 4. Repository map

```text
AGENTS.md                  this file
blueprint.md               original spec (historical reference)
docs/                      the implementation contract
app/
  Domain/                  entities, value objects, policies, state machines
  Application/             actions, services, DTOs, events
  Infrastructure/          GitHub, Registry, Storage, Execution adapters
  Http/                    controllers, middleware, requests, resources
  Jobs/                    control-plane queued jobs (not execution jobs)
workers/
  build-worker/            isolated builder (own process, own credentials)
  deployment-agent/        container runtime adapter (own credentials)
resources/js/              Inertia + React + TS
routes/                    web.php, internal.php, console.php
tests/                     Unit, Feature, Integration, Security
infrastructure/            docker, compose, proxy, monitoring, scripts
.github/workflows/         CI, security, image build, release
```

Ownership rule: `workers/` must not import control-plane internals. They speak HTTP contracts only
(`docs/WORKER-CONTRACTS.md`).

---

## 5. Stack (pinned)

| Layer | Version | Notes |
|---|---|---|
| PHP | 8.4 (8.3–8.5 supported) | Docker image pins 8.4; local WSL is 8.3.6 |
| Laravel | `^13.0` (13.46) | Released 2026-03-17; security patches applied |
| Inertia | `inertiajs/inertia-laravel ^3.7` | Server-driven pages |
| Frontend | React 19.3 + TypeScript 5.9 + Vite 8 | `@inertiajs/react ^3.11` |
| Styling | Tailwind CSS 4 | utility-first, no component framework |
| DB | PostgreSQL 17 | `timestamptz`, UUIDv7 |
| Cache/Queue | Redis 7 | queues, locks, rate limits, nonce cache |
| Queue ops | Laravel Horizon | control-plane queues only |
| Builds | rootless BuildKit | never inside the app container |
| Routing | Traefik 3 | file-provider dynamic config for blue-green switching |
| Registry | `registry:2` (dev) / GHCR (prod) | behind `RegistryGateway` |
| Object storage | MinIO (dev) / S3-compatible (prod) | logs |
| Tests | Pest 4, Larastan 3, Pint, `opis/json-schema` (dev-only, DF-015 contract validation) | CI gates |
| Scans | Trivy, Composer audit, `npm audit` | CI gates |

Adding or bumping a major version requires an ADR note.

---

## 6. Commands

These are the contract. They are created during M0 (DF-001…DF-004); if a command below is missing, your task is to add
it, not to invent a new one.

```bash
make setup          # host workflow: composer install, npm ci, .env, key, build, storage link, migrate
make up             # container workflow: build + start the full stack, then run migrations
make infra          # start dependencies only (postgres, redis, minio, registry, traefik)
make down           # stop the local stack
make logs           # follow stack logs
make compose-config # validate docker-compose.yml
make dev            # make up + print the app URL
make dev-host       # app server + horizon + vite on the host (needs PHP extensions)
make migrate        # apply migrations
make test           # pest
make lint           # pint --test + tsc --noEmit
make analyse        # phpstan (level 8)
make typecheck      # tsc --noEmit
make check          # lint + analyse + test  (the gate CI runs)
make fresh          # migrate:fresh --seed (local only)
make demo           # seed the local demo org/user/application (stack must be running)
make worker-build   # run build worker against local control plane (M4)
make deploy-agent   # run deployment agent against local docker (M5)
```

`make worker-build` and `make deploy-agent` arrive with the workers (M4/M5).

`make demo` runs `DemoSeeder`, which is idempotent and local-only: one owner (`demo@deployflow.test`), one organization,
one fake installation/repository, one application, and three environments. Pest runs against a separate
`deployflow_test` database forced by `phpunit.xml`, so tests never truncate the local stack's data.

Local development hot reload lives in `docker-compose.override.yml`, auto-loaded by `make up` /
`docker compose up`: the working tree is bind-mounted into the PHP services (edits live on the next request,
`opcache.validate_timestamps=1` on the dev server), image-built `vendor/`/`node_modules/`/`bootstrap/cache` stay
in named volumes, and host `npm run dev` provides Vite HMR through `public/hot`. The base `docker-compose.yml`
remains the prod-shaped stack; production/release runs it without the override
(`docker compose -f docker-compose.yml up`).

Never commit `.env`, credentials, dumps, or generated build output.

---

## 7. Code conventions

**PHP**
- `declare(strict_types=1);` in every file.
- Domain models are Eloquent models in `app/Domain/<Module>/Models`; they may contain relations, casts, scopes, and
  small invariant guards — no HTTP, no facades that touch the network.
- Business operations are single-purpose Actions in `app/Application/Actions` with an `execute(DTO): Result`.
- Controllers validate via Form Requests, authorize via policies, call one Action, return Inertia/JSON.
- No `DB::raw` outside migrations, reporting queries, and `SELECT ... FOR UPDATE SKIP LOCKED` in the job repository.
- Enums are PHP backed enums in `app/Domain/<Module>/Enums`; DB stores their `value`.
- Every external system is an interface in `app/Infrastructure/<Area>` bound in a service provider, so tests can fake it.

**TypeScript/React**
- Strict mode. No `any` in committed code.
- Pages in `resources/js/Pages/<Area>/...`, shared components in `resources/js/Components`.
- Server data arrives as Inertia props; do not fetch the same data again client-side.
- All copy goes through the components in `docs/UI-SPEC.md`; no ad-hoc button/table styles.

**Naming**
- DB: snake_case plural tables, `*_id` FKs, `*_at` timestamps.
- Routes: kebab-case; route names `area.resource.action`.
- Jobs: `VerbNounJob`; events past tense; failures use codes from `docs/ERROR-CODES.md`.

---

## 8. Testing gates

A PR is not mergeable unless `make check` passes and:

| Change type | Required tests |
|---|---|
| State transition | unit test for every allowed and rejected transition |
| Policy / role | feature test per role × action, plus cross-tenant denial |
| New endpoint | feature test: 200, 403 (wrong role), 404 (other tenant), 422 (validation) |
| Webhook change | signature valid/invalid, duplicate delivery, wrong installation |
| Worker contract change | contract test against the schema in `docs/WORKER-CONTRACTS.md` |
| Migration | `migrate` + `migrate:rollback` on empty DB; no data loss on existing rows |
| Secret handling | assert value absent from response body, logs, and exception traces |
| Deployment flow | failure-injection case from `docs/TESTING.md` §Failure matrix |

Coverage: domain state machines, policies, and idempotency paths must be **exhaustively** covered. Overall line
coverage is reported, not gated.

---

## 9. Git workflow

- Branch: `feat/DF-0NN-short-slug`, `fix/DF-0NN-short-slug`, `chore/short-slug`.
- Commit: Conventional Commits, scoped by area, referencing the task:
  `feat(deployments): enforce health gate before activation (DF-025)`.
- One logical change per PR; migrations and the code that uses them ship together.
- PR body must state: task ID, invariant(s) touched, tests added, docs updated, rollback plan (for infra changes).
- Never force-push `main`. Never commit secrets. Never disable a CI gate to get green.

---

## 10. Definition of Done

From blueprint §14, plus local additions:

- [ ] Acceptance criteria of the DF task met.
- [ ] Validation, authorization, and tenant isolation implemented and tested.
- [ ] Failure paths handled with a code from `docs/ERROR-CODES.md`.
- [ ] Idempotency, timeout, cancellation, and recovery considered (deployment-related work).
- [ ] No secret in logs, responses, exceptions, or build args.
- [ ] `make check` green; docs updated (`docs/` and this file where relevant).
- [ ] Migration reversible and backward compatible.
- [ ] Observability: structured log fields and at least one metric/event for the new path.
- [ ] PR reviewed before merge.

---

## 11. Current state

- M0 complete locally. Done: Laravel 13.46 skeleton, Inertia 3 + React 19 + TypeScript 5.9 + Vite 8 + Tailwind 4,
  Pest 4 / Larastan 3 / Pint, Horizon 5, `/up` and `/healthz` (database + Redis, no secrets), `config/deployflow.php`,
  `.env.example`, the M0 `Makefile`, the compose stack (postgres/redis/s3mock/registry/traefik + app/queue/horizon/
  scheduler/migrate), and `.github/workflows/ci.yml` + `security.yml`. Remaining: confirm CI green on the first pushed
  PR and pin actions by SHA before public release (DF-033).
- M1 complete. DF-005 authentication, DF-006 organizations, DF-007 RBAC, and DF-008 tenant isolation are done.
  DF-008 adds `TenantContext` (scoped binding), the `BelongsToOrganization` global scope, scoped route bindings,
  tenant-safe organization listing, and `tests/Security/TenantIsolationTest` (SEC-01…03, SEC-19).
- M2 in progress. DF-009 (GitHub App) is implemented on `feat/DF-009-github-app`: `GitHubAppClient` +
  `GitHubAppClientAdapter`, `InstallationTokenProvider` (JWT → cached installation token), `InstallationActions`
  (install, repository sync, revoke, suspend), unguessable HMAC-signed session-bound single-use `state` on the install/callback routes, and the
  `github_installations` / `repositories` tables (composite tenant FK per `DATA-MODEL.md` §5). Tenant-owned models
  use `BelongsToOrganization`. Tests: `tests/Feature/GitHub/GitHubInstallationTest`. DF-009 PR #5 merged.
- M2 in progress. DF-010 webhooks. Chunks 1–8 done; full DF-010 gate passed; **PR #6 merged**; remote checks passed,
  including Dependency audit, PHP, Frontend, Compose, Trivy. Handoff: `docs/agents/DF-010-step-by-step.md`.
- M2 in progress. DF-011 repository management on `feat/DF-011-repository-management`. Implemented `repositories.index`,
  `repositories.sync`, `RepositoryPolicy`, `ListRepositories`, `SyncRepositories`, `RepositoryAvailability`,
  `RepositoryUnavailable`, `Repositories/Index`, repository selection, safe rename matching by numeric id, metadata sync,
  cache invalidation, revoked / suspended / archived / missing availability, `REPOSITORY_UNAVAILABLE`, cross-tenant +
  per-role tests. Targeted `RepositoryManagementTest` **21 / 164**; PHPStan + typecheck. Handoff:
  `docs/agents/DF-011-step-by-step.md`. Full repository Pest **151 / 755**, Pint **145**, PHPStan, typecheck, build,
  `git diff --check`. No deployment caller yet; repository registration / local archive actions are not separate
  endpoints; actual `REPOSITORY_UNAVAILABLE` emission on deployment creation lands with DF-012 caller. Separate
  register/archive + complete acceptance pending.
- M3 in progress. DF-012 application management. **PR #8 merged** (`7d51162`). Additive `applications`
  migration + `repositories(organization_id,id)` unique; `Application`, `ApplicationPolicy`, `ListApplications`,
  `CreateApplication`, `UpdateApplication`, `ArchiveApplication`, `RestoreApplication`, `ApplicationDeploymentGate`,
  `ApplicationBuildConfiguration`, `HealthCheckPath`; `ApplicationArchived` `APPLICATION_ARCHIVED`, repository
  `REPOSITORY_UNAVAILABLE`. CRUD = list/show/create/update + archive/restore; slug
  uniqueness per org + auto-suggest/collision; repository in current org + available + unarchived + active installation;
  safe repository-relative `dockerfile_path` + `context`; `container_port`; `health_check_path` + `health_check_port`;
  no `build_args` / secrets / env-derived build args; `Applications/Index`, `Applications/Show`. `RepositoryUnavailable`.
  Targeted `ApplicationManagementTest` **52 / 219**; full Pest **203 / 974**; Pint **164**; PHPStan; typecheck; build;
  migration `migrate:fresh` → rollback → migrate; `git diff --check`. No environments / variables / worker dispatch /
  actual deployment caller. Handoff `docs/agents/DF-012-step-by-step.md`.
- M3 in progress. DF-013 environment management. **PR #9 merged** (`83d0fd4`). Additive
  `environments` migration + composite tenant FK `(organization_id, application_id)`; `Environment`,
  `EnvironmentStatus`, `DeploymentStrategy` (fixed `blue_green`), `EnvironmentPolicy`, `ListEnvironments`,
  `CreateEnvironment`, `UpdateEnvironment`, `EnvironmentDeploymentGate`, `EnvironmentName` / `EnvironmentBranch` /
  `PublicHost` value objects, `EnvironmentDisabled` `ENVIRONMENT_DISABLED`. Routes `environments.index/store/show/update`
  (no delete/archive); `name` unique per application; `public_host` unique + lowercase DNS under `DEPLOY_BASE_DOMAIN`,
  derived as `<name>.<app>.<base>`; archived app → `APPLICATION_ARCHIVED`; disabled env blocks new work via the gate.
  `EnvironmentRouteBinding` + `ResolveOrganization` environment branch; central 409 renderer; environment count on
  `Applications/Index`, environments section on `Applications/Show`, `Environments/Index` + `Environments/Show`.
  Targeted `EnvironmentManagementTest` **34 / 115**; full Pest **237 / 1089**; Pint **184**; PHPStan; typecheck; build;
  migration `migrate:fresh` → `migrate:rollback --step=2` → `migrate`; `git diff --check`. No variables / deployment
  execution / worker dispatch / release display. Handoff `docs/agents/DF-013-step-by-step.md`.
- M3 complete. DF-014 environment variables merged (PR #13). Additive
  `environment_variables` migration + composite tenant FK; `EnvironmentVariable` encrypted cast + hidden payload;
  `EnvironmentVariableKey`; `ListEnvironmentVariables`, `UpsertEnvironmentVariables`, `DeleteEnvironmentVariable`;
  `EnvironmentVariablePolicy` (`ReadSecretNames` names-only reads, `WriteSecrets` writes); `variables.index/upsert/
  destroy`; key-only audit actions; `Redactor` + `RedactionTest`; write-only variables table on `Environments/Show`.
  `dontFlash(['variables'])` in `bootstrap/app.php` keeps submitted plaintext out of the session when validation
  fails (proven by a negative-control test); `trimStrings(except: ['variables.*.value'])` keeps values byte-for-byte
  as submitted. Targeted Pest **94 / 445**; full Pest **338 / 1566**; Pint **204 files**;
  PHPStan L8; `tsc --noEmit`; `npm run build`; migration `migrate:fresh` → rollback → `migrate`;
  `git diff --check`. Handoff: `docs/agents/DF-014-step-by-step.md`.
- M4 in progress. DF-015 worker contract + schemas on `feat/DF-015-worker-contracts` (merged #14). Draft 2020-12
  schemas in `workers/contracts/` (common defs, registration, claim, build/deploy/rollback jobs, build/deploy
  complete, step, logs, job heartbeat, fail, config) + manifest fixtures (**18 valid / 15 invalid**, fake secrets
  only); `WorkerFailureCode` enum as the single PHP source synced to `ERROR-CODES.md` §2; Pest harness
  `tests/Unit/Workers/WorkerContractTest.php`; worker-side stub `workers/contracts/bin/validate-fixtures.php` + CI
  step. `opis/json-schema` added dev-only (user-approved stack exception, AGENTS §5). Targeted Pest **61 / 416**;
  full Pest **399 / 1982**; Pint **208 files**; PHPStan L8; `tsc --noEmit`; `npm run build`; `composer audit` clean.
  No internal endpoints or payload builders yet (DF-016/017). Handoff: `docs/agents/DF-015-step-by-step.md`.
- M4 in progress. DF-016 worker registration + heartbeat on `feat/DF-016-worker-registration`. `workers` +
  `worker_credentials` migration (DATA-MODEL); `RegisterWorker` (bootstrap token fail-closed, secret returned once
  and stored encrypted, rotation only after revocation/expiry, `type` immutable, duplicate active name →
  `WORKER_NAME_TAKEN` 409); `VerifyWorkerSignature` HMAC middleware (canonical string pinned by test,
  verify-before-nonce replay protection, generic `401 WORKER_UNAUTHORIZED`); `POST /internal/workers/heartbeat` +
  schemas (offline revival exempt from the status check, `draining` preserved); `MarkOfflineWorkers` sweep every
  minute; registration throttled 5/min/IP. Targeted Pest **108 / 605**; full Pest **446 / 2171**; Pint **233 files**;
  PHPStan L8. No revocation endpoint or worker audit yet (DF-022). Handoff: `docs/agents/DF-016-step-by-step.md`.
- M4 in progress. DF-017 job leasing + reaper on `feat/DF-017-leasing`. `deployments` substrate pulled forward per
  DATA-MODEL (composite FKs, partial-unique idempotency, checks; state machine still DF-021) + `worker_jobs`
  (composite FK, partial unique one-live-lease per `(deployment_id, job_type)`); claim via transactional
  `FOR UPDATE SKIP LOCKED` (worker-type eligibility ∩ declared types, capacity-bounded, draining → 204, envelope
  synthesized from the stored payload); lease renewal with uniform `409 LEASE_LOST`; `ReapExpiredLeases` every
  30 s (backoff requeue with `LEASE_EXPIRED`, else `failed` + `WORKER_LOST` incl. deployment propagation).
  Targeted Pest **138 / 722**; full Pest **476 / 2288**; Pint **257 files**; PHPStan L8. Review APPROVE; `SECURITY.md`
  §3 allow-lists the three platform bypasses. Open PR #16. Handoff: `docs/agents/DF-017-step-by-step.md`.
- M4 in progress. DF-018 isolated build worker + build-phase control plane on `feat/DF-018-build-worker` (merged via #20,
  stacked on PR #16).
  `deployment_steps` migration (DATA-MODEL §7, CHECKs, unique `(deployment_id, name, attempt)`) + `DeploymentStep`
  model/enums/factory; partial `DeploymentStateMachine` (`queued -> cloning`, `cloning -> building`,
  `building -> pushing`, `cloning|building|pushing -> failed`, terminal immutable, failure-code guard) and shared
  `LeaseGuard` (platform-scoped lock, uniform `409 LEASE_LOST`); `POST /internal/jobs/{job}/start` (`leased ->
  running`, `queued -> cloning`, seeds `clone` running + `build`/`push` queued), `/step` (build steps
  `clone|build|push`, `attempt == job.attempts`, predecessor-succeeded order, idempotent `(step,status,attempt)`
  repeat, metadata validation) and `/fail` (unknown/out-of-stage code -> `INTERNAL_ERROR`, advisory `retriable`
  ignored, deployment/steps failed via state machine, terminal idempotent); `workers/build-worker` Node 22 ESM
  zero-dependency service (signed client matching `WorkerRequestVerifier` byte-for-byte, workspace lifecycle,
  safe clone at exact `commit_sha` with per-command auth header + retries, rootless `buildctl` build with
  Dockerfile/context/build-arg validation, process-group timeout/cancel kill, 30 s heartbeat, step reporting,
  `Dockerfile`, README). Resume-aware retry via `DeploymentStateMachine::advanceTo` (never moves backwards);
  git credentials passed only via child-env `GIT_CONFIG_*` (never argv); `/fail` never downgrades a succeeded step;
  segment-aware metadata traversal regex; `max:64` failure codes. Homepage overview (`HomeController` + `Home.tsx`)
  now shows milestone/task status. Gate: targeted **198 / 1275**, full Pest **537 / 2898**, Pint **284 files**,
  PHPStan L8, `tsc --noEmit`, `npm run build`, contract stub 38/38, worker **84 / 84**, migration fresh → rollback
  → migrate. Review: REQUEST CHANGES resolved (2 HIGH, 3 MEDIUM, 2 LOW; verified by lead). CI gains a `worker` job
  (`node --test`). Deliberate gaps: no `complete`/logs/config endpoints (DF-019/020/022–023), no events/outbox and
  `cancelled` state (DF-021; `CANCELLED` currently terminal `failed`), helper `workerWithCredential()` still in
  `WorkerHeartbeatTest.php`. Handoff: `docs/agents/DF-018-step-by-step.md`.
- M4 in progress. DF-019 registry push + digest on `feat/DF-019-registry` (stacked on `feat/DF-018-build-worker`,
  Merged #20/#21). `RegistryGateway` (`LocalRegistry` for `registry:2`, `GhcrRegistry` token flow, `FakeRegistryGateway`
  for tests; allowlisted host enforced before any registry call) + `POST /internal/jobs/{job}/complete`:
  verified digest → job completed, `image_uri`/`image_digest` persisted, deployment `pushing -> deploying`;
  mismatch/auth/unavailable → failed with `DIGEST_MISMATCH`/`REGISTRY_AUTH_FAILED`/`REGISTRY_UNAVAILABLE`, no deploy
  job; idempotent replay → `204`. No events/outbox (DF-021). Build worker now pushes by tag (creds only via
  per-job `DOCKER_CONFIG`), reads the digest back from the registry (compared with the OCI tar local manifest
  digest), bounded retries 5/15/45 s, then reports `/complete`. No migration. Gate: workers feature+unit
  **262 passed**, worker **113 / 113**, Pint **299**, PHPStan L8. Reviewer REQUEST CHANGES (1 CRITICAL — registry
  creds were inside the build context — plus 10 hardening findings) all fixed and re-verified. Handoff:
  `docs/agents/DF-019-step-by-step.md`.
- M4 complete. DF-020 build logs on `feat/DF-020-logs` (off `main`, merged #23): `deployment_logs` index +
  `LogStore` (S3/fake), lease-guarded `POST /internal/jobs/{job}/logs` (redact-before-store, 64 KiB byte limit
  422, duplicate 204 / conflict `LOG_SEQUENCE_CONFLICT` 409), daily retention prune, cursor read
  `GET /deployments/{deployment}/logs` with signed URLs (cross-tenant 404); worker `LogStreamer` (UTF-8-safe
  slicing, monotonic sequence, retry-then-drop, never fails the job). Stack note: DF-015…019 landed on `main`
  via #20 (`fe7c7d8`), digest fix #21, compose buildkit/build-worker wiring (profile `workers`, proven E2E
  push+verify in compose) #22. Gate: PHP workers+deployments **280 passed**, worker **150 / 150** (Node 22 too),
  Pint **316**, PHPStan L8. Handoff: `docs/agents/DF-020-step-by-step.md`.
- M5 in progress. DF-021 state machine on `feat/DF-021-state-machine` (off `main`, merged #24; first commit is the
  M4-complete docs refresh): full transition table + guards, `deployment_events` on every transition (same tx),
  `CreateDeployment` (idempotent, gated, attempt-1 step seeding, `deployment.queued` outbox + audit), build/deploy
  payload builders + outbox consumers + generalized relay, `deployment.deploy_requested` on build completion,
  ADR-022 cancellation (`cancellation_requested_at`, machine `cancelled`, reaper/FailJob propagation). Rollback
  creation rejected until DF-028. Gate: workers+deployments **308 passed**, Pint **334**, PHPStan L8. Handoff:
  `docs/agents/DF-021-step-by-step.md`.
- M5 in progress. DF-022 agent auth groundwork on `feat/DF-022-agent-auth` (off `main`, merged #25): runtime
  config endpoint `GET /internal/jobs/{job}/config` (lease-holder check, fail-closed `env_keys`, decrypted values
  to holder only, `worker.config_access` audit keys-only, `no-store`) + deploy/rollback generalization of
  start/step/fail (`queued -> deploying` rollback-only). Gate: Feature/Workers **162 passed**, Pint **338**,
  PHPStan L8. Handoff: `docs/agents/DF-022-step-by-step.md`.
- M5 in progress. DF-023 deployment agent on `feat/DF-023-deployment-agent` (off `main`, merged #26): new
  zero-dep Node service `workers/deployment-agent` (docker CLI runtime + fake, pull-by-digest w/ pull-host alias,
  env-file tmpfs lifecycle, §13 create argv, orphan reconciliation, TCP health probe, activate seam failing
  `TRAFFIC_SWITCH_FAILED` until DF-025) + compose service (socket mount, profile `workers`). Proven live against
  Docker Desktop + `registry:2`. Gate: **119/119** (Node 22 + local). Handoff: `docs/agents/DF-023-step-by-step.md`.
- M5 in progress. DF-024 health gate on `feat/DF-024-health-gate` (off `main`, merged #27): HTTP probe in the
  deployment agent (`probeHealth`: grace + retries×interval, per-attempt timeouts, manual redirects,
  `HEALTH_CHECK_FAILED`/`HEALTH_CHECK_TIMEOUT`/`PORT_NOT_LISTENING` precedence, SEC-16 path validation, timing
  caps). Gate: **135/135** (Node 22 + local), review APPROVE. Handoff: `docs/agents/DF-024-step-by-step.md`.
- M5 in progress. DF-025 blue-green activation on `feat/DF-025-blue-green` (off `main`, merged #28): `releases`
  table + activation transaction in deploy `/complete` (slot flip, prev→inactive, audit), agent Traefik
  render/verify/restore + post-activation retention (I-10 ordering), env `{}` encoding fix from live E2E.
  Gate: PHP Deployments **39 passed**, agent **162/162**, Pint **344**, PHPStan L8. Handoff:
  `docs/agents/DF-025-step-by-step.md`.
- M6 complete. DF-026 history on `feat/DF-026-history` (off `main`, merged #30): `DeploymentPolicy`,
  history index/detail Inertia pages (filters, pagination, steps+events timelines, 2 s polling), store 202 +
  cancel 202 endpoints with API §6 throttles; `commit_sha` required until GitHub branch-head resolution exists.
  Gate: history tests **24 passed**, tsc/build clean. Handoff: `docs/agents/DF-026-step-by-step.md`; plan:
  `docs/agents/M6-plan.md`.
- M6 complete. DF-027 log viewer on `feat/DF-027-log-viewer` (off `main`, merged #31): same-origin log
  content proxy (`GET /deployments/{id}/logs/content`, viewer+, no-store) + `DeploymentLogViewer` on the detail
  page (cursor pagination, step filter, follow polling, render caps). Gate: log tests **19 passed**,
  tsc/build clean. Handoff: `docs/agents/DF-027-step-by-step.md`.
- M6 complete. DF-028 rollback on `feat/DF-028-rollback` (off `main`, merged #32): creation unblocked
  (digest copied from target release, no rebuild), `POST /deployments/{id}/rollback` (default = most recent
  excluding source's own), rollback job via consumer, dialog UI. Gate: RollbackTest **9 passed**, tsc/build
  clean. Handoff: `docs/agents/DF-028-step-by-step.md`.
- M6 complete. DF-029 notifications on `feat/DF-029-notifications` (off `main`, merged #33): `notifications`
  table + failure funnel (FailJob/reaper/CompleteJob, deduped per user+deployment, savepoint-isolated inserts),
  list/read endpoints + `notificationUnreadCount` shared prop, bell UI. Gate: NotificationTest **11 passed**,
  tsc/build clean. Handoff: `docs/agents/DF-029-step-by-step.md`.
- M7 complete locally (stacked DF-030…033 branches, PRs pending connectivity). DF-030 idempotency on `feat/DF-030-idempotency` (stacked on `chore/smoke-fixes-docs`):
  stored `request_hash` per ADR-016 (legacy field-equality fallback, unpinned-rollback replay pinned to
  stored target), `Idempotency-Key` limit aligned to the 128-char column (was 255 → 500 bug),
  `HandleDeploymentQueued` null-outbox dedupe, fork-based FT-20/SEC-08 concurrency + FT-19 crash injection.
  Gate: Deployments+Workers **266 passed**, Pint/PHPStan clean. Handoff: `docs/agents/DF-030-step-by-step.md`.
- DF-031 failure injection on `feat/DF-031-failure-injection`: `tests/FailureInjection/`
  (FT-03/04 integrated, FT-14 CP chain, FT-18 bogus-connection), FT-02 `deployment.failed` audit in all
  three failure funnels, build-worker FT-18 callback retry, FT-05/08/09/12 worker clauses, FT-16 matrix
  reconciled to tenant-safe 404/409. Gate: PHP **274 passed**, workers **160 + 165**. Handoff:
  `docs/agents/DF-031-step-by-step.md`.
- DF-032 observability on `feat/DF-032-observability`: JSON stderr logs + `request_id`
  log context (terminable clearing), worker log binding (`worker_id`/`job_id`/`deployment_id`),
  token-gated scrape-time `/metrics`, `horizon:snapshot` + long-wait warning, `infrastructure/monitoring/`
  (9 alert rules; Prometheus+Grafana in `docker-compose.monitoring.yml`, ADR-023 **Accepted** 2026-12-21).
  Staged drill executed (bearer scrape `up`, rules ok, dashboard provisioned).
  Gate: PHP **314 passed** incl. Security, workers **162 + 167**. Handoff: `docs/agents/DF-032-step-by-step.md`.
- DF-033 security review on `feat/DF-033-security-review`: SEC-13 surface sweep, SEC-15
  straddle characterization (accepted limitation), SEC-18 explicit tag case, SEC-20 live CSRF smoke
  (419 proven; untestable in PHPUnit by design), I-1 `ContainerSurfaceTest`, §14 audit completion
  (application/environment lifecycle, deployment cancellation, installation suspend, login
  success/failure, worker registration; recorder org-nullable, actor required-positional, mutations+audit
  transactional), CI migration rollback step, `SECURITY.md` §8 limitations + §16 real paths (flagged edits).
  Residuals: Actions SHA pinning (network-blocked), Trivy CI-only, revocation/export audits (no endpoints).
  Gate: full Pest **787 passed**, Pint/PHPStan clean, composer+npm audits clean. Handoff:
  `docs/agents/DF-033-step-by-step.md`.
- M7 complete. DF-030…DF-033 merged bottom-up as PRs #36–#39 (superseding the stacked-local wording above);
  docs sweep #40, ADR-023 accepted #41, Actions SHA pinning #42.
- M8 in progress. DF-034: v1.0.0 released (GHCR images + GitHub Release; #43–#56), public demo repo
  `fairulmuhammad/deployflow-demo`, README setup rewrite. Live staging rehearsal cycle proven in WSL2
  (good deploy green → `BROKEN=1` rejected at health_check with previous release untouched → deploy blue →
  rollback to green), including two activation fixes merged #57: `verifyRoute` now sends the Host header via
  `node:http` (undici `fetch` silently drops it — every live activation had failed `ROUTE_VERIFY_FAILED`) and
  the agent's first-deploy slot is green, matching `CompleteJob`. Remaining (owner-blocked): duplicate-webhook
  rehearsal (needs a public webhook URL), production inputs/deploy, second-person PRD §10 acceptance.
  Handoff: `docs/agents/DF-034-step-by-step.md`.
- UI polish. Branch `chore/ui-polish` (PR **#60**) is a frontend-only pass across the AppLayout shell, shared components
  (Dialog/DangerDialog, Button, StatusBadge, DeploymentStatusBadge kind-aware, FormField, Alert, EmptyState, Timeline,
  copy/code helpers, Skeleton) and all 19 Inertia pages with semantic tokens only, mobile stacked-card tables, accessible
  dialogs/toasts, SHA validation, request IDs + role copy on errors, follow-state log viewer announcements, and
  relative+absolute dates. No backend or dependency changes. Verified: `tsc --noEmit`, Docker Vite build, grep gates,
  and live Playwright QA. Deferred homework (deploy dialog active release/branch head, DataTable sort/page/skeleton,
  log download, frontend helper unit tests needing Vitest approval) is itemized with steps in
  `docs/agents/UI-POLISH-step-by-step.md`.
- Installer scripts (`scripts/install.sh` for Linux/macOS/WSL2, `scripts/install.ps1` for Windows) automate the
  README first run: preflight (docker compose v2, ports, RAM, WSL `/mnt/*` guard), `.env` + generated secrets
  (DB password only when no `deployflow_postgres-data` volume exists — it is baked in on first init),
  `.secrets/github-app.pem` placeholder file (a missing file becomes a directory mount — never let Docker
  create it), base-compose build/up + migrations, optional demo seed and worker registration via the
  bootstrap-token API. README gained Prerequisites detail, a Quick install section, and a Windows vs
  Linux vs WSL2 differences table (watcher-less bind mounts, forward-slash paths, socket/permissions,
  dev-override blank-page trap, Traefik 504-after-recreate behavior). E2E-tested: fresh-clone install in
  WSL2 on alternate ports (after fixing the volume-password bug the test caught); PS dry-run on Windows.
- Post-v1 direction docs (2026-12-29). Added `docs/POST-V1.md` (draft for owner decision): response to the
  external product review, corrected priorities (close v1 first), phased roadmap, ADR/dependency gates, and open
  decisions. Updated `docs/ROADMAP.md` (post-v1 section + sequencing rule 6), `docs/PRD.md`, `docs/TASKS.md`
  §3/§3.1/§5, and `README.md`. Audit found an open v1 gap: PRD goal 3 / FR-009 push webhook auto-deploy is not
  implemented (`GitHubWebhookEventProcessor::processPush()` creates no deployment; `is_auto_deploy` has no consumer;
  `DeploymentTrigger::Webhook`/`source_event_id` have no producer); README claims corrected. Docs-only change, no
  code, no ADR or invariant changes. Phase 0 closeout starts with FR-009.
- v1 closeout plan (2026-12-29). Owner accepted the Phase 0 sequence from `docs/POST-V1.md` as the next
  development work (starts 2026-12-30): DF-035 push webhook auto-deploy (FR-009), DF-036 public homepage,
  DF-037 organization dashboard + post-login home, DF-038 deploy dialog active release + resolved branch head,
  DF-039 remaining UI homework; DF-034 acceptance closes last. Execution plan:
  `docs/agents/V1-CLOSEOUT-plan.md`. Updated `docs/TASKS.md` (§1-§5), `docs/POST-V1.md`, `docs/ROADMAP.md`,
  `docs/PRD.md`. Docs only; no code, ADR, or invariant changes. Corrected the stale `docs/TASKS.md` §3.1 note
  claiming Actions were unpinned (all workflows pin by SHA since #42).
- M2 fix. `fix/DF-011-github-sync-guard` (rebased onto `main`) adds
  `IntegrationNotConfigured` (`INTEGRATION_NOT_CONFIGURED`, JSON 422 + Inertia flash). It is thrown by
  `InstallationTokenProvider::assertConfigured()` (missing app id or unreadable PEM, no host path in the message) and by
  `GitHubIntegrationController@install` (empty App slug). Installation token request failures now map to
  `REPOSITORY_UNAVAILABLE` with reason `installation_token_failed` instead of a bare 500. `bootstrap/app.php` renders the
  new exception centrally, so `repositories.sync` needs no `try/catch`. Tests: `tests/Feature/GitHub/GitHubSyncGuardTest`.
  **PR #10 merged** (`8f87f5b`).
- Local tooling. `DemoSeeder` + `make demo` seed a local-only owner (`demo@deployflow.test`), organization,
  fake installation/repository, application, and three environments; idempotent, covered by
  `tests/Feature/DemoSeederTest`. Pest now runs against `deployflow_test`: `phpunit.xml` forces both the `<env>` and
  `<server>` value (Laravel reads `$_SERVER` first), the local stack creates the database in
  `infrastructure/compose/postgres/init/02-testing-database.sh`, and the CI PHP job creates it before the test step, so
  `RefreshDatabase` no longer truncates the development database. Documented in `docs/TESTING.md` §1.
- Verification: `pint --test` **188 files**, `phpstan` level 8, `tsc --noEmit`, `npm run build`, and Pest (244 passed,
  1121 assertions) are green; the new migrations pass `migrate:fresh` + `migrate:rollback --step=2` + `migrate`;
  `docker compose config` is valid. `/healthz` returns 503 with `{"status":"degraded","checks":{"database":false,"redis":false}}` on this WSL
  host because `pdo_pgsql`/`redis` are absent, and 200 inside the compose stack.
- Local toolchain caveat: this WSL install is PHP 8.3.6 without `pdo_pgsql`, `pdo_sqlite`, or `redis`, and Docker WSL
  integration is disabled — host-run DB work needs the extensions, and `docker compose up` needs Docker Desktop with
  WSL integration enabled. Tests run inside `deployflow/control-plane:dev` on the `deployflow` network.
- Do not scaffold ad-hoc; follow `docs/TASKS.md` and `docs/agents/M1.md`.
- Task status snapshot, carry-over gaps, and local development notes live in `docs/TASKS.md` §3; keep them current when a
  task lands.
- When a milestone starts or lands, move this section forward and keep the command table accurate.
- DF-035 push webhook auto-deploy (FR-009) implemented on `feat/DF-035-push-auto-deploy` → **PR #62** (open; security + code review APPROVE, full Pest 810 passed/5579 assertions, Pint/PHPStan clean); see `docs/agents/DF-035-step-by-step.md` for the matrix, gates, and verification results.
