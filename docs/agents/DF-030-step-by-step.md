# DF-030 — End-to-end idempotency (M7 Chunk 1)

Status: **implemented locally on `feat/DF-030-idempotency` (off `chore/smoke-fixes-docs` HEAD `c776407`,
which includes the Flysystem-S3 fix not yet on `main`), PR pending.**
Plan: `docs/agents/M7-plan.md` Chunk 1. Branch-base decision was assumed (owner unreachable
non-interactively) — see plan "Decisions".

## Delivered

- **BUG fix — key length (SEC-08):** controller accepted `Idempotency-Key` ≤255 chars but
  `deployments.idempotency_key` is `varchar(128)`; keys of 129–255 chars 500'd on first create.
  Limit is now 128 everywhere (`DeploymentController`, `IdempotencyKeyMissing` docblock).
  HTTP boundary test: 128 → 202, 129 → 422 `IDEMPOTENCY_KEY_MISSING` (`DeploymentHistoryTest`).
- **Stored request hash (SEC-09, ADR-016):** additive nullable `deployments.request_hash`
  (migration `2026_12_21_000001`, expand-only per I-13). `CreateDeployment` stores sha256 over the
  canonical identity (org/app/env, commit, branch, trigger, rollback target, target digest) in the
  creation transaction; replay compares with `hash_equals`. The actor (`triggered_by`) is deliberately
  excluded — same key+body from another member is the same logical request (tested). Legacy rows
  (null hash) use the previous field-equality guard (tested both match and mismatch).
- **FT-13 latent hole fixed:** `HandleDeploymentQueued` stored `(string) null` (`''`) as `outbox_id`
  but compared with `=== null` on redelivery → second job. Now normalized; empty on either side
  matches any existing job of the type (`deployment.queued` fires once per deployment).
- **FT-19 crash injection:** recording/crashing `Dispatcher` double — crash after publish rolls the
  relay transaction back (row stays `pending`), redispatch reuses the outbox id, both deliveries
  handled → exactly one worker job. (`DeploymentOutboxTest`.)
- **FT-20/SEC-08 true concurrency** (`DeploymentIdempotencyTest`, `pcntl_fork` verified in the PHP 8.4 image):
  - held `FOR UPDATE` env lock on a raw PDO → action blocks → statement-timeout `57014` → after release, succeeds;
  - two forked processes race creates (different keys) → one success, one `DeploymentAlreadyRunning`, one row;
  - uncommitted winner insert + forked loser → loser blocks on its environment `lockForUpdate`
    (winner's FK KEY SHARE; detected via `pg_locks` ungranted rows — `pg_stat_activity` wait events
    are invisible to the app role), parent commits → loser's in-transaction raced re-check finds the
    winner and replays it. (Reviewer correction: the QueryException catch is NOT exercised — the env
    lock serializes first; it remains defense-in-depth. FT-20's fork race now uses a held-lock barrier
    so both children genuinely contend.)
  Concurrency tests commit their seed (children can't see the test transaction) and delete the
  organization in `finally`. Ran 4× green locally, no flakes.

## Verification

- `DeploymentIdempotencyTest` **8 passed** (33 assertions); `DeploymentOutboxTest` **16 passed**;
  combined `tests/Feature/Deployments tests/Feature/Workers` **266 passed** (2208 assertions).
- Pint clean on touched files; PHPStan L8 (configured paths) clean; migration rollback→migrate verified.
- Local invocation (compose injects `APP_ENV=local`/`CACHE_STORE=redis`/real registry host, which
  silently override phpunit.xml's non-forced envs — pristine code fails identically without these):
  `docker compose exec -T -e APP_ENV=testing -e CACHE_STORE=array -e SESSION_DRIVER=array -e QUEUE_CONNECTION=sync -e REGISTRY_HOST=registry.local:5000 -e REGISTRY_ALLOWED_HOSTS=registry.local:5000 app php artisan test <path>`

## Not implemented / deferred

- `SECURITY.md` §16 I-8 already names `Feature\DeploymentIdempotencyTest` (now exists); no edit made
  (AGENTS.md §3 stop-and-ask) — owner to confirm path spelling at sweep.
- Worker-callback replay-after-terminal dimensions (`/start`, `/step`, `/logs` after lease loss)
  inventoried for DF-030 but left to DF-031's FT-18/FT-12 closure, where they belong.
- Full-suite Pest + frontend build not re-run for this chunk (docs/test-only + narrow PHP change);
  full gate runs at M7 sweep / via CI on the PR.

## Review resolutions (independent reviewer, REQUEST CHANGES → addressed)

- **MEDIUM unpinned rollback replay:** default-target re-resolution at replay time broke after the
  rollback activated. Fixed with `replayStoredRollback` (stored target lookup before resolution) +
  regression test in `RollbackTest`. (Latent today: the rollback HTTP endpoint sends no key —
  pre-existing; SEC-08 evidence therefore covers manual/action creates, not rollback HTTP replay.)
- **MEDIUM race-test over-claim:** relabeled (above); docs corrected in `TESTING.md` + here.
- LOW: FT-20 barrier added; `source_event_id` exclusion documented in `CreateDeployment` docblock
  alongside the actor rationale; action-level 128-char key guard (`IdempotencyKeyMissing`) added as
  defense-in-depth (`mb_strlen` both layers); FT-19 strengthened to a two-row batch proving relay
  transaction rollback distinctly.

## Known issues

- `workerWithCredential()` is still defined in `WorkerHeartbeatTest.php` and breaks
  `RollbackTest` when run standalone (pre-existing; DF-031 extracts it to `tests/Support/`).
- Concurrency tests skip when `pcntl_fork` is unavailable (present in the pinned PHP 8.4 image
  and CI's setup-php); documented in-test, not a silent skip.
