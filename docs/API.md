# API and Routes

**Transport decision:** the dashboard is Inertia (server-rendered pages, JSON props). There is no public REST API in v1
(ADR-012). JSON endpoints exist only for GitHub webhooks, internal worker traffic, and the session-authenticated
environment-variable endpoints described in §5 (a documented exception awaiting ADR reconciliation). Internal shapes
are specified in `docs/WORKER-CONTRACTS.md`.

---

## 1. Conventions

| Item | Convention |
|---|---|
| Base | web routes at `/`, internal at `/internal`, webhook at `/webhooks/github` |
| Auth (browser) | Laravel session, `auth` + `verified` middleware |
| Auth (internal) | per-worker HMAC signature (`SECURITY.md` §Worker authentication) |
| Auth (webhook) | `X-Hub-Signature-256` HMAC over the raw body |
| CSRF | required for browser mutations; **exempt** only `/webhooks/github` and `/internal/*` (HMAC-authenticated) |
| Identifiers | UUIDv7 in URLs and props; slugs only for organization scoping |
| Response envelope (JSON errors) | `{"error":{"code","message","details?"},"meta":{"request_id"}}` |
| Success envelope (JSON actions) | `{"data":{...},"meta":{"request_id"}}` |
| Inertia success | 200 page render or 303 redirect after a mutation |
| Pagination | cursor for logs/events, page-based for lists (`per_page` max 100) |
| Time | ISO-8601 UTC (`2026-11-05T12:00:00Z`) |
| Rate limits | see §6 |

Every request gets `X-Request-Id` (accepted from the client if it is a UUID, otherwise generated) and the same value is
returned and logged.

---

## 2. Authentication and account routes

| Method | Path | Name | Notes |
|---|---|---|---|
| GET/POST | `/register` | `register` | Throttle 6/min/IP |
| GET/POST | `/login` | `login` | POST throttled 5/min/email+IP |
| POST | `/logout` | `logout` | Session invalidate |
| GET | `/forgot-password` | `password.request` | |
| POST | `/forgot-password` | `password.email` | Always returns generic success; 3/min/email+IP |
| GET | `/reset-password/{token}` | `password.reset` | Token single-use, 60-minute expiry |
| POST | `/reset-password` | `password.store` | Token in body; 3/min/email+IP |
| GET | `/verify-email` | `verification.notice` | |
| GET | `/verify-email/{id}/{hash}` | `verification.verify` | Signed URL |
| POST | `/email/verification-notification` | `verification.send` | Throttle 1/min |
| GET | `/settings/profile` | `profile.edit` | Name, email, password |
| PATCH | `/settings/profile` | `profile.update` | Changing email re-triggers verification |
| GET | `/up` | `health` | Liveness only, no auth, no data |

---

## 3. Organizations and members

All routes are scoped by `{organization:slug}` and require membership.

| Method | Path | Name | Permission |
|---|---|---|---|
| GET | `/organizations` | `organizations.index` | any member |
| POST | `/organizations` | `organizations.store` | any verified user |
| GET | `/organizations/{organization:slug}` | `organizations.show` | viewer+ |
| PATCH | `/organizations/{organization:slug}` | `organizations.update` | owner/admin |
| DELETE | `/organizations/{organization:slug}` | `organizations.destroy` | owner |
| GET | `/organizations/{organization:slug}/members` | `members.index` | viewer+ |
| POST | `/organizations/{organization:slug}/invitations` | `invitations.store` | owner/admin |
| DELETE | `/organizations/{organization:slug}/invitations/{invitation}` | `invitations.destroy` | owner/admin |
| GET | `/invitations/{token}` | `invitations.accept` | authenticated, email must match |
| PATCH | `/organizations/{organization:slug}/members/{user}` | `members.update` | owner/admin |
| DELETE | `/organizations/{organization:slug}/members/{user}` | `members.destroy` | owner/admin |
| POST | `/organizations/{organization:slug}/transfer` | `organizations.transfer` | owner |

Rules: admins cannot modify/remove owners; nobody can remove the last owner; role changes and removals are audited.

---

## 4. GitHub integration

