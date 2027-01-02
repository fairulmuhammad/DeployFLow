# v1 closeout - Phase 0 execution plan

Status: **accepted by owner 2026-12-29; implementation starts 2026-12-30. DF-035 implemented locally on
`feat/DF-035-push-auto-deploy` (pending PR/merge) — see `DF-035-step-by-step.md`; DF-036 is next.**
Scope: finish v1 before any post-v1 feature: close the one missing P0 requirement (FR-009), give new users a
proper public homepage and an authenticated dashboard, finish the remaining UI-contract gaps, and complete the
owner-blocked DF-034 acceptance.
Contract: `docs/POST-V1.md` §4 Phase 0, `docs/TASKS.md` DF-035…DF-039, `docs/PRD.md`, `docs/UI-SPEC.md`,
`docs/API.md`, `docs/TESTING.md`, `AGENTS.md`. Invariants I-1…I-14 still apply.

## Definition of v1 complete

- [x] FR-009 automated behavior (DF-035, pending merge): a verified, deduplicated push webhook creates exactly one
      deployment per matching auto-deploy environment; duplicate delivery never creates a second one (covered by
      `tests/Feature/GitHub/PushAutoDeployTest.php`, 19 cases).
- [ ] FR-009 live evidence: the DF-034 duplicate-webhook rehearsal passes on a reachable URL (owner-blocked).
- [ ] `/` is a public product homepage that explains what DeployFlow is, for whom, the pipeline, guarantees,
      limitations, and how to start. No milestone/task/status-development data is rendered by the application.
- [ ] After login, an organization dashboard shows in-flight and recent deployments, environments needing
      attention, failures/notifications, and an onboarding empty state. Tenant- and role-safe.
- [ ] Deploy dialog shows the active release and resolved branch head (or the owner explicitly accepts the
      documented SHA-only limitation for v1).
- [ ] Remaining UI homework (DataTable controls where the backend supports them, log download, frontend helper
      tests if Vitest is approved) is done or explicitly deferred with evidence.
- [ ] DF-034 exit: duplicate-webhook rehearsal, production deploy with real inputs, second-person PRD §10
      acceptance; evidence recorded in `docs/agents/DF-034-step-by-step.md` and release notes.
- [ ] `make check` green in CI; docs updated in the same PR per I-14.

## Task order

| Order | Task | Branch | Depends | Notes |
|---|---|---|---|---|
| 1 | DF-035 Push webhook auto-deploy (FR-009) | `feat/DF-035-push-auto-deploy` | DF-010, DF-021 (done) | **Implemented locally, pending PR/merge.** Unblocks the duplicate-webhook acceptance case. Handoff: `DF-035-step-by-step.md`. |
| 2 | DF-036 Public homepage + product framing | `feat/DF-036-public-homepage` | none | Can run in parallel with DF-035; if the copy mentions push auto-deploy, publish that copy only after DF-035 is merged. |
| 3 | DF-037 Organization dashboard + post-login home | `feat/DF-037-org-dashboard` | DF-036 | Redirect authenticated users to the dashboard; update login/verification redirects + tests. |
| 4 | DF-038 Deploy dialog: active release + resolved branch head | `feat/DF-038-deploy-dialog-release` | DF-026 (done) | Backend props/endpoint + GitHub client; can run parallel with DF-036/037. |
| 5 | DF-039 Remaining UI homework | `chore/DF-039-ui-homework` | DF-037 | DataTable optional props where server params exist; log download through the content proxy; Vitest only after approval. |
| 6 | DF-034 closeout | `docs/DF-034-acceptance` (or reuse the release branch) | DF-035 + all closeout tasks; owner inputs | Duplicate-webhook rehearsal, production deploy, second-person PRD §10 acceptance. |

No post-v1 feature (approvals, canary, previews, multi-host, external notifications) may start before DF-034
closes. Each task lands as one PR with its docs and tests.

## DF-035 - Push webhook auto-deploy (FR-009)

**Status (2026-12-31): implemented locally on `feat/DF-035-push-auto-deploy`, pending PR/merge.** 19-case
`PushAutoDeployTest` plus supporting test additions; full Pest **808 passed (5572 assertions)**, Pint 381 files,
PHPStan L8 clean, `git diff --check` clean. Security review APPROVE (4 LOW; 3 fixed, SECURITY.md allow-list note
deferred to owner per AGENTS §3); independent code-review subagent was unavailable (provider limit) so lead review
was applied. Full evidence and deviations: `docs/agents/DF-035-step-by-step.md`.

Requirements and sketch: `docs/POST-V1.md` §4 Phase 0.1; `docs/PRD.md` FR-009; `docs/STATE-MACHINES.md` §1/§4;
`docs/DATA-MODEL.md` `deployments.trigger_type` / `source_event_id`.

