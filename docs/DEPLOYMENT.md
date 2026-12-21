# Deploying DeployFlow

This is how the platform itself is built, released, and rolled back. It is deliberately stricter than how user
applications are deployed, because a mistake here affects every tenant.

---

## 1. Images and artifacts

| Image | Built from | Runs as | Notes |
|---|---|---|---|
| `deployflow/control-plane` | `Dockerfile` (PHP-FPM + nginx or Octane) | app + queue + horizon | no Docker socket, no build tools |
| `deployflow/build-worker` | `workers/build-worker/Dockerfile` | build worker | rootless BuildKit |
| `deployflow/deployment-agent` | `workers/deployment-agent/Dockerfile` | deploy agent | narrow Docker access |
| `deployflow/migrate` | same as control-plane, entrypoint runs migrations | one-shot | separate DB role |

Every image:
- is tagged with the full commit SHA and (for releases) a semver tag;
- embeds an SBOM (`/sbom.spdx.json`);
- is scanned by Trivy; critical findings block promotion;
- runs as non-root, read-only root filesystem where possible;
- has no secrets baked in.

The tag is not the deployable reference for user applications — that rule applies to DeployFlow's own release too:
promotion records the digest.

---

## 2. Pipeline

```text
PR → CI (lint, analyse, unit, feature, security, frontend, compose config)
   → image build (SHA tag) + SBOM + Trivy
   → merge to main
   → push SHA image to registry
   → deploy staging (compose or orchestrator)
   → run migrations (expand step)
   → smoke tests (health, login, org create, deployment dry-run)
   → manual approval
   → deploy production (blue-green or rolling)
   → run migrations (contract step, next release)
   → verify health + queue + workers
   → tag release, publish notes
```

Workflow files (blueprint §8.2): `ci.yml`, `security.yml`, `release.yml` (DF-034: on `v*.*.*` tags it
builds and pushes the three images to GHCR with semver + SHA tags, SBOM/provenance attestations, and a
post-push Trivy gate; `workflow_dispatch` builds without pushing). `build-control-plane.yml` and
`dependency-review.yml` from the blueprint remain unbuilt (tracked in `docs/agents/M8-plan.md`).
Pin third-party actions by full SHA.

---

## 3. Migration policy (expand → contract)

Migrations must be safe while the previous version is still running (I-13).

| Change | Pattern |
|---|---|
| Add column | nullable or with default; backfill in batches; add NOT NULL in a later release |
| Rename column | add new → dual-write → backfill → switch reads → drop old in a later release |
| Drop column | stop using it in release N; drop in release N+1 |
| Add index | `CREATE INDEX CONCURRENTLY` outside a transaction |
| Add FK | add `NOT VALID`, validate in a separate migration |
| Enum change | add value; never remove/rename in place |
| Data migration | separate command, idempotent, batched, resumable |

Rules:
- Never edit an applied migration.
- Every migration has a working `down()` or an explicit irreversible note in the PR.
- `migrate --force` runs as the `migrate` role, separate from the app role.
- Long backfills run as queue jobs, not in the deploy path.
- A migration PR includes the rollback plan in the description.

---

## 4. Staging

Purpose: prove the release and the worker contracts before production.

- Separate database/Redis/bucket/registry namespace.
- One build worker and one deployment agent, pointed at a dedicated Docker host.
- Demo application repository (`deployflow-demo`) with a known-good and a known-broken commit.
- Smoke script (must pass):
  1. `/up` 200, `/healthz` 200.
  2. Login + organization + application fixture exists.
  3. Trigger deployment of the good commit → succeeds, release active.
  4. Trigger the broken commit → fails with `HEALTH_CHECK_FAILED`, previous release still active.
  5. Rollback → succeeds, digest matches the earlier release.
  6. Duplicate webhook delivery → no second deployment.

---

## 5. Production

### Order of operations

1. Pre-flight: backup verification, disk space, registry reachable, worker heartbeats fresh.
2. Put the app in maintenance mode only for the seconds required by the migration step; prefer zero-downtime otherwise.
3. Run **expand** migrations.
4. Deploy new app containers alongside the old ones (or blue-green at the proxy).
5. Wait for health + a real request through the proxy.
6. Restart queue workers gracefully: `php artisan queue:restart` (Horizon picks it up); do not kill in-flight jobs.
7. Verify Horizon is processing; verify the outbox relay is draining.
8. Shift traffic; keep the old app slot for 15 minutes.
9. Run **contract** migrations in a later release.
10. Record release metadata (image digest, migration set, operator).

### Zero-downtime constraints

- No destructive migration in the same release as the code that needs it.
- Queue jobs must tolerate both old and new payload shapes during rollout (additive contract changes only).
- Sessions in Redis survive app restarts; changing `APP_KEY` invalidates them intentionally.