### Installation (DF-009)

| Method | Path | Name | Notes |
|---|---|---|---|
| GET | `/organizations/{organization:slug}/integrations/github/install` | `integrations.github.install` | Requires `update_organization`. Stores a single-use `state` in the session and redirects to the GitHub App installation page |
| GET | `/integrations/github/callback` | `integrations.github.callback` | Authenticated. Validates `state`, resolves the installation against GitHub, stores it, syncs repositories |

The callback is deliberately not an organization route: GitHub cannot carry the `{organization}` parameter, so the
organization is selected by the session-bound `state`. The controller starts `TenantContext` explicitly, then re-checks
the caller's current membership and `update_organization` permission before writing `github_installations` /
`repositories` (I-2, I-3).

`integrations.github.destroy` is not implemented. GitHub webhooks are implemented at `webhooks.github`.
Repository management is implemented in DF-011; see **Repositories**.

### Repositories (DF-011)

| Method | Path | Name | Permission |
|---|---|---|---|
| GET | `/organizations/{organization:slug}/repositories` | `repositories.index` | viewer+ (`view_organization`) |
| POST | `/organizations/{organization:slug}/repositories/sync` | `repositories.sync` | owner/admin (`update_organization`) |

Rules:
- Organization-scoped; caller membership + `RepositoryPolicy` are re-checked; wrong role → `403`; other tenant /
  unknown organization → `404`; invalid optional `github_installation_id` UUID → `422`.
- `repositories.sync` accepts optional `github_installation_id`; without it, every active installation for the
  organization is synced. Revoked, suspended, and unselected installations are not called; their cached token +
  repository list entries are invalidated. `github_installation_id` is scoped to the current organization; no name
  matching.
- Sync refreshes `full_name`, `default_branch`, `is_private`, `is_archived`, and repo metadata for existing + newly
  accessible repositories. Existing repositories match by `(github_installation_id, external_id)` numeric GitHub repo
  id; renames are safe; `full_name` is never identity. Cached `github_installation_token_*` +
  `github_installation_*_repositories` entries are forgotten.
- `repositories.index` returns known repositories, including unavailable ones. `RepositorySummary` safe fields:
  `id`, `external_id`, `full_name`, `default_branch`, `is_private`, `is_archived`, `github_installation_id`,
  `installation_account_login`, `installation_status`, `available`, `failure_code`, `unavailable_reason`.
  `failure_code=REPOSITORY_UNAVAILABLE` + `unavailable_reason` is set when installation is revoked / suspended /
  inactive / missing or repository `is_archived=true`. No installation token, private key, webhook secret, raw GitHub
  payload, or secret value is returned.
- Repository registration is created by GitHub installation sync; repository records are not created from untrusted
  names. Archived repositories remain listed + unavailable; no separate local archive endpoint. Archived or revoked
  repositories cannot create new work; revoked / suspended installations cannot create new work.
- `REPOSITORY_UNAVAILABLE` (422 per `docs/ERROR-CODES.md`): `RepositoryAvailability::assertAvailable()` throws
  `RepositoryUnavailable`; `RepositoryUnavailable` renders `error.code=REPOSITORY_UNAVAILABLE` +
  `error.message` + `error.details.reason` + `meta.request_id` for JSON; `failure_code` is exposed for repository
  selection. Actual emission on deployment creation requires the DF-012 caller; no deployment endpoint exists in
  DF-011. `GitHubAppClient::isRepositoryInstalled()` also returns `false` for revoked / suspended / archived / missing
  repositories, scoped to current organization.

### Callback state

`state` is `<nonce>.<hmac-sha256>`: a 32-byte random `bin2hex(random_bytes(32))` nonce signed with HMAC-SHA256
using `app.key`. It is appended to the GitHub installation URL, kept server-side in the session, and removed with
`pull()` on first use. The callback checks the stored + incoming value with `hash_equals`, verifies the HMAC, and
rejects missing, expired, mismatched, or tampered values before storing anything. It is unguessable, HMAC-signed,
single-use, and bound to the user session. `SECURITY.md` §6 uses the phrase "signed, single-use, bound to the user
session"; implementation meets it. `SECURITY.md` need not be modified.

