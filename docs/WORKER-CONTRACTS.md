# Worker Contracts

Normative interface between the control plane and the two execution services.

- Build worker: `workers/build-worker`
- Deployment agent: `workers/deployment-agent`
- Transport: HTTPS, JSON, contract version `1`.
- Source of truth for types: JSON Schemas in `workers/contracts/` (created in DF-015; see `workers/contracts/README.md`
  for layout, evolution rules, and how to run the harness/stub). This document explains them.

Changes are **additive only** within version 1. Removing/renaming a field requires `contract_version: 2` and a
migration plan (I-14).

---

## 1. Trust model

- Workers are registered, individually credentialed, and never trust each other.
- A worker may only act on a job it holds a live lease for (I-12).
- The control plane is authoritative for deployment state. Workers report facts; they never write status directly.
- Job payloads contain **no runtime secret values**; deploy agents fetch them per job (§7).
- Workers must not accept commands from users. Their only input is the job payload.

---

## 2. Registration

```http
POST /internal/workers/register
X-Bootstrap-Token: <operator-issued token>
Content-Type: application/json

{
  "name": "build-01",
  "type": "build",
  "version": "0.1.0",
  "capabilities": {"buildkit": "rootless", "platforms": ["linux/amd64"]},
  "labels": {"host": "df-host-1"},
  "max_concurrency": 1
}
```

Response `201`:

```json
{
  "data": {
    "worker_id": "0192f0c4-...",
    "worker_secret": "dfw_3f9c...",
    "expires_at": "2027-02-01T00:00:00Z"
  },
  "meta": {"request_id": "..."}
}
```

Rules:

- `name` unique; duplicate → `409`.
- `type` is immutable after registration.
- `worker_secret` is returned **once**, stored encrypted server-side, and never retrievable again.
- Bootstrap token comes from `WORKER_BOOTSTRAP_TOKEN` (env/secret store), rotatable, rate-limited 5/min/IP.
- Re-registration with the same name requires the old credential to be revoked or expired (operator revocation, or
  natural expiry); rotation then issues a fresh secret on the same `worker_id`. `type` stays immutable.

### Worker heartbeat

```http
POST /internal/workers/heartbeat
X-Worker-*: ... (§3)
Content-Type: application/json

{"version": "0.2.0", "capabilities": {"buildkit": "rootless"}, "labels": {"host": "df-host-1"}, "max_concurrency": 2}
```

- Body fields are all optional (schemas: `worker-heartbeat-request/response.schema.json`, DF-016): an empty body is
  a pure liveness heartbeat; present fields refresh the stored registration values. `type` and `name` are not
  accepted here — identity comes from `X-Worker-Id`.
- Updates `last_heartbeat_at`. An `offline` worker returns to `online` (STATE-MACHINES); a `draining` worker stays
  `draining`. This endpoint is exempt from the §3 `status != offline` check — a heartbeat is how an offline worker
  returns. Revoked or expired credentials still fail with `401`.
- Response `200`: `{data: {worker_id, status, last_heartbeat_at}, meta}`.
- Workers heartbeat every 30 s (`deployflow.workers.heartbeat_seconds`); the offline sweep marks `online` workers
  stale for over `offline_after_seconds` (60 s) as `offline` (DF-016 sweep; DF-017 owns lease reaping).
- Heartbeats are not audited (high frequency); registration revocation/rotation will be audited with the
  platform-admin surface.

---

## 3. Request signing (every authenticated worker call)

Headers:

```text
X-Worker-Id: 0192f0c4-...
X-Worker-Timestamp: 1762345678          # unix seconds, UTC
X-Worker-Nonce: 4b1c2f7e-...            # uuid v4, unique per request
X-Worker-Signature: <hex hmac-sha256>
```

Canonical string (UTF-8, `\n` separators, no trailing newline):

```text
METHOD
PATH
TIMESTAMP
NONCE
SHA256_HEX(RAW_BODY)
```

- `PATH` is the request path only, without a leading slash (e.g. `internal/jobs/claim`; pinned by DF-016 tests),
  and no query string (internal endpoints use none).
