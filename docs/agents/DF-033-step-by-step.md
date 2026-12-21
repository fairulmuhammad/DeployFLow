# DF-033 — Security review (M7 Chunk 4)

Status: **implemented locally on `feat/DF-033-security-review` (stacked on DF-032), PR pending.**
Plan: `docs/agents/M7-plan.md` Chunk 4. Exit per ROADMAP: SEC-01…20 green;
`SECURITY.md` §16 updated with actual test paths.

## SEC tally (inventory → closure)

16 covered as-is, 3 partial, 1 missing — all closed in this chunk:

| Row | Closure |
|---|---|
| SEC-13 (partial: sampled endpoints) | Sweep test (`SecretExposureTest`): planted secret asserted absent from deployment store/index/show, application show, home, and logs list+content surfaces |
| SEC-15 (partial: straddle gap) | Characterization test in `RedactionTest` pins the chunk-boundary leak as an accepted v1 limitation (fails loudly if fixed); limitation documented in `SECURITY.md` §8 |
| SEC-18 (partial: no explicit tag case) | Tag-form `image_uri` added to `JobCompleteTest` payload-validation matrix → 422 |
| SEC-20 (missing) | Live smoke `infrastructure/scripts/csrf-smoke.sh`, executed: `POST /login` without token → **419**, GET control → 200. PHPUnit cannot test this (framework skips CSRF under test runner) — documented in `TESTING.md`/§16 |
| I-1 (no test existed) | `tests/Security/ContainerSurfaceTest.php`: line-based compose inspection — no `docker.sock`/`privileged` in app/queue/horizon/scheduler or the shared `x-app-service` anchor; deployment-agent positively asserted as the single socket holder; monitoring override likewise clean |

## Audit gaps closed (SECURITY §14)

New `AuditAction` cases: `application.created/updated/archived/restored`,
`environment.created/updated`, `auth.login_succeeded/failed`, `worker.registered`,
`github_installation.suspended`. Wiring follows the established optional-actor pattern
(`?User $actor`, controllers pass `$request->user()`; registration/login are platform-level
with nullable organization via the recorder's new `?Organization` signature):

- Applications: create always audited (actor = creator); update audited on every successful call;
  archive/restore audited only on actual transitions (idempotent repeats write nothing).
  (Reviewer round: actor became required-positional and mutations+audit became transactional.)
- Environments: create/update audited when actor supplied (metadata: name/branch/public_host/status — no values).
- Deployment cancellation: `deployment.cancellation_requested` exactly once per recorded
  cancellation (queued-immediate and running-request branches); repeats/terminal no-ops write nothing.
- Installation suspend: audited inside the transaction like revoke (was the one unaudited transition).
- Login success/failure: `RecordLoginAudit` listener on Laravel auth events. Failure metadata
  carries only `guard` + sha256(email) — never the raw address or password (sentinel-asserted).
- Worker registration: `worker.registered` platform row (name/type/rotated flag; secret never in metadata).
  **Revocation audit remains deferred**: no revocation endpoint exists (rotation re-registers);
  when one lands it must audit in the same call.

Tests: `tests/Feature/Audit/AuditCoverageTest` (6), registration audit in `WorkerRegistrationTest`,
cancelled-branch/divide assertions from DF-031 remain the negative net.

## Other DF-033 items

- **CI I-13 gap closed:** `ci.yml` now runs `migrate:rollback --step=2` + re-migrate after the
  initial migrate (proves newest migrations reversible in CI, not just locally).
- **Action pinning: NOT done — documented residual.** All workflows still tag-pin
  (`actions/checkout@v4` etc.), contradicting `SECURITY.md` §12/§13. Pinning by SHA requires
  resolving tags via GitHub, unreachable from this host (proxy 503 throughout M7). No SHAs were
  fabricated. Owner action at PR time (one `git ls-remote` per action + `uses:` rewrite).
- **Dependency/image findings:** `composer audit` clean; `npm audit --omit=dev` 0 vulnerabilities
  (run locally 2026-12-21). Trivy remains the CI `security.yml` gate (not runnable locally;
  binary absent) — CI evidence at PR time is the disposition. New monitoring images are pinned by
  version tag in `docker-compose.monitoring.yml` (see ADR-023 Proposed).
- **Build isolation limitations:** `SECURITY.md` §8 now carries an explicit accepted-limitations
  list (daemon-enforced limits, egress enforcement point, shared BuildKit cache across trusted
  repos, amd64-only, chunk-straddle redaction). No cache-poisoning claim was found documented
  anywhere before; it is now stated plainly as accepted-under-trusted-repo-scope.
- **`SECURITY.md` §16** rewritten with real test paths (9 previously-named files did not exist;
  equivalents mapped) + SEC-20 note. Flagged: §16 edits were made under the M7 plan's explicit
  deliverable; no policy/semantic text changed beyond §8's limitations list.

## Review resolutions (independent reviewer, REQUEST CHANGES → addressed)

- **MEDIUM ip/user_agent:** every DF-033 action now threads `?Request` into the recorder
  (controllers pass `$request`); login listener binds the current request. Regression-asserted
  (`ip_address` non-null on `application.created`).
- **MEDIUM optional-actor skip:** actor is now required-positional (`?User`) on
  update/archive/restore/create-env/update-env/cancel — audits always write (system when null),
  never silently skipped. All callers updated (controllers + 6 test sites).
- **MEDIUM atomicity:** application/environment mutations + audit now run in one transaction
  (cancel/register/suspend already did).
- **MEDIUM ContainerSurface over-claim:** test now asserts *every* service except
  `deployment-agent` is socket-free (any future socket holder fails), includes `migrate`, and
  parses `docker-compose.override.yml` when present.
- **MEDIUM platform-row read path:** documented in `SECURITY.md` §3 escape list (null-org rows
  are platform-only; `AuditLogPolicy` denies them to tenants). No application read path added —
  deliberate (no admin UI in v1).
- LOW: suspend/revoke idempotency guards (+ repeat tests); login listener failures are caught and
  logged class-only (never break auth) and the email hash is now HMAC with `app.key`; SEC-13 home
  assertion gained `assertOk()` and the log-content comment states its real scope; straddle test
  also covers the pattern-only path; restore-repeat + running-branch cancel + env-update actor
  assertions added; §14/TASKS wording corrected (revocation/export endpoints don't exist yet).

## Verification

- Full PHP suite: **786 passed** (4892 assertions) incl. Security + new `Feature\Audit`.
- Pint 376 files clean; PHPStan L8 clean.
- Node: deployment-agent **167/167** (runOnce outcome change), build-worker unchanged since DF-032 gate.
- Live SEC-20 smoke executed (419/200 above); audits: `composer audit` + `npm audit` clean.

## Not implemented / deferred

- GitHub Actions SHA pinning (network-blocked; see above).
- Worker revocation endpoint + audit (does not exist; rotation only).
- Admin export audit (no exporter exists; §14 item remains a documented gap for a future task).
- Audit `actor_type=worker` emission (recorder hardcodes user/system): tracked from DF-031/032,
  still open — worker-identity audit rows currently use `system` + `worker_job_id` metadata.
- Trivy local run (CI-only evidence).
