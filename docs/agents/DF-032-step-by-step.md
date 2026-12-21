# DF-032 — Observability (M7 Chunk 3)

Status: **implemented locally on `feat/DF-032-observability` (stacked on DF-031), PR pending.**
Plan: `docs/agents/M7-plan.md` Chunk 3. Exposure/stack decisions were assumed (owner unreachable
non-interactively): token-gated `/metrics`, Prometheus/Grafana profile-gated; **no ADR file created**
— ratification of the two new infra images is flagged for the owner at PR time.

## Delivered

- **JSON application logs (PHP):** `stderr` channel now uses Monolog `JsonFormatter` (no new deps);
  compose defaults `LOG_CHANNEL=stderr` (was `stack`/file, contradicting the prod image). Verified
  live: one JSON object per line on stderr.
- **Correlation:** `AssignRequestId` binds `request_id` via `Log::withContext` — every HTTP-path log
  line (incl. worker callbacks) carries it (test: inbound id preserved; generated id == response
  header). Queue/console paths have no request context (noted limitation); the two existing app log
  sites already carry structured fields.
- **Worker logs:** both CLIs bind `base: {worker_id, worker_type}`; both runners bind a per-job
  child `{job_id, deployment_id}`. Tests assert `job_failed` lines carry both ids in each worker
  (real logger capture, not the fake-child stub).
- **Metrics endpoint `GET /metrics`** (`App\Domain\Observability\MetricsService`, scrape-time from
  Postgres/Redis, no new tables/deps): deployments by status, failures by code, registry-leg subset;
  duration histogram (60s…7200s buckets, 30d window, capped 5000 rows); per-worker heartbeat age;
  outbox pending count + oldest age; `failed_jobs` count; Redis queue depth per Horizon-configured
  queue. Labels are bounded enums only (never org/user/deployment). Each section is best-effort
  (class-only warning, series omitted) so a broken source never fails the scrape.
  Gate: 404 unless `METRICS_ENABLED`; Bearer `METRICS_TOKEN` required when set (401); enabled
  without token serves only in `local` (fail-closed). Tests assert exact seeded values for every
  series + all three gate branches.
- **Horizon:** `horizon:snapshot` scheduled every 5 minutes; `LongWaitDetected` → structured
  `horizon.long_wait_detected` warning (connection/queue/wait_seconds), test-asserted.
- **Monitoring stack (profile-gated):** `infrastructure/monitoring/prometheus.yml` (scrape
  `app:8000/metrics`), `rules.yml` (9 of 11 OPERATIONS §2 alerts as live rules; secret-exposure
  and disk documented as signal-less gaps, no fake rules), Grafana provisioning + 6-panel
  `DeployFlow Overview` dashboard JSON, `prometheus`/`grafana` services under
  `--profile monitoring` (loopback ports only, dev-default Grafana password env-overridable).
  `MonitoringFilesTest` pins alert names/series wiring.
- **Staged drill executed (2026-12-21, this Windows host):** profile up → Prometheus healthy,
  target `app:8000` health `up` (lastError empty, scrape 0.17s), all 9 rules loaded `health: ok`
  via `/api/v1/rules`, Grafana 12.1.0 healthy and `deployflow-overview` dashboard provisioned
  (found via `/api/search`). Live `/metrics` served real series from the dev DB pre-drill.
  Known transient: `DeployFlowDatabaseUnavailable` (absent()) goes pending at cold start until
  first scrape — expected. **Dashboard screenshots: deferred to PR time** (profile is one command:
  `docker compose --profile monitoring up -d grafana prometheus`, Grafana on 127.0.0.1:3001).

## Verification

- PHP: `tests/Feature/Observability` **15 passed** (71 assertions) + full Deployments/Workers/FailureInjection/Security regression **314 passed** — exact metric values, gate
  branches, log context, long-wait warning, monitoring-file wiring. Full regression at chunk gate.
- Node: both worker suites re-run (logger/runner changes).
- Compose: `docker compose config` valid with and without `--profile monitoring`.
- Live probes: stderr JSON line observed; `/metrics` 200 with real series; drill outputs above.

## Not implemented / deferred

- ADR-023 (Prometheus/Grafana + token model) is **Proposed** — owner must Accept it (or drop the
  monitoring profile) before merge; it was not marked Accepted unilaterally.
- Secret-exposure and disk alert signals (need log/host exporters) — documented gaps in `rules.yml`.
- `/healthz` depth (queue/outbox/worker probes): unchanged by design (readiness semantics);
  metrics + alerts cover these signals instead.
- Audit gaps (login/platform events, worker actor_type) → DF-033 chunk per plan.
- HTTP 5xx/latency metrics: Traefik/app instrumentation is a follow-up; `up()` + series-absence
  alerts cover availability for v1.

## Review resolutions (independent reviewer, REQUEST CHANGES → addressed)

- **HIGH tokenless-by-default:** the `local` exemption is gone — `/metrics` now always requires a
  ≥16-char Bearer token (404 when disabled/missing/short, 401 on mismatch), compose defaults
  `METRICS_ENABLED=false`, throttled 60/min/IP, and the route sits outside
  session/CSRF/Inertia/tenant middleware. Re-drilled live: 401 unauthenticated, 200 with bearer,
  Prometheus target `up` via bearer token file.
- **HIGH ADR:** `docs/adr/ADR-023-monitoring-stack.md` added as **Proposed** (owner ratification
  required before merge; accept it or drop the monitoring profile). No ADR was marked Accepted
  unilaterally.
- **HIGH histogram semantics:** `_total` series are now declared `counter` (cumulative over
  append-only tables); the dashboard p95 uses instant-vector `histogram_quantile` (the series is a
  sliding-window snapshot — `rate()` on it was meaningless). Service docblock states both.
- MEDIUM: log context is cleared in `AssignRequestId::terminate()` (duck-typed terminable; runs
  after exception rendering, so error logs keep context while later work in long-running runtimes
  cannot inherit a stale id) + unit test. Empty-DB sentinel series (`status="none" 0`) makes
  `absent()` mean "scrape failing", not "fresh install". Durations computed in SQL
  (`extract(epoch …)`) behind a new `finished_at` index migration. Queue discovery also handles
  string-form queues. Section isolation proven by a savepoint table-rename test; queue-depth value
  asserted; gate tests split per-case (no sticky headers); CLI `base` binding test-asserted in both
  workers; agent `job_run_finished` now carries `deployment_id` (build-worker's was already inside
  the child-bound `runJob`).
- Infra hardening from review: monitoring services moved to `docker-compose.monitoring.yml`
  (required-var interpolation broke plain `docker compose config` when inline — verified both
  files validate); Grafana password is required (no default); Prometheus bearer token file is
  gitignored and actually mounted. Drill discovery: explicit `-f` lists drop the auto-loaded
  `docker-compose.override.yml` bind mount (app ran stale image code) — the documented drill
  command includes the override only implicitly via the default file set for `app`; monitoring
  services don't need it.

## Known issues

- `docker compose --profile monitoring down` stops the WHOLE project (compose semantics), not just
  the profile — use `docker compose -f docker-compose.yml -f docker-compose.monitoring.yml --profile monitoring stop prometheus grafana`.
- Existing Grafana volumes from pre-`uid` provisioning fail with "data source not found" until the
  `grafana-data` volume is reset (documented in OPERATIONS.md).
- Histogram window is last-30d/first-5000-finished-rows; long-lived busy control planes will want
  a wider sample or native histogram later (documented in service docblock).