- `RAW_BODY` is the exact bytes sent; empty body hashes as `e3b0c442...b855`.
- `signature = hex(HMAC_SHA256(worker_secret, canonical))`.
- Server checks: credential exists and not revoked/expired → skew ≤ 300 s → `hash_equals` compare → nonce unseen
  (Redis `SET NX EX 600`, keyed by the canonical worker id) → worker `status != offline` → lease ownership when
  applicable. The nonce is consumed only after signature verification succeeds, so failed attempts cannot burn a
  victim worker's nonces (DF-016).
- Every failure returns `401 WORKER_UNAUTHORIZED` with no detail about which check failed.
- Clocks must be NTP-synced. A worker with persistent skew fails registration health checks.

Nonce cache is per worker; a replayed request is rejected even if the signature is valid.

---

## 4. Claim

```http
POST /internal/jobs/claim
{"types": ["build", "deploy", "rollback"], "capacity": 1}
```

- Server-side: transaction + `SELECT ... FOR UPDATE SKIP LOCKED` on `worker_jobs`
  (`status='queued'`, `available_at <= now()`, type in `types`), oldest first.
- Marks `leased`, sets `worker_id`, `lease_token`, `lease_expires_at = now() + 90s`, `attempts += 1`.
- Returns `200` with the full job payload, or `204` with no body when nothing is claimable.
- Never returns a job of a type the worker did not declare.

### Job start acknowledgement (DF-018)

```http
POST /internal/jobs/{job}/start
{"lease_token": "..."}
```

- Lease-guarded like every job callback (I-12): any mismatch is `409 LEASE_LOST`.
- Build jobs only. Moves the job `leased -> running` and the deployment `queued -> cloning` (same-state repeats are
  idempotent `204`), then seeds the attempt's steps: `clone` running, `build` and `push` queued.
- Retry/resume (attempt > 1, e.g. after a reaped crash): the deployment may already be `cloning`, `building`, or
  `pushing`. Start then only advances the deployment forward (never backwards) and seeds the new attempt's steps; the
  job's `attempts` counter is the step `attempt` for the new rows.
- `204` on success. A terminal deployment or an out-of-slice state is `409 STATE_CONFLICT` (no change).

```json
{
  "data": {
    "job_id": "0192f1...",
    "job_type": "build",
    "contract_version": 1,
    "lease_token": "0192f1aa-...",
    "lease_expires_at": "2026-11-05T12:01:30Z",
    "deployment_id": "0192f1ab-...",
    "organization_id": "0192e0...",
    "attempt": 1,
    "max_attempts": 3,
    ...job-specific fields...
  },
  "meta": {"request_id": "..."}
}
```

---

## 5. Build job payload

### Application build configuration

Application `build_configuration` stores only safe repository build fields. Unknown keys are rejected; no `build_args`,
secrets, environment-derived values, shell snippets, absolute paths, parent traversal, or backslash path separators.

```json
{
  "dockerfile_path": "Dockerfile",
  "context": ".",
  "container_port": 8080
}
```

- `dockerfile_path` (optional): non-empty repository-relative Dockerfile path; `.` and parent traversal are rejected.
- `context` (optional): repository-relative build context; `.` is allowed; `..`, absolute paths, and traversal are rejected.
- `container_port` (optional): integer `1..65535`; application `health_check_port` can override health port.
  Deployment runtime `container_port` is emitted separately when a worker job is created.
- Empty `{}` remains allowed; no environment variable substitution or build-arg injection occurs at configuration time.

### Build job payload

```json
{
  "job_id": "0192f1...",
  "job_type": "build",
  "contract_version": 1,
  "deployment_id": "0192f1ab-...",
  "organization_id": "0192e0...",
  "source": {
    "provider": "github",
    "installation_id": 12345678,
    "repository": "acme/api",
    "commit_sha": "0123456789abcdef0123456789abcdef01234567",
    "ref": "refs/heads/main"
  },
  "build": {
    "dockerfile_path": "Dockerfile",
    "context": ".",
    "target": null,
    "platforms": ["linux/amd64"],
    "build_args": {"NODE_ENV": "production"},
    "cache": {"enabled": true, "scope": "app-0192e0"}
  },
  "image": {
    "registry": "registry.local:5000",
    "repository": "acme/api",
    "tag": "df-0192f1ab-0123456"
  },
  "limits": {
    "cpu": 2,
    "memory_mb": 2048,
    "disk_mb": 10240,
    "timeout_seconds": 1200
  },
  "callback": {"base_url": "https://deployflow.internal"}
}
```

