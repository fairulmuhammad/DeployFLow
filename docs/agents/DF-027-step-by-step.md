# DF-027 — log viewer

Status: **implemented locally on `feat/DF-027-log-viewer` (off `main` @ `fda11b1`), PR pending.**
Plan: `docs/agents/M6-plan.md` Chunk 3.

## Delivered

- **Backend:** `GET /deployments/{deployment}/logs/content?sequence=<n>` (`deployments.logs.content`,
  `throttle:log-reads`, viewer+ via `DeploymentPolicy::view`, tenant-scoped binding → cross-tenant 404).
  Missing/invalid/negative sequence → 422; missing row or object → 404 (no oracle split); stored bytes verbatim
  with `Cache-Control: private, no-store`, content never logged. Signed-URL API (DF-020) unchanged; the index
  endpoint now also re-checks `view` policy for symmetry (lead harmonization).
- **Frontend:** `DeploymentLogViewer` on Deployments/Show — step filter, cursor pagination
  (100/page, load-more), per-chunk content via the proxy, follow mode (2 s polling while the deployment is
  non-terminal, pauses on terminal/unmount/filter change via generation guard), near-bottom auto-scroll,
  render caps (1000 chunks / ~2M chars with notice), per-chunk failure placeholders, empty/error states with retry.

## Verification

- PHP: `DeploymentLogReadTest` **19 passed** (proxy success/422s/404s/tenant/never-logged + prior suite).
- Frontend: `tsc --noEmit` + `npm run build` clean (no JS test runner in repo; behavior verified by code path).
- Independent review: see PR thread.

## Deferred

- SSE streaming (API §5 notes it as later; polling is the v1 follow mode).
- Log search/download-all affordances (not in DF-027 exit).