### Rollback of the control plane

- Re-deploy the previous image **digest** (not tag).
- Roll back only additive migrations; never run `migrate:rollback` in production for destructive changes.
- If a bad migration is already applied, ship a forward fix — do not reverse in place.
- Verify: health, login, deployment list, worker heartbeats, queue processing.
- Record the incident and add a regression test.

---

## 6. Compose topology (v1 reference host)

```yaml
services:
  traefik:        # :80/:443, file provider, watches /traefik/dynamic
  app:            # control-plane, no docker socket
  queue:          # same image, queue:work
  horizon:        # same image, horizon
  scheduler:      # schedule:work
  postgres:       # volume, healthcheck, app/migrate/readonly roles
  redis:          # password, no published port
  s3:            # logs bucket, S3Mock locally (managed S3 in prod)
  registry:       # registry:2 (dev; GHCR in prod)
  build-worker:   # rootless BuildKit, egress-limited
  deploy-agent:   # docker access limited to deployflow-* labels
```

Hard rules:
- Only `deploy-agent` may mount the Docker socket, and it must be documented as the highest-risk service.
- `app`, `queue`, `horizon`, `scheduler` share the same image and config.
- No service uses `network_mode: host`.
- Volumes are named; no bind mounts of the host root.
- Resource limits on every service.

### 6.1 Build worker (DF-018)

`workers/build-worker` is its own Node 22 service/image (`workers/build-worker/Dockerfile`, `deployflow/build-worker`)
with **zero npm dependencies**. It is never part of the control-plane image and never mounts `docker.sock`.

```bash
# local (host has Node >= 22 and git); requires a rootless BuildKit endpoint
cd workers/build-worker
CONTROL_PLANE_URL=http://localhost:8000 \
WORKER_ID=<worker uuid> WORKER_SECRET=<one-time secret> \
WORKSPACE_ROOT=/tmp/deployflow-builds \
BUILDKIT_HOST=unix:///run/buildkit/buildkitd.sock \
GITHUB_APP_ID=<app id> GITHUB_APP_PRIVATE_KEY_PATH=/run/secrets/github-app.pem \
node src/cli.js            # add --once to claim and run at most one job
```

- Host capabilities: `git`, `ca-certificates`, writable workspace volume, read-only GitHub App key mount, and a
  **rootless** BuildKit daemon (`buildkitd --oci-worker-no-process-sandbox`, rootless user namespace) exposed as a
  unix socket or TCP address in `BUILDKIT_HOST`. `docker://` transports, the Docker socket, and privileged containers
  are rejected at startup.
- Worker env (full table in `workers/build-worker/README.md`): `CONTROL_PLANE_URL`, `WORKER_ID`, `WORKER_SECRET`,
  `WORKSPACE_ROOT`, `BUILDKIT_HOST`, `GITHUB_APP_ID`, `GITHUB_APP_PRIVATE_KEY_PATH`,
  `WORKER_MAX_CONCURRENCY` (default 1), `HEARTBEAT_INTERVAL_MS` (30000), `LEASE_SECONDS` (90),
  `REQUEST_TIMEOUT_MS` (15000), `REGISTRY_HOST` (required; must equal the job payload registry), `REGISTRY_SCHEME`
  (http/https; default http only for localhost/`*.local`/`*.test`/`*.internal`/private-IP hosts — a port never
  implies http), `REGISTRY_USERNAME`/`REGISTRY_PASSWORD`
  (both-or-neither), `REGISTRY_REPOSITORY_PREFIX` (optional, informational — the payload repository is
  authoritative), `REGISTRY_PUSH_TIMEOUT_MS` (600000), `REGISTRY_PUSH_RETRIES` (3, after the first attempt),
  `REGISTRY_PUSH_HOST` (optional push-target alias, e.g. `localhost:5000` when the canonical host is a
  compose-internal name — BuildKit speaks HTTP only to loopback names).
- The worker holds its own GitHub App credentials (read-only contents) and mints/caches a short-lived installation
  token in memory until 60 s before expiry; credentials are passed to git per-command via `GIT_CONFIG_*` environment
  variables only (never argv or the remote URL) and never persisted or logged.
- Compose (local stack): `make workers` starts the profile-gated `buildkit` (rootless BuildKit on TCP
  `:1234`, internal network only, never published) and `build-worker` services. Register the worker first
  (`POST /internal/workers/register`), put the issued credentials in `BUILD_WORKER_ID`/`BUILD_WORKER_SECRET`
  (see `.env.example`), and mount the GitHub App key at `/run/secrets/github-app.pem`. The registry service
  has a static IP (`172.28.0.50`); only the buildkit service maps `localhost` to it via `extra_hosts`
  (`REGISTRY_PUSH_HOST=localhost:5000`), because BuildKit speaks plain HTTP only to loopback names while
  `localhost` resolution (`::1`-first) is unreliable for the PHP/Node clients. Proven end-to-end in compose:
  worker build → push → digest recorded == registry `Docker-Content-Digest` == control-plane resolution.
