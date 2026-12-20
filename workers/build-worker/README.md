# DeployFlow build worker (DF-018 + DF-019 + DF-020)

Isolated build worker for DeployFlow. It claims `build` jobs from the control plane over the signed internal worker
API, checks out the exact commit SHA with `git`, builds an OCI image tar with **rootless BuildKit** (`buildctl`),
pushes the image to the configured registry, reads the digest back, verifies it against the local OCI tar, and
reports step progress plus `POST /internal/jobs/{job}/complete`. Clone/build/push output is redacted and streamed
to `POST /internal/jobs/{job}/logs` as it is produced (DF-020). Node.js 22+ ESM, **zero runtime or dev dependencies** (plain JS + JSDoc, `node:test`).

- Contract: `docs/WORKER-CONTRACTS.md` (§2, §3, §4, §5, §8, §10, §11, §12), `docs/ERROR-CODES.md` §2.
- Owns `workers/build-worker/**` only. It never imports control-plane internals.

## Scope boundary (DF-018 + DF-019)

DF-018 ends after `build` succeeds (OCI tar produced); DF-019 adds the registry push, digest read-back, and
`POST /internal/jobs/{job}/complete`; DF-020 adds redacted log streaming to `POST /internal/jobs/{job}/logs`
(best-effort: log upload never fails the job — see *Log streaming* below). With the default runner options:

1. `clone` is reported `running` → `succeeded`.
2. `build` is reported `running` → `succeeded` (OCI tar produced at `<workspace>/image.oci.tar`).
3. `push` is reported `running`, the image is pushed by re-running `buildctl` with
   `--output type=image,name=<host>/<repo>:<tag>,push=true`, and the digest is read back from the registry
   (`GET /v2/<repo>/manifests/<tag>`). When the local OCI tar's `index.json` yields a manifest digest it must
   match the registry digest, otherwise the job fails `DIGEST_MISMATCH` before any success is reported.
4. `push` is reported `succeeded` (metadata `{duration_ms, image_digest}`) and `/complete` is called with
   `{lease_token, image_uri, image_digest, manifest_sha256?, steps: [clone/build/push succeeded]}`. The runner
   returns `{ status: 'completed', job_id, image_digest }`.
5. Failures in the push phase fail the job at step `push` via `/fail`; a lost lease discards everything silently.
   The ephemeral workspace (including the OCI tar and any docker config) is removed in the `finally` block.

The post-build phase can still be replaced for tests/extensions via `runJob({ ..., deps: { afterBuild } })` (full
custom strategy) or `deps.pushImage` (replacement for the whole push+complete flow, same context/result contract
as `pushAndComplete` in `src/push.js`). Both receive `{ job, client, workspace, buildResult, spec, signal,
reportStep, log, config, run, sleep, fetchImpl, secrets }`.

`POST /internal/jobs/{job}/start` is called before any work (job-start acknowledgement) and is implemented on the
control plane together with `POST /step` and `POST /fail` (DF-018). If the control plane rejects the start
(`STATE_CONFLICT`, `LEASE_LOST`, transport error), `runJob` logs `job_start_failed` and returns without touching
job state.

## Requirements

- Node.js >= 22 (host) or the provided container image.
- `git` and `ca-certificates` available to the worker process.
- A **rootless** BuildKit daemon reachable through `BUILDKIT_HOST`:
  - `unix:///run/buildkit/buildkitd.sock` (default in the image; mount the rootless socket), or
  - `tcp://<host>:<port>`.
  - `docker://` transports, `docker.sock`, `/var/run/docker`, and non-unix/tcp values are rejected at startup.
- Never privileged, never the Docker socket, never the control-plane host (I-1).

## Environment variables

