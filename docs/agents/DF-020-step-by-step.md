# DF-020 — build log capture + redaction (step by step)

Status: **implemented locally on `feat/DF-020-logs` (off `main` @ `9741257`, incl. DF-015…019 + compose wiring), PR pending.**

Read first: `docs/WORKER-CONTRACTS.md` §9; `docs/API.md` §5 (Logs read path); `docs/DATA-MODEL.md` §deployment_logs;
`docs/ERROR-CODES.md` §2 (`LOG_SEQUENCE_CONFLICT`); ADR-019 (log pipeline), ADR-010 (logs in object storage).

## 1. Scope (delivered vs deferred)

- **Control plane** (backend): `deployment_logs` migration + model/factory, `LogStore` abstraction (S3 + fake),
  `POST /internal/jobs/{job}/logs` ingestion, daily retention prune, `GET /deployments/{deployment}/logs` cursor
  read with signed URLs.
- **Build worker** (general): `src/log-stream.js` chunker/uploader, runner wiring (clone/build/push output,
  step-boundary flushes), `uploadLog` client, tests + README.
- **Docs** (lead): WORKER-CONTRACTS §9 implemented rules, API §7 note, ERROR-CODES row, DATA-MODEL note, TASKS,
  AGENTS §11, homepage, this handoff.

Deferred: log viewer UI (DF-027; read API is delivered), deploy-job logs (DF-022+ — ingestion accepts build jobs
only in this slice), SSE. SEC-15 exit: oversized chunk rejected, retrieval by cursor works, index rows match objects.

## 2. Control plane (as implemented)

- Migration `2026_12_20_000001_create_deployment_logs_table`: DATA-MODEL columns exactly (no `updated_at`,
  no `organization_id` — tenancy through `deployment_id`, mirroring `deployment_steps`), unique
  `(deployment_id, sequence)` + `storage_key`, index `(deployment_id, step_id, sequence)`, FKs cascade/null-on-delete.
- `LogStore` (`app/Infrastructure/Storage/`): `put/get/delete/temporaryUrl`; `S3LogStore` over the configured disk
  (`deployflow.logs.disk`, env `LOG_DISK`, default `s3`); `FakeLogStore` in-memory for tests. Bound in
  `AppServiceProvider`.
- `UploadJobLog` (`POST /internal/jobs/{job}/logs`, signed stack): `LeaseGuard` live lease → running build job →
  step row for `(deployment, job.attempts, step)` else `409 STATE_CONFLICT`. Content redacted first
  (`Redactor`, patterns only for build jobs), byte limit `strlen` > `logs.chunk_max_bytes` → `422`, key
  `org/{org}/deployments/{dep}/{step}/{sequence}.log`. Existing sequence: byte-compare stored object vs redacted
  incoming — identical `204` no-op, different `409 LOG_SEQUENCE_CONFLICT` (new exception + renderer). Insert race:
  unique-violation catch re-reads winner, applies same compare, deletes loser's orphan object when keys differ.
  `trimStrings(except: ['content'])` keeps log whitespace byte-exact. Content is never logged.
- `PruneOldDeploymentLogs`: rows older than `logs.retention_days` (30) deleted objects-first then rows, chunked
  by 500; scheduled daily (`logs:prune-retention`).
- Read path `GET /deployments/{deployment}/logs` (`deployments.logs`, throttled 120/min): tenant-scoped
  `DeploymentRouteBinding` + `ResolveOrganization` deployment branch (cross-tenant → 404). Envelope per API §5:
  `data:{chunks:[{sequence,step,size_bytes,url}], next_cursor}` (+ mirrored `meta.next_cursor`); cursor is the
  plain sequence (`>= cursor`; `next_cursor = last+1` when more exist), limit default 100 / max 500; step filter
  by name; no matching rows → 404; cursor past end → empty `200` page. Signed URLs expire after
  `logs.signed_url_ttl` (300 s). No `DeploymentPolicy` exists yet — membership via binding only (policy with DF-026).

## 3. Build worker (as implemented)

- `src/log-stream.js` `LogStreamer`: per-(step, stream) buffers; UTF-8-safe slicing at ≤ 65536 bytes
  (`sliceByBytes` never splits a codepoint; `process.js` decodes pipe reads per stream with `StringDecoder`);
  sequences monotonic per deployment via attempt stride (`(attempt-1) × 1_000_000 + local`, overflow burns one
  sequence leaving a visible gap); redaction at emit with live `secretsFn()`; uploads queued on a promise chain
  with pending bytes capped at the 4 MiB buffer cap (excess shed + counted), retry transient only
  (`NETWORK_ERROR`/`REQUEST_TIMEOUT`/429/5xx; 1 + 2 attempts, 1 s/2 s/4 s backoff honoring `Retry-After`);
  422/409 drop without retry; lease loss disables further uploads; exhaustion drops + counts (never throws
  into the job); step-boundary flushes are deadline-bounded (15 s default).
- Runner: streamer created after `startJob` (disabled when the client lacks `uploadLog` — old fakes unaffected);
  composite `onOutput` (streamer + legacy redacted callback) threaded to clone/build/push and the `afterBuild`
  context; flushes after clone and build (before success reports), push flushed inside `pushAndComplete` before
  push-succeeded/`/complete`, best-effort flush on failure paths; `job_logs_dropped` summary logged at job end.
- Known limitation (documented in README + WORKER-CONTRACTS §9): a secret split exactly across a 64 KiB chunk
  boundary may evade pattern redaction on both sides; exact-value redaction lands with deploy jobs.

## 4. Verification (lead re-run after integration)

- PHP targeted (`JobLogUploadTest` + `DeploymentLogReadTest`): **16 passed**; workers+deployments+home suites:
  **280 passed (1926 assertions)**. Pint **316 files PASS**; PHPStan L8 clean; migration rollback → migrate OK.
- Worker: `node --test` **150 / 150** locally and under `node:22-alpine` (CI runtime).
- `git diff --check` clean. Full-suite caveat from DF-019 applies on this host's mount (pre-existing unrelated
  failures reproduce on clean HEAD); CI is authoritative.

## 5. Review + follow-ups

- Independent review round 1: **REQUEST CHANGES** (2 HIGH, 2 MEDIUM, LOWs) — fixed and re-verified:
  attempt-strided sequences (retry collisions), pending-byte queue cap + deadline-bounded flush (hang/OOM),
  `StringDecoder` pipe-boundary decoding, dedicated `worker-logs` limiter + `Retry-After` honoring, orphan
  cleanup on post-put failures, `dontFlash('content')`, retention clamp, sequence-burn on overflow, plus
  retention-partial-failure / limit-clamp / cross-attempt tests. Re-review verdict in PR thread.
  Lead doc reconciliations in this PR: `LOG_SEQUENCE_CONFLICT`
  added to ERROR-CODES; §9 duplicate is `204` (not `200`); §5 read envelope verbatim (404 cross-tenant per the
  binding rule, not the §5 paragraph's 403); DATA-MODEL org-column note.
- Next: DF-021 (full state machine, `deployment_events`, outbox `deployment.deploy_requested` — retro-fill note
  for deployments DF-019/020 left in `deploying`), log viewer UI in DF-027.
