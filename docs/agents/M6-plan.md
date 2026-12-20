# M6 — Visibility & recovery (execution plan)

Status: **complete** (DF-026 #30, DF-027 #31, DF-028 #32, DF-029 #33, docs sweep after). M5 complete
(#24–#28 merged, docs #29). This note is the durable chunk plan (`breaking-down-tasks` skill): one DF per
PR, each chunk verified before moving on. M7 is next.

## Goal / exit (ROADMAP)
A failed deployment is diagnosable from logs alone; rollback restores the previous digest without a rebuild
and passes the health gate; FT-16/17 pass; audit records exist for both.

## Chunk list (ordered, one PR each)

### Chunk 1 — DF-026 backend (history API + create/cancel endpoints)
- Objective: paginated/filterable deployment history, detail (steps+timeline), create (202 + idempotency
  replay header), cancel (202) behind a new `DeploymentPolicy`.
- Files: `app/Domain/Deployments/{Policies,Actions}`, controllers, `routes/organizations.php`, tests.
- Verification: targeted Pest (policy × role, cross-tenant 404, filters, N+1 query-count assertion, replay).
- Docs: API §5 implemented notes (commit_sha resolution deviation if any), DF-026 handoff.

### Chunk 2 — DF-026 frontend (history + detail pages)
- Objective: `Deployments/Index` (under application) + `Deployments/Show` (summary, steps timeline, events,
  cancel action, 2 s polling while non-terminal) per UI-SPEC §5.5/§5.6.
- Files: `resources/js/Pages/Deployments/*`, deploy dialog on Environments/Show, nav links.
- Verification: `tsc --noEmit` + `npm run build`; feature tests for Inertia props.

### Chunk 3 — DF-027 log viewer (frontend, backend API exists since DF-020)
- Objective: log section on deployment detail: cursor pagination, step filter, follow polling; signed-URL
  fetches client-side. SEC-13 (viewer never renders secret values beyond stored redacted content — server-side
  redaction already landed in DF-020; test tenant denial on the API remains).
- Verification: tsc/build; component-level behavior via manual check + existing API tests.

### Chunk 4 — DF-028 rollback (backend + agent verification)
- Objective: `POST /deployments/{deployment}/rollback` (developer+, target validation, default = most recent
  inactive release), unblock `rollback` creation in `CreateDeployment`, rollback job payload builder
  (image = target release, previous = current active), `HandleDeploymentQueued` rollback branch.
  No rebuild: assert no build job; deploy job digest == target digest.
- Verification: FT-16/17-style feature tests (rollback completes via existing complete path with factory jobs;
  agent steps unchanged), audit assertion.

### Chunk 5 — DF-029 notifications (backend + mini frontend)
- Objective: `notifications` table per DATA-MODEL §9, dedupe per (user,type,deployment_id), created on
  deployment failure (single funnel), list + mark-read endpoints, bell badge in layout.
- Verification: one-notification-per-failure tests, dedupe on replays, read-state tests, tenant scoping.

## Constraints (unchanged)
Invariants I-1…I-14; no new prod deps; controllers thin (actions+policies); docs updated in the same PR;
stop-and-ask list in `AGENTS.md` §3 (incl. SECURITY.md/ADR touches). Rollback creation rejection (DF-021)
lifts only in Chunk 4.

## Stop condition
Each chunk: targeted tests green + Pint/PHPStan (PHP) or tsc/build (FE) → reviewer → PR → CI green → merge.
If a chunk fails twice with the same approach, change approach or stop and report.