| Variable | Required | Default | Validation / notes |
|---|---|---|---|
| `CONTROL_PLANE_URL` | yes | — | `http(s)://host[:port]`, no credentials, path, query, or fragment. |
| `WORKER_ID` | yes | — | UUID registered with the control plane (`workers.id`). |
| `WORKER_SECRET` | yes | — | HMAC secret. Never logged; redacted from all output/errors. |
| `WORKER_TYPE` | no | `build` | Must be `build`. |
| `WORKSPACE_ROOT` | no | `<os.tmpdir()>/deployflow-build-worker` (container: `/var/lib/deployflow/workspaces`) | Absolute dir, not a filesystem root. Created 0700; each job gets a `mkdtemp` child removed in `finally`. |
| `GITHUB_APP_ID` | yes | — | Positive integer. |
| `GITHUB_APP_PRIVATE_KEY_PATH` | yes | — | PEM RSA private key path readable by the worker. Never logged. |
| `BUILDKIT_HOST` | yes | — (image sets `unix:///run/buildkit/buildkitd.sock`) | Rootless `unix://` or `tcp://` only. |
| `REGISTRY_HOST` | yes | — | Bare `host[:port]` — no scheme, path, credentials, whitespace, or control chars. The job's `image.registry` must match it exactly (fail closed, `PUSH_FAILED`). |
| `REGISTRY_SCHEME` | no | `http` for `localhost` / `*.local` / `*.test` / `*.internal` / private-IP hosts (a port never implies http), else `https` | `http` or `https` only. Used for the digest read-back request. |
| `REGISTRY_PUSH_HOST` | no | `REGISTRY_HOST` | Optional push-target alias with the same bare-host grammar. When set, `buildctl` pushes to this host (e.g. `localhost:5000` for plain-HTTP loopback registries that BuildKit requires a loopback name for) while the reported `image_uri` and the digest read-back use `REGISTRY_HOST`. The docker-config auth entry is keyed by the push host. |
| `REGISTRY_USERNAME` | no | — | Registry push username. Must be set together with `REGISTRY_PASSWORD`; no whitespace/control chars. Never logged. |
| `REGISTRY_PASSWORD` | no | — | Registry push password. Both-or-neither with the username; no control chars. Never logged; supplied to `buildctl` only via the per-job docker config file. |
| `REGISTRY_REPOSITORY_PREFIX` | no | — | Optional lowercase repository path prefix, validated at startup. It is **not** enforced against the job payload repository (the payload stays authoritative); it documents the expected namespace for the deployment. |
| `REGISTRY_PUSH_TIMEOUT_MS` | no | `600000` | Integer 1..3600000 per push attempt. |
| `REGISTRY_PUSH_RETRIES` | no | `3` | Integer 0..10 — retries **after** the first attempt (total attempts = 1 + retries), backoff 5 s / 15 s / 45 s. |
| `WORKER_MAX_CONCURRENCY` | no | `1` | Integer 1..1000. Advertised in heartbeat; one job per process loop. |
| `HEARTBEAT_INTERVAL_MS` | no | `30000` | Integer 1..3600000. Worker liveness heartbeat (contract: 30 s). |
| `LEASE_SECONDS` | no | `90` | Integer 1..3600 (reserved; the server owns the actual lease TTL). |
| `REQUEST_TIMEOUT_MS` | no | `15000` | Integer 1..300000 per control-plane request. |

Invalid configuration fails fast with exit code 2 and a sanitized JSON error — secret values are never printed.

## Run

```bash
cd workers/build-worker

# Tests (Node built-in test runner; no install step, zero dependencies)
node --test
# or: npm test

# Run once (claim at most one job) or as a loop
node src/cli.js --once
node src/cli.js

# Help / version
node src/cli.js --help
node src/cli.js --version
```

`SIGTERM`/`SIGINT`: stops claiming, aborts the in-flight job (process-group kill) and reports `CANCELLED` within the
120 s cancellation window, deletes the workspace in `finally`, then exits. A second signal exits immediately; a
125 s safety timer bounds a hung shutdown.

## Docker

Build from this directory:

```bash
docker build -t deployflow/build-worker:dev workers/build-worker
```

