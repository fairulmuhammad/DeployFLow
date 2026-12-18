# DeployFlow build worker (DF-018)

Isolated build worker for DeployFlow. It claims `build` jobs from the control plane over the signed internal worker
API, checks out the exact commit SHA with `git`, builds an OCI image tar with **rootless BuildKit** (`buildctl`), and
reports step progress. Node.js 22+ ESM, **zero runtime or dev dependencies** (plain JS + JSDoc, `node:test`).

- Contract: `docs/WORKER-CONTRACTS.md` (§2, §3, §4, §5, §8, §10, §11, §12), `docs/ERROR-CODES.md` §2.
- Owns `workers/build-worker/**` only. It never imports control-plane internals.

## DF-018 scope boundary (important)

DF-018 ends **after `build` succeeds**. Registry push, digest capture, and `POST /internal/jobs/{job}/complete` are
**DF-019** (and log upload is DF-020). With the default runner options there is no `afterBuild` strategy, so:

1. `clone` is reported `running` → `succeeded`.
2. `build` is reported `running` → `succeeded` (OCI tar produced at `<workspace>/image.oci.tar`).
3. The runner logs `job_post_build_deferred` and returns `{ status: 'building', job_id }`.
4. It does **not** call `/complete` and does **not** call `/fail`. The job stays in `building` until DF-019 wires the
   push/digest/complete step (or the lease reaper reclaims it if nothing does).
5. The ephemeral workspace is still removed in the `finally` block.

DF-019 plugs into `runJob({ ..., deps: { afterBuild } })`; the hook receives `{ job, client, workspace,
buildResult, signal, reportStep, log, config }` and must push + report digest/complete (or throw a step error).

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
- **Workspaces** (`src/workspace.js`): `mkdtemp` under `WORKSPACE_ROOT` (0700), never `/` or a drive root, deleted in
  `finally` on success, failure, timeout, cancel, and lease loss.

## Failure codes and retries

Allowed codes per step follow `docs/ERROR-CODES.md` §2 (single PHP source `WorkerFailureCode`). Any step may also
report `WORKER_LOST`, `LEASE_EXPIRED`, `CANCELLED`, `STUCK_DEPLOYMENT`, `INTERNAL_ERROR`; unknown/out-of-step codes are
replaced with the step default.

| Step | Codes this worker emits | Retriable |
|---|---|---|
| `clone` | `GIT_AUTH_FAILED` (auth/404/permission, no retry), `COMMIT_NOT_FOUND` (unknown SHA/`not our ref`, no retry), `GIT_CLONE_FAILED` (transient: 2 retries, backoff 5 s / 15 s) | `GIT_CLONE_FAILED` only |
| `build` | `DOCKERFILE_MISSING` (before spawn), `BUILD_TIMEOUT` (timeout kill), `BUILD_OOM` (OOM signature / SIGKILL 137), `BUILD_FAILED` (non-zero/spec invalid) | `BUILD_TIMEOUT`, `BUILD_OOM` |
| any | `CANCELLED` (cancel request or SIGTERM, `retriable: false`) | no |

Clone timeout is 300 s per attempt (WORKER-CONTRACTS §11). Build timeout is `limits.timeout_seconds` (1..3600 s).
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
  reserved for DF-019. Best-effort BuildKit daemon cache applies.
- The OCI tar (`image.oci.tar`) and all logs stay in the workspace/process; upload is DF-019/DF-020. Logs of
  `buildctl` output are never sent to the control plane yet (redacted `onOutput` hook is available for DF-020).
- `POST /internal/jobs/{job}/start`, `/step`, and `/fail` are implemented in DF-018, together with `/heartbeat`,
  `/claim`, and `/workers/heartbeat` from DF-015/016/017. `/complete` and `/logs` remain DF-019/DF-020 work.
- One job at a time per process (`runLoop` claims `capacity: 1`); scale by running more worker containers with
  distinct `WORKER_ID`s.

## Layout

| File | Purpose |
|---|---|
| `src/config.js` | Env loading + fail-closed validation (`loadConfig`). |
| `src/errors.js` | `StepError`, `CloneError`, `BuildError`, `CancelledError`, `ConfigError`. |
| `src/logger.js` | JSON logger, redaction, host-path stripping, failure message sanitizer. |
| `src/http-client.js` | Canonical string, HMAC signer, `WorkerClient` + error classes. |
| `src/process.js` | No-shell `spawn` runner, bounded buffers, process-group/process-tree kill, abort-aware sleep. |
| `src/workspace.js` | Ephemeral workspace create/cleanup. |
| `src/github-token.js` | GitHub App RS256 JWT + cached installation token provider. |
| `src/clone.js` | Source validation, `git init/remote/fetch/checkout/rev-parse`, retries, classification. |
| `src/build.js` | Build spec/path/arg validation + rootless `buildctl` invocation and error mapping. |
| `src/steps.js` | Failure-code mapping, step payload builder, metadata sanitization. |
| `src/runner.js` | `runJob`, `runOnce`, `runLoop`, heartbeat/cancel/lease-lost/cleanup handling. |
| `src/cli.js` | Entrypoint: config, worker heartbeat, loop/once, signal shutdown. |
| `test/*.test.js` | Built-in `node:test` suite. |
| `Dockerfile` | Multi-stage rootless-ready non-root image. |
