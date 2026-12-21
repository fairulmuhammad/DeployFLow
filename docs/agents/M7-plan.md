# M7 — Security & reliability (execution plan)

Status: **complete locally** (DF-030 `e11fe30`, DF-031 `b6c32de`, DF-032 `16810cf`,
DF-033 `b885e7a`, stacked; PRs pending GitHub connectivity — proxy 503 throughout).
M6 complete (#30–#34 merged; `main` @ `81167cb` + local
`chore/smoke-fixes-docs` @ `c776407` Flysystem-S3 fix, pushed, not yet on `main`).
This note is the durable chunk plan (`breaking-down-tasks` skill): one DF per PR,
each chunk verified before moving on. Inventories (3 read-only agents, 2026-12-21)
mapped every SEC/FT case to code+test evidence; summaries below are from those.

## Goal / exit (ROADMAP + TASKS + `docs/agents/M7.md`)

- SEC-01…20 and FT-01…20 green (automated, or documented scripted evidence).
- Alerts fire in a staged drill (documented output).
- Build-isolation limitations documented and accepted.
- No critical image/dependency findings without an accepted-risk ADR.

## Inventory verdicts (evidence-backed, 2026-12-21)

**DF-030 idempotency:** mechanisms exist everywhere; tests are sequential-only.
Real defects/gaps: (1) **BUG** controller accepts `Idempotency-Key` ≤255 chars,
column is `varchar(128)` → 129–255-char key 500s on first create; (2) no stored
`request_hash` (ADR-016 promises one) — field-equality guard substitutes, and
`triggered_by`/`source_event_id` are unpinned; (3) `HandleDeploymentQueued`
redelivery with null `outboxId` misses dedupe (relay always passes it, so latent);
(4) FT-19 crash-between-dispatch-and-mark never injected; (5) FT-20/SEC-08 race
paths (env-row lock, unique-index catch) never exercised concurrently.
Webhook dedupe (SEC-06), worker `/complete`+`/start`+`/fail` replay: covered.

**DF-031 failure injection:** FT tally **8 covered / 12 partial / 0 missing**.
Partials are unasserted clauses, not missing mechanisms: previous-release-intact
(FT-04/08/15/16), Traefik-untouched on health fail (FT-09), workspace-removed on
the timeout path itself (FT-05), chained agent-retry→CP-replay (FT-12), integrated
cancel arc (FT-14). Spec/product gaps: FT-02 expects an audit entry — `FailJob`
writes none and `AuditAction` has no `deployment.failed` case; FT-18 (DB down
during callback) is weakest — build-worker step/fail/complete callbacks have **no
retry wrapper** (agent has one), no DB-down injection exists; FT-16 expects 422,
implemented tenant-safe contract is 404/409 (doc reconciliation needed).

**DF-032 observability:** near-greenfield. PHP logs are plain text (no
JsonFormatter), `request_id` is generated but never bound to the logger, only 2
`Log::` sites in `app/`; compose forces `LOG_CHANNEL=stack` (file) overriding the
prod image's `stderr`. Worker logs are JSON but `deployment_id` absent,
`worker_id` sporadic (`base`/`child()` unused). No `/metrics` endpoint,
`METRICS_ENABLED` is dead config, `horizon:snapshot` never scheduled, no
`infrastructure/monitoring/`. All metric source data exists in Postgres.
Audit gaps (split to DF-033): application/environment changes unaudited,
`DeploymentCancellationRequested` enum has no caller, login + worker
registration/revocation platform audit missing (recorder requires an org).

## Chunk list (ordered, one PR each)

### Chunk 0 — this plan + branch base decision
- Objective: durable plan; decide M7 branch base (`main` vs including `c776407`).
- Verification: `git diff --check` (docs-only).

### Chunk 1 — DF-030 idempotency suite
- Objective: SEC-08/09 + FT-13/19/20 proven under replay, crash, and real
  concurrency; fix the key-length bug and pin request identity per ADR-016.
- Preconditions: container test path works (`docker compose exec -T app php artisan test`);
  `pcntl_fork` available in the PHP 8.4 image (verified) for parallel-process tests.
