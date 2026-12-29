# UI polish pass (branch `chore/ui-polish`)

Status: **implementation complete, uncommitted handoff → PR** (2026-12-29).
Scope: frontend-only pass across the Inertia/React/TypeScript console. No backend, controller, route, migration, or
test changes; no new npm dependencies. Contract followed: `docs/UI-SPEC.md`, `docs/GLOSSARY.md`, `docs/ERROR-CODES.md`,
`AGENTS.md`.

## What shipped

- **Tokens and CSS** (`resources/css/app.css`): added `--color-danger-contrast` and the stacked-card table styles used
  below 768 px; all new page/component code uses semantic utilities only (no raw hex outside `app.css`).
- **Shell** (`resources/js/Layouts/AppLayout.tsx`, `AuthLayout.tsx`): sidebar collapses into a focus-trapped drawer below
  1024 px and closes automatically when the viewport reaches desktop (`matchMedia`); flash status/error alerts; toast
  live region (`role="status"`, auto-dismiss after 6 s, dismiss button) fed by `resources/js/lib/toast.ts`; skip link
  and landmarks; notification bell unread count.
- **Shared components** (new in `resources/js/Components/`): `Button`, `CodeBlock`, `CopyButton`, `CopyField`,
  `DangerDialog`, `Dialog`, `EmptyState`, `Icon`, `PageHeader`, `SelectInput`, `Skeleton`, `StatusBadge`, `Timeline`;
  reworked `Alert`, `DataTable`, `FormField`, `PrimaryButton`, `TextInput`.
  - `DangerDialog` replaces every `window.confirm` and keeps typed-phrase confirmation for destructive actions.
  - `DeploymentStatusBadge` requires `kind: 'deployment' | 'step' | 'release'`; deployments show `succeeded` as
    "Deployed" per `docs/STATE-MACHINES.md` §2.
  - Every data `<td>` carries `data-label` so mobile stacked cards show labels; empty-state cells are hidden by CSS.
- **Helpers** (new in `resources/js/lib/`): `dates.ts` (relative + absolute + short date), `deployments.ts`
  (labels, SHA/digest helpers, terminal-status check, duration formatting), `failureActions.ts` (code → next-step copy
  for all 30 `ERROR-CODES.md` §2 worker failure codes), `jsonPost.ts` (JSON fetch with CSRF header, request ID parsing
  from `meta.request_id`, `errorWithRequestId`, XSRF fallback), `toast.ts`, `ui.ts`, `useFocusTrap.ts`.
- **Pages**: all 19 Inertia pages under `resources/js/Pages/**` restyled on the shared components; `resources/js/types/index.ts`
  extended with the new local prop types; `resources/views/app.blade.php` updated for the font/meta setup.
  - `DeployDialog`: 40-char lowercase hex SHA validated client-side before submit, idempotency key per open,
    409 `DEPLOYMENT_ALREADY_RUNNING` links the running deployment, 2xx shows a "Deployment queued" toast then navigates.
  - `RollbackDialog`: same request-ID/403-copy treatment and "Rollback queued" toast.
  - `DeploymentLogViewer`: initial skeleton, follow checkbox disabled/reflects state when polling is unavailable, single
    polite live region announcing follow-mode changes, 403 role copy, request IDs on errors.
  - `Applications/Index` and `Applications/Show`: Archive/Restore gated on owner/admin, Restore only when archived and
    the repository is available, pending state and error surfacing, prerequisite copy in empty/unavailable states.
  - `Organizations/Show`: ownership transfer confirms in a dialog with a client empty-selection guard; member role
    errors rendered inline with `aria-invalid`; relative dates with absolute tooltips. `Organizations/Index` resets the
    create form only on success (input preserved on validation errors). `Organizations/Members` shows a static badge for
    owners/non-managers instead of an invalid select.

## Review findings resolved

Independent reviewer verdict: REQUEST CHANGES (2 HIGH, 8 MEDIUM, 9 LOW). Resolved by the lead, reverified with tsc,
build, and live browser QA (no second review pass was run):

