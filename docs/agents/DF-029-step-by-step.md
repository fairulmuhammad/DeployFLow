# DF-029 — in-app failure notifications

Status: **implemented locally on `feat/DF-029-notifications` (off `main` @ `cb074c1`), PR pending.**
Plan: `docs/agents/M6-plan.md` Chunk 5 (final M6 chunk).

## Delivered

- **Table/model:** `notifications` per DATA-MODEL §9 (org FK cascade, nullable user FK, `type`, `data` jsonb
  default `{}`, `read_at`, index `(user_id, read_at, created_at desc)`); `Notification` model overrides the
  unused Laravel `Notifiable` relation (different table shape — documented in code).
- **Funnel:** `NotifyDeploymentFailed` — one `deployment.failed` row per organization member (any role),
  deduped per `(user, type, deployment_id)` inside the caller's transaction; payload carries ids +
  `failure_code` only (never reasons/messages/secrets). Per-user inserts run in nested transactions
  (savepoints) so one delivery failure cannot poison the failure transaction; failures log
  `notification.delivery_failed` with `{deployment_id, user_id, error_class}` only. Wired into all three
  failure funnels (worker fail, reaper exhaustion, build digest-verification failure) — never on
  cancelled/succeeded; replay paths return before notify, dedupe is the backstop.
- **Endpoints:** `GET /notifications` (own rows, 20/page desc), `POST /notifications/{id}/read` (own-only
  404, idempotent), `POST /notifications/read-all` — all redirect-back Inertia flows. Shared prop
  `notificationUnreadCount` (indexed count, 0 for guests).
- **Tenant note:** rows are read through `Notification::scopeForUser` (user pin instead of org scope —
  inboxes are per-user across the orgs a user belongs to), allow-listed in `docs/SECURITY.md` §3.

## Verification

- `NotificationTest` **11 passed** (one-per-member, dedupe, cancel→none, all three funnels, delivery-failure
  isolation with class-only logging, own-only index, mark-read/read-all, tenant exclusion, guest redirect);
  regressions + TenantIsolationTest green (agent-run); Pint 361, PHPStan L8 clean.
- Frontend: bell badge (aria count, hidden at 0) + Notifications page (unread highlight, mark-read → deployment,
  mark-all, pagination); `tsc --noEmit` + build clean (lead-verified).

## Deferred

- Notification preferences/channels (email/Slack) — in-app only per DF-029 scope.
- Notification-type expansion (deploy succeeded, rollback completed) — funnel generalizes when needed.
