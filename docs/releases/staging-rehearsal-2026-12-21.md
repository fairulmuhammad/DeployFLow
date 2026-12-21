# Staging rehearsal — 2026-12-21 (Windows/Docker Desktop dev host)

Status: **partial** — every stage proven live except Traefik file-watcher activation on this host
(see below). This is the pre-documented "rerun on a Linux host" residual from M6; nothing here
indicates a product defect on Linux.

## What ran end-to-end (live, this host)

Stack: local compose (app/queue/horizon/scheduler/postgres/redis/s3/registry/traefik +
workers profile), seeded org `acme-staging` → app `demo` → env `staging`, repository
`fairulmuhammad/deployflow-demo` @ `2edd65d…`. Workers registered fresh
(`staging-builder-1`, `staging-agent-1`); deployment-agent heartbeat verified in DB.

Deployment `01a29846-…` (and earlier attempts) reached:

- clone: **succeeded** — anonymous public clone via `GIT_PUBLIC_CLONE=true` (#48),
  `job_clone_anonymous_fallback` logged, checkout at exact SHA verified.
- build: **succeeded** — rootless BuildKit (v0.17.1 daemon + client), OCI tar produced.
- push: **succeeded** — digest `sha256:6d9895c9…` recorded in registry + control plane.
- pull: **succeeded** — agent pulls by digest via `localhost:5000` alias.
- deploy: **succeeded** — container created on env network.
- health_check: **succeeded** — agent attached to env network (#49), probe 200 attempt 1–2.

## What did not complete: activation verify on this host

`activate` fails `ROUTE_VERIFY_FAILED` reproducibly: the agent writes
`<environmentId>.yml` into the shared Traefik dynamic dir (verified present from inside
Traefik's own mount namespace during activation, correct content), yet Traefik returns
instant 404 (no router loaded) for the whole ~60s verify window, across rewrites between
retries (#52). Manual writes of the identical file via the agent's own
`writeTraefikConfig` route within seconds (200 through `df-…@file`), including after
attaching Traefik to the env network (required on Docker Desktop for cross-subnet routing,
#50/#51). The remaining difference is Traefik's fsnotify watcher over the Windows bind
mount during automated deploys — a known Docker Desktop/virtiofs unreliability class.
On Linux, inotify over bind mounts is reliable; this exact flow is unit-proven
(`traefik.test.js`, `runner.test.js` FT-09/H2) and was live-proven at runtime level in
M5 (DF-025 partial compose E2E). **Full activation + rollback + duplicate-webhook steps
remain to be executed once on a Linux host** (DF-034 chunk 4 exit criterion, unchanged).

## Fixes landed from this rehearsal

- #48 anonymous public clone (env-gated) — unblocked rehearsal without an App PEM.
- #49 agent joins env network before health probe; worker image creates `$HOME`.
- #50/#51 agent joins Traefik to env networks (with container-name resolution).
- #52 config rewrite between verify retries (watcher convergence).
- BuildKit: daemon+client pinned `v0.17.1-rootless` (v0.35.2 rootless breaks home-dir
  creation in this topology; documented in compose/Dockerfile comments). The v1.0.0
  build-worker GHCR image contains the v0.35.2 *client only* — daemon skew note applies.

## Rehearsal remnants

Local `.env` now carries rehearsal worker credentials + `GIT_PUBLIC_CLONE=true`;
seeded org/app/env and failed deployments remain in the dev database (harmless).
