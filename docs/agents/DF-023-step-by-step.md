# DF-023 — deployment agent (pull by digest, container create, cleanup)

Status: **implemented locally on `feat/DF-023-deployment-agent` (off `main` @ `98803c8`), merged #26.**

Read first: `docs/WORKER-CONTRACTS.md` §6/§7/§8/§13, `docs/STATE-MACHINES.md` §1/§4, `docs/DEPLOYMENT.md` §6/§6.1,
ADR-007/008/009.

## 1. Scope (delivered vs deferred)

- **New service** `workers/deployment-agent/` (Node 22 ESM, zero npm deps): config (fail-closed), signed HTTP
  client (copied canonical signing, pinned vector), `DockerCliRuntime` (docker CLI via arg arrays;
  `DOCKER_HOST` to child env only) + `FakeDockerRuntime`, env-file lifecycle (mkdtemp 0700/`wx` 0600 tmpfs,
  retry-safe cleanup), runner mirroring the build worker (30 s heartbeat, cancel/lease-loss semantics).
- **Flow:** claim deploy/rollback → start → fetch config → validate env values + payload strictness → validate
  image (digest-pinned, segment == payload digest, host == `REGISTRY_HOST`; optional `REGISTRY_PULL_HOST` alias
  for the pull target only) → pull (600 s, creds via per-pull `DOCKER_CONFIG` under the env tmpfs) → report pull
  succeeded → ensure network + label verification → deploy running → pre-create orphan reconciliation
  (name+labels+digest) → env file → create (§13 argv: cap-drop ALL, no-new-privileges, memory/cpus/pids, labels,
  no published ports) → env file deleted → start → health_check (inspect named-network IP, fail-fast when not
  running, TCP probe retries/grace from payload health) → activate running → **seam:** `TRAFFIC_SWITCH_FAILED`
  (DF-025 adds switching + completion). Failures stop/remove the created container; env file removed in `finally`.
- **Compose:** `deployment-agent` service (profile `workers`): socket bind (trust boundary), tmpfs env dir
  (`/run/deployflow-env`, 0700/1 MiB), no published ports, `REGISTRY_PULL_HOST=localhost:5000`.
- Deferred: health gate semantics (DF-024; DF-023 probe is TCP-listen only), traffic switch + deploy
  `/complete` + releases/slots (DF-025), rollback creation (DF-028).

## 2. Verification

- Node tests **119/119** locally (Node 24) and under `node:22-alpine`; `docker build` succeeds (docker CLI
  digest-pinned); `docker compose config` valid with/without profile.
- **Live proof** (agent image + host Docker socket): network ensure + label-mismatch rejection, pull by digest
  from local `registry:2` via pull-host alias, env-file write/cleanup, §13 create, start, inspect, cleanup —
  all green; recovered a real alias bug en route (create must use the pull-host ref the daemon knows).
- Independent review: round 1 REQUEST CHANGES (2 HIGH: UUIDv7-prefix env-ID collisions sharing networks,
  orphaned-container slot wedge; 3 MEDIUM; LOWs) → fixed; re-review **APPROVE** (3 cosmetic LOWs closed by lead).

## 3. Follow-ups

- DF-024: HTTP health gate (statuses, interval/timeout/grace semantics, `HEALTH_CHECK_FAILED` vs
  `PORT_NOT_LISTENING` attribution) in the agent.
- DF-025: releases table + slot allocation, Traefik file-provider switch + verification + revert, deploy
  `/complete` with activation transaction (release swap, `health_checking -> succeeded`).
