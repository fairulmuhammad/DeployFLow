# DF-035 — Push webhook auto-deploy (FR-009)

**Branch:** `feat/DF-035-push-auto-deploy` → **PR #62** (`https://github.com/fairulmuhammad/DeployFLow/pull/62`, base `main`).
The branch also carries the two accepted planning commits `9c0d361` and `cfbcb3d` that DF-035 was based on.
**Status:** implemented, security + independent code review **APPROVE**, all gates green; PR open pending CI and merge (not merged by the agent).

## 1. Scope delivered

FR-009: a verified, deduplicated GitHub `push` for an active installation and registered repository creates one
deployment per matching auto-deploy environment through `CreateDeployment` (`trigger_type=webhook`, `triggered_by=null`,
deterministic idempotency key `webhook:<delivery_id>:<environment_id>`, `source_event_id` passed for audit metadata).

Push processing order in `GitHubWebhookEventProcessor::processPush()`:
1. active installation required (`inactive_or_unknown_installation`)
2. persisted event row + payload repository-id agreement (`repository_mismatch`, `unknown_repository`)
3. `refs/heads/<branch>` ref, valid branch name (same rules as `EnvironmentBranch` ≤255 bytes, no ref syntax) (`unsupported_ref`, `invalid_branch`, `deleted_ref`)
4. commit SHA: `after` wins when string; empty string is missing, not fallback; `head_commit.id` fallback only when `after` absent/non-string (`missing_sha`, `malformed_sha`, `zero_sha`); SHA normalized to lowercase
5. bounded repository metadata refresh (`full_name` ≤255 `owner/repo` shape; `default_branch` branch-safe)
6. `TriggerPushDeployments` candidate query + per-environment `CreateDeployment` with savepoint per candidate

Triggered candidates (by `TriggerPushDeployments`, ordered by application id then environment id — the global lock order):
- environments in event org, `is_auto_deploy = true`, `branch == pushed branch`
- application same org + same repository
- disabled env → `ENVIRONMENT_DISABLED`; archived app → `APPLICATION_ARCHIVED`; unavailable repo → `REPOSITORY_UNAVAILABLE` + reason; active deployment → `DEPLOYMENT_ALREADY_RUNNING` + running deployment id; key already used by a different request → `IDEMPOTENCY_KEY_REUSED` (manual-key collision in the `webhook:` namespace)
- any other throwable bubbles → whole event transaction rolls back → queue retries

Event final status: `processed` even with zero candidates/all skipped; `ignored` for unusable pushes, with coded reason.
Post-commit structured logs: `webhook.push.processed`, `webhook.push.deployed`, `webhook.push.skipped`, `webhook.push.ignored` (safe IDs/branch/SHA/outcome codes only).

No migration, no new dependency, no new audit action, no new metric, no frontend changes. `CreateDeployment::requestHash()` kept at v1 field list (source event/delivery excluded) to preserve existing stored hashes; uniqueness comes from `(environment_id, idempotency_key)`.

## 2. Files changed

Modified:
- `app/Application/DTOs/Deployments/CreateDeploymentData.php` — `sourceEventDeliveryId`
- `app/Domain/Deployments/Actions/CreateDeployment.php` — lock order application→environment, audit metadata `source_event_id` + `webhook_delivery_id`, docblock
- `app/Domain/GitHub/Actions/GitHubWebhookEventProcessor.php` — push validation, `repositoryMetadataAttributes` bounded fields, post-commit logs
- `app/Domain/Environments/ValueObjects/EnvironmentBranch.php` — reject full `refs/` prefixes (CR-3)
- `tests/Feature/GitHub/GitHubWebhookEventProcessorTest.php` — push fixtures include `ref`
- `tests/Feature/Deployments/CreateDeploymentTest.php` — webhook audit metadata vs manual omission
- `tests/Feature/Deployments/DeploymentIdempotencyTest.php` — hash exclusion for webhook source/delivery
- `tests/Feature/Environments/EnvironmentManagementTest.php` — `refs/heads` + `refs/tags` branch rejection dataset (CR-3)
- `tests/Feature/Deployments/DeploymentHistoryTest.php` — prefixed-ref manual branch 422 assertion (CR-3)
- `docs/API.md`, `docs/TESTING.md`, `docs/STATE-MACHINES.md`, `docs/DATA-MODEL.md`, `docs/PRD.md`, `docs/POST-V1.md`, `docs/ROADMAP.md`, `docs/TASKS.md`, `docs/OPERATIONS.md`, `README.md`, `AGENTS.md`, `docs/agents/V1-CLOSEOUT-plan.md`

