# Post-v1 strategy and roadmap

**Status (2026-12-29):** Phase 0 (close v1) is **accepted by the owner** and scheduled in `docs/TASKS.md` as
DF-035…DF-039 plus the remaining DF-034 acceptance; execution plan
[`docs/agents/V1-CLOSEOUT-plan.md`](agents/V1-CLOSEOUT-plan.md), implementation starts 2026-12-30. Phases 1-2
remain **drafts** and authorize nothing until accepted. This planning document does not change the v1 contract;
any item marked *ADR required* needs a new or revised ADR (and a `docs/PRD.md` update) before code, per
`AGENTS.md` §3.

**Inputs:** external product review of DeployFlow (user-provided, 2026-12-29, based on the repository documentation);
audit of `main` at `f49dae9`; `docs/PRD.md`; `docs/ROADMAP.md`; `docs/TASKS.md`; `docs/SECURITY.md`; `docs/DEPLOYMENT.md`.

Sizes: **S** ≤ 1 day, **M** 1–3 days, **L** 3–7 days, **XL** > 1 week. Estimates assume one developer with context.

---

## 1. Verdict on the external review

The review gets the product thesis right. DeployFlow should be a **secure, auditable release control plane** for teams
that own their infrastructure, not a second Coolify/Dokploy. Its architecture review matches the repository: the
control-plane/build-worker/deployment-agent split, rootless BuildKit, digest-pinned images, health-gated blue-green,
write-only encrypted variables, lease/outbox discipline, and audit trail are the differentiators and should not be
traded away for feature breadth.

Its priority list is a reasonable first sketch, but it misses the most important immediate item: **v1 is not closed,
and one P0 v1 requirement is not implemented**. As a desk review (no source audit) its 8/10 concept/design score is
fair; production maturity should stay the lowest score until the gap and the remaining acceptance items are cleared.

| Review point | Our assessment | What we should do |
|---|---|---|
| Positioning between GitHub Actions, Coolify/Dokploy, Portainer, CapRover, Kamal as "deployment safety focused" | Agree. It matches PRD §1 and §5 and the actual architecture. Competitor details are directional and date-sensitive; re-check before using them publicly. | Keep the v1 non-goals. Do not compete on app/database/template breadth. |
| P0: production acceptance and security audit | Partly agree, but split the two. Internal review (DF-033: SEC-01…20, threat model, failure injection) and the live staging rehearsal already exist. What remains is the owner-blocked DF-034 acceptance **plus** the v1 gap below. An independent third-party audit has not happened. | Close the v1 gap and DF-034 acceptance first. Commission an external audit before broad production/security marketing claims. |
| P1: database migration safety | Partly out of scope. v1 never runs application migrations or commands; blue-green cannot make a non-backward-compatible schema change safe. | Start with an explicit zero-downtime compatibility contract for application teams. Opt-in release/migration jobs are a later, larger execution-boundary change. |
| P1: deployment approval | Right feature, strong fit. Cheaper than previews or canary and reuses RBAC, audit, notifications, and the outbox. | Make it the first new product feature after closeout. *ADR required* (state model and approval policy). |
| P1: automated rollback after metrics | The premise is incomplete. Pre-activation abort on a failed health check already exists. Post-activation rollback needs application telemetry (error rate/latency) that v1 neither collects nor queries. | Do not build as a standalone feature. It is the failure path of progressive delivery, after per-app observability. |
| P1: GitHub PR preview environments | High workflow value and a natural fit, but not a small task: PR lifecycle, ephemeral environment ownership, cleanup, quotas, and untrusted fork code conflict with the trusted-repository scope in `SECURITY.md` §8. | v2 candidate. Start with trusted repositories/org members only. *ADR required.* |
| P2: multi-server | Valid extension (`ARCHITECTURE.md` §9 already names target selection), but it breaks the single-host assumptions in ADR-021 and adds placement, networking, per-host routing, and failure-domain work. | Build only when demand is demonstrated. *ADR required* (amend or supersede ADR-021). |
| P2: progressive delivery / canary | Best long-term differentiator, also the largest change: weighted traffic, evaluation window, automated abort, a metrics source, new contracts/states, and a deliberate revision of invariant I-9. | v2 flagship after approvals and per-app observability. *ADR required.* |
| P2: external notifications (Slack, Discord, Telegram) | Useful and moderate cost; fits the existing notification funnel. Outbound webhooks add SSRF, signing, retry, and secret-handling requirements. | Do after approvals; an outbound-delivery policy is needed (see `SECURITY.md` §10 stance). |
| P3: Kubernetes | Recommend **not** doing. It contradicts v1 non-goals and competes with Argo/Flux/Helm where DeployFlow has no advantage. | Keep out of the roadmap. Revisit only with concrete demand and a separate thesis. |
| "Blue-green does not guarantee zero downtime" | Correct. v1 guarantees a health-gated traffic switch and retention of the previous healthy release; it does not handle application schema migrations, mixed-version queue workers, WebSockets/long-lived connections, session compatibility, or connection draining. | Document the limits honestly and publish an application compatibility checklist (Phase 1). |