- HIGH-1 `Organizations/Members` owner/non-manager role select.
- HIGH-2 / MEDIUM-1 Applications role gating and restore availability/pending/error handling.
- MEDIUM-2 drawer closing on desktop breakpoint.
- MEDIUM-3 context-aware deployment vs step/release badge labels.
- MEDIUM-4 transfer-ownership confirmation + empty guard.
- MEDIUM-5 organization create reset on success only.
- MEDIUM-6 request IDs appended to API error messages; 403 copy names the role/membership needed.
- MEDIUM-7 explicit SHA validation in the deploy dialog.
- MEDIUM-8 log viewer follow state/announcements, skeleton, single alert region.
- LOW-1 StatusBadge alias keys removed; CSRF fallback sends the raw XSRF cookie in `X-XSRF-TOKEN`.
- LOW-6/LOW-7 role error display and relative+absolute dates.
- Deferred low-severity items are listed as homework below.

## Verification evidence (local, 2026-12-29)

- `node node_modules/typescript/bin/tsc --noEmit` → exit 0.
- `docker run --rm -v "${PWD}:/app" -w /app node:22-alpine sh -lc "node node_modules/vite/bin/vite.js build"` → built
  successfully; `public/build` regenerated (gitignored).
- `git diff --check` → exit 0.
- Greps clean for `window.confirm`, `window.alert`, `@ts-ignore`, `@ts-expect-error`, `console.log`, `any`, raw hex in
  Pages/Layouts/Components, and legacy `text-white`/`slate` classes.
- `failureActions.ts` maps 30/30 failure codes from `docs/ERROR-CODES.md` §2.
- Live Playwright QA against the local stack (`http://localhost:8000`, demo user `demo@deployflow.test`):
  organizations index/show, members, org validation preserves input, deploy dialog client validation, applications
  index, failed-deployment detail (failure code + "What to do", disabled follow with announced status, logs empty
  state), plus the earlier full-pass sweep of environments/variables/deployments/rollback/repositories/notifications/
  profile/home/login/logout. QA cleanup removed the accidental test organization created during form testing.
- Not run: Pest/PHPStan/Pint (no PHP changes). The frontend unit-test runner is not configured yet (see Homework 4).

## Homework (deferred, with instructions)

These are the gaps that remain against `docs/UI-SPEC.md` or that need backend/dependency approval. Do them in follow-up
PRs; do not fold backend changes into the UI polish PR.

### 1. Deploy dialog: active release + resolved branch head (UI-SPEC §5.5)

**Why deferred:** `Environments/Show` does not receive the active release or a branch-head resolution endpoint, and the
spec's "resolved branch head" requires a GitHub API call or a new internal endpoint + contract doc.

**Steps:**
1. Read `app/Http/Controllers/EnvironmentController.php@show` (or equivalent) and the environment page props; add
   `active_release: { id, image_digest, activated_at } | null` and `branch_head: { sha, branch } | null` (or a small
   endpoint if branch-head must be fetched lazily). Use existing `Release`/`Environment` relations and the GitHub client
   adapter; keep tenant scoping and authorization unchanged.
2. If you add an endpoint: update `docs/API.md` (table + response + error codes) and `routes/` in the same PR, per
   `AGENTS.md` I-14; add feature tests for 200, 403, 404 cross-tenant, and invalid environment.
3. Update the env types in `resources/js/types/index.ts` and `DeployDialog` props in
   `resources/js/Pages/Environments/Show.tsx`; render the active release digest/activation time and the branch head
   (read-only) above the editable commit SHA. Keep the 40-char validation, idempotency key per open, 409 link, and
   toast behavior unchanged.
4. Verify: backend tests for the new props/endpoint, `tsc --noEmit`, Vite build, and a live/browser check of the dialog
   with active and empty release states. Update `docs/UI-SPEC.md` only if the contract changes.

### 2. Shared `DataTable`: sort, pagination controls, and loading skeleton (UI-SPEC §3, §6)

**Why deferred:** current pages are server-rendered Inertia lists (some paginated server-side, others full lists); no
list endpoint exposes sort/loading state to drive these controls yet, and adding fake client-side sorting/pagination
would violate "server data arrives as Inertia props".

**Steps:**
1. Audit each page that uses `DataTable` (`rg -n "<DataTable" resources/js/Pages`) and the matching controller/props to
   see which lists already have server-side `page`/`per_page` (deployments, events) and which are full lists.