New:
- `app/Application/DTOs/GitHub/PushTriggerData.php`
- `app/Application/DTOs/GitHub/PushDeploymentOutcome.php`
- `app/Application/DTOs/GitHub/PushProcessingResult.php`
- `app/Domain/GitHub/Actions/TriggerPushDeployments.php`
- `tests/Feature/GitHub/PushAutoDeployTest.php`

## 3. Tests added

`PushAutoDeployTest.php` — 19 cases:
1. one queued webhook deployment for matching env + processed event
2. deploys every matching env across multiple apps sharing a repo
3. processed with zero deployments when branch matches no env
4. skips auto-deploy disabled envs without deployments
5. skips disabled env while deploying sibling
6. skips archived app while deploying sibling
7. skips archived repo with `REPOSITORY_UNAVAILABLE` detail `archived`
8. ignores pushes for revoked/suspended/unknown installations without refreshing metadata
9. skips busy env with `DEPLOYMENT_ALREADY_RUNNING` while sibling deploys; existing untouched
10. duplicate deliveries idempotently through outbox relay + job replay (one deployment max)
11. concurrent pushes serialized on environment lock → one deployment
12. ignores unusable push payload fields (tag ref, deleted ref, zero/malformed/missing SHA, invalid branch, uppercase SHA, `head_commit.id` fallback) with coded reason, no side effects. Syntactically malformed JSON never reaches this processor: the webhook controller rejects it `422` at ingestion (`GitHubWebhookTest`); a corrupt stored `payload` would make `payloadFor()` throw and the job retry to `failed`
13. skips env whose deterministic key was already used by a different deployment request (`IDEMPOTENCY_KEY_REUSED`)
14. ignores oversized repository metadata fields without failing deployment (bounded metadata fix)
15. rolls back whole event on unexpected failure; succeeds on retry (raw PDO fork barrier; both envs deploy)
16. normalizes uppercase SHA to lowercase
17. falls back to `head_commit.id`, accepts nested branch name
18. deploys only tenant owning installation/repository (cross-tenant)
19. emits structured log contract; no secret payload data logged (sentinel)

Supporting additions in `CreateDeploymentTest`, `DeploymentIdempotencyTest`, `GitHubWebhookEventProcessorTest`,
`EnvironmentManagementTest` (refs-prefix rejection dataset), and `DeploymentHistoryTest` (prefixed manual branch 422).

## 4. Verification executed (actual outputs)

All runs inside `deployflow-app-1` with test env overrides:

```
docker exec -e APP_ENV=testing -e CACHE_STORE=array \
  -e SESSION_DRIVER=array -e QUEUE_CONNECTION=sync \
  -e MAIL_MAILER=array -e BCRYPT_ROUNDS=4 \
  -e REGISTRY_HOST=registry.local:5000 \
  -e REGISTRY_ALLOWED_HOSTS=registry.local:5000 \
  deployflow-app-1 php artisan test
```

Why overrides: compose exports `APP_ENV=local`, `QUEUE_CONNECTION=redis`, Redis cache/session; without them phpunit's non-forced `<env>` entries are overridden and ~373 false failures (419 CSRF / 429 rate-limit) occur. This is pre-existing container behavior, not a DF-035 change.