### The gap the review could not see: FR-009 was unimplemented

> **Status update (2026-12-30):** closed by **DF-035** on `feat/DF-035-push-auto-deploy` (pending PR/merge):
> `GitHubWebhookEventProcessor::processPush()` now validates branch/SHA/active installation/registered repository and
> calls `TriggerPushDeployments`, which creates each matching auto-deploy deployment through `CreateDeployment`.
> Covered by `tests/Feature/GitHub/PushAutoDeployTest` (see `docs/agents/DF-035-step-by-step.md`). The live
> duplicate-webhook rehearsal remains a DF-034 owner-blocked acceptance step. The historical analysis below is kept
> for context.

`docs/PRD.md` §4 goal 3 and FR-009 (P0) say push webhooks trigger deployments for matching branches. On `main`:

- `GitHubWebhookEventProcessor::processPush()` verifies and records the event and refreshes repository metadata, but
  creates **no deployment** (the code says explicitly: "DF-010 itself creates no deployment").
- `environments.is_auto_deploy` is stored and displayed, but nothing outside environment management reads it.
- `DeploymentTrigger::Webhook` and `deployments.source_event_id` exist with no producer.
- `CreateDeployment` is called only by the manual store and rollback endpoints (plus tests).
- `README.md` claimed "webhook-driven deployments for supported GitHub events" (corrected 2026-12-29). That was not
  true. The webhook intake, signature verification, deduplication, and installation/repository lifecycle handling are
  implemented and tested (DF-010); only the push → deployment step is missing.

This is an unfinished **v1** requirement, not post-v1 scope. It also makes the DF-034 duplicate-webhook acceptance
case ("duplicate delivery → no second deployment") vacuous: no delivery creates a deployment yet. The PRD §10
acceptance script uses a manual trigger, which is how the gap passed milestone exit checks.

---

## 2. Product direction

**Position:** a secure, auditable release control plane for teams that own their infrastructure and want predictable,
reversible releases — first on a single Docker host, then across hosts only if needed.

Order of ambition:

1. **Honest, complete v1** — every promised v1 requirement demonstrably works on staging and in production.
2. **Release safety** — approvals, migration-compatibility guidance, progressive rollout, automatic abort, rollback.
3. **Auditability and operability** — evidence for every change, security review, runbooks, credential lifecycle.
4. **Workflow integration** — GitHub-native triggers, preview environments, notifications, coexistence with CI.
5. **Scale** — multi-host agents only on demonstrated demand.

**Non-goals beyond v1** (keep saying no):

- Kubernetes or cluster management (Flux/Argo territory).
- General-purpose PaaS: managed databases, Compose stacks, backups, app marketplace/templates.
- Container management (Portainer) or infrastructure provisioning.
- Public untrusted-repository build sandbox until build isolation is hardened and independently audited.
- Billing, multi-region, and "feature parity with Coolify".

---

## 3. Ground truth snapshot (2026-12-29)