Run (rootless BuildKit socket mounted read/write, workspace on a named volume; **no** `docker.sock`, **no**
`--privileged`):

```bash
docker run --rm \
  --read-only --tmpfs /tmp \
  -v deployflow-build-workspaces:/var/lib/deployflow/workspaces \
  -v /run/buildkit/buildkitd.sock:/run/buildkit/buildkitd.sock \
  -e CONTROL_PLANE_URL=https://deployflow.internal \
  -e WORKER_ID=0192f0c4-0000-4000-8000-000000000001 \
  -e WORKER_SECRET=... \
  -e GITHUB_APP_ID=123456 \
  -v /etc/deployflow/github-app.pem:/run/secrets/github-app.pem:ro \
  -e GITHUB_APP_PRIVATE_KEY_PATH=/run/secrets/github-app.pem \
  -e BUILDKIT_HOST=unix:///run/buildkit/buildkitd.sock \
  -e REGISTRY_HOST=registry.local:5000 \
  deployflow/build-worker:dev
```

- Image: multi-stage (`moby/buildkit:v0.17.1-rootless` supplies `buildctl`; runtime is `node:22-alpine` + `git`,
  `ca-certificates`, `tini`), non-root UID/GID `10001:10001`, `WORKDIR /app`, entrypoint `tini -- node src/cli.js`.
- The image does not declare or mount any Docker socket and must not be run privileged.
- `/var/lib/deployflow/workspaces` is the workspace volume; mount it on a volume with enough disk for build contexts
  and OCI tars, and monitor it. Workspaces are always deleted by the runner's `finally`.

## Security design

- **Request signing** (`src/http-client.js`) reproduces `WorkerRequestVerifier.php` byte for byte:

  ```text
  METHOD
  PATH
  TIMESTAMP
  NONCE
  SHA256_HEX(RAW_BODY)
  ```

  UTF-8, `\n` separators, **no trailing newline**. `METHOD` is uppercased, `PATH` has no leading slash and no query
  string, `TIMESTAMP` is unix seconds, `NONCE` is a UUID v4 per request, `RAW_BODY` is the exact JSON bytes sent
  (hashed with SHA-256 hex, so `{}` hashes to `44136fa3...ff8a`). `X-Worker-Signature` is
  `hex(HMAC_SHA256(worker_secret, canonical))`. Headers: `X-Worker-Id`, `X-Worker-Timestamp`, `X-Worker-Nonce`,
  `X-Worker-Signature`, `Content-Type: application/json`. Requests use `redirect: 'manual'`, and responses are unwrapped
  (`data`) / mapped (`204 → null`, `409 LEASE_LOST → LeaseLostError`, `409 STATE_CONFLICT → StateConflictError`,
  `401 → AuthError`).
- **No shell**: every command runs via `child_process.spawn` with argument arrays (`shell: false`). User/DB/API
  values are never interpolated into a shell string. POSIX children are spawned detached and killed by process group
  (`SIGTERM` then `SIGKILL` after grace); Windows uses `taskkill /pid <pid> /T /F`. Output buffers are bounded
  (1 MiB per stream).
- **Git auth**: the remote URL is fixed `https://github.com/<owner>/<repo>.git` (validated `owner/name`, no
  credentials). The credential is supplied to the network-touching `git fetch` child through its **environment only**:
  `GIT_CONFIG_COUNT=1`, `GIT_CONFIG_KEY_0=http.https://github.com/.extraHeader`,
  `GIT_CONFIG_VALUE_0=AUTHORIZATION: basic base64(x-access-token:<installation token>)`. It is never in argv (so it
  cannot appear in `/proc/<pid>/cmdline`/`ps`), never persisted in `.git/config`, never in the remote URL, and never
  logged. `git init`, `git remote add`, `git checkout`, and `git rev-parse` receive only the minimal allowlisted
  environment (`GIT_TERMINAL_PROMPT=0`, `GIT_CONFIG_NOSYSTEM=1`, `GIT_LFS_SKIP_SMUDGE=1`) and no credential; no
  worker/host secrets are exposed to git. Requires Git >= 2.31 for `GIT_CONFIG_COUNT` support.