Implementation defaults (confirm with the owner before coding if any is disputed):
- Trigger only from verified, deduplicated `push` events for active installations and registered repositories.
- Derive branch from `refs/heads/<branch>`; ignore tags, deleted branches/zero SHA, malformed SHA, and events
  for unknown repositories/installations.
- Match environments in the event's organization where `is_auto_deploy = true` and `environment.branch` equals
  the pushed branch, with an active application and available repository. Skip disabled environments and
  archived applications with a recorded outcome; do not create a partial deployment.
- Create through `CreateDeployment` (same transaction discipline: steps, events, outbox, audit). Use a
  deterministic idempotency key derived from the event/environment (e.g. `webhook:<delivery_id>:<environment_id>`)
  and pass `source_event_id`; document whether `source_event_id` joins the request hash (the `CreateDeployment`
  comment leaves this to the webhook caller).
- If one environment already has an active deployment, record a skip for that environment and continue with the
  others; never fail the whole event because of one busy environment.
- `triggered_by = null` (system actor); audit references the event/delivery, never payload secrets. Add a metric
  or structured log field for deployed vs skipped outcomes.
- Tests: branch mismatch, auto-deploy off, disabled environment, archived application, unavailable repository,
  duplicate delivery (one deployment max), concurrent pushes to the same environment, one push matching multiple
  environments, tag/deleted-branch ref, malformed payload, crash/replay behavior. Update `docs/TESTING.md` SEC-06
  to assert the real end-to-end behavior, `docs/API.md` if any payload/limit changes, and README/docs.
- Exit: targeted + full Pest, Pint, PHPStan; the live duplicate-webhook rehearsal can now be performed (DF-034).

Starting points: `app/Domain/GitHub/Actions/GitHubWebhookEventProcessor.php`,
`app/Domain/Deployments/Actions/CreateDeployment.php`,
`app/Application/DTOs/Deployments/CreateDeploymentData.php`, webhook routes/tests.

## DF-036 - Public homepage

Current state: `HomeController` + `resources/js/Pages/Home.tsx` render milestone M0…M8, tasks DF-026…DF-034,
`nextSteps`, and Laravel/PHP versions. That is a development-status page, not a product homepage, and it is also
where login currently redirects. `tests/Feature/HomeTest.php` asserts those internal props.

Deliver:
- `/` for guests becomes a product homepage: what DeployFlow is and who it is for; the pipeline
  (commit → isolated build → digest-pinned registry push → deploy → HTTP health gate → blue-green switch →
  keep previous release → rollback); differentiators (self-hosted, rootless builds, digest-pinned promotion,
  health-gated blue-green, rollback without rebuild, RBAC/tenant isolation, encrypted variables, logs, audit,
  observability); honest v1 limitations; how to start (install scripts/README/docs, GitHub App requirement);
  CTA to sign in/create account; link to docs/GitHub. Use existing components and semantic tokens.
- Remove milestone/task data from runtime; do not add new props to replace them. Development status stays in
  `docs/ROADMAP.md` / `docs/TASKS.md` / GitHub.
- Copy must match shipped behavior. Do not claim push-triggered auto-deploy until DF-035 is merged and live.
- Keep `/` usable for authenticated users until DF-037 adds the redirect (or redirect in DF-036; pick one and
  keep tests aligned).
- Update `docs/UI-SPEC.md` with the homepage screen and rewrite `tests/Feature/HomeTest.php` assertions (no
  internal data exposed; guest vs auth behavior).
- Exit: guest + auth feature tests, `tsc --noEmit`, Vite build, browser check at narrow and desktop widths.

## DF-037 - Organization dashboard + post-login home

UI-SPEC §5.1 and API §8 already name `/dashboard` (cross-application overview). To keep tenant scoping automatic
(`ResolveOrganization` + `BelongsToOrganization`) and the header organization switcher working, implement the
dashboard **organization-scoped**: `/organizations/{organization:slug}/dashboard`, and make `/dashboard` resolve
the user to their only organization's dashboard or the organizations picker. Update `docs/API.md` §8 and
`docs/UI-SPEC.md` §5.1 in the same PR (I-14). Add a "Dashboard" nav item before "Organization overview".

Content (v1, no charts):
- Counts/cards: active deployments in this organization; deployments in the last 24 h with success/failure split
  (use existing deployment indexes; add none unless required and documented); environments with an active
  release or needing attention.