- Targeted GitHub + Deployments suite (`tests/Feature/GitHub tests/Feature/Deployments`): **198 passed (1833 assertions)**
  - `PushAutoDeployTest`: **19 passed**
- Full Pest suite (initial run 2026-12-31): **808 passed (5572 assertions)**
- Full Pest suite (re-run 2026-01-02 after machine/Docker restart, fresh containers, same overrides):
  **808 passed (5572 assertions), 238.95 s**
- Full Pest suite (**final run 2026-01-02 after the independent-review fixes CR-1…CR-4**, incl. 2 new
  environment-branch dataset rows): **810 passed (5579 assertions), 136.25 s**
- `./vendor/bin/pint --test`: **PASS, 381 files** (re-run after review fixes)
- `./vendor/bin/phpstan analyse --memory-limit=1G` (level 8): **No errors, 307 files** (re-run after review fixes)
- `git diff --check`: clean; no stale `artisan test`/Pest processes left in the container

## 4a. Independent reviews

- **Security review: APPROVE** (read-only security subagent; full report received in session). No CRITICAL/HIGH/MEDIUM;
  four LOW findings. Findings 1–3 were fixed before the final gate run, each with a regression test:
  1. A manual `Idempotency-Key` collision with the `webhook:` namespace could burn the webhook retry budget →
     `TriggerPushDeployments` now catches `IdempotencyKeyReused` as an `IDEMPOTENCY_KEY_REUSED` skip (test:
     "skips an environment whose deterministic key was already used by a different deployment request").
     HTTP-boundary reservation of the `webhook:` prefix for manual keys was deliberately NOT added: it would be an
     unannounced API restriction, and the conflict now fails closed in both directions (manual-first → webhook
     skip; webhook-first → manual 409 `IDEMPOTENCY_KEY_REUSED`).
  2. Unbounded `full_name` / `default_branch` payload strings could overflow `varchar(255)` and fail the event →
     shared `repositoryMetadataAttributes()` validates shape/length/branch rules and skips only invalid fields
     (test: "ignores oversized repository metadata fields in a push payload without failing the deployment").
  3. ABBA deadlock between push fan-out (several environment locks plus the shared application row in one event
     transaction) and a concurrent manual create on a sibling environment → `CreateDeployment` now locks the
     application row before the environment row on every creation path (comment near `CreateDeployment.php:267`).
     A deterministic webhook-vs-manual deadlock-injection test was judged disproportionate for a LOW finding and is
     recorded here as a possible follow-up; existing push/push concurrency + full suite cover behavior.
  4. **NOT applied — owner decision required:** add the webhook processor's pre-tenant-context discovery reads
     (`github_webhook_events`, `github_installations` lookups) to the `docs/SECURITY.md` §3 allow-list. AGENTS.md §3
     forbids agents from editing `docs/SECURITY.md` without approval. The reads are keyed by event id and the
     globally-unique installation id, return only ids/status/org, and pre-date DF-035 — a documentation-compliance
     gap, not an exploitable issue.
