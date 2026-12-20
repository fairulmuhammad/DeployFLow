# DF-028 — rollback (new deployment from a verified release)

Status: **implemented locally on `feat/DF-028-rollback` (off `main` @ `8f8c4ee`), PR pending.**
Plan: `docs/agents/M6-plan.md` Chunk 4. ADR-014 governs: rollback is a NEW deployment row, digest reused, never rebuilt.

## Delivered

- **Creation unblocked:** `CreateDeployment` accepts `trigger_type=rollback` with required
  `rollback_of_deployment_id`; target must share org/app/environment and have a release; the new row copies
  `image_uri`/`image_digest` from the target release and forces `commit_sha` from the target deployment
  (idempotent replay compares the effective forced identity). Audit metadata gains
  `rollback_of_deployment_id` + `target_release_id`.
- **Dispatch:** `HandleDeploymentQueued` rollback branch creates exactly one `Rollback` worker job
  (dedupe on `outbox_id`) via `DeployJobPayloadBuilder` — image = target release, `previous_release` = current
  active (agent flips slot). No build job is ever created (FT-16). Completion reuses DF-025 activation.
- **Endpoint:** `POST /deployments/{deployment}/rollback` (`deployments.rollback`, developer+, throttle
  10/min per deployment). Optional `release_id` (scoped by org+environment → 404 otherwise; active or inactive
  allowed); default = most recent release in the environment excluding the source deployment's own
  (`activated_at DESC NULLS LAST`, then `created_at DESC`), none → 409. Returns 202
  `{id, status, rollback_of_deployment_id, target_release_id, environment_id}`.
- **Frontend:** Rollback dialog on Deployments/Show (release radio list with slot/status/short digest/
  activated time, current-source labelled, default = first non-current, spec warning copy, submit → navigate
  to the new deployment). `can.rollback` = developer+ on a terminal deployment.

## Verification

- `RollbackTest` **9 passed** (default/explicit targets, cross-env 404, no-target 409, viewer 403, consumer
  exactly-one-rollback-job + no-build-job + previous_release, activation slot flip, detail props, direct-action
  rejections); regressions green; Pint 355 / PHPStan L8 clean (agent-run, lead spot-verified RollbackTest).
- Frontend `tsc --noEmit` + `npm run build` clean (lead-verified).
- Live agent rollback run not performed (agent rollback flow is the same tested deploy path; FT-16/17 covered
  by feature tests through completion).

## Follow-ups

- DF-029 notifications (next chunk), DF-026 branch-head `commit_sha` resolution (still required at store time).