### Webhook behavior

1. Reject bodies > 2 MiB (`413`).
2. Verify `X-Hub-Signature-256` with `hash_equals` against the raw body → `401 SIGNATURE_INVALID`.
3. Read `X-GitHub-Event` and `X-GitHub-Delivery`; reject unknown event types with `202` and no processing.
4. Insert `github_webhook_events` (unique `delivery_id`). Duplicate → `202`; original event retained; no new event + no second `ProcessGithubWebhook`; original `status` unchanged.
5. Acknowledge `202` **before** any processing.
6. Dispatch `ProcessGithubWebhook` through the outbox.

Supported events in v1: `push`, `installation`, `installation_repositories`, `repository` (archived/renamed/transferred).
`pull_request` is ignored by design.

#### Push auto-deploy (DF-035)

- A `push` is usable only when it resolves to an **active** installation and a registered repository in that
  installation's organization, a `refs/heads/<branch>` ref with a valid branch name (same rules as
  `EnvironmentBranch`: ≤255 bytes, no forbidden ref characters/sequences, no empty or dot-prefixed segment), and a full
  40-hex commit SHA from `after` (falling back to `head_commit.id` only when `after` is absent or non-string; an empty
  string is missing, not a fallback). Tags/pull refs, deleted refs, zero/missing/malformed SHAs, and malformed push
  fields are ignored, as are unknown or mismatched installations/repositories (`status = ignored`, no deployment, no
  audit/outbox row, no repository metadata change). SHAs are normalized to lowercase. Syntactically invalid JSON is
  rejected with `422` at the webhook boundary before an event row is written; it never reaches this processor.
- For a usable push, candidates are all environments in the event's organization whose application points at that
  repository, has `is_auto_deploy = true`, and `environment.branch` equals the pushed branch (deterministic order by
  application id then environment id, matching the creation lock order). Each candidate is created through `CreateDeployment` with `trigger_type = webhook`,
  `triggered_by = null`, `source_event_id`, and idempotency key `webhook:<delivery_id>:<environment_id>`
  (≤109 chars with the delivery id capped at 64; column limit 128), in the same transaction discipline as manual
  deploys (steps, event, outbox, audit).
- A disabled environment, archived application, unavailable repository, active deployment in the environment, or a
  deterministic key already occupied by a different request is recorded as a per-environment skip
  (`ENVIRONMENT_DISABLED`, `APPLICATION_ARCHIVED`, `REPOSITORY_UNAVAILABLE` + `reason`,
  `DEPLOYMENT_ALREADY_RUNNING` + running deployment id, `IDEMPOTENCY_KEY_REUSED`) while sibling candidates continue.
  The event is `processed` even with zero candidates or all skipped; any other error rolls the whole event transaction
  back and the queued job retries.
- Duplicate delivery reuses the single `github_webhook_events` row and never processes again; replaying a terminal event
  has no side effects. `deployments.request_hash` keeps its v1 identity (source event and delivery id excluded) so
  existing stored hashes remain valid; per-delivery uniqueness comes from the idempotency key.
- `deployment.created` audit metadata adds `source_event_id` and `webhook_delivery_id` (never raw payload or secrets).
  Structured logs emitted after commit: `webhook.push.processed`, `webhook.push.deployed`, `webhook.push.skipped`,
  `webhook.push.ignored` with event/delivery/organization/application/environment/deployment ids, branch, commit SHA,
  and coded outcomes only.

---

## 5. Applications, environments, variables, deployments