| Area | State |
|---|---|
| M0–M7 | Complete and merged; CI and Security workflows green on `main` (`f49dae9`). |
| Release artifacts | `v1.0.0` images on GHCR, release notes, demo repository, one-command installers (#59). |
| Live proof | Staging rehearsal cycle proven in WSL2 (#57): good deploy → broken deploy rejected at health check with previous release untouched → slot flip → rollback. |
| UI | Frontend-only polish merged (#60) across shell, components, and 19 pages. |
| **Open v1 gap** | **FR-009 push webhook auto-deploy** is implemented by DF-035 on `feat/DF-035-push-auto-deploy` (pending PR/merge; see §1 status update and `docs/agents/DF-035-step-by-step.md`). |
| **Homepage / dashboard** | `/` is a development-status page (`HomeController` renders milestones/tasks) and there is no authenticated dashboard. Scheduled as DF-036 / DF-037. |
| DF-034 exit | Owner-blocked: production inputs/deploy, duplicate-webhook rehearsal (same public webhook URL the live deploy needs; DF-035 now provides the deployment path), second-person PRD §10 acceptance. |
| UI homework | Deploy dialog active release + branch head (DF-038), DataTable controls/loading + log download + frontend helper unit tests (DF-039; Vitest approval needed). Handoff: `docs/agents/UI-POLISH-step-by-step.md`. |
| Security residuals | Worker revocation endpoint/audit and admin export audit have no endpoints yet (`SECURITY.md` §14); accepted limits in `SECURITY.md` §8; no independent external audit. |
| Operations | Runbooks, monitoring profile, retention and smoke script exist; backup/restore evidence, registry image retention/GC, and a documented upgrade path for DeployFlow itself should be verified and recorded. |
| Per-app telemetry | Not present. Platform metrics exist (Prometheus scrape, Horizon); deployed-application latency/error metrics do not. |

---

## 4. Roadmap

### Phase 0 - Close v1 (accepted 2026-12-29; starts 2026-12-30)

**Objective:** make every v1 claim true and finish DF-034 — including a product-ready public homepage and an
authenticated dashboard — before any post-v1 feature. Accepted by the owner on 2026-12-29; tracked in
`docs/TASKS.md` as DF-035…DF-039; step-by-step execution plan: `docs/agents/V1-CLOSEOUT-plan.md`. Nothing in
Phase 1 or 2 starts before Phase 0 is done.

| # | Task | Work | Size | Notes / exit |
|---|---|---|---|---|
| 0.1 | DF-035 | **Push webhook auto-deploy (FR-009)** | M | **Implemented locally on `feat/DF-035-push-auto-deploy` (pending PR/merge; see `docs/agents/DF-035-step-by-step.md`).** Verified `push` event → deploy matching environments. See scope below. No new ADR expected: PRD, `STATE-MACHINES.md` §1/§4, and `DATA-MODEL.md` already model `trigger_type=webhook` + `source_event_id`. Update `API.md`, tests, and README/docs to describe shipped behavior. **Start here.** |
| 0.2 | DF-036 | **Public homepage + product framing** | M | Replace the development-status page at `/` with a product homepage: what DeployFlow is and for whom, pipeline, guarantees, honest v1 limits, how to start, sign-in/register CTAs. No milestone/task data in runtime; copy matches shipped behavior (auto-deploy copy only after 0.1). Can run in parallel with 0.1. |
| 0.3 | DF-037 | **Organization dashboard + post-login home** | M | Org-scoped dashboard (tenant-safe; `/organizations/{slug}/dashboard`, `/dashboard` resolves to the only org or the organizations picker): active/recent deployments, environments needing attention, recent failures/notifications, onboarding empty state, quick actions; no charts; role + tenant tests; no N+1. Update `API.md` §8/`UI-SPEC.md` §5.1 in the same PR; redirect login/verification to it. After 0.2. |
| 0.4 | DF-038 | **Deploy dialog: active release + resolved branch head** | M | UI-SPEC §5.5: backend props/endpoint + GitHub client fallback, render above the editable 40-char SHA; keep idempotency key/409 link/toast. Can run parallel with 0.2/0.3. |
| 0.5 | DF-039 | **Remaining UI homework** | S | DataTable optional controls where server params exist; log download through the same-origin content proxy within render caps; frontend helper tests only if Vitest is approved. |
| 0.6 | DF-034 | **Acceptance closeout** | owner | Duplicate-webhook rehearsal (after DF-035 so it proves exactly one deployment), production deploy with real inputs, second-person PRD §10 acceptance; record evidence in `DF-034-step-by-step.md` and release notes. Finishes last. |
| 0.7 | - | **Docs truth pass** | S | Ongoing per PR (README/UI/API/UI-SPEC/TESTING/PRD in the same PR, I-14); README overclaim corrected 2026-12-29; zero-downtime limits can land with Phase 1.1. |

**FR-009 scope sketch (task DF-035; details in `docs/agents/V1-CLOSEOUT-plan.md`):**

- Trigger only from a verified, deduplicated `push` event for an active installation and registered repository.
- Derive branch from `refs/heads/<branch>`; ignore tags, deleted branches/zero SHA, malformed or non-40-hex SHA, and
  events for a repository/installation that no longer matches.
- Match active applications/environments in the event's organization where `is_auto_deploy = true`,
  `environment.branch = branch`, application/environment usable, repository available. Disabled environments and
  archived applications are skipped (consistent with `EnvironmentDeploymentGate`), not half-created.
- Create each deployment through `CreateDeployment` inside the same transaction discipline (steps, events, outbox,
  audit, idempotency). **Resolved by DF-035:** deterministic key `webhook:<delivery_id>:<environment_id>`;
  `source_event_id`/delivery id stay OUT of `request_hash` (v1 field list preserved for existing stored hashes)
  because the key already embeds the delivery id. Documented in `DATA-MODEL.md` §7 and
  `docs/agents/DF-035-step-by-step.md`.
- If an environment already has an active deployment, skip or record an explicit per-environment outcome; do not
  fail the whole event for one busy environment. Re-delivery must never create a second deployment.
- `triggered_by` is null (system actor); audit shows webhook trigger with event/delivery reference, never payload
  secrets. Add metrics/log fields for auto-deployed vs skipped.
- Tests: branch mismatch, auto-deploy off, disabled env, archived app, unavailable repo, duplicate delivery,
  concurrent pushes to the same env, multiple matching envs, deleted/tag ref, malformed payload, replay after crash.
- Update `docs/TESTING.md` (SEC-06 becomes a real end-to-end assertion), `docs/API.md` if payload shapes/limits
  change, and `README.md`.

**Homepage and dashboard scope (0.2 / 0.3):**

- `/` today is `HomeController` + `Home.tsx` showing milestone M0…M8 and tasks DF-026…DF-034; authenticated users
  are also redirected there after login. It becomes a guest-facing product page; the development roadmap lives
  only in `docs/`/GitHub.
- The authenticated dashboard follows `UI-SPEC.md` §5.1 but is organization-scoped so tenant isolation stays
  automatic and the header organization switcher keeps working; worker counts are platform-level (platform admins
  only, or omitted in v1). No per-app metrics/charts in v1 — that is Phase 2.1.
- Definition of v1 complete and per-task verification: `docs/agents/V1-CLOSEOUT-plan.md`.

### Phase 1 — Production hardening and release-safety basics (v1.x)

**Objective:** earn the production-ready and security claims; make DeployFlow trustworthy for teams beyond the author.

| Order | Work | Size | ADR? | Why / gate |
|---|---|---|---|---|
| 1.1 | **Zero-downtime compatibility contract** | S | No | New doc (e.g. `docs/RELEASE-SAFETY.md` or section in `DEPLOYMENT.md`): expand/contract migrations, mixed-version queue workers, WebSockets/long-lived connections, draining, session compatibility, health-check quality. Answers the review's "blue-green is not zero downtime" point. |
| 1.2 | **Worker lifecycle hardening** | S–M | No (existing contracts) | Revocation endpoint + audit (closes `SECURITY.md` §14 gap), rotation/drain procedure and operator UI/CLI, worker status visibility, host-isolation guidance for the Docker-socket trust boundary. |
| 1.3 | **Deployment approvals** | M | **Yes** | Per-environment approval policy (e.g. production requires approval), approver roles/self-approval rule, expiry, cancel, audit, notification, interaction with webhook auto-deploy (auto-deploy into a protected environment must not bypass approval). Decide: pre-queue approval object vs state-machine state. |
| 1.4 | **External notifications** | S–M | Outbound policy | Slack/Discord/generic webhook for failed/succeeded/awaiting-approval events. Signed delivery, bounded retry/backoff, SSRF-safe endpoint validation (`SECURITY.md` §10 rules), secret storage, delivery status. |
| 1.5 | **Independent security audit** | owner | No | Third-party review of control plane, workers, auth/tenant boundaries, supply chain, and the documented limitations; fix or formally accept findings before strong security claims. |
| 1.6 | **Release hooks / migration jobs (conditional)** | L | **Yes** | Opt-in, digest-pinned one-shot container running an explicit configured release command (e.g. expand migration) before activation; timeout, logs, failure aborts before traffic switch. Expands execution scope — only if users want DeployFlow to own migrations instead of their CI. |
| 1.7 | **Operations evidence** | S | No | Backup/restore drill recorded, registry/image retention + GC policy, log retention/verification, DeployFlow upgrade/rollback procedure, secret-rotation runbook, monitoring gaps (secret exposure/disk alerts). |
| 1.8 | **Prebuilt-digest / CI integration (evaluate)** | M–L | **Yes** | Let teams keep building in GitHub Actions/other CI and hand DeployFlow an immutable digest + verifiable commit provenance, while DeployFlow still gates promotion, activation, audit, and rollback. I-5 stays intact (digest + commit SHA, never tag). Strategic fork: build-own vs release-safety-beside-CI. |

### Phase 2 — Differentiators (v2)

**Objective:** deepen the release-safety moat. Each item is large and changes architecture or invariants; none starts
without an accepted ADR and PRD update.

| Order | Work | Size | ADR? | Why / gate |
|---|---|---|---|---|
| 2.1 | **Per-application observability** | M–L | **Yes** | Foundation for progressive delivery and auto-rollback: deployment annotations, scrape/probe model that respects `SECURITY.md` §10, latency/error-rate visibility per environment. Also covers PRD FR-020. |
| 2.2 | **Progressive delivery (canary)** | XL | **Yes** | Weighted traffic (Traefik), step schedule (e.g. 5→25→50→100), evaluation window against metrics, automatic abort back to the previous release, pause/resume. Requires revised invariant I-9 (traffic may move progressively only after health gate), new worker contracts and state-machine work. Depends on 2.1 and 1.3. |
| 2.3 | **GitHub PR preview environments** | L–XL | **Yes** | PR events → ephemeral environment/app per PR with deterministic host, build from PR head SHA, cleanup on close/merge/TTL, quotas, PR status feedback. Trusted repos/org members only at first; fork PRs excluded until build isolation is hardened and audited. Depends on FR-009 event plumbing and branch-head resolution. |
| 2.4 | **Multi-host deployment agents** | XL | **Yes** | Environment→host targeting in the deploy job payload, per-host agent registration, per-host Traefik/registry reachability, placement/capacity, failure domains. Amends or supersedes ADR-021. Only on demonstrated demand. |
| 2.5 | **Custom domains and TLS (FR-021)** | M–L | **Yes** | Useful for adoption, lower safety value; only on demand. |
| 2.6 | **Enterprise access (2FA, SSO, API tokens)** | M–L | **Yes** | 2FA/SSO is standard post-v1 security; public API tokens contradict ADR-012 unless deliberately accepted with scopes/rotation/audit. Do after the external audit. |

### Not planned

- Kubernetes orchestration, cluster add-ons, Helm/CRD management.
- General-purpose PaaS breadth (managed databases, templates, Compose stacks, container terminal).
- Container/infrastructure management (Portainer-style).
- Public untrusted-repository builds without a hardened, independently reviewed builder.
- Multi-region scheduling, autoscaling, billing.
- Chasing competitor feature counts.

---

## 5. Priority summary and sequencing

| Order | Item | Phase | Size | Gate |
|---:|---|---|---|---|
| 1 | DF-035 FR-009 push webhook auto-deploy | Phase 0 | M | Implemented locally, pending PR/merge — unblocks DF-034 duplicate-webhook rehearsal |
| 2 | DF-036 public homepage + product framing | Phase 0 | M | Can run parallel with DF-035; auto-deploy copy after DF-035 |
| 3 | DF-037 organization dashboard + post-login home | Phase 0 | M | After DF-036; update API/UI-SPEC in same PR |
| 4 | DF-038 deploy dialog active release + resolved branch head | Phase 0 | M | GitHub client fallback; can run parallel |
| 5 | DF-039 remaining UI homework | Phase 0 | S | Vitest approval for helper tests |
| 6 | DF-034 closeout (duplicate webhook, prod, second-person acceptance) | Phase 0 | owner | After DF-035 + closeout tasks; owner inputs |
| 7 | README/docs truth + zero-downtime compatibility contract | Phase 0-1 | S | None |
| 8 | Worker revocation/audit and credential lifecycle | Phase 1 | S-M | Existing contracts |
| 9 | Deployment approvals | Phase 1 | M | ADR |
| 10 | External notifications | Phase 1 | S-M | Outbound policy |
| 11 | Independent security audit | Phase 1 | owner | Budget/timing |
| 12 | Release hooks / migration jobs | Phase 1 | L | ADR; user demand |
| 13 | Prebuilt-digest / CI integration | Phase 1 | M-L | ADR; strategic decision |
| 14 | Per-application observability | Phase 2 | M-L | ADR |
| 15 | Progressive delivery (canary + auto-rollback) | Phase 2 | XL | ADR; 11 + 9 |
| 16 | PR preview environments | Phase 2 | L-XL | ADR; trusted repos only first |
| 17 | Multi-host agents | Phase 2 | XL | ADR; demonstrated demand |
| 18 | Custom domains/TLS, enterprise access | Phase 2 | M-L | ADR; demand |

**Next action (accepted):** the owner accepted Phase 0 on 2026-12-29; implementation starts 2026-12-30 per
`docs/agents/V1-CLOSEOUT-plan.md` — DF-035 first, DF-036 in parallel, then DF-037…DF-039, with DF-034 closing
last. Reserve the owner-side prerequisites for 0.6 (public webhook URL/host, production inputs, second person).

---

## 6. Decisions needed from the owner

1. **Post-v1 frame:** Phase 0 (v1 closeout) accepted 2026-12-29 as DF-035…DF-039. Phase 1/2 direction and their
   promotion into `docs/TASKS.md` are still open.
2. **FR-009 semantics:** direct deployment on matching auto-deploy env vs an approval request when approvals land;
   skip vs fail on disabled/busy environments; whether basic webhook deployments should include a first-deploy
   guard. (Default recommendation: direct for non-protected envs; skip busy/disabled with explicit recorded outcome;
   when approvals ship, protected envs create an approval request.)
3. **Vitest approval** for frontend helper tests (`AGENTS.md` §3 and DF-039); without it, DF-039 ships the UI
   pieces and records the helper-test deferral.
4. **External security audit:** budget, timing, and scope; is it required before any paid/public production use?
5. **CI coexistence:** is DeployFlow a build-own platform, or also a release-safety gate for images built by GitHub
   Actions (Phase 1.8)? This affects positioning and roadmap priority.
6. **Metrics assumption** for progressive delivery: Prometheus-compatible endpoint only, or a pluggable provider?
   Needed before 2.2 design starts.
7. **Multi-host demand:** any concrete users waiting for it, or defer indefinitely?
8. **Untrusted repositories/fork PRs:** permanently out of scope, or is a hardened-builder project funded later?

---

## 7. Guardrails for future work

- Invariants I-1…I-14 still apply. Expanding I-9 (progressive traffic), adding execution steps, or changing the
  control-plane/execution boundary requires an ADR before implementation.
- Every new capability updates the matching contract docs in the same PR: `STATE-MACHINES.md`, `API.md`,
  `DATA-MODEL.md`, `WORKER-CONTRACTS.md`, `ERROR-CODES.md`, `TESTING.md`, and `PRD.md` if scope changes.
- Keep the control plane free of repository code and Docker sockets (I-1). Release hooks, prebuilt images, and
  previews must not weaken that boundary.
- Outbound requests and user-supplied URLs follow `SECURITY.md` §10 rules (SSRF, redirects, DNS pinning) and secret
  handling rules (I-4).
- No marketing claim — README, release notes, site — may describe a capability that does not have code, tests, and
  a demonstrable path. The FR-009 overclaim is the cautionary example.