Constraints:

- `build_args` never contains values derived from `environment_variables`; the control plane rejects them at
  configuration time and again before dispatch.
- The worker must check out `commit_sha` exactly; a branch name is metadata only.
- The image is pushed by tag, then the worker **reads the digest from the registry** and reports it. Tags are never
  reported as the deployable artifact (I-5).
- `cache` is best-effort; a cache miss must not fail the build.

### Completion

```http
POST /internal/jobs/{job}/complete

{
  "lease_token": "0192f1aa-...",
  "image_uri": "registry.local:5000/acme/api@sha256:<64hex>",
  "image_digest": "sha256:<64hex>",
  "steps": [{"name": "clone", "status": "succeeded"}, {"name": "build", "status": "succeeded"}, {"name": "push", "status": "succeeded"}]
}
```

Server verifies: digest format, registry host allowlist, digest belongs to the pushed manifest (worker also reports
`manifest_sha256` optionally). Mismatch → `DIGEST_MISMATCH`, deployment fails.

Implemented completion rules (DF-019, build jobs):
- `204` on success. A short lease pre-check runs **before** any registry call (a completed-job replay returns
  `204` without contacting the registry; wrong lease/worker is `409 LEASE_LOST` with zero registry traffic), then
  verification runs against the registry (`RegistryGateway`) outside the main transaction and changes no state;
  only the lease-validated transaction applies the outcome. The reported host/repository must match the job
  payload's `image.registry`/`image.repository` when present, else `422 IMAGE_REFERENCE_INVALID` (no state
  change). Transient `REGISTRY_UNAVAILABLE` during verification is retried by the control plane (3 attempts,
  short backoff) before failing terminally.
- `422` with no state change for malformed references, a non-allowlisted registry host
  (`REGISTRY_NOT_ALLOWED`), or an `image_uri` digest that disagrees with `image_digest`
  (`IMAGE_REFERENCE_INVALID`). Shape, unknown fields, duplicate steps, and non-`succeeded` step statuses are also
  `422`.
- A missing/mismatched registry digest, or a `manifest_sha256` that disagrees with the registry digest, fails the
  job, the push step (even if it already reported `succeeded` — verification invalidates it), and the deployment
  with `DIGEST_MISMATCH`; registry auth failure / unavailability fail the same way with `REGISTRY_AUTH_FAILED` /
  `REGISTRY_UNAVAILABLE`. No deploy job is created. An incomplete reported step set, or DB steps other than
  clone/build succeeded with push running-or-succeeded, is `409 STATE_CONFLICT`.
- Verified: job `completed` (lease cleared), push step `succeeded`, `deployments.image_uri`/`image_digest`
  persisted, deployment `pushing -> deploying` through `DeploymentStateMachine` (which requires a non-null
  `image_digest`). An identical replay from the same worker is a `204` no-op; the same job completed with a
  different digest is `409 STATE_CONFLICT`, another worker `409 LEASE_LOST`.
- Push mechanics (worker): 600 s timeout; retriable failures (`REGISTRY_UNAVAILABLE`, `PUSH_FAILED`, timeout)
  retry up to `REGISTRY_PUSH_RETRIES` (default 3) times after the first attempt with 5/15/45 s backoff;
  `REGISTRY_AUTH_FAILED` and `DIGEST_MISMATCH` never retry. The worker reads the digest back from the registry
  (`GET /v2/<repo>/manifests/<tag>`) and compares the manifest **config** digest with the local OCI tar's — not
  the manifest digests, which legitimately differ between OCI and Docker serialization of the same image
  (verified live against `registry:2` + rootless BuildKit, DF-019 E2E). It reports `manifest_sha256` as the
  registry manifest digest; registry credentials
  are supplied only through a per-job `DOCKER_CONFIG` directory created with `mkdtemp` **outside** the workspace
  (never inside the build context, so `COPY . .` cannot bake credentials into the image), never argv/logs. The
  read-back supports the Bearer challenge flow (GHCR) as well as Basic/anonymous registries, with a per-request
  timeout and a 1 MiB body cap.
- Nothing is written to `deployment_events` or the outbox, and no deploy job is dispatched, in this slice
  (DF-021, I-7).

---

## 6. Deploy and rollback job payload

