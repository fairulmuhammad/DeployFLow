# DF-025 — blue-green activation (releases, slot allocation, traffic switch)

Status: **implemented locally on `feat/DF-025-blue-green` (off `main` @ `cc4481a`), PR pending.**

Read first: `docs/STATE-MACHINES.md` §1/§5, `docs/DATA-MODEL.md` §releases, ADR-009, ADR-014,
`workers/contracts/deploy-complete.schema.json`, `docs/WORKER-CONTRACTS.md` §6/§13.

## Delivered

- **Backend:** `releases` migration (composite tenant FKs, digest/slot/status CHECKs, partial-unique one
  active per environment) + `Release` model/enums/factory + relations; `DeployJobPayloadBuilder` now fills
  `previous_release` from the active release; `CompleteJob` deploy/rollback variant (union request validation:
  build XOR deploy shape, null-as-absent → 422) — activation transaction locks job/deployment/environment/
  active release, verifies all four steps succeeded + slot expectation (opposite of active, else `green`),
  swaps releases (prev → inactive + `deactivated_at`, new → active), transitions `health_checking -> succeeded`,
  audits `deployment.succeeded` (slot/container/attempts, no secrets). Replay compares slot+container from the
  audit row written atomically with activation.
- **Agent:** real activation replacing the DF-023 seam — render Traefik config (atomic tmp+fsync+rename into the
  shared dynamic dir), verify through the router (Host header, health statuses), restore previous route (or
  remove file) on any post-switch failure **before** container cleanup, then report `activate` succeeded and
  `POST /complete` (bounded transient retries; definitive rejection restores first). Retention runs only
  **after** successful completion (previous is inactive by definition; label-verified, aged by inspect
  `Created`, best-effort) — never before verification (I-10).
- **Contract fixes from live E2E:** empty env now encodes as JSON `{}` from the config endpoint (was `[]`),
  agent tolerates `[]` as empty (DF-025 E2E, DF-022 retro-fix in this PR).

## Verification

- PHP: DeployCompleteTest + regressions green locally (Deployments suite 39, workers suites green), Pint 344,
  PHPStan L8 clean, migration rollback verified. Agent: **162/162** (Node 24 + 22).
- Live compose E2E (partial): seeded deployment + deploy job in the live stack; agent claimed, pulled by digest
  via pull-host alias, created/started the §13 container and reported pull/deploy success against the real
  control plane. The health/activate legs could not complete in this Windows/Docker-Desktop dev environment:
  control-plane step reports from the agent container deterministically failed with network errors at the
  health step (app logs confirm the requests never arrived; probe never invoked) while the same calls succeed
  from the host. Activation legs are covered by agent fake-runtime tests + CP feature tests; re-run the live
  happy path on a Linux host or with `php artisan serve` replaced by a multi-worker server.
- Independent review: backend core verified sound initially; agent ordering defects (retention before
  verification, restore-before-cleanup) fixed in round 2 — see PR thread for verdicts.

## Follow-ups

- DF-028: rollback creation (currently rejected at `CreateDeployment`), rollback payloads from target release,
  completion reusing this activation path.
- DF-026: deployment history UI/API + create/cancel endpoints; DF-027 log viewer.
- Reaper cadence note: `Schedule` cron for `ReapExpiredLeases` uses `*/30` minutes (clamped config) — leases
  can sit expired up to that long before requeue; consider a tick-based schedule in a future chore.