- **Independent code review: APPROVE** (fresh read-only reviewer, 2026-01-02; no CRITICAL/HIGH/MEDIUM). Four LOW
  findings, all addressed in this PR:
  - **CR-1 (fixed):** fan-out ordered by environment id could acquire distinct application locks in different
    orders across two concurrent multi-app pushes (residual cross-app ABBA deadlock). Candidate query now orders by
    `applications.id` then `environments.id`, matching the application→environment lock order; class docblock and
    API/TASKS wording updated. The existing multi-app fan-out test plus full suite cover the path.
  - **CR-2 (fixed):** `docs/OPERATIONS.md` skip list omitted `IDEMPOTENCY_KEY_REUSED`; added.
  - **CR-3 (fixed, root-cause):** `EnvironmentBranch::validate()` accepted a full `refs/heads/main` despite its own
    "no ref syntax" contract; such a row would never exact-match a stripped push branch and would make the build
    payload emit `refs/heads/refs/heads/main`. The VO now rejects any `refs/` prefix with a clear 422 (covers
    environment create/update and the manual deployment branch rule). Tests: two new
    `EnvironmentManagementTest` dataset rows (`refs/heads/main`, `refs/tags/v1`) and a prefixed-branch 422
    assertion in `DeploymentHistoryTest`. Docs: API branch wording (environments + deployments) and this handoff.
    Existing prefixed rows (none in the demo/seeder data; production deploy not run yet) need an operator data fix:
    `UPDATE environments SET branch = regexp_replace(branch, '^refs/heads/', '') WHERE branch LIKE 'refs/heads/%';`
  - **CR-4 (fixed docs):** this handoff claimed a malformed-JSON ignored-payload test that does not exist; corrected
    — malformed JSON is rejected `422` at ingestion (`GitHubWebhookTest`), while the processor handles malformed
    push *fields*. `API.md` and `TESTING.md` wording tightened the same way.

## 4b. CI security-advisory lockfile fixes (2026-01-02, PR #62)

The PR's PHP/Frontend/worker/Compose checks passed; the two security jobs failed on **new upstream advisories
published after the last green `main` security run (2026-12-29)** — `package-lock.json` is identical to `main` at the
feature commit, so this is advisory drift, not a DF-035 dependency change. Fixed lockfile-only within existing
`package.json` ranges (no dependency added):

- `ws` 8.23.2 → **8.23.4** — CVE-2026-162250 / CVE-2026-162251 (`GHSA-8862-65x6-997w`, `GHSA-25qv-j4h4-x525`),
  reachable in the production audit tree via optional `@laravel/multiplex` → `ink` → `ws`; this is what failed
  `npm audit --omit=dev --audit-level=high` and Trivy.
- `vite` 8.3.6 → **8.4.6** — `GHSA-p4f5-76q4-ffq7` (network-exposed dev server RCE, devDependency); the npm audit
  gate omits dev dependencies, but Trivy scans the full lockfile, so it was bumped as well.

Verified locally after the bump: `npm audit` → **0 vulnerabilities**, `npm audit --omit=dev --audit-level=high` →
exit 0, `npm run typecheck` clean, `npm run build` succeeds. CI Node is 24 (frontend/audit) and 22 (workers), within
Vite 8's engine range.

## 5. Remaining items before merge

| Item | Owner | Note |
|---|---|---|
| Security review sign-off | security | **APPROVE**; LOW S1–S3 fixed + tested; LOW S4 (SECURITY.md allow-list) needs owner approval |
| Independent code review sign-off | reviewer | **APPROVE** 2026-01-02; LOW CR-1…CR-4 all fixed in this PR; gates re-run after fixes |
| PR created from `feat/DF-035-push-auto-deploy` to `main` | user/lead | PR body: task ID, invariants touched, tests added, docs updated (I-14), rollback note |
| PR merged; `main` gate green | CI | `make check` equivalent (Pint + PHPStan + Pest) |
| DF-034 duplicate-webhook live rehearsal | owner | needs public webhook URL; now unblocked by DF-035 |
| `docs/TASKS.md` §11 status advance | lead | after merge |

## 6. Invariants check

I-1…I-14 reviewed against the diff: no control-plane repo code/Docker socket (I-1); every org-scoped (I-2); policy on mutations via `CreateDeployment` (I-3); no secrets in logs/audit/outbox — logs post-commit only, audit carries ids + codes, no raw payload (I-4); 40-hex immutable SHA (I-5); state machine only (I-6); outbox in same transaction (I-7); composite idempotency `(environment_id, idempotency_key)` (I-8); no traffic before health gate — push only creates `queued`, activation still DF-025 (I-9/I-10); raw-body HMAC + `X-GitHub-Delivery` dedupe intact (I-11); workers untouched (I-12); no migration/schema change (I-13); docs updated same PR (I-14).
