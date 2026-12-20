# DF-026 — deployment history + detail + create/cancel endpoints

Status: **implemented locally on `feat/DF-026-history` (off `main` @ `410b1dc`), PR pending.**
Plan: `docs/agents/M6-plan.md` Chunk 1–2.

Read first: `docs/API.md` §5, `docs/UI-SPEC.md` §5.5/§5.6, `docs/STATE-MACHINES.md` §2 (status labels).

## Backend (as implemented)

- `DeploymentPolicy`: view/viewAny = `ReadDeployments` (viewer+), create (on Environment) + cancel =
  `TriggerDeployments` (developer+), via existing `OrganizationPolicy::check`; registered in `AppServiceProvider`.
  Cross-tenant remains 404 via scoped bindings.
- Routes: `GET /applications/{application}/deployments` (Inertia Deployments/Index, 20/page, status +
  environment filters, N+1-pinned ≤6 history queries), `POST /environments/{environment}/deployments`
  (202 JSON, `Idempotency-Replayed` on replay), `GET /deployments/{deployment}` (Inertia Deployments/Show:
  latest-attempt steps ordered per trigger, events timeline, active release, `can.cancel`/`can.rollback=false`),
  `POST /deployments/{deployment}/cancel` (202; succeeded → 409 `CANNOT_CANCEL_AFTER_ACTIVATION`).
- `commit_sha` is **required** (40-hex): `GitHubAppClient` has no branch-head resolution method — documented
  deviation in API §5, tracked for a follow-up. Rate limits per API §6 implemented (`deployment-create`
  10/min/environment, `deployment-cancel` 10/min/deployment) with a throttle test.
- No rollback route yet (DF-028); `GET /deployments/{deployment}/events` not added (events embedded in detail).

## Frontend (as implemented)

- `Deployments/Index`: filters (status/environment), table (status badge, short commit, branch, trigger,
  environment, actor, short digest, created/duration, failure code), pagination, row navigation.
- `Deployments/Show`: summary, failure banner, steps timeline, events timeline (metadata as `from → to` only),
  active-release chip, cancel with confirm, 2 s polling while non-terminal. Log viewer section intentionally
  absent (DF-027 next chunk).
- `DeployDialog` on Environments/Show: branch prefilled, commit SHA required (matches backend), per-open
  idempotency key, 202 → navigate to detail, inline 409/422/403 errors. JSON posts use fetch + CSRF token
  (codebase has no Inertia-JSON precedent for these session JSON endpoints; mirrors variables-page pattern).
- Shared `DeploymentStatusBadge` + `lib/deployments.ts` (STATE-MACHINES §2 labels).

## Verification

- PHP: `DeploymentHistoryTest` **19 passed** (pagination/filters/N+1, policy roles, cross-tenant 404s,
  store/replay/conflicts, cancel matrix, throttle); regressions green (see PR). Pint + PHPStan L8 clean.
- Frontend: `tsc --noEmit` + `npm run build` clean (no JS test runner in repo).
- Independent review: see PR thread.

## Follow-ups

- DF-027 log viewer section on Show (existing signed-URL API, cursor polling).
- DF-028 rollback endpoint + creation unblock.
- Branch-head resolution on `GitHubAppClient` to restore optional `commit_sha`.
