# DeployFlow deployment agent (DF-023/DF-024/DF-025)

Node 22 ESM service with **zero npm dependencies** (`node:test` for tests).
It is the control plane's only Docker-talking worker: it claims
`deploy`/`rollback` jobs, pulls the digest-pinned image, creates and starts
the blue-green container on the per-environment network, runs the HTTP
health gate against it, switches traffic via Traefik dynamic config,
verifies the public route, and completes the job — reporting each step
back over the signed worker API (`docs/WORKER-CONTRACTS.md` §6/§7/§8/§13).

DF-024 replaced the DF-023 TCP-listen probe with the real HTTP health gate
(below). DF-025 replaced the activate seam with real blue-green traffic
switching: render → write → verify → restore-on-failure → `activate`
succeeded → `/complete` (see "Activation (DF-025)").

## Job flow

```
claim (deploy|rollback) -> start (control plane seeds `pull` running)
  -> GET /internal/jobs/{id}/config   (env VALUES; lease holder only)
  -> validate env + image ref (digest-pinned, host == REGISTRY_HOST)
  -> docker pull <image@digest>            pull succeeded        (25%)
  -> ensure network df-env-<envShort>
  -> write env file (0600 tmpfs) -> docker create df-<envShort>-<slot>
     -> start                              deploy succeeded      (60%)
  -> inspect IP -> HTTP health gate         health_check succeeded(85%)
  -> activate running -> write Traefik config -> verify public route
     -> activate succeeded -> POST /complete (95%)
```

After a successful `/complete` only, an aged previous-slot container
(older than `SLOT_RETENTION_SECONDS`, label-verified) is stopped+removed
best-effort (DF-025c retention). It is never touched before activation
completes — on a failed deploy the previous release (and its route)
survive intact.

On activation failure the previous route is restored (previous container's
config rewritten, or the environment config removed when there is no
previous release) before the new container is cleaned up.