| Method | Path | Name | Permission |
|---|---|---|---|
| GET | `/organizations/{organization:slug}/applications` | `applications.index` | viewer+ |
| POST | `/organizations/{organization:slug}/applications` | `applications.store` | developer+ |
| GET | `/applications/{application}` | `applications.show` | viewer+ |
| PATCH | `/applications/{application}` | `applications.update` | developer+ |
| DELETE | `/applications/{application}` | `applications.archive` | admin+ |
| POST | `/applications/{application}/restore` | `applications.restore` | admin+ |
| GET | `/applications/{application}/environments` | `environments.index` | viewer+ |
| POST | `/applications/{application}/environments` | `environments.store` | developer+ |
| GET | `/environments/{environment}` | `environments.show` | viewer+ |
| PATCH | `/environments/{environment}` | `environments.update` | developer+ |
| GET | `/environments/{environment}/variables` | `variables.index` | viewer+ (names only) |
| PUT | `/environments/{environment}/variables` | `variables.upsert` | developer+ |
| DELETE | `/environments/{environment}/variables/{key}` | `variables.destroy` | developer+ |
| GET | `/applications/{application}/deployments` | `deployments.index` | viewer+ |
| POST | `/environments/{environment}/deployments` | `deployments.store` | developer+ |
| GET | `/deployments/{deployment}` | `deployments.show` | viewer+ |
| POST | `/deployments/{deployment}/cancel` | `deployments.cancel` | developer+ |
| POST | `/deployments/{deployment}/rollback` | `deployments.rollback` | developer+ |
| GET | `/deployments/{deployment}/logs` | `deployments.logs` | viewer+ |
| GET | `/deployments/{deployment}/events` | `deployments.events` | viewer+ |

Route-model binding is tenant-aware: a model outside the active organization yields `404`, never `403`.

### Applications (DF-012)

Applications are organization-scoped, bound to exactly one repository, and slug-unique per organization. Created-by,
repository id, organization id, and repository relation are immutable. `repository_id` must reference an available
repository in the current organization; unknown ids → `404`; malformed ids → `422`; other-tenant → `404`.

- `applications.index` / `applications.show`: safe application + repository metadata + availability; no secrets.
- `applications.store`: create. Fields `repository_id`, `name`, optional `slug`, `description`, `framework`,
  `build_configuration`, `health_check_path`, `health_check_port`. `slug` uses lowercase `^[a-z0-9-]+$`, max 80;
  omitted slugs are auto-suggested + collision-resolved; duplicate per organization → `VALIDATION_FAILED`.
- `applications.update`: partial update for `name`, `slug`, `description`, `framework`, `build_configuration`,
  `health_check_path`, `health_check_port`. Duplicate slug → `VALIDATION_FAILED`; invalid → `422`; archived app →
  `APPLICATION_ARCHIVED` (409); repository + created_by cannot be reassigned.
- `applications.archive`: set `archived_at`; preserve repository + history; block new work; `APPLICATION_ARCHIVED`
  for new work. Idempotent. **Destructive confirmation in UI.** `applications.restore`: clear `archived_at` only when
  repository availability checks pass; `REPOSITORY_UNAVAILABLE` when repository is archived / deleted / inactive /
  revoked / suspended.
- `applications.store` checks repository availability; revoked / suspended / inactive / missing / archived repository
  or revoked repository installation → `REPOSITORY_UNAVAILABLE`. `RepositoryAvailability::assertAvailable()` +
  `GitHubAppClient::isRepositoryInstalled()` are reusable new-work checks. `ApplicationDeploymentGate::assertCanCreateWork()`
  checks `APPLICATION_ARCHIVED` first + `REPOSITORY_UNAVAILABLE`; actual deployment creation wiring is DF-013+ /
  deployment work, not implemented in DF-012.
- `build_configuration` safe shape documented in `docs/WORKER-CONTRACTS.md` §5 Application build configuration. No
  `build_args`, secrets, environment-derived values, absolute paths, parent traversal, backslash separators, or shell
  snippets. `health_check_path` must be a safe absolute URL path starting `/`, no `..`, query, fragment, whitespace,
  backslash, or controls. `health_check_port` 1..65535 or null.
- Policy `ApplicationPolicy`; organization membership; `view_organization` list/show; `manage_applications`
  create/update; admin+ `applications.archive` / `applications.restore`; wrong role `403`; other tenant `404`.
- Application `status` is `active` / `archived`; archived apps remain listed; no hard delete. No environment,
  deployment, worker, build, repository register/archive local action, or secret handling in DF-012.

### Environments (DF-013)