- Recent deployments table (app, environment, commit, status, duration, actor) with links to deployment detail.
- Environments overview: active release short digest, public host, auto-deploy on/off.
- Attention strip: recent failures and unread notifications that need action (reuse the notification unread
  count; do not leak other users' notifications).
- Empty state/onboarding: connect repository → create application → create environment → deploy.
- Quick actions: applications list, repositories, deployment history.
- Worker online counts are platform-level and UI-SPEC notes Workers is platform-admin only; omit the card for
  non-admins or omit it from the org dashboard entirely in v1 — decide during implementation and document it.
- Scoping/permissions: viewer+ can read; non-members 404; queries stay inside the organization's tenant context;
  no N+1 (query-count assertion); cap or paginate recent deployments.

Post-login redirect: `AuthenticatedSessionController` (and email verification controllers) currently redirect to
`home`; route them to the new dashboard entry and update `tests/Feature/Auth/*` redirect assertions.
- Exit: feature tests (roles, cross-tenant 404/empty, empty state, query count), `tsc --noEmit`, Vite build,
  browser check, docs updated.

## DF-038 - Deploy dialog: active release + resolved branch head

Source: `docs/UI-SPEC.md` §5.5, `docs/agents/UI-POLISH-step-by-step.md` Homework 1.

Deliver:
- `EnvironmentController@show` props (or a lazily fetched endpoint if branch-head must not block page load):
  `active_release: { id, image_digest, activated_at } | null` and `branch_head: { sha, branch } | null`.
- Use existing `Release`/`Environment` relations and the GitHub client adapter with a bounded timeout and
  rate-limit handling; if the repository/installation is unavailable, show "unavailable" and still allow manual
  SHA entry.
- Update `resources/js/types/index.ts`, `Environments/Show.tsx`, and `DeployDialog` props; render the active
  release (short digest, activation time) and resolved branch head above the editable SHA, keeping 40-char
  validation, idempotency key per open, 409 running-deployment link, and toast behavior.
- If a new endpoint is added: update `docs/API.md`, add 200 / 403 / 404 cross-tenant / 422 feature tests, and
  enforce policies in the controller.
- Exit: feature tests with fake GitHub client, `tsc --noEmit`, Vite build, browser check with active + empty
  release and branch-head unavailable states.

## DF-039 - Remaining UI homework

Source: `docs/agents/UI-POLISH-step-by-step.md` Homework 2-4:
- `DataTable` optional sort/pagination/loading props (Skeleton, `aria-busy`, `aria-sort`); wire only where the
  backend already exposes params; leave unsupported pages as a documented follow-up rather than faking it.
- Log viewer download through the same-origin `/deployments/{deployment}/logs/content` proxy within render caps
  (no direct S3 signed-URL leak; keep authorization/tenant checks).
- Frontend helper unit tests need an approved runner (Vitest is not in the approved dependency list; AGENTS §3
  requires owner approval). If approved, add the dependency + minimal config + tests for `dates`, `deployments`,
  `jsonPost`, `failureActions`, `logViewer`; if not, record the deferral explicitly.
- Exit: `tsc --noEmit`, Vite build, browser/keyboard check; Pest only if a controller/route changes; docs updated.

## DF-034 closeout

Prerequisite: DF-035 merged (otherwise duplicate-delivery "no second deployment" is vacuous).
- Duplicate-webhook rehearsal on a reachable URL (public host or a temporary tunnel): send the same delivery id
  twice; expect one deployment; record request/response evidence.
- Production deploy with real owner-supplied inputs (host, domain, registry, rotated secrets, GitHub App PEM).
  Do not commit secrets; follow `docs/CONFIGURATION.md` / `docs/SECURITY.md`.
- Second-person PRD §10 acceptance on the production install; record who ran it and the observed results.
- Append evidence to `docs/agents/DF-034-step-by-step.md`, update `docs/releases/v1.0.0.md` or add a v1.0.x
  release note, and set DF-034 complete in `docs/TASKS.md` / `docs/ROADMAP.md` / `AGENTS.md` §11 only when all
  exit criteria are shown.
- Then: only after DF-034 is closed, bring Phase 1 items from `docs/POST-V1.md` for owner decision.

## Verification per PR (AGENTS §8, §10)

- `make check` (Pint, PHPStan L8, Pest) on the changed area + full suite; frontend `tsc --noEmit` and Vite build.
- Required tests by change type: state transitions/policy/endpoint/webhook/migration/secret per AGENTS §8.
- On this Windows/WSL host use the Docker test container with the CI-equivalent env (`docs/TASKS.md` §3.2,
  `AGENTS.md` §11); never claim unexecuted checks pass.
- Every PR body: task ID, invariants touched, tests added, docs updated (I-14: API, UI-SPEC, TESTING, TASKS),
  rollback note where applicable.
- No new dependency without owner approval (Vitest is the only pending one).

## Guardrails

- Invariants I-1…I-14 apply: no repository code or Docker socket in the control plane (I-1); tenant scope on
  every query (I-2); policy on every mutation (I-3); secrets never returned/logged/build-arg (I-4); digest +
  commit immutability (I-5); state machine only (I-6); outbox in the same transaction (I-7); deployment
  idempotency (I-8); no traffic before the health gate (I-9); previous release retained (I-10); webhook dedupe +
  raw-body signature (I-11); lease before worker action (I-12); backward-compatible migrations (I-13); docs in
  the same PR (I-14).
- No post-v1 features during closeout. No claims on the homepage or README that are not shipped.
- Keep `docs/POST-V1.md` Phase 1/2 as draft; update docs when a task lands.