- Files/touches: `app/Http/Controllers/DeploymentController.php` (key ≤128),
  additive migration `deployments.request_hash` (nullable, expand-only per I-13),
  `app/Domain/Deployments/Actions/CreateDeployment.php` (store hash; replay
  compares hash when present, field-equality fallback for legacy rows),
  `app/Jobs/HandleDeploymentQueued.php` (null-outboxId dedupe guard),
  new `tests/Feature/Deployments/DeploymentIdempotencyTest.php` (the file
  `SECURITY.md` §16 already names) + additions to `DeploymentOutboxTest.php`.
- Action: hash = sha256 over canonical {org, env, commit, branch, trigger_type,
  rollback target/digest} stored same-tx; mismatch → 409 `IDEMPOTENCY_KEY_REUSED`.
  Tests: same-key/different-env allowed (scope), replay-after-progress returns
  current status, hash-mismatch 409 incl. different-user attempt,
  key-length 128 ok / 129 → 422, cancel-consumer redelivery, Queued null-outboxId
  redelivery, FT-19 throwing-dispatcher crash → relay again → exactly one side
  effect, FT-20 + same-key race via `pcntl_fork` children (each reconnects its
  own PDO; assert exactly one winner + one 409).
- Verification: targeted Pest (idempotency + outbox + workers regression subset),
  Pint, PHPStan L8, migration fresh→rollback→migrate.
- Docs update: `docs/TESTING.md` §6/§7 rows SEC-08/09 FT-13/19/20 → test paths;
  DF-030 handoff. (ADR-016 already describes hash semantics — no ADR edit.)
- Stop if: fork-based concurrency proves flaky in CI twice → fall back to
  two-PDO lock-blocking test (held `FOR UPDATE` + `statement_timeout`), documented.

### Chunk 2 — DF-031 failure-injection closure (FT-01…20)
- Objective: every FT row has a passing automated test asserting final deployment
  state, release state, and no orphans (`TESTING.md` §7 preamble) — in
  `tests/FailureInjection/` where a chain spans layers.
- Preconditions: Chunk 1 merged (FT-13/19/20 evidence reused, not duplicated).
- Files/touches: `tests/FailureInjection/*` (new), worker suites
  (`workers/build-worker/test/*`, `workers/deployment-agent/test/*`),
  `app/Domain/Workers/Enums/AuditAction.php` + `FailJob.php` (FT-02
  `deployment.failed` audit, keys/ids only) **or** TESTING.md amendment —
  see decision; build-worker runner retry wrapper for transient callback
  failures (FT-18, mirroring agent predicate: network/5xx, bounded);
  extract `workerWithCredential()` from `WorkerHeartbeatTest.php` to
  `tests/Support/` for reuse.
- Action per partial: FT-02 audit assertion (or doc-reconcile), FT-04 seed active
  Release → build fail → byte-identical release + logs retrievable, FT-05 single
  timeout test (killed + `BUILD_TIMEOUT` + workspace gone), FT-08 create-fail
  with previous blue seeded, FT-09 health-fail asserts Traefik file unchanged +
  previous intact, FT-12 chain agent 500-retry → CP replay → exactly one release,
  FT-14 integrated cancel (HTTP cancel → heartbeat → abort → `/fail CANCELLED` →
  `cancelled` + workspace gone), FT-15/16 release-unchanged assertions,
  FT-18 DB-down injection (throwing connection/dispatcher on CP callbacks →
  worker retries → idempotent success).
- Verification: targeted Pest + both Node suites (`node --test`, Node 22 in CI),
  Pint/PHPStan, `tsc` untouched.
- Docs update: `TESTING.md` §7 matrix → per-row test paths + FT-16 expected-result
  reconciliation (422 → tenant-safe 404/409); DF-031 handoff.
- Stop if: FT-18 retry wrapper needs contract change → stop, amend
  `WORKER-CONTRACTS.md` in-chunk per I-14 instead of improvising.

### Chunk 3 — DF-032 observability
- Objective: structured JSON logs with correlation, scrape-time metrics,
  OPERATIONS §2 alert rules on disk; metric assertions in tests.
- Preconditions: Chunk 2 merged. **Decisions needed:** `/metrics` exposure
  (token vs network-only) and Prometheus/Grafana stack components (ADR note).