```json
{
  "job_id": "0192f2...",
  "job_type": "deploy",
  "contract_version": 1,
  "deployment_id": "0192f2ab-...",
  "organization_id": "0192e0...",
  "environment": {
    "id": "0192e1...",
    "name": "staging",
    "public_host": "api.staging.deployflow.test"
  },
  "image": {
    "uri": "registry.local:5000/acme/api@sha256:<64hex>",
    "digest": "sha256:<64hex>"
  },
  "runtime": {
    "container_port": 8080,
    "env_keys": ["APP_ENV", "DATABASE_URL", "REDIS_URL"],
    "resources": {"cpu": 1.0, "memory_mb": 512, "pids": 256},
    "read_only_rootfs": false,
    "user": "10001:10001"
  },
  "health": {
    "path": "/health",
    "port": 8080,
    "interval_seconds": 5,
    "timeout_seconds": 2,
    "retries": 12,
    "startup_grace_seconds": 10,
    "success_statuses": [200, 204]
  },
  "strategy": {
    "type": "blue_green",
    "slots": ["blue", "green"],
    "previous_release": {
      "release_id": "0192e9...",
      "slot": "blue",
      "image_uri": "registry.local:5000/acme/api@sha256:<64hex>"
    }
  },
  "callback": {"base_url": "https://deployflow.internal"}
}
```

`job_type=rollback` is identical except it carries `rollback_of_deployment_id` and the image comes from the target
release. There is no build, push, or clone step.

Slot selection (blue-green): the agent starts the idle slot — opposite `previous_release.slot` when a release is
active, or `green` when `previous_release` is null (first deploy to the environment) — and reports that slot at
completion. The control plane rejects any other reported slot with `STATE_CONFLICT` (DF-025).

---

## 7. Runtime configuration fetch (deploy only)

```http
GET /internal/jobs/{job}/config
X-Worker-*: ...
```

```json
{
  "data": {
    "env": {"APP_ENV": "staging", "DATABASE_URL": "postgres://..."},
    "health": {...},
    "container_port": 8080
  },
  "meta": {"request_id": "..."}
}
```

- Only for a deploy/rollback job with a live lease, and only for the worker holding it.
- Response is `Cache-Control: no-store`; the control plane never logs the body.
- Each access writes `audit_logs.action = worker.config_access` (keys only, never values).

Implemented rules (DF-022): the GET carries no lease token (contract has no body/header for one), so holding is
verified as signature-authenticated worker id == `job.worker_id` with a live (leased/running, unexpired) lease —
uniform `409 LEASE_LOST` otherwise. Env values are filtered fail-closed to the payload's `runtime.env_keys`
(missing/malformed/empty ⇒ no values, never all variables); malformed payload health/port is `409 STATE_CONFLICT`
before any audit row. The audit metadata carries `env_keys`, `job_type`, and `worker_id` (never values).
- The worker keeps values in memory, passes them to the container runtime via an env file created with `0600` in a
  `tmpfs`, and deletes it immediately after `docker create`.
- The worker must never write values to its own logs, the job log stream, or disk outside the ephemeral file.

---

## 8. Step reporting

```http
POST /internal/jobs/{job}/step
{"lease_token":"...", "step":"build", "status":"running", "attempt":1, "error_code":null, "metadata":{"digest_progress":0.4}}
```

Mapping worker step names → deployment steps:

| Worker `step` | Deployment step | Allowed next |
|---|---|---|
| `clone` | `clone` | — |
| `build` | `build` | — |
| `push` | `push` | — |
| `pull` | `pull` | — |
| `deploy` | `deploy` | — |
| `health_check` | `health_check` | — |
| `activate` | `activate` | — |

The server validates order and rejects out-of-order reports with `409 STATE_CONFLICT`. `metadata` must not contain
secrets or host paths.

Implemented rules (DF-018 build sequence; DF-022 deploy/rollback sequence):
- Build jobs accept only `clone`, `build`, `push`; deploy/rollback jobs accept only `pull`, `deploy`,
  `health_check`, `activate`; any other step name for the job type is `409 STATE_CONFLICT`. Deploy-job `start`
  promotes `pull` to running and advances the deployment to `deploying` (from `queued` for rollback jobs only —
  plain deploy jobs on a `queued` deployment are rejected so the build pipeline cannot be skipped).
  `health_check` running advances `deploying -> health_checking`. Deploy-job `fail` follows the same rules as
  build-job `fail` (including requested-cancellation mapping).
