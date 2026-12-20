# DF-016 — worker registration + heartbeat

**Branch:** `feat/DF-016-worker-registration` (merged via #20, stacked on DF-015 contracts)
**Base:** `feat/DF-015-worker-contracts` (`b49ac05`)
**Scope:** DF-016 only. No leasing/claim (DF-017), no build execution (DF-018), no revocation endpoint, no worker
audit (DF-022), no deployment jobs.
**Skill:** `@breaking-down-tasks`

## Read first
`AGENTS.md` → `docs/GLOSSARY.md` → `docs/ARCHITECTURE.md` → `docs/agents/M4.md` → `docs/TASKS.md` DF-016 →
`docs/WORKER-CONTRACTS.md` §1–§3, §10 → `docs/adr/ADR-020*` (HMAC), ADR-013 → `docs/DATA-MODEL.md` workers →
`docs/STATE-MACHINES.md` worker lifecycle → `docs/SECURITY.md` worker authentication.

## Requirements / acceptance (`docs/TASKS.md` DF-016)
- Registration (bootstrap token, secret once), HMAC middleware, heartbeat, offline detection, capabilities/labels.
- Exit: registration/heartbeat/offline tests; replay rejected (SEC-11).

## Decisions recorded in this PR
- **Worker heartbeat payload** (previously undefined): all-optional body (`version`, `capabilities`, `labels`,
  `max_concurrency`) refreshing stored registration values; identity from `X-Worker-Id` only. Schemas
  `worker-heartbeat-request/response.schema.json` + fixtures; specced in WORKER-CONTRACTS §2 and API.md §7.
- **Routing:** `routes/internal.php` rides the web bucket with `prefix('internal')`, CSRF-exempt
  (`internal/*`), and `shouldRenderJsonWhen` + the Validation/Auth/Throttle renderers extended to `internal/*` so
  worker calls always get the JSON envelope (never redirects/HTML), with or without an `Accept` header.
- **401 rendering:** `WorkerUnauthorized` domain exception rendered centrally as the generic
  `401 WORKER_UNAUTHORIZED` envelope; `WorkerNameTaken` → `409 WORKER_NAME_TAKEN` (new code in ERROR-CODES §1).
  Bootstrap-token failures use the same generic 401 (fail-closed when unconfigured).
- **Canonical string:** `METHOD\nPATH\nTIMESTAMP\nNONCE\nSHA256(raw body)` with `PATH = $request->path()`
  (no leading slash). Pinned by a dedicated test (leading-slash signature must fail).
- **Nonce ordering:** signature verified *before* `Cache::add` nonce consumption (documented deviation from the
  §3 listing order) so attackers cannot burn a worker's nonces; replay after a valid request still fails.
- **Offline exemption:** the heartbeat endpoint is exempt from the `status != offline` check (a heartbeat is how
  an offline worker returns); `draining` is never cleared by heartbeats. Revoked/expired credentials always 401.
- **Rotation:** re-registering a name whose credentials are all revoked/expired issues a fresh secret on the same
  worker row; `type` stays immutable (409 on mismatch). Duplicate active name → 409. Unique-index races map to
  the same 409.
- **Name length:** 120 (DATA-MODEL `varchar(120)` wins over the DF-015 schema's 255; schema updated).
- **Audit:** none for registration/heartbeat — `AuditRecorder` requires an organization and workers are
  platform-level; platform audit (worker actor) lands with DF-022. Heartbeats are too frequent regardless.
- **Offline sweep:** scheduled `Schedule::call` every minute (console-precedent shape), transitions only
  `online → offline` after `offline_after_seconds` (including never-heartbeated old registrations); DF-017 owns
  lease reaping/reconciliation.
- **Throttles:** registration 5/min/IP (`worker-register`); signed API 600/min keyed by the *authenticated*
  worker id (`worker-api`, applied after `worker.auth` so the header cannot be spoofed pre-auth).

## Implemented
- Migration `2026_12_18_000001_create_workers_tables`: `workers` (unique name, type/status enums as strings,
  jsonb capabilities/labels, `(type, status)` index) + `worker_credentials` (unique 12-char prefix, encrypted
  secret, expires/revoked/last-used) with cascade FK. Additive and reversible.
- Models `Worker` / `WorkerCredential` (platform-level, no tenant scope; encrypted cast + hidden secret;
  `currentCredential()` = newest non-revoked, non-expired), enums `WorkerType` / `WorkerStatus`, factories.
- Actions `RegisterWorker`, `HeartbeatWorker`, `MarkOfflineWorkers`; DTOs under `app/Application/DTOs/Workers`.
- `VerifyWorkerSignature` middleware (`worker.auth`): header shape, ±300 s skew (config), credential lookup,
  `hash_equals` HMAC, nonce via `Cache::add` (config TTL), offline check with heartbeat exemption, throttled
  `last_used_at` touch, attaches `worker`/`worker_credential` request attributes.
- `WorkerRequestVerifier` (Infrastructure/Execution) + `WorkerSecretGenerator` (32-byte base64url, `dfw_` prefix).
- Endpoints: `POST /internal/workers/register` (201, secret once), `POST /internal/workers/heartbeat` (200).
  Internal routes always render the JSON envelope.
- Contracts chunk: heartbeat schemas/fixtures/manifest (38 cases), registration `name` maxLength 120.

## Verification
- Targeted (`tests/Unit/Workers` + `tests/Feature/Workers`): **108 passed / 605 assertions** — includes replay
  rejection (incl. upper-cased-UUID replay), nonce-not-burned-on-bad-signature, skew boundary, canonical pinning,
  secret-once/encrypted-at-rest, rotation (new secret authenticates, old does not), throttles, offline sweep.
- Full Pest: **446 passed / 2171 assertions** (DF-015 baseline 399 / 1982).
- Pint **233 files**; PHPStan L8 clean; `tsc --noEmit`; `npm run build`; contract stub 38/38; migration
  fresh → rollback → migrate on `deployflow_test`; `git diff --check` clean.

## Remaining gaps (deliberate, owners named)
- No revocation endpoint/CLI — operator revocation deferred; middleware already honors `revoked_at`.
- No worker audit rows (platform audit with DF-022, including `worker.config_access`).
- Offline sweep is liveness-only; lease expiry/reaping and `draining` transitions are DF-017.
- `last_used_at` updates are throttled to 1/min per credential (observability, not enforcement).
- DF-015 carry-over: schema stricter-than-VO control/whitespace rejections; harness completeness micro-guards.
- Review residuals (non-blocking): internal routes still ride the web middleware bucket (verified benign for JSON;
  revisit a dedicated stateless group before DF-017 adds routes); server validation cannot distinguish a JSON
  capability list from an object (PHP arrays erase it); the 60/min pre-auth flood guard also counts successful
  calls from the same IP.