- DF-018 builds an OCI tar in the ephemeral workspace. DF-019 then pushes by tag with rootless BuildKit
  (`type=image,name=<registry>/<repo>:<tag>,push=true`, same build inputs; cached layers make the re-run cheap),
  reads the digest back from the registry, compares the manifest **config** digest with the tar's (manifest
  digests differ between OCI and Docker serialization for the same image), and
  reports `/complete`. Registry credentials reach `buildctl` only through a per-job `DOCKER_CONFIG` directory
  created with `mkdtemp` **outside** the workspace (0700/0600, deleted in `finally`) — never argv or logs, and
  never inside the build context where `COPY . .` could bake them into the image. The workspace is removed in a `finally` block on success,
  failure, timeout, and cancel. The control plane independently re-verifies the digest through `RegistryGateway`
  (allowlisted host only) before recording it.

### 6.2 Deployment agent (DF-023)

`workers/deployment-agent` is its own Node 22 service/image (`deployflow/deployment-agent:dev`), zero npm
dependencies, and the **only** service permitted to mount the Docker socket (`/var/run/docker.sock`, the trust
boundary from §6). It runs as root in-container solely for socket access; it claims `deploy`/`rollback` jobs,
fetches runtime env via `GET /internal/jobs/{job}/config` (values in memory only, written to a `0600` env file in
a `0700` tmpfs dir deleted right after `docker create`), pulls **by digest only** (canonical `REGISTRY_HOST`
must match the payload; `REGISTRY_PULL_HOST` may alias the pull target to a loopback name for the daemon, since
the daemon does the pulling), and creates containers per WORKER-CONTRACTS §13 (labels, caps, limits, network
`df-env-<envshort>`, name `df-<envshort>-<slot>`; `envshort = substr(sha256(environment_id), 0, 16)` in both
implementations). Compose: the `deployment-agent` service (profile `workers`) mounts the socket read-write —
required for create/remove — and a `0600`-mode-capped tmpfs at `/run/deployflow-env`; register it with
`type=deploy` and set `DEPLOY_AGENT_ID`/`DEPLOY_AGENT_SECRET`. DF-023 seam: after the health probe the agent
reports `activate` running and fails `TRAFFIC_SWITCH_FAILED` (traffic switching + completion land in DF-025);
failure paths stop/remove the created container and unsettled orphans from crashed attempts are reconciled by
name+labels before create. Proven live against Docker Desktop + local `registry:2` (pull-by-digest → create →
start → inspect → cleanup through the agent's runtime). DF-025 replaces the seam: the agent renders the
per-environment Traefik file into the shared dynamic dir (atomic rename), verifies through the router
(`Host: <public_host>`), restores the previous route on any post-switch failure, reports `activate` succeeded,
and completes via the control plane's activation transaction (release slot swap; previous container retained
until post-activation retention ages it out — never removed before verification, I-10).

---

## 7. Secrets in deployment

- Production secrets come from the orchestrator's secret store or mounted files, never from the image or the repo.
- `GITHUB_APP_PRIVATE_KEY_PATH` points to a read-only mounted file.
- Rotate in this order: provider → environment → deploy → revoke old.
- After rotating `APP_KEY`, run the documented re-encryption command and invalidate sessions.

---

## 8. Smoke tests and acceptance

Automated (post-deploy script):
- `/up`, `/healthz`
- login page renders
- public webhook endpoint rejects an unsigned request with 401
- worker heartbeat age < 60 s
- queue depth < threshold after 2 minutes

Manual (release acceptance, PRD §10): full deploy → break → rollback scenario with screenshots and deployment IDs.

---

## 9. Rollback decision table

| Symptom | Action |
|---|---|
| New app version unhealthy | redeploy previous digest, keep DB |
| Bad additive migration | ship forward fix; do not roll back |
| Worker contract mismatch | redeploy previous worker + app together |
| Registry unavailable | keep running containers; retry pushes; no new deploys |
| Mass deployment failures with one code | stop new deployments, inspect worker/registry, then rollback app if needed |

---

## 10. Post-release checklist

- [ ] Release digest and tag recorded.
- [ ] Migrations listed (expand/contract).
- [ ] Smoke + acceptance evidence attached.
- [ ] Alerts silent for 30 minutes.
- [ ] No failed jobs accumulating.
- [ ] Worker heartbeats fresh.
- [ ] Backup completed after release.
- [ ] Docs updated (this file, `OPERATIONS.md` if runbooks changed).