- The job must be `running`, `attempt` must equal `job.attempts` (the claim count), and the predecessor step must be
  `succeeded` before the next step may report `running` (or `succeeded`/`failed`).
- Step progression drives the deployment through the partial `DeploymentStateMachine`:
  `build running` -> `cloning -> building`; `push running` -> `building -> pushing`. Reporting a failed step records
  `error_code` and `finished_at` without failing the deployment (the worker follows with `fail`).
- An exact repeat of `(step, status, attempt)` is an idempotent `204`; any other conflicting report is
  `409 STATE_CONFLICT`.
- Request `status` is limited to `running | succeeded | failed` by `common.schema.json#/$defs/stepStatus`; `queued`
  and `skipped` are control-plane-owned row states (seeded on start / on failure).
- `error_code` is required for a failed step and validated against `ERROR-CODES.md` (unknown -> `INTERNAL_ERROR`).
- `metadata`: encoded JSON <= 4096 bytes; rejects secret-like keys (`secret`, `token`, `password`, `credential`,
  `authorization`, `private_key`), values that are absolute paths (leading `/` or Windows drive) and `..` traversal
  segments (`../x`, `a/../b`, `..`) anywhere recursively (`422`). Ordinary values containing dots (e.g. `1..2`) are
  allowed.

---

## 9. Logs

```http
POST /internal/jobs/{job}/logs
{
  "lease_token": "...",
  "sequence": 42,
  "step": "build",
  "stream": "stdout",
  "content": "Step 1/8 : FROM node:22-alpine\n",
  "truncated": false
}
```

Rules:

- `content` ≤ 64 KiB; split larger output.
- `sequence` is monotonic per deployment. Duplicate `(sequence, sha256(content))` is a no-op `200`; a conflicting
  payload with the same sequence is `409 LOG_SEQUENCE_CONFLICT`.
- Worker redacts known secret values before sending (it may hold them only in memory during a deploy job; during a
  build it holds none).
- Control plane redacts again (defense in depth) then writes to object storage:
  `org/{organization_id}/deployments/{deployment_id}/{step}/{sequence}.log`.
- Only the chunk index is stored in PostgreSQL (`deployment_logs`).
- Log content is never used to derive state.
- A worker must not log request headers, signatures, env values, or repository credentials.

Implemented upload rules (DF-020, build jobs):
- `204` on success and on identical duplicate (the duplicate no-op is `204` here, consistent with the other
  job-callback endpoints, not `200`). Conflicting content for an existing sequence is
  `409 LOG_SEQUENCE_CONFLICT` and the stored object is untouched.
- Byte limit is enforced server-side on the UTF-8 byte length (`deployflow.logs.chunk_max_bytes`, default
  65536) → `422`. The step must be initialized for the job's current attempt (`409 STATE_CONFLICT` otherwise);
  the step row id is stored as `step_id`. Sequence gaps and out-of-order delivery are tolerated (the worker
  guarantees monotonicity; the server does not enforce it against the stored maximum). Because sequences are
  monotonic **per deployment** while a reclaimed job restarts its local counter, the worker encodes the attempt
  in the sequence (`(attempt-1) × 1_000_000 + local`) so retries never collide with the dead attempt's chunks.
  Log uploads run under their own `worker-logs` limiter (3600/min/worker), separate from the shared
  `worker-api` budget, so verbose builds cannot starve heartbeat/claim/step traffic.
- `stream` and `truncated` are validated but not indexed (the index has no such columns); they remain part of
  the wire contract for the worker's own bookkeeping.
- Worker side: output is buffered per (step, stream), sliced at ≤ 64 KiB on UTF-8 boundaries (pipe reads are
  decoded per stream with `StringDecoder`, so codepoints split across pipe reads survive), redacted at emit,
  and uploaded with bounded retries (transient failures only, honoring `Retry-After` on 429); exhausted uploads
  are dropped and counted — log upload never fails the job. Pending upload bytes are capped (4 MiB; excess
  segments are shed and counted) and step-boundary flushes are deadline-bounded (15 s), so a stalled control
  plane can neither grow memory unboundedly nor hang the job. Overflow also burns one sequence number, leaving
  a visible gap for readers. A secret split exactly across a chunk boundary may evade worker-side pattern
  redaction; the control plane re-redacts the stored boundary segment with the same limitation (accepted v1
  limitation; exact-value redaction applies to deploy jobs). Post-redaction expansion can exceed the byte cap
  by a bounded amount; `size_bytes` always reflects the stored bytes.