- Files/touches: `config/logging.php` (JsonFormatter on `stderr` + request-id
  Monolog processor), `docker-compose.yml` (`LOG_CHANNEL` default → `stderr`),
  `app/Domain/Observability/*` (metrics reader + controller; ARCHITECTURE map
  already reserves this module), `config/deployflow.php` (`metrics.enabled`
  reading the existing dead `METRICS_ENABLED`), `routes/console.php`
  (`horizon:snapshot` schedule), `LongWaitDetected` listener → structured
  warning, worker `logger.js` usage (`base:{worker_id}` + `child({job_id,
  deployment_id})` in both runners), `infrastructure/monitoring/`
  (Prometheus rules transcribing OPERATIONS §2 + scrape config; Grafana
  provisioning/dashboard JSON if stack decision approves),
  `tests/Feature/Observability/MetricsEndpointTest.php` + log-context test.
- Action: metrics computed at scrape time from Postgres/Redis (no new tables,
  no prod deps): queue depth by queue, outbox pending + oldest age, failed jobs,
  deployments by status, duration histogram buckets, registry failures by code
  (bounded labels only — never org/user/deployment), worker heartbeat age.
  Hand-rolled Prometheus text exposition (~100 lines) unless ADR approves client lib.
- Verification: targeted Pest (metrics values, labels, disabled→404, log context
  carries `request_id`), worker Node suites, `promtool check rules` if available
  (optional), Pint/PHPStan.
- Docs update: `OPERATIONS.md` §1/§2 → implemented signals + rule file paths;
  `CONFIGURATION.md` `METRICS_ENABLED` (already documented — now true);
  DF-032 handoff with staged-alert-drill output.
- Stop if: exposure decision unresolved → ship logs+metrics endpoint behind
  agreed gate only; alert files can land as rules without live Prometheus.

### Chunk 4 — DF-033 security review sweep
- Objective: SEC-01…20 evidence table with real test paths; close audit gaps;
  compose-surface test (I-1); container/dependency findings dispositioned.
- Preconditions: Chunks 1–3 merged.
- Files/touches: audit recorder calls in `Applications`/`Environments` actions +
  `CancelDeployment.php` (existing enum, no caller), recorder org-nullable
  signature for platform events (login, worker registration) — touches
  `SECURITY.md` §14 semantics → confirm with owner first (AGENTS.md §3),
  `tests/Security/ContainerSurfaceTest.php` (new, named in `SECURITY.md` §16),
  `SECURITY.md` §16 test-path corrections, security-review checklist doc.
- Verification: full Pest Security + AuthorizationMatrix, Trivy/audit outputs
  recorded (CI already gates), Pint/PHPStan.
- Docs update: `SECURITY.md` §16 paths, `TESTING.md` §6 matrix → paths,
  DF-033 handoff (checklist signed in PR body).
- Stop if: any SEC row has no test and no safe fix within chunk → record as
  accepted-risk ADR candidate for owner, do not weaken the row.

### Chunk 5 — M7 docs sweep (PR after Chunk 4)
- ROADMAP/TASKS/AGENTS §11/homepage mark M7 complete (DF-030…033), following
  the proven #34 pattern. Docs-only verification: `git diff --check` + tsc if
  homepage copy changes.

## Constraints (unchanged)

Invariants I-1…I-14; no new production dependencies without ADR (AGENTS.md §3/§5);
controllers thin; migrations expand→migrate→contract (I-13); docs updated in the
same PR (I-14); never weaken/skip a security test; no `docs/SECURITY.md`/`docs/adr/`
edits without owner approval (Chunk 4 recorder change flagged accordingly).

## Stop condition

Each chunk: targeted tests green + Pint/PHPStan (PHP) or Node suites (workers) →
reviewer → PR → CI green → merge. One chunk per PR, sequential (DF-031 harness
reuses DF-030 evidence; DF-033 audit work reuses DF-032 log context). If a chunk
fails twice with the same approach, change approach or stop and report.

## Decisions (owner-unavailable 2026-12-21; recommended defaults assumed, flagged for review)

1. Branch base: **off current HEAD** (`c776407` S3 fix included).
2. FT-02: **add `deployment.failed` audit** in Chunk 2 (FailJob funnel).
3. DF-032: **token-gated `/metrics`** (bearer when `METRICS_TOKEN` set; enabled
   without token only in `local`) + Prometheus/Grafana profile-gated files.
   No ADR file created unilaterally — ratification flagged in DF-032 handoff.