- **GitHub App tokens** (`src/github-token.js`): RS256 JWT built with `node:crypto` (`createSign`), exchanged at
  `POST https://api.github.com/app/installations/{installation_id}/access_tokens`. Tokens are cached per installation
  in memory until 60 s before expiry and reused across jobs/claims (not minted per claim); concurrent requests for the
  same installation share one in-flight fetch. Injectable `fetchImpl`/`now` for tests. Raw and base64 credential forms
  are redacted from errors/logs.
- **Redaction** (`src/logger.js`): JSON-lines logs to stdout; removes `ghs_`, `ghu_`, `ghp_`, `gho_`, `ghr_`,
  `github_pat_`, `dfw_`, `Bearer`, `Basic` blobs, `Authorization:`/`AUTHORIZATION:` headers, `x-access-token:`
  fragments, `user:pass@` URL credentials, PEM private keys, sensitive object keys (`token`, `secret`, `password`,
  `authorization`, `signature`, `private_key`, `credential`), and any registered secrets (worker secret, live
  installation token, and its `base64(x-access-token:<token>)` form). Error objects log name + redacted message only
  (no stack). Step metadata and `/fail` messages
  are sanitized: workspace paths become relative, remaining host absolute paths become `[path]`, messages ≤ 200 chars.
- **Build input validation** (`src/build.js`): `dockerfile_path` and `context` must be repository-relative, no
  control chars/NUL, no backslashes, no leading `/`, `~`, or drive, no `..` segment (`v1..2` is a valid filename
  segment; `.` is allowed only for `context`), and the resolved/realpath target must stay inside the workspace
  (symlink escape rejected). Only platform `linux/amd64` is supported. Build arg names must match
  `^[A-Za-z_][A-Za-z0-9_]*$` and may not start with `DF_`, `DEPLOYFLOW_`, `GITHUB_`, `AWS_`, `SECRET`, `TOKEN`,
  `PASSWORD` or contain sensitive segments (`_SECRET_`, `_TOKEN_`, `_PASSWORD_`, `_PRIVATE_KEY_`, `_API_KEY_`);
  values are strings ≤ 1024 chars with no control chars/newlines. Build args are sorted for deterministic argv.
- **Rootless BuildKit**: `buildctl --addr <BUILDKIT_HOST> build --frontend dockerfile.v0 --local context=<abs> --local
  dockerfile=<abs dir> --opt filename=<basename> --opt platform=linux/amd64 [--opt target=...] [--opt
  build-arg:K=V ...] --output type=oci,dest=<workspace>/image.oci.tar`. `buildctl` receives a minimal allowlisted
  environment (`PATH`, `HOME`, `TMPDIR`, `BUILDKIT_PROGRESS=plain`, locale) — no worker/GitHub secrets.
  `.dockerignore` in the context (and `<Dockerfile>.dockerignore`) is read directly by BuildKit's dockerfile
  frontend; the worker passes the context directory unchanged and never copies or edits it. Missing Dockerfile is
  rejected (`DOCKERFILE_MISSING`) before `buildctl` is spawned.