- Retention: `PruneOldDeploymentLogs` runs daily (`logs:prune-retention`), deleting objects and rows older
  than `deployflow.logs.retention_days` (default 30). Read path: `GET /deployments/{deployment}/logs`
  (API §5) with cursor pagination and short-lived signed URLs; cross-tenant access is `404` via the scoped
  deployment binding.

---

## 10. Heartbeat, cancellation, failure

```http
POST /internal/jobs/{job}/heartbeat
{"lease_token": "...", "progress": {"step": "build", "percent": 30}}
```

Response:

```json
{"data":{"lease_expires_at":"...","cancel_requested":false,"cancel_deadline":null},"meta":{"request_id":"..."}}
```

- Worker renews every 30 s; lease is 90 s.
- `cancel_requested=true` → stop at the next safe point, report `fail` with `CANCELLED` (idempotent).
- `409 LEASE_LOST` → stop immediately and discard results; do not call `complete`.

```http
POST /internal/jobs/{job}/fail
{"lease_token":"...", "code":"HEALTH_CHECK_FAILED", "message":"Health check returned 502 for 12 attempts.", "step":"health_check", "retriable":false}
```

The code must exist in `docs/ERROR-CODES.md` and be valid for the step. Unknown codes are replaced with
`INTERNAL_ERROR` and logged. Two control-plane derivations apply: (1) the rollback-stage codes
(`ROLLBACK_FAILED`, `ROLLBACK_TARGET_INVALID`) are never worker-reported — `rollback` is not a worker step, a
rollback job reports step-specific codes, and the control plane derives rollback failures itself; (2) retryability
is derived from the `ERROR-CODES.md` retryable column (single PHP source: `WorkerFailureCode::isRetryable()`), so
the worker's `retriable` field is advisory and must not drive control-plane retry decisions.

Implemented failure rules (DF-018 build jobs; DF-022 deploy/rollback jobs share the same rules with their own step sequence):
- `204` on success. A terminal job of the same worker, or a terminal deployment, returns `204` unchanged (terminal
  states are immutable, I-6); a different worker on a terminal job gets `409 LEASE_LOST`.
- Otherwise the job must be `running`: job -> `failed` (lease cleared), deployment -> `failed` via
  `DeploymentStateMachine` with `failure_code`, redacted `failure_reason`, `finished_at`; the reported step ->
  `failed` with `error_code` + `finished_at`; any other `running`/`queued` step -> `skipped` (no `finished_at`).
- Every status change writes a `deployment_events` row in the same transaction (DF-021); build completion also
  writes the `deployment.deploy_requested` outbox row atomically (I-7).
- `CANCELLED` reported after a user cancel request (`cancellation_requested_at` set) terminates the deployment
  as `cancelled` (steps skipped); a worker-initiated `CANCELLED` without a request (e.g. shutdown/SIGTERM) is
  recorded as job `failed` and deployment `failed` with `failure_code = CANCELLED`. The job/deployment are
  terminal and immutable in the meantime.
- A step that already reported `succeeded` is never downgraded by a later `fail`: the failure attaches to the next
  non-succeeded step in the job sequence (running first, else queued) and remaining live steps are skipped.

---

## 11. Timeouts, retries, cancellation

| Operation | Timeout | Auto-retry | Notes |
|---|---:|---|---|
| Clone | 300 s | 2 | exponential 5/15 s |
| Build | 1200 s (max 3600) | 0 | user retries |
| Push | 600 s | 3 | backoff 5/15/45 s |
| Pull | 600 s | 3 | backoff 5/15/45 s |
| Container start | 120 s | 0 | |
| Health check | grace 10 s + `retries × interval` (default 70 s) | 0 | retries are probes, not job retries |
| Traffic switch | 60 s | 2 | verify route before declaring success |
| Whole job | 3600 s | — | hard kill, `WORKER_LOST` after lease expiry |
| Cancellation | 120 s to acknowledge | — | then `cancelled` best-effort; container cleanup by reaper |