On **every** failure path the container this attempt created is stopped and
removed and the env file is deleted. The previous healthy release (the
other slot) is never touched (§13: "On failure, always remove the green
container and its env file; never touch the active slot").

Slot selection: `previous_release.slot === 'blue' ? 'green' : 'blue'`.

## Health gate (DF-024)

`src/health.js` (`probeHealth`) runs the real HTTP gate the control plane
configured in the job/config health block
(`{path, port, interval_seconds, timeout_seconds, retries,
startup_grace_seconds, success_statuses}`):

1. **Fail-fast inspect:** the container must be `running` with an IP on the
   environment network, else `PORT_NOT_LISTENING` without probing.
2. **Startup grace:** abortable sleep of `startup_grace_seconds` first.
3. **Attempts:** `retries + 1` total GETs to
   `http://<container-ip>:<port><path>`, each with a per-attempt timeout of
   `timeout_seconds` (manual AbortController + ref'd timer, combined with
   the job signal), `interval_seconds` between attempts (never after the
   last). Redirects are **manual** — a 3xx counts by its own status.
   Worst-case bound ≈ grace + attempts×timeout + (attempts−1)×interval.
4. **Success:** response status ∈ `success_statuses` →
   `{attempts, status}`; the runner reports `health_check` succeeded with
   `{attempts, status, duration_ms}` metadata and stashes attempts in
   `lastHealthAttempts` for the DF-025 `/complete` payload. Response bodies
   are cancelled best-effort, never read or logged.

Exhaustion mapping (all non-retriable, step `health_check`):

| Observed | Code |
|---|---|
| ≥1 HTTP response, none successful | `HEALTH_CHECK_FAILED` |
| No response; every failure was a per-attempt timeout | `HEALTH_CHECK_TIMEOUT` |
| No response; any connect error (incl. mixed timeout+connect) | `PORT_NOT_LISTENING` |

Any failure removes the freshly created container (previous release
untouched) as on every failure path. Caller/lease abort cancels promptly
with `CANCELLED` at `health_check` instead.

Validation (config-validation stage, `INTERNAL_ERROR` at `pull`, SEC-16):
`path` must be an absolute path with no `..` segments, no `//host`, scheme,
whitespace/control, backslash, query or fragment; `port` an int 1..65535;
`success_statuses` a non-empty list of ints 100..599; timing fields
non-negative ints (`retries` ≤ 1000). A missing health block is invalid.

## Activation (DF-025)

`src/traefik.js` implements blue-green switching via Traefik's file
provider. The agent mounts the same host dir Traefik watches
(`infrastructure/traefik/dynamic`, rw for the agent, ro for Traefik) and:

1. **Report `activate` running**, render
   `buildTraefikConfig({routerName: df-<envShort>, publicHost, serviceUrl:
   http://<containerIP>:<containerPort>})` — one `Host(...)` router on
   entryPoint `web` → loadBalancer server — and write it **atomically**
   (temp file in the same dir + `fsync` + rename to
   `<environmentId>.yml`; failures remove the temp and leave the previous
   config intact).
2. **Verify the route**: GET `http://<TRAEFIK_HOST>:<TRAEFIK_PORT><health.path>`
   with `Host: <publicHost>`, `retries+1` attempts, per-attempt timeout,
   manual redirects, success ∈ `success_statuses`.
3. **On any switch/verify failure, restore first**: rewrite the previous
   slot's config when its container is found running with an IP, onto that
   container's own first exposed TCP port (`Config.ExposedPorts` from
   inspect — it may differ from the new container's port); with no exposed
   port, remove the environment config. Restore errors are swallowed
   (warned); the job then fails at `activate` and the *new* container is
   cleaned up — the previous release is never stopped or removed by this
   path. Write failures fail `TRAFFIC_SWITCH_FAILED`; route-verification
   exhaustion fails `ROUTE_VERIFY_FAILED` (retriable).
4. **On success**: report `activate` succeeded
   (`{slot, container_id, duration_ms}`; transient report failures retry
   once), then `POST /internal/jobs/{id}/complete` with
   `{lease_token, slot, container_id, health: {status: 'succeeded',
   attempts?}}` (`attempts` included when the DF-024 probe reported ≥1).
   `/complete` retries transient errors only (network/timeout/5xx: 3
   attempts, 1s/2s backoff); definitive errors (e.g. `409 STATE_CONFLICT`)
   restore the previous route first, then fail
   `TRAFFIC_SWITCH_FAILED` at `activate` (server-side the succeeded step
   is never downgraded). Invariant: the new container is never removed
   while the route still targets it — restore always precedes cleanup.
   `LEASE_LOST` restores best-effort, then propagates for silent discard.

**Retention (025c):** runs **only after a successful `/complete`** — never
before the new deploy is proven (I-10: the previous container is still the
active rollback target until then, and survives any failed deploy). At
that point the previous slot is inactive; if label-verified
(managed + environment + slot) and older than `SLOT_RETENTION_SECONDS`
(default 900, via inspect `Created > age`), it is stopped+removed
best-effort (failures only warn). Young or foreign previous containers
are always kept.

Config-stage activation inputs are validated with the other strictness
checks (`INTERNAL_ERROR` at `pull`): `environment.public_host` must match
`^[A-Za-z0-9.-]+$` and `strategy.type` must be `blue_green`.

## Security model

- **Socket boundary.** Per `docs/DEPLOYMENT.md` §6 this is the *only*
  service allowed a Docker socket — the control plane never mounts one
  (invariant I-1). The agent container therefore **runs as root**: the host
  socket's group id varies per host, and a fixed non-root uid would break
  socket access. The socket is the trust boundary; the agent gets no other
  host mounts and publishes **no ports**. Containers it creates never mount
  the host filesystem, the Docker socket, or host devices, and publish no
  ports either (Traefik reaches them over the environment network).
- **Pull-by-digest allowlist.** Before any pull the runner rejects
  (step `pull`, `IMAGE_NOT_ALLOWED`): tag-only refs, a digest segment that
  differs from the job payload's `image.digest`, a repository outside the
  lowercase grammar, and any registry host other than `REGISTRY_HOST`
  (case-insensitive). Every pull failure otherwise maps to
  `IMAGE_PULL_FAILED` (retriable).
- **Env-file lifecycle.** Secret values arrive only via the signed config
  fetch. They are written to a per-job file (`mkdtemp` under
  `DEPLOY_ENV_DIR`, mode `0600`, `wx`) whose *path only* reaches
  `docker create --env-file`; values are never in argv, logs, step metadata
  or failure messages (the runner feeds fetched values into its redaction
  list). The file is deleted as soon as `docker create` returns and again
  (idempotently) from the runner's `finally` on every path. Values
  containing `\n`/`\r` are rejected before any container work (config
  validation pin: step `pull`, `INTERNAL_ERROR`).
- **Registry pull credentials** (when configured) are supplied through a
  per-pull docker config in a `mkdtemp` directory outside any workspace
  (`0700`/`0600`, removed in `finally`), passed via `DOCKER_CONFIG` to the
  child only. Never in argv/logs/errors.
- **Signed requests** are byte-identical to the build worker's client
  (canonical string pinned by test against `WorkerRequestVerifier`);
  `GET .../config` signs `sha256('')` with an empty body. The response is
  fetched only while holding a live lease; `409 LEASE_LOST` discards the
  job silently. Fetched env values join every redaction list for the job.

## Container creation (§13 reference)

```
docker create --name df-<envShort>-<slot> \
  --network df-env-<envShort> \
  --env-file <tmpfs file, 0600> \
  --memory <mb>m --cpus <c> --pids-limit <p> \
  --cap-drop ALL --security-opt no-new-privileges \
  --restart unless-stopped \
  [--read-only] [--user <uid:gid>] \
  --label deployflow.environment=<uuid> \
  --label deployflow.managed=true \
  --label deployflow.organization=<uuid> \
  --label deployflow.release=<deployment uuid> \
  --label deployflow.slot=<blue|green> \
  <image>@<digest>
```

`<envShort>` is `sha256(environment_id)` hex, first 16 chars — **never** a
UUIDv7 prefix (its leading segments are a timestamp and collide across
tenants created in the same millisecond). DF-025 control-plane activation
must use the identical derivation in PHP:
`substr(hash('sha256', $environmentId), 0, 16)`.

Environment networks `df-env-<envShort>` are created with
`deployflow.managed=true` + organization/environment labels and are **not**
removed in DF-023 (cleanup scope: containers + env files only). When a
network already exists its labels are verified before joining — a mismatch
hard-fails (`CONTAINER_START_FAILED`); the agent never joins a foreign
network. Likewise, a leftover container with the target name is reconciled
(stop + force-remove, then recreate) only when its managed/environment/slot
labels and image digest match this deployment; a foreign container is
never touched.

## Configuration

Fail-closed: missing/invalid values abort startup with a message that never
contains secret values.

| Variable | Required | Default | Notes |
|---|---|---|---|
| `CONTROL_PLANE_URL` | yes | — | http/https base URL, no credentials/path |
| `WORKER_ID` | yes | — | worker UUID from registration |
| `WORKER_SECRET` | yes | — | one-time secret from registration |
| `WORKER_TYPE` | yes | `deploy` | must be `deploy` |
| `DOCKER_HOST` | no | `unix:///run/docker.sock` | `unix://<abs path>` or `tcp://<host>:<port>` only |
| `DEPLOY_ENV_DIR` | no | `os.tmpdir()` | parent for per-job env-file `mkdtemp` dirs (tmpfs in compose) |
| `REGISTRY_HOST` | yes | — | bare `host[:port]`; canonical pull allowlist |
| `REGISTRY_PULL_HOST` | no | — | bare `host[:port]`; host the **daemon** pulls from (validation/canonical refs keep `REGISTRY_HOST`) |
| `REGISTRY_USERNAME` / `REGISTRY_PASSWORD` | both-or-neither | — | pull credentials via temp docker config |
| `WORKER_MAX_CONCURRENCY` | no | `1` | advertised at heartbeat; claim capacity is 1 |
| `HEARTBEAT_INTERVAL_MS` | no | `30000` | worker + job heartbeat interval |
| `REQUEST_TIMEOUT_MS` | no | `15000` | signed control-plane request timeout |
| `TRAEFIK_DYNAMIC_DIR` | no | `/etc/traefik/dynamic` | dir the agent writes `<environmentId>.yml` into (shared with Traefik) |
| `TRAEFIK_HOST` | no | `traefik` | host used to verify the public route (bare `host[:port]`) |
| `TRAEFIK_PORT` | no | `80` | port used to verify the public route |
| `SLOT_RETENTION_SECONDS` | no | `900` | how long the previous slot's container is kept before cleanup |

There is no scheme setting: the Docker daemon performs pulls, so http/https
is a daemon concern. For a **local plain-http registry**, set
`REGISTRY_PULL_HOST` (e.g. `localhost:5000`, mirroring the build worker's
`REGISTRY_PUSH_HOST` rationale): the daemon resolves/fetches that name
while the agent still validates and records the canonical `REGISTRY_HOST`
ref. Note the daemon may additionally need the registry listed in
`insecure-registries` for non-loopback http registries.

## Running

Compose (profile `workers` — this service comes up alongside build-worker):

```bash
# 1. register with type=deploy using the bootstrap token, then export:
export DEPLOY_AGENT_ID=<worker uuid> DEPLOY_AGENT_SECRET=<issued secret>
make workers   # or: docker compose --profile workers up -d deployment-agent
```

Without credentials the agent fails closed at startup (same pattern as the
build worker). Registration is `POST /internal/workers/register` with the
bootstrap token and `{"name": ..., "type": "deploy"}` (see DF-016).

Host (needs the `docker` CLI on PATH and a reachable daemon):

```bash
cd workers/deployment-agent
CONTROL_PLANE_URL=http://localhost:8000 \
WORKER_ID=<uuid> WORKER_SECRET=<secret> WORKER_TYPE=deploy \
DOCKER_HOST=unix:///run/docker.sock REGISTRY_HOST=registry:5000 \
node src/cli.js            # add --once to claim and run at most one job
```

## Layout

```
src/
  cli.js         entrypoint: config, heartbeats, loop/once, signals
  config.js      fail-closed env validation (docker host, registry, ...)
  runner.js      claim -> pull -> deploy -> health_check -> activate -> complete
  health.js      HTTP health gate probe (DF-024) + SEC-16 path grammar
  traefik.js     Traefik config render/atomic write, route verify (DF-025)
  docker.js      DockerCliRuntime (docker CLI) + FakeDockerRuntime (tests)
  envfile.js     per-job 0600 env file under a mkdtemp dir
  http-client.js signed client (canonical-identical; GET config support)
  steps.js       step reporting + per-step failure-code mapping
  process.js     shell-free spawner with process-group kill (copied)
  logger.js      structured JSON logger with redaction (copied)
  errors.js      DeployError / CancelledError / ConfigError
test/            node --test suites (config, http-client, docker, envfile,
                 runner, cli, steps)
```

Utilities are copied from `workers/build-worker/src/` on purpose: workers
must not import each other or control-plane internals — duplication across
services is the established pattern.

## Tests

```bash
cd workers/deployment-agent
node --test            # host Node >= 22
# or in the pinned runtime image (no daemon needed; tests use fakes):
docker run --rm -v "$PWD:/app" -w /app node:22-alpine node --test
```