- **Registry push** (`src/push.js`): the job's `image.registry` must equal `REGISTRY_HOST` (case-insensitive) or the
  push fails closed with non-retriable `PUSH_FAILED`; `image.repository`/`image.tag` are validated before any push.
  `buildctl` is re-run with the same frontend/locals/opts as the build (the normalized `spec` returned by
  `buildImage`) but `--output type=image,name=<host>/<repo>:<tag>,push=true`. When `REGISTRY_USERNAME`/
  `REGISTRY_PASSWORD` are set, credentials are written to a per-job docker config created with `mkdtemp`
  **outside the job workspace** (`<os.tmpdir()>/deployflow-docker-config-*`, lstat-verified real directory,
  `config.json` written `wx` mode 0600, `{auths:{<host>:{auth: base64(user:pass)}}}`) and passed to `buildctl`
  only through the child `DOCKER_CONFIG` env var — never inside the build context (a context of `.` must never
  contain credentials that `COPY . .` could bake into the image), never in argv, logs, or error messages;
  buildctl output is redacted (password + base64 blob) before classification/logging, and the directory is
  deleted in a `finally` on every path (including partial setup failure). After push exit 0, the digest is read
  back from `GET {scheme}://{host}/v2/{repo}/manifests/{tag}` under a 30 s per-request timeout (caller abort →
  `CANCELLED`, timeout → retriable `REGISTRY_UNAVAILABLE`) with a 1 MiB body cap: on a 401 `WWW-Authenticate:
  Bearer` challenge (e.g. GHCR) a token is exchanged at the realm (`service`/`scope` URL-encoded, Basic creds
  presented) and the manifest retried once with `Authorization: Bearer …`; a 401 without a Bearer challenge, or
  a 401/403 from the token endpoint, fails `REGISTRY_AUTH_FAILED`. The `Docker-Content-Digest` header wins when
  it matches `^sha256:[0-9a-f]{64}$` (body never read), otherwise the digest is `sha256:` + SHA-256 of the
  streamed manifest bytes. The local OCI tar's `index.json` manifest digest is read via fd header seeks (only
  the ≤1 MiB index entry is read; the tar is never loaded whole) and must match when readable — a mismatch
  fails `DIGEST_MISMATCH` (no retry) before push success is reported; an unreadable tar/index simply omits
  `manifest_sha256`.
- **Workspaces** (`src/workspace.js`): `mkdtemp` under `WORKSPACE_ROOT` (0700), never `/` or a drive root, deleted in
  `finally` on success, failure, timeout, cancel, and lease loss.

## Log streaming (DF-020)

Clone, build, and push process output is captured through the `onOutput(stream, chunk)` hooks and streamed to
`POST /internal/jobs/{job}/logs` (`src/log-stream.js`, `LogStreamer`) with payload
`{lease_token, sequence, step, stream, content, truncated}` (`workers/contracts/log-chunk.schema.json`):

- **Chunking**: output is buffered per `(step, stream)`. Full segments of at most **65536 bytes** are emitted eagerly
  and queued for upload in order; slicing is UTF-8-safe and never splits a multi-byte codepoint. Remainders smaller
  than the cap are flushed at step boundaries — after `clone` and after `build` succeed, for `push` inside
  `pushAndComplete` *before* push success/`/complete` is reported, and best-effort on failure paths before `/fail`
  (never after a lease loss). The 30 s heartbeat keeps the lease alive during long uploads because flushes are
  awaited between steps.
- **Sequence**: sequences are monotonic **per deployment**, across job attempts: attempt `N` (from `job.attempt`,
  default 1) starts at `(N-1) × 1_000_000` (`SEQUENCE_STRIDE`) and increases independent of step/stream within the
  attempt, so a requeued/reclaimed retry never restarts at 0 and collides with the previous attempt's chunks (bound:
  `max_attempts` 3 × 1M chunks). The control plane can deduplicate/order chunks (`409 LOG_SEQUENCE_CONFLICT` on
  conflicting content is a drop, below). A buffer-overflow drop also burns one sequence, leaving a visible gap.
- **Redaction**: each segment is redacted at emit time with the live secret list (`secretsFn`, consulted per segment
  so rotated installation tokens are covered: worker secret, installation token + its base64 basic form, registry
  password + its base64 form) plus the pattern rules in `src/logger.js`. Known limitation (accepted v1): a secret
  split across two emitted segments is not matched by the exact-value redactor; the flush-time remainder is a single
  segment and is redacted whole. Output decoding is codepoint-safe end to end: the process layer decodes the
  `onOutput` path per stream with `StringDecoder` (`src/process.js`), so a multi-byte character straddling OS pipe
  reads is held until complete instead of degrading to U+FFFD; the remaining limitation is only the
  secret-split-across-chunks case above.