2. Extend `DataTable` with **optional** props: `sort?: { key: string; direction: 'asc' | 'desc' }`,
   `onSort?: (key: string) => void`, pagination `links`/`prev`/`next` metadata, and `loading?: boolean` rendering
   `SkeletonText` rows with `aria-busy`. Keep current call sites unchanged when props are omitted.
3. Wire server-backed controls only where the backend already exposes them (Inertia paginator links or query params
   already accepted by the controller). For pages without backend sort/pagination, leave controls out rather than
   faking them; note the remaining pages as a backend follow-up with the exact controller/props change needed.
4. Verify: `tsc --noEmit`, Vite build, keyboard/screen-reader check of sort buttons (`aria-sort`) and pagination, and a
   browser check on desktop + <768 px stacked cards showing the current page. Add `sort`/`page` query handling tests in
   Pest only where backend params change.

### 3. Log viewer: download logs (UI-SPEC §3)

**Why deferred:** UI download needs to respect the same-origin content proxy and render caps; it should not bypass
tenant checks or signed-URL handling.

**Steps:**
1. Implement a "Download logs" button in `resources/js/Components/DeploymentLogViewer.tsx` (only after logs load
   successfully; disabled while loading/capped until handled).
2. Fetch all chunks through the existing same-origin content proxy (`GET /deployments/{id}/logs` then
   `/logs/content?sequence=<n>`; reuse `parseLogPage`, `next_cursor`, and the existing per-chunk error handling) with a
   hard page/chunk cap and a progress/disabled state; never use raw signed URLs cross-origin (CORS) and never
   include env values. Save the joined text as `deployment-<short-sha>.log` using a `Blob` download; announce success
   or failure via the existing `role="status"` live region and include `request_id` on failure per §6.
3. If a cursor cannot be followed due to the cap, show the existing cap copy instead of silently truncating the file.
4. Add pure helpers to `resources/js/lib/logViewer.ts` for filename/assembly and cover them under Homework 4. Verify:
   `tsc --noEmit`, Vite build, browser check on a deployment with logs and on a 404/empty-log deployment (button hidden
   or disabled, no request storm).

### 4. Frontend unit tests for pure helpers (requires dependency approval)

**Why deferred:** `AGENTS.md` §3 requires approval before adding a dev dependency. The frontend currently has no test
runner; logic-heavy helpers are untested.

**Steps:**
1. Ask the owner to approve adding **Vitest** (dev-only; no jsdom needed for pure helpers; add a `test` script and a
   CI `frontend-test` job running `npm test`). Record the approval/stack note in `docs/ARCHITECTURE.md` §Stack if
   required.
2. Write focused unit tests for:
   - `resources/js/lib/logViewer.ts`: `parseLogPage` valid/malformed, chunk append/dedupe, cursor derivation, render
     caps (`MAX_RENDERED_CHUNKS`, `MAX_RENDERED_CHARS`), overlap handling.
   - `resources/js/lib/jsonPost.ts`: `apiErrorInfo` (nested/flat error envelopes, `meta.request_id` fallback, field
     errors, `deploymentId`), `createdId`, `errorWithRequestId`.
   - `resources/js/lib/dates.ts`: invalid/null/date boundaries, relative + absolute formatting.
   - `resources/js/lib/deployments.ts`: status labels including `succeeded → Deployed`, terminal statuses, SHA/digest
     shortening, duration formatting.
   - `resources/js/lib/failureActions.ts`: every `WorkerFailureCode` in `app/Domain/Workers/Enums/WorkerFailureCode.php`
     has a mapping and matches `docs/ERROR-CODES.md` §2 (30 codes).
3. Verify: `npm test` passes in Docker/CI; `tsc --noEmit` and Vite build still pass.

### 5. Smaller known limitations (no blocker)

- Toast channel is single-slot: a newer `showToast()` replaces the current one and auto-dismisses after 6 s. If two
  quick actions need stacking, extend `resources/js/lib/toast.ts` + `AppLayout.tsx` and cover with unit tests.
- `Applications/Index` and `Applications/Show` restore errors rely on server validation `onError` plus the shared
  flash `error` path (`RepositoryUnavailable`/`ApplicationArchived` return `back()->with('error')` for Inertia XHR);
  live-test the flash-only failure path when a repository is unavailable and confirm no duplicate alert appears.
- `resources/js` components remain manually tested only; all visual checks are documented in this file and should be
  redone after any shared-component change at 375 px, 768 px, and 1280 px.