Environments are organization-scoped children of an application with a denormalized `organization_id` (I-2). Route-model
binding is tenant-aware: other-tenant, malformed, and missing ids all yield `404`.

- `environments.index` / `environments.show`: safe environment metadata (`name`, `branch`, `is_auto_deploy`, `status`,
  `deployment_strategy`, `health_check_path`, `health_check_port`, `public_host`); no secrets, no releases in DF-013.
- `environments.store`: create. Fields `name`, `branch`, optional `is_auto_deploy`, `public_host`, `health_check_path`,
  `health_check_port`. Created `active`; `deployment_strategy` is fixed `blue_green` and is not caller-controlled.
  Duplicate `name` per application and duplicate `public_host` → `VALIDATION_FAILED`; archived application →
  `APPLICATION_ARCHIVED` (409).
- `environments.update`: partial update for `name`, `branch`, `is_auto_deploy`, `status`, `public_host`,
  `health_check_path`, `health_check_port`. An omitted `public_host` keeps the current value. `status` is `active` or
  `disabled`; a disabled environment is kept but blocks new deployments.
- `name` uses lowercase `^[a-z][a-z0-9-]*$`, max 40. `branch` is the **short** Git branch name (`main`, `feature/x`);
  a full ref such as `refs/heads/main` is rejected with `422` (`branch` must not start with `refs/`). `public_host` is a lowercase DNS name
  under `DEPLOY_BASE_DOMAIN`, derived as `<name>.<application.slug>.<base>` when omitted.
- Policy `EnvironmentPolicy`: viewer+ read; `manage_environments` (developer+) create/update. Wrong role `403`; other
  tenant `404`.
- `EnvironmentDeploymentGate::assertCanCreateWork()` runs the application gate first (`APPLICATION_ARCHIVED`,
  `REPOSITORY_UNAVAILABLE`) then raises `ENVIRONMENT_DISABLED` (409). Callers: `CreateDeployment` for manual,
  rollback, and push-webhook (DF-035) creation paths.

### Trigger a deployment

```http
POST /environments/{environment}/deployments
Idempotency-Key: 7f3c0b9e-...
Content-Type: application/json

{"commit_sha":"0123456789abcdef0123456789abcdef01234567","branch":"main"}
```

- `commit_sha` required in the current implementation (40-hex): `GitHubAppClient` has no branch-head resolution
  method yet, so branch-head defaulting is deferred (DF-026 deviation, tracked). `branch` defaults to the
  environment branch and must be the short branch name under the same `EnvironmentBranch` rules as environments
  (a `refs/heads/...` value is rejected `422`). Creation is throttled 10/min per environment (§6); cancel/rollback
  10/min per deployment.
- Returns `202` with the deployment id and status `queued`. Never waits for a build.
- Replay with the same key + same body returns `202` and the existing deployment (`Idempotency-Replayed: true`).
- Replay with the same key + different body returns `409 IDEMPOTENCY_KEY_REUSED`.
- An active deployment in the environment returns `409 DEPLOYMENT_ALREADY_RUNNING`.
- Webhook-triggered deployments use the same creation path with server-derived commit SHA, `trigger_type=webhook`,
  `triggered_by=null`, and idempotency key `webhook:<delivery_id>:<environment_id>`; see Webhook behavior above.

```json
{"data":{"id":"0192f...","status":"queued","commit_sha":"0123...","environment_id":"0192e..."},"meta":{"request_id":"..."}}
```

### Cancel

`POST /deployments/{deployment}/cancel` → `202` with `{status, cancellation_requested_at}`. See
`STATE-MACHINES.md` §Cancellation; post-activation returns `409 CANNOT_CANCEL_AFTER_ACTIVATION`.

### Rollback

