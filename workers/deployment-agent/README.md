# DeployFlow deployment agent (DF-023)

Node 22 ESM service with **zero npm dependencies** (`node:test` for tests).
It is the control plane's only Docker-talking worker: it claims
`deploy`/`rollback` jobs, pulls the digest-pinned image, creates and starts
the blue-green container on the per-environment network, TCP-probes its
health port, and reports each step back over the signed worker API
(`docs/WORKER-CONTRACTS.md` §6/§7/§8/§13).

DF-023 stops at the **activate seam**: after a successful health probe the
agent reports `activate` running and fails the job with
`TRAFFIC_SWITCH_FAILED` ("Traffic activation is not yet implemented
(DF-025)."). There is no `/complete` call in DF-023. DF-025 implements
Traefik file-provider switching; DF-024 replaces the TCP probe with the
HTTP health gate.

## Job flow

```
claim (deploy|rollback) -> start (control plane seeds `pull` running)
  -> GET /internal/jobs/{id}/config   (env VALUES; lease holder only)
  -> validate env + image ref (digest-pinned, host == REGISTRY_HOST)
  -> docker pull <image@digest>            pull succeeded        (25%)
  -> ensure network df-env-<envShort>
  -> write env file (0600 tmpfs) -> docker create df-<envShort>-<slot>
     -> start                              deploy succeeded      (60%)
  -> inspect IP -> TCP probe health.port   health_check succeeded(85%)
  -> activate running -> FAIL TRAFFIC_SWITCH_FAILED (DF-025 seam, 95%)
     -> created container stopped+removed, env file deleted
```

On **every** failure path the container this attempt created is stopped and
removed and the env file is deleted. The previous healthy release (the
other slot) is never touched (§13: "On failure, always remove the green
container and its env file; never touch the active slot").

Slot selection: `previous_release.slot === 'blue' ? 'green' : 'blue'`.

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
  runner.js      claim -> pull -> deploy -> health_check -> activate(seam)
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