- **Backpressure/overflow**: each `(step, stream)` buffer is capped at 4 MiB. On overflow the oldest bytes are
  dropped (newest kept, UTF-8-safe), `droppedBytes` is counted, one sequence is burned (visible gap), and the next
  emitted chunk for that stream carries `truncated: true`. The upload queue is bounded too: queued-but-unsent
  redacted bytes (`stats.pendingBytes`) never exceed 4 MiB — segments that would exceed the cap are dropped
  immediately (counted in `droppedChunks`/`droppedBytes`, logged without content).
- **Flush deadline**: `flush()` drains are bounded by a 15 s deadline (`flushTimeoutMs`): on timeout `flush()`
  returns `false` promptly instead of hanging the job (queued chunks may still settle in the background and
  `pendingBytes` accounting continues); it returns `true` when fully drained.
- **Retries/drops — logs never fail the job**: transient upload errors (`NETWORK_ERROR`, `REQUEST_TIMEOUT`, 429,
  5xx) are retried twice with 1 s / 2 s / 4 s backoff; on 429 the delay is at least the server's `Retry-After`
  (delta-seconds or HTTP-date, parsed by `WorkerClient` into `HttpError.retryAfterMs`) capped at 60 s; other errors
  (422, 409 conflict) drop the chunk without retry; `LEASE_LOST` drops the chunk and disables further uploads for
  the rest of the run. `write()` is synchronous and never throws, `flush()` never rejects, and dropped chunks are
  logged without content (`log_upload_dropped` with `{job_id, sequence, step, code}`, plus a `job_logs_dropped`
  summary `{job_id, dropped_chunks, dropped_bytes}` at job end). Streaming is disabled when the client has no
  `uploadLog` (older fakes); tests can inject `deps.logStreamer` instead.

## Failure codes and retries

Allowed codes per step follow `docs/ERROR-CODES.md` §2 (single PHP source `WorkerFailureCode`). Any step may also
report `WORKER_LOST`, `LEASE_EXPIRED`, `CANCELLED`, `STUCK_DEPLOYMENT`, `INTERNAL_ERROR`; unknown/out-of-step codes are
replaced with the step default.

| Step | Codes this worker emits | Retriable |
|---|---|---|
| `clone` | `GIT_AUTH_FAILED` (auth/404/permission, no retry), `COMMIT_NOT_FOUND` (unknown SHA/`not our ref`, no retry), `GIT_CLONE_FAILED` (transient: 2 retries, backoff 5 s / 15 s) | `GIT_CLONE_FAILED` only |
| `build` | `DOCKERFILE_MISSING` (before spawn), `BUILD_TIMEOUT` (timeout kill), `BUILD_OOM` (OOM signature / SIGKILL 137), `BUILD_FAILED` (non-zero/spec invalid) | `BUILD_TIMEOUT`, `BUILD_OOM` |
| `push` | `REGISTRY_AUTH_FAILED` (401/403/unauthorized/access-denied signature, read-back 401 without Bearer challenge, or token-endpoint 401/403 — no retry), `DIGEST_MISMATCH` (read-back 404, or local tar digest ≠ registry digest, no retry), `REGISTRY_UNAVAILABLE` (connection/DNS/429/5xx, read-back timeout or oversized body, other token failures — retried), `PUSH_FAILED` (timeout, spawn failure, registry config mismatch, other non-zero — retried except config mismatch) | `REGISTRY_UNAVAILABLE`, `PUSH_FAILED` (retriable cases) |
| any | `CANCELLED` (cancel request or SIGTERM, `retriable: false`) | no |

