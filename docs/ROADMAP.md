# Roadmap

Execution order and exit criteria. Task-level detail lives in `docs/TASKS.md`.
Estimates assume one developer with full context; the blueprint's original part-time estimate was 13–16 weeks.

Status: M0 and M1 are complete; M2 is complete (DF-009…DF-011 plus the `INTEGRATION_NOT_CONFIGURED` fail-closed fix);
M3 is complete (DF-012 applications, DF-013 environments, DF-014 encrypted variables merged); M4 is complete
(DF-015 contracts, DF-016 registration, DF-017 leasing, DF-018 build worker, DF-019 registry push + verified
digest, DF-020 build logs — all merged: #14, #20, #21, #22, #23); M5 is complete (DF-021 state machine +
events/outbox, DF-022 agent auth + config endpoint, DF-023 deployment agent, DF-024 health gate, DF-025
blue-green activation — merged #24–#28); M6 is complete (DF-026 history, DF-027 log viewer, DF-028 rollback,
DF-029 notifications — merged #30–#33); M7 is complete (DF-030…DF-033 merged #36–#39, docs sweep #40);
M8 is in progress: v1.0.0 is released (GHCR images + GitHub Release) and the DF-034 live rehearsal cycle
(deploy → broken variant → rollback, including two activation fixes) is proven — merged #57. Production
deploy and second-person PRD §10 acceptance remain, pending owner inputs. A 2026-12-29 audit found one
open v1 requirement — PRD goal 3 / FR-009 (push webhook triggers a deployment for a matching branch) — which
DF-035 now implements on `feat/DF-035-push-auto-deploy` (pending PR/merge; see
`docs/agents/DF-035-step-by-step.md`). Task-level status, carry-over notes, and every known gap live in
`docs/TASKS.md` §3. Post-v1 direction is drafted in `docs/POST-V1.md`; the owner accepted its Phase 0
(v1 closeout) on 2026-12-29: DF-035…DF-039 plus the remaining DF-034 acceptance, execution plan
`docs/agents/V1-CLOSEOUT-plan.md`, implementation started 2026-12-30. Phases 1-2 remain draft.

| M | Milestone | Est. | Status | Outcome |
|---|---|---:|---|---|
| M0 | Foundation | 1 w | Complete (CI green since PR #5) | Clean boot + green CI |
| M1 | Identity & tenancy | 1–2 w | Complete (DF-005…DF-008) | Isolated organizations with tested roles |
| M2 | GitHub integration | 1–2 w | Complete (DF-009…DF-011, PR #5–#7, #10) | Repository connected; webhooks safe |
| M3 | Applications | 1 w | Complete (DF-012 + DF-013 + DF-014 merged) | Configurable apps without deploys |
| M4 | Build pipeline | 2-3 w | Complete (DF-015…DF-020 merged #14, #20–#23) | Isolated build → verified digest |
| M5 | Deployment engine | 2–3 w | Complete (DF-021…DF-025 merged #24–#28) | Blue-green with a health gate |
| M6 | Logs & rollback | 1–2 w | Complete (DF-026…DF-029 merged #30–#33) | Investigate failures, restore releases |
| M7 | Security & reliability | 2 w | Complete (DF-030…DF-033 merged #36–#39) | Failure/security suites green |
| M8 | Release | 1 w | In progress (v1.0.0 released; DF-035 implemented pending merge; DF-036…DF-039 closeout + acceptance pending) | Reproducible demo + docs |

---

## M0 — Foundation

**Objective:** a repository that anyone can clone and run, with the guardrails that keep later work honest.

Deliverables: Laravel 13 skeleton, compose dependencies, docs/ADRs, CI, Make targets, `.env.example`, health routes,
base frontend (Inertia + React + TS + Tailwind), code style and static analysis configured at target levels.

**Exit criteria**
- `make setup && make check` passes on a clean clone.
- `docker compose config` valid; no service mounts the Docker socket except the deployment agent.
- CI runs composer validate, Pint, PHPStan 8, Pest, frontend build.
- ADRs 001–022 committed; `docs/` contains no TBD that blocks M1.

**Risks:** tooling drift (pin versions), CI runtime (cache Composer/npm).

---

## M1 — Identity & Multi-Tenancy

**Objective:** prove isolation before any tenant data exists in volume.

Deliverables: auth, organizations, invitations, membership, RBAC policies, `TenantContext`, audit logging, tenant
isolation tests.

**Exit criteria**
- SEC-01…03, SEC-19 green.
- Every policy method has allow + deny coverage.
- Removing a member revokes access on the next request.

**Risks:** global-scope leaks in system contexts; invitations edge cases (email change, expiry).

---

## M2 — GitHub Integration

**Objective:** receive trusted events and know which repositories an organization may deploy.

Deliverables: GitHub App, installation callback, repository sync, webhook signature + dedupe, installation lifecycle
handling.

**Exit criteria**
- A real `push` event is accepted once and rejected if forged/replayed.
- Revoking the app blocks new deployments with `REPOSITORY_UNAVAILABLE`.
- No token or private key reaches the browser.

**Risks:** installation-token permissions; GHCR push permission ambiguity (verify before M4).

---

## M3 — Application Management

**Objective:** all configuration needed for a deploy, with no execution yet.

Deliverables: application CRUD, environments, build configuration validation, encrypted variables, dashboard pages.

**Exit criteria**
- Users can configure an app end-to-end; the deployment button exists but enqueues nothing until M4.
- Secret values are unreadable everywhere.
- PRD §9 steps 1–4 work in the UI.

**Risks:** UI scope creep; build config validation diverging from the worker contract.

---

## M4 — Build Pipeline

**Objective:** turn a commit into a verified, immutable digest.

Deliverables: worker contract, registration, leasing, checkout, rootless BuildKit build, registry push, digest capture,
log capture, timeouts and retries.

**Exit criteria**
- An authorized repository builds and pushes; digest is recorded and matches the registry.
- FT-01…07 pass.
- Workspaces are removed in success, failure, timeout, and cancel paths.
- No runtime secret is present in the build environment.

**Risks:** highest-risk milestone; isolation quality, BuildKit rootless setup, registry auth.

---

## M5 — Deployment Engine

**Objective:** take a digest to an active release without risking the current one.

Deliverables: state machine, agent auth, container deployment, health gate, blue-green switch, retention.

**Exit criteria**
- PRD §9 steps 5–8 work end-to-end.
- I-9 and I-10 are proven by tests (FT-09, FT-10).
- No tag-based deploy path exists; no arbitrary command endpoint exists.

**Risks:** Traefik switch atomicity and verification; container networking; env injection safety.

---

## M6 — Logs & Rollback

**Objective:** make failure explainable and recovery one click.

Deliverables: history, timeline, log viewer, rollback, in-app notifications.

**Exit criteria**
- A failed deployment is diagnosable from logs alone.
- Rollback restores the previous digest without a rebuild and passes the health gate.
- FT-16/17 pass; audit records exist for both.

**Risks:** log volume/retention; SSE complexity (defer if needed).

---

## M7 — Security & Reliability

**Objective:** prove the platform fails safely.

Deliverables: idempotency suite, failure-injection suite, observability, security review, runbooks.

**Exit criteria**
- SEC-01…20 and FT-01…20 green.
- Alerts fire in a staged failure drill.
- Build isolation limitations documented and accepted.

**Risks:** time sink; prioritize the matrix over polish.

---

## M8 — Release & Documentation

**Objective:** someone else can reproduce it and see the demo.

Deliverables: control-plane image pipeline, worker images, staging/prod deploy, smoke tests, monitoring, demo repo,
release notes, screenshots, known limitations.

**Exit criteria**
- PRD §10 acceptance script passes on a clean installation.
- Queue workers restart gracefully during deploy; migrations are expand/contract.
- A second developer completes the quickstart without help.

---

## After v1 — direction (draft)

Post-v1 direction, the response to the external product review, and sequencing live in
[`docs/POST-V1.md`](POST-V1.md) (Phase 0 accepted and scheduled as DF-035…DF-039; Phases 1-2 are draft).
Summary:

- **Phase 0 — close v1 first (accepted 2026-12-29; started 2026-12-30):** tracked as DF-035 push webhook
  auto-deploy (FR-009 — implemented locally, pending PR/merge), DF-036 public homepage + product framing,
  DF-037 organization dashboard + post-login home, DF-038 deploy dialog active release + branch-head
  resolution, DF-039 remaining UI homework, and the owner-blocked DF-034 acceptance items (production deploy,
  duplicate-webhook rehearsal, second-person PRD §10 acceptance). Execution plan:
  `docs/agents/V1-CLOSEOUT-plan.md`. No new scope before these.
- **Phase 1 — production hardening and release-safety basics:** worker lifecycle/revocation and audit,
  zero-downtime compatibility contract, deployment approvals, external notifications, independent security
  audit, conditional release/migration hooks, operations evidence, and an evaluation of prebuilt-digest/CI
  integration.
- **Phase 2 — differentiators:** per-application observability, progressive delivery (canary with automatic
  abort), GitHub PR preview environments (trusted repos first), multi-host deployment agents, and on-demand
  custom domains / enterprise access.
- **Not planned:** Kubernetes orchestration, general-purpose PaaS breadth, container-management features,
  public untrusted-repository builds, multi-region/autoscaling, billing.

No post-v1 item is authorized until it is accepted into `docs/TASKS.md`; items marked *ADR required* in
`docs/POST-V1.md` need an ADR and a `PRD.md` update before code.

---

## Sequencing rules

1. Never start M4 before M1 isolation tests are green.
2. Never start M5 before a verified digest exists end-to-end.
3. Never start M8 before the failure suite runs.
4. A milestone is not complete because tasks are merged; its exit criteria must be demonstrated.
5. Scope additions require an ADR and a `PRD.md` update first.
6. Post-v1 candidates require owner acceptance, task IDs in `docs/TASKS.md`, and an ADR where `docs/POST-V1.md`
   marks one as required.
7. v1 closeout tasks DF-035…DF-039 follow `docs/agents/V1-CLOSEOUT-plan.md`; no post-v1 feature starts until
   DF-034 is closed and the owner accepts the next Phase 1 item.
