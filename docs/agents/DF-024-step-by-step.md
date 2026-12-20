# DF-024 — HTTP health gate (deployment agent)

Status: **implemented locally on `feat/DF-024-health-gate` (off `main` @ `dc52f8c`), PR pending.**

Read first: `docs/WORKER-CONTRACTS.md` §6 (health block), `docs/ERROR-CODES.md` §2 (health codes),
`workers/contracts/common.schema.json` health definition.

## Delivered

- `src/health.js` `probeHealth`: abortable startup grace → `retries+1` HTTP GETs to
  `http://<containerIP>:<port><path>`, per-attempt timeout via manual `AbortController` + ref'd timer
  (cleared on settle; late resolutions after the deadline never count), `redirect: 'manual'`, bodies cancelled
  never read. Success returns `{attempts, status}` (used by DF-025's complete payload).
- Exhaustion precedence (all non-retriable, step `health_check`): any HTTP response seen →
  `HEALTH_CHECK_FAILED`; else all attempts timed out → `HEALTH_CHECK_TIMEOUT`; else → `PORT_NOT_LISTENING`.
  Caller abort anywhere (grace/interval/mid-attempt) → `CancelledError(health_check)`.
- Runner: fail-fast inspect retained (not-running/null-IP → `PORT_NOT_LISTENING` before probing, named-network
  IP only); health source is the fetched config block; succeeded metadata `{duration_ms, attempts, status}`;
  `lastHealthAttempts` retained for DF-025.
- Validation (`validatePayloadStrictness`, `INTERNAL_ERROR` at `pull`): health block required; SEC-16 path
  pattern (rejects `//`, `..` segments, absolute URLs, whitespace/control, backslash, query/fragment; accepts
  `/a..b/status`); port 1..65535; `success_statuses` non-empty ints 100..599; timing caps
  (interval/timeout ≤ 300 s, grace ≤ 3600 s, retries ≤ 1000 — prevents an unbounded probe pinning the lease).

## Verification

- `node --test` **135/135** locally (Node 24) and under `node:22-alpine`; 16 new health tests (success after
  failures with grace/interval ordering, wrong-status, refused, hanging-timeout, mixed precedence, aborts,
  manual redirects, injection matrices) + migrated runner tests.
- Independent review: **APPROVE** (2 LOWs — timing caps + late-resolving fetch — closed by lead before merge).

## Follow-ups

- DF-025: traffic switch + verification + restore, releases/slots, deploy `/complete` activation transaction.
- Percent-encoded dot segments (`/%2e%2e/`) pass validation on both sides (consistent with schema/VO; the path
  is tenant-configured for their own app — hardening note only).