`POST /deployments/{deployment}/rollback` with an optional `{"release_id": "..."}` (default: the most recent
release in the same environment excluding the source deployment's own release).

- Creates a **new** deployment, `trigger_type=rollback`, `rollback_of_deployment_id` set.
- Returns `202`; never rebuilds; reuses the release digest.
- Target must be `inactive` or `active`, belong to the same environment, and have a stored digest.
- Implemented (DF-028): developer+ (`deployments.rollback`, throttle 10/min per deployment);
  response `{data:{id,status,rollback_of_deployment_id,target_release_id,environment_id}}`. Default target is
  the most recent release in the environment excluding the source deployment's own; no target →
  `409 STATE_CONFLICT`; an explicit `release_id` from another environment → `404`. The new deployment copies
  `image_uri`/`image_digest` and `commit_sha` from the target at creation; dispatch creates a rollback job
  only (no build job).

### Logs

`GET /deployments/{deployment}/logs?step=build&cursor=<sequence>&limit=200`

```json
{"data":{"chunks":[{"sequence":42,"step":"build","size_bytes":8192,"url":"https://.../signed?sig=..."}],"next_cursor":43},"meta":{"request_id":"..."}}
```

- Signed object-storage URLs expire in 5 minutes.
- `403` if the deployment is outside the tenant; `404` if it has no logs.
- UI viewers use the same-origin content proxy instead of fetching signed URLs cross-origin (CORS):
  `GET /deployments/{deployment}/logs/content?sequence=<n>` (`deployments.logs.content`, viewer+, dedicated
  `log-content` throttle 600/min per user — one list page fans out to ~100 content fetches) returns the stored
  chunk bytes verbatim (`text/plain; charset=utf-8`, `Cache-Control: private, no-store`); missing row/object →
  `404`, invalid `sequence` → `422` (DF-027).
- v1 is cursor polling; SSE arrives in M6 (`text/event-stream`, `Last-Event-ID` = sequence).

### Variables

`GET` returns names and `is_secret` only. The value is never serialized, including in validation error messages,
audit metadata, and Inertia props.

```json
{"data":[{"key":"DATABASE_URL","is_secret":true,"updated_at":"..."}],"meta":{"request_id":"..."}}
```

`PUT` accepts `{"variables":[{"key":"APP_ENV","value":"staging","is_secret":false}]}` (1–100 entries, values up to
65535 characters). It is a per-key upsert inside one transaction: omitted keys are left unchanged, existing keys keep
their identity, and an unchanged value + flag produces no audit row. Keys must match `^[A-Z_][A-Z0-9_]*$` and must not
be reserved (`PATH`, `PORT`, `HOME`, `HOSTNAME`, `LD_*`, `DYLD_*`); duplicate keys in one request are rejected.

`DELETE /environments/{environment}/variables/{key}` removes one key; unknown keys are `404`, malformed/reserved keys
are `422`. Every write records `environment_variable.created|updated|deleted` with the key only (create/update also
record `is_secret`) — never the value. Reads are viewer+ (names only); writes are developer+. Values are stored exactly
as submitted (leading/trailing whitespace is preserved).

These endpoints are session-authenticated. JSON clients must send `Accept: application/json`; Inertia visits always
receive a redirect, and validation failures flash errors without the submitted values (the variable payload is never
flashed). This session-authenticated JSON surface is the documented exception to ADR-012's Inertia-first transport and
needs an ADR reconciliation before any broader public API work.

---

## 6. Rate limits

| Scope | Limit |
|---|---|
| Login | 5/min per email+IP |
| Registration | 6/min per IP |
| Password reset | 3/min per email |
| Deployment creation | 10/min per environment |
| Cancel/rollback | 10/min per deployment |
| Webhook | 200/min per installation |
| Internal worker API | 600/min per worker |
| Worker registration | 5/min per IP |
| Worker auth flood guard (pre-auth, signed endpoints) | 60/min per IP |
| Log reads (list) | 120/min per user |
| Log content (proxy) | 600/min per user |

Responses include `Retry-After` and `429 RATE_LIMITED`.

---

## 7. Internal worker endpoints (summary)

Full request/response schemas: `docs/WORKER-CONTRACTS.md`. All require worker HMAC auth except `register`.

| Method | Path | Purpose |
|---|---|---|
| POST | `/internal/workers/register` | One-time registration with bootstrap token |
| POST | `/internal/workers/heartbeat` | Worker liveness + capability refresh (DF-016) |
| POST | `/internal/jobs/claim` | Atomically lease a job (DF-017) |
| POST | `/internal/jobs/{job}/start` | Job-start acknowledgement: `leased -> running`, `queued -> cloning`, seeds build steps (DF-018) |
| POST | `/internal/jobs/{job}/step` | Report step transition, ordered server-side (DF-018; addition to blueprint §4.8) |
| GET | `/internal/jobs/{job}/config` | Fetch runtime env values + health rules (deploy only, DF-022) |
| POST | `/internal/jobs/{job}/logs` | Upload a log chunk (DF-020) |
| POST | `/internal/jobs/{job}/heartbeat` | Renew lease / receive cancel flag (DF-017) |
| POST | `/internal/jobs/{job}/complete` | Report success with artifact facts (DF-019) |
| POST | `/internal/jobs/{job}/fail` | Report failure with a code (DF-018) |

Worker endpoints return `204` for empty success, never redirect, and never render HTML. `start`, `step`, and `fail`
are implemented on the DF-016 signed-route stack with the shared `LeaseGuard` (uniform `409 LEASE_LOST`, I-12) and
the partial `DeploymentStateMachine` build-phase slice (`409 STATE_CONFLICT`, I-6). `step` accepts only `clone`,
`build`, `push` for build jobs, requires the predecessor succeeded and `attempt == job.attempts`, and treats an
exact `(step, status, attempt)` repeat as a no-op. `fail` replaces unknown or out-of-stage codes with
`INTERNAL_ERROR`, ignores the advisory `retriable` flag, and is idempotent (204 unchanged) for a terminal job of the
same worker or a terminal deployment. Start/step are resume-aware for retry attempts (they never move the deployment
backwards), `/fail` never downgrades a `succeeded` step (the failure attaches to the next live step), and worker
`CANCELLED` is recorded as terminal `failed` with `failure_code = CANCELLED` until DF-021 introduces the `cancelled`
state. `complete` (DF-019) is lease-guarded the same way: shape and `steps` status are `422`, malformed or
non-allowlisted image references are `422` (`IMAGE_REFERENCE_INVALID` / `REGISTRY_NOT_ALLOWED`, no state change),
and — after a lease pre-check (no registry traffic without a live lease; the reported image must also match the
job payload's registry/repository) — the reported digest is verified against the registry through
`RegistryGateway` before anything is applied, with bounded control-plane retries on transient unavailability. A
missing/mismatched digest, registry auth failure, or unavailable registry fails the job, the push step, and the
deployment (`DIGEST_MISMATCH` / `REGISTRY_AUTH_FAILED` / `REGISTRY_UNAVAILABLE`, no deploy job created). On
verification the job completes, `image_uri`/`image_digest` are persisted, and the deployment moves
`pushing -> deploying`; an identical replay from the same worker is a `204` no-op. No `deployment_events` or outbox
row is written yet (DF-021, I-7). Worker liveness heartbeat was specced by DF-016
(`worker-heartbeat-*.schema.json`); job claim/renewal by DF-017. `logs` (DF-020) is implemented lease-guarded like the other callbacks (204,
byte-limit 422, `409 LOG_SEQUENCE_CONFLICT` on conflicting reuse of a sequence, redacted before storage, never
state-driving; retention prune runs daily) with the §5 cursor read path (`GET /deployments/{deployment}/logs`,
signed URLs, cross-tenant 404). `config` remains with DF-022/DF-023.

---

## 8. Web UI routes (pages)

| Path | Page |
|---|---|
| `/dashboard` | Cross-application overview |
| `/organizations/{slug}` | Org overview |
| `/organizations/{slug}/members` | Members + invitations |
| `/organizations/{slug}/repositories` | Repository picker |
| `/organizations/{slug}/applications` | Application list |
| `/applications/{app}` | Application overview + environments |
| `/applications/{app}/deployments` | Deployment history |
| `/deployments/{deployment}` | Deployment detail (steps, timeline, logs) |
| `/organizations/{slug}/audit` | Audit log (admin+) |
| `/organizations/{slug}/workers` | Workers and leases (platform admin only) |
| `/notifications` | In-app notifications |

Screen contracts are in `docs/UI-SPEC.md`.
