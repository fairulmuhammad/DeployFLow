# DF-034 — Staging rehearsal (M8 Chunk 4)

Status: **live rehearsal cycle executed successfully** (WSL2 Ubuntu, native Docker,
2026-12-24). Two activation-path bugs were found, proven, and fixed on
`fix/DF-034-route-verify-host`. Remaining chunk-4 items are owner-blocked (below).
Plan: `docs/agents/M8-plan.md` Chunk 4.

## Bugs found by the rehearsal (both would fail every live activation)

1. **Route verification never sent the `Host` header.**
   `verifyRoute` used global `fetch` (undici), which treats `Host` as a forbidden
   header and silently drops caller-supplied values. Traefik therefore saw
   `Host: traefik:80`, the `Host(<public_host>)` rule never matched, and every
   activation exhausted with `ROUTE_VERIFY_FAILED` (404, no router) — on Windows
   *and* Linux, regardless of watcher behavior. Proven live with one loaded
   router: `wget` with Host → 502 (matched), `fetch` with Host → 404, raw
   `http.request` with Host → 502. Mock-based unit tests could not see this.
   Fix: default transport is now `hostHeaderFetch` (`node:http`), which honors
   the explicit Host header; redirects are never followed. Regression tests are
   wire-level against a real local server (observed Host; hanging-server timeout).
2. **First deploy to an environment used the wrong slot.**
   The control plane expects the idle slot to be `green` when no release is
   active (`CompleteJob`, DF-025); the agent defaulted to `blue` when
   `previous_release` was null, so `/complete` was rejected
   `STATE_CONFLICT "The reported slot is not the idle slot…"` *after* a
   successful route verification (restore + cleanup then hid the real cause
   behind `TRAFFIC_SWITCH_FAILED`). Fix: agent mirrors the green-first rule;
   pinned in `docs/WORKER-CONTRACTS.md` §6.

Also in the same fixes: the post-rename in-place config rewrite (DF-034 PR #52)
truncated the live config before rewriting it — replaced with a second atomic
temp+fsync+rename publish (reviewer MEDIUM; a failed rewrite can no longer
strand an empty/partial config), and the GitHub App PEM bind mounts in
`docker-compose.yml` now use forward slashes (the backslash form created a
literal `./\.secrets\github-app.pem` path under Linux Docker).

## Rehearsal evidence (real GitHub App path, demo env `staging.demo.apps.deployflow.test`)

| Step | Deployment | Result |
|---|---|---|
| Good deploy #1 (`2edd65d…`, first deploy) | `01a2a608-1630-7259-8f2c-baf306bd3250` | **succeeded**, release `green` active; route serves the demo page via Traefik |
| Broken deploy (`BROKEN=1` env var → `/healthz` 500) | `01a2a60a-e871-7217-99df-5e92391cf195` | **failed** `HEALTH_CHECK_FAILED` at `health_check`; previous green release stayed active and serving (I-9/I-10) |
| Good deploy #2 | `01a2a60d-fedd-71c8-97b5-eb6496699520` | **succeeded**, release `blue` active (slot flip both ways now covered) |
| Rollback from #2 (target = release #1) | `01a2a614-dd16-723c-bda2-3119f466dd0d` | **succeeded**, new `green` release active reusing release #1's digest (no rebuild) |

All 7 steps (clone/build/push/pull/deploy/health_check/activate) succeeded on the
good deploys; the broken container was cleaned up and never received traffic.

## Environment notes (local only, not product changes)

- The stack ran from a WSL-native clone (`~/DeployFlow`) with the base compose
  file only (`-f docker-compose.yml`): the dev override bind-mounts the tree and
  shadows the image-built `public/build` on a fresh clone (no built assets),
  which 500s pages. The database/worker registrations are the shared local ones.
- The WSL clone's `.secrets/github-app.pem` is mode 644 so the `www-data` /
  `node` container users can read the bind mount (Windows copy stays 600).
- Deployments/variables for the rehearsal were created by invoking the same
  Application/Domain actions the controllers call (demo-user credential in this
  DB predates the documented seed password; it was not guessed or reset).

## Remaining chunk-4 items (owner-blocked)

- Duplicate-webhook delivery rehearsal (needs the public tunnel + replayed
  `X-GitHub-Delivery` against a reachable webhook URL).
- Production inputs (host, domain, registry, secrets rotation) — not provided.
- Second-person PRD §10 acceptance — needs a second person.