Clone timeout is 300 s per attempt (WORKER-CONTRACTS §11). Build timeout is `limits.timeout_seconds` (1..3600 s).
Push timeout is `REGISTRY_PUSH_TIMEOUT_MS` per attempt (default 600 s), with `REGISTRY_PUSH_RETRIES` retries
(default 3) at 5 s / 15 s / 45 s backoff for retriable failures only.
Heartbeat every `HEARTBEAT_INTERVAL_MS` renews the lease and carries `progress {step, percent}`:
- `cancel_requested: true` → abort process group, report step `failed` + `/fail` with `CANCELLED`.
- `409 LEASE_LOST` → abort immediately, discard results, **never** call `/fail` or `/complete`.
- Non-lease heartbeat errors are logged sanitized and retried on the next tick.

## Known limitations / deviations

- CPU, memory, and disk limits from `limits` are validated and passed to/build-constrained by the rootless BuildKit
  daemon configuration; this worker enforces timeout and process-group kill itself, and does not repartition
  cgroups or quota the workspace volume. Enforce host-level quotas on `WORKSPACE_ROOT` and configure BuildKit
  workers accordingly.
- `build.cache` and `image` fields are accepted and validated; persistent cache export (`cache_dir`) is
  reserved. Best-effort BuildKit daemon cache applies.
- The OCI tar (`image.oci.tar`) stays in the workspace; build logs are streamed to the control plane (DF-020, see
  *Log streaming*). Upload is best-effort by design: dropped chunks (counted/logged) never fail the job, and a
  secret straddling a chunk boundary can escape exact-value redaction (accepted v1 limitation).
- `POST /internal/jobs/{job}/start`, `/step`, `/fail`, `/complete`, and `/logs` are implemented (DF-018 + DF-019 +
  DF-020), together with `/heartbeat`, `/claim`, and `/workers/heartbeat` from DF-015/016/017.
- `REGISTRY_REPOSITORY_PREFIX` is validated but deliberately not enforced against the job payload repository
  (the control plane owns allowlist enforcement); the worker only fails closed when `image.registry` differs
  from `REGISTRY_HOST`.
- One job at a time per process (`runLoop` claims `capacity: 1`); scale by running more worker containers with
  distinct `WORKER_ID`s.

## Layout

| File | Purpose |
|---|---|
| `src/config.js` | Env loading + fail-closed validation (`loadConfig`). |
| `src/errors.js` | `StepError`, `CloneError`, `BuildError`, `PushError`, `CancelledError`, `ConfigError`. |
| `src/logger.js` | JSON logger, redaction, host-path stripping, failure message sanitizer. |
| `src/http-client.js` | Canonical string, HMAC signer, `WorkerClient` + error classes (incl. `uploadLog`). |
| `src/log-stream.js` | DF-020 log buffering/chunking (UTF-8-safe ≤64 KiB segments), redaction, queued upload with retry/drop semantics. |
| `src/process.js` | No-shell `spawn` runner, bounded buffers, process-group/process-tree kill, abort-aware sleep. |
| `src/workspace.js` | Ephemeral workspace create/cleanup. |
| `src/github-token.js` | GitHub App RS256 JWT + cached installation token provider. |
| `src/clone.js` | Source validation, `git init/remote/fetch/checkout/rev-parse`, retries, classification. |
| `src/build.js` | Build spec/path/arg validation + rootless `buildctl` invocation and error mapping; returns the normalized `spec` for the push phase. |
| `src/push.js` | Registry push (docker-config credentials), digest read-back + local tar verification, retries, and `pushAndComplete` (`/complete`). |
| `src/steps.js` | Failure-code mapping, step payload builder, metadata sanitization. |
| `src/runner.js` | `runJob`, `runOnce`, `runLoop`, heartbeat/cancel/lease-lost/cleanup handling. |
| `src/cli.js` | Entrypoint: config, worker heartbeat, loop/once, signal shutdown. |
| `test/*.test.js` | Built-in `node:test` suite. |
| `Dockerfile` | Multi-stage rootless-ready non-root image. |
