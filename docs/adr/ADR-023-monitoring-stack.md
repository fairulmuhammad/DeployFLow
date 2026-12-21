# ADR-023 — Monitoring stack: Prometheus + Grafana as opt-in infra

- **Status:** Proposed (owner ratification required before merge — DF-032 review HIGH)
- **Date:** 2026-12-21
- **Deciders:** project owner (pending)
- **Related:** DF-032, `docs/OPERATIONS.md` §1–§2, `docs/ARCHITECTURE.md` §Stack

## Context
M7 exit criteria require alerts firing in a staged drill and metric assertions. The control plane
exposes Prometheus text at `GET /metrics` (token-gated, fail-closed) computed at scrape time; no
Prometheus client library is used and no production Composer/npm dependency is added.

## Problem
May Prometheus and Grafana join the stack as infrastructure components, and under what exposure
model, without expanding the always-on attack surface?

## Decision
Adopt `prom/prometheus` and `grafana/grafana` as **opt-in** compose services in a separate override
file (`docker-compose.monitoring.yml`, `--profile monitoring`):

- Loopback-only host port bindings; not part of the default stack.
- Prometheus scrapes with a bearer token file (from `METRICS_TOKEN`, gitignored); the app serves
  `/metrics` only when enabled **and** a ≥16-char token is configured (401/404 otherwise).
- Grafana admin password is a required environment variable (no repo-known default); sign-up disabled.
- Alert rules (`infrastructure/monitoring/rules.yml`) transcribe `OPERATIONS.md` §2 verbatim;
  alerts without an exporter signal are documented gaps, never fake rules.

## Alternatives considered
| Option | Why rejected |
|---|---|
| Prometheus client library (new prod dep) | Requires a dependency decision for a ~150-line scrape-time exposition; operators keep one less moving part in the control plane. Revisit if cardinality grows. |
| Always-on monitoring in the default stack | Expands default attack surface (two more HTTP services) for a v1 single-host product. |
| Horizon UI only | No alerting, no PromQL retention, weak drill evidence. |
| Tokenless `/metrics` on the internal network | Review finding: `APP_ENV=local` ≠ loopback; the app port can be published beyond the host. |

## Consequences
Positive: staged drill executed (target `up` with bearer auth, rules loaded, dashboard provisioned);
alerts are reviewable files in-repo. Negative: two more images to patch/pin; dashboard p95 uses
instant-vector quantile over a sliding-window snapshot histogram (documented in service + dashboard).
Follow-up: secret-exposure and disk alert signals need exporters (tracked in `rules.yml` header).

## Security implications
Scrape credentials exist only as a gitignored token file + env; Grafana has no default credential and
no sign-up; metrics labels are bounded enums + per-worker names (never tenant/user/deployment ids).