Worker rules on shutdown (SIGTERM): stop claiming, finish or fail the current job within the cancellation deadline,
destroy ephemeral workspaces, release the lease.

---

## 12. Build worker execution rules

- Ephemeral workspace per job: `mktemp -d` under an isolated volume; deleted in a `finally` block.
- Rootless BuildKit; never the host Docker socket; never privileged.
- CPU, memory, and disk limits from the payload; kill the process group on timeout.
- Egress limited to the Git host, the registry, and the package mirrors explicitly configured. Default deny.
- No runtime secrets in the build environment. Build args allowlisted.
- No shell interpolation of user/DB values; arguments passed as arrays.
- The build never runs on the control-plane host or in the app container (I-1).

---

## 13. Deployment agent execution rules

Container creation (reference):

```text
docker create --name df-<env-short>-<slot> \
  --label deployflow.managed=true \
  --label deployflow.organization=<uuid> \
  --label deployflow.environment=<uuid> \
  --label deployflow.release=<uuid> \
  --label deployflow.slot=<blue|green> \
  --network df-env-<env-short> \
  --restart unless-stopped \
  --memory <m> --cpus <c> --pids-limit <p> \
  --cap-drop ALL --security-opt no-new-privileges \
  --user <uid:gid> \
  --env-file <tmpfs file, 0600> \
  <image>@<digest>
```

- Pull by digest only. Reject tags and registries outside the allowlist.
- Never mount the host filesystem, the Docker socket, or host devices.
- No published ports; Traefik reaches the container over the environment network.
- The agent may only create/stop/inspect containers and networks labelled `deployflow.managed=true` for environments
  it was assigned. Any other target is a hard error.
- On failure, always remove the green container and its env file; never touch the active slot.

Traffic switching (Traefik file provider):

- Dynamic config per environment: `infra/traefik/dynamic/<environment_id>.yml`, referencing the active slot's service.
- Write to a temp file, `fsync`, then atomic `rename`; Traefik watches the directory.
- Switch, poll the public host for the expected release header/body, and only then report `activate` success.
- If verification fails, atomically restore the previous router config and report `ROUTE_VERIFY_FAILED`.

Container names, labels, and network names are contract: the agent must not invent a different scheme.
`<env-short>` is `substr(sha256(environment_id), 0, 16)` (hex) in both the agent and the control plane — never a
UUID prefix (UUIDv7 prefixes are timestamps and collide across tenants). DF-023 server/agent rules implemented:
pull by digest only with the payload host allowlisted against the agent's configured registry (an optional
pull-host alias changes only where the daemon fetches from); pre-create reconciliation removes a same-name
container only when its managed/environment/slot labels and image digest match; existing networks are reused
only when their labels match the expected organization/environment.

---

## 14. Contract tests

CI validates both implementations against `workers/contracts/*.schema.json`:

1. Control plane serializes each job payload and validates it.
2. Worker parses the fixture and validates it.
3. Adding a required field fails until both sides are updated.
4. Round-trip tests cover digest format, step order, and error codes.

Any change to this document without a schema/contract test change is an incomplete PR (I-14).

**Status (DF-015, implemented):** schemas in `workers/contracts/*.schema.json` (draft 2020-12; layout and evolution
rules in `workers/contracts/README.md`), fixtures + `fixtures/manifest.json` as the single expectation source.
Control-plane harness: `tests/Unit/Workers/WorkerContractTest.php` (runs in CI via `php artisan test`) — validates
every manifest fixture, cross-checks failure codes against `docs/ERROR-CODES.md` §2 via the `WorkerFailureCode`
enum, pins step vocabulary/order, and asserts digest cross-field agreement beyond shape. Worker-side stub:
`workers/contracts/bin/validate-fixtures.php` (CI step in the PHP job) validates the same manifest outside Laravel.
Until DF-017, item 1 above is satisfied by the manifest fixtures (no payload builders exist yet). Strictness
decision for v1: `additionalProperties: false` on contract objects; adding an optional field is additive but still
requires both sides updated in the same PR. **DF-017 update:** claim/renewal/reaper are implemented — stored
`worker_jobs.payload` holds the job-specific fields and claim synthesizes the envelope (`job_id`, `lease_token`,
`attempt`, …); claim-time schema validation is test-time only (`opis/json-schema` is dev-only; payload builders
land with DF-021/023). Nonce consumption happens after signature verification (§3).
