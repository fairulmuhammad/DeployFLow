# M8 — Release & documentation (execution plan)

Status: **in progress.** M7 complete and merged (`main` @ `4cb5ead` + SHA pinning #42).
This note is the durable chunk plan (`breaking-down-tasks` skill): one logical change per PR,
each verified before moving on.

## Goal / exit (ROADMAP + TASKS DF-034)

- Control-plane + worker images published by a release pipeline (digest-addressed, scanned).
- Staging deploy proven; smoke script green.
- Demo repository a stranger can deploy with DeployFlow.
- Release notes + screenshots; PRD §10 acceptance executed by someone other than the author.

## Chunk list

### Chunk 1 — plan + smoke script
- Objective: this plan; `infrastructure/scripts/smoke.sh` implementing DEPLOYMENT.md §8 automated
  checks (up/healthz/login/webhook-401/metrics-gate), executed against the local stack.
- Verification: script exit 0 locally; `git diff --check`.
- Docs update: this file; TASKS DF-034 stays open until Chunk 4.

### Chunk 2 — release image pipeline
- Objective: `.github/workflows/release.yml` — on `v*.*.*` tags, build + push
  `ghcr.io/fairulmuhammad/deployflow/{control-plane,build-worker,deployment-agent}` by digest with
  semver + SHA tags and SBOM; all actions SHA-pinned (DF-033 rule). `workflow_dispatch` builds
  without publishing (publish gated to tags).
- Files: `.github/workflows/release.yml` only. No Dockerfile changes (targets already exist:
  root `app`, workers' default runtime stages).
- Verification: workflow parses (GitHub runs it on PR as build-only via dispatch-guard);
  push on PR → CI green. First real publish happens at the `v1.0.0` tag (Chunk 4).
- Docs update: DEPLOYMENT.md §2 workflow list reconciled (build-control-plane.yml /
  dependency-review.yml remain unbuilt — noted, not silently dropped).

### Chunk 3 — demo app + release notes draft
- Objective: `demo-app/` zero-dependency app (python stdlib server: `/` hello page,
  `/healthz` 200, `BROKEN=1` env makes `/healthz` 500 for the broken-commit scenario),
  its README with DeployFlow hookup steps, and `docs/releases/v1.0.0.md` draft notes.
- External (after merge): owner-account repo `deployflow-demo` created from `demo-app/`
  via `gh repo create --public --source=… --push` (reversible, public demo intent).
- Verification: demo image builds + curl checks (`/`, `/healthz`, `BROKEN=1` → 500).

### Chunk 4 — staging/prod deploy + acceptance (OWNER-BLOCKED inputs)
- Preconditions (owner-provided): Linux host (also closes the Windows live-E2E residual),
  public domain/DNS for `DEPLOY_BASE_DOMAIN`, prod registry + S3 credentials, prod GitHub App,
  secret custody, and a second person for PRD §10 acceptance.
- Action: deploy staging from release images by digest; run smoke + DEPLOYMENT §4 staging script
  (good commit → active, broken commit → `HEALTH_CHECK_FAILED` with previous active, rollback,
  duplicate webhook); tag `v1.0.0`; prod deploy per DEPLOYMENT §5; screenshots; release notes final.
- Stop if: host/domain/secrets unavailable — chunks 1–3 still ship; DF-034 exit remains open
  and is recorded as such in ROADMAP/TASKS (not marked complete).

## Constraints (unchanged)

Invariants I-1…I-14; no new prod deps in images (demo app is a separate repo artifact, zero-dep);
all workflow actions SHA-pinned; image promotion by digest (DEPLOYMENT.md §1); docs in same PR.

## Decisions assumed (owner-delegated 2026-12-21)

- GHCR namespace `ghcr.io/fairulmuhammad/deployflow/*` from the repo owner (changeable in one line).
- Demo repo is public and lives under the owner account, created from `demo-app/`.
- Dockerfile base images are not digest-pinned in this milestone (follow-up hardening note).
