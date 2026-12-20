# DF-019 — registry push + digest capture (step by step)

Status: **implemented locally on `feat/DF-019-registry` (stacked on `feat/DF-018-build-worker`), PR pending.**
Stacked on the DF-018 branch / PR #17 (which stacks #14 → #15 → #16 → #17). No commit made by the agents.

Read first: `docs/WORKER-CONTRACTS.md` §5 (Completion), §11 (Push row); `docs/STATE-MACHINES.md` §1
(`pushing -> deploying`) and §8; `docs/ERROR-CODES.md` §2 (push codes); `docs/DATA-MODEL.md` §8
(`deployments.image_*`); ADR-018 (registry gateway).

## 1. Scope (what DF-019 delivered vs deferred)

- **Control plane** (backend agent): `RegistryGateway` with `LocalRegistry` + `GhcrRegistry` +
  `FakeRegistryGateway`, `RegistryReference` parser, `POST /internal/jobs/{job}/complete`, and the
  `pushing -> deploying` state-machine transition. No migration — `image_uri`/`image_digest` exist since DF-017.
- **Build worker** (general agent): `src/push.js` push-by-tag + digest read-back + local tar digest compare,
  runner default post-build flow (push running/succeeded → `/complete`), registry config, `completeJob` client.
- **Docs/homepage** (lead): `docs/API.md` §7, `docs/WORKER-CONTRACTS.md` §5, `docs/STATE-MACHINES.md` §8,
  `docs/DEPLOYMENT.md` §6.1, `docs/TASKS.md`, `AGENTS.md` §11, `HomeController` status, this handoff.

Deferred (owner named): log chunks (DF-020), `deployment_events` + `deployment.deploy_requested` outbox +
deploy-job dispatch (DF-021, I-7 — DF-019 lands `deploying` + digest only), deployment-agent pull by digest
(DF-023). The DF-018 stop-after-build default is removed: the default runner always pushes and completes;
`deps.afterBuild` remains as a test/override hook only.

## 2. Control plane (as implemented)

- `app/Infrastructure/Registry/RegistryGateway.php`: `resolveDigest(string $imageReference): ?string` — null on
  404, throws `RegistryAuthFailed` (401/403) / `RegistryUnavailable` (network, 5xx, other). Bound in
  `AppServiceProvider` by `deployflow.registry.driver` (`ghcr` → `GhcrRegistry`; `local`/unknown → `LocalRegistry`).
- `RegistryReference::parse()`: digest-pinned and tag forms; host allowlist (`REGISTRY_NOT_ALLOWED` 422) checked
  before any network call, malformed → `IMAGE_REFERENCE_INVALID` 422. Exceptions render the standard JSON
  envelope in `bootstrap/app.php`.
- `LocalRegistry`: `GET {scheme}://{host}/v2/{repo}/manifests/{ref}` (Http facade, 10 s timeout); digest from
  `Docker-Content-Digest`, else `sha256:` of the body. Scheme derived (http for localhost/`*.local`/port
  5000/80/IP literals, https otherwise). `GhcrRegistry`: `ghcr.io/token?service=ghcr.io&scope=repository:<repo>:pull`
  then manifest GET with Bearer token.
- `CompleteJob` (`POST /internal/jobs/{job}/complete`, route `jobs.complete`, same signed middleware stack):
  1. Parse/allowlist/cross-check (`image_uri` digest must equal `image_digest`) — 422s, no state change.
     A `manifest_sha256` disagreement is **not** a 422: it is a verification mismatch.
  2. Short lease pre-check transaction (`lockJob`, completed-replay branch, `assertLiveLease`, payload-image
     binding) — no registry traffic before this passes — then registry verification **outside** the main
     transaction (bounded retry on transient unavailable); no state changes before lease validation.
  3. Transaction: `lockJob` → completed-replay handling (same worker + same digest → 204 no-op; different digest
     → `STATE_CONFLICT`; other worker → `LEASE_LOST`) → `assertLiveLease` (`409 LEASE_LOST`) → build + running
     checks → payload steps exactly {clone,build,push} succeeded (else `STATE_CONFLICT`) and DB clone/build
     succeeded with push running-or-succeeded.
     - Verified: job `completed` (lease cleared), push step succeeded (`finished_at` preserved if already
       succeeded), `image_uri`/`image_digest` persisted **before** `pushing -> deploying`
       (`DeploymentStateMachine` guard: deploying requires a non-null digest).
     - Mismatch / auth / unavailable: job failed, push step failed with the code (even if it had succeeded —
       verification invalidates it), deployment failed via the state machine
       (`DIGEST_MISMATCH` / `REGISTRY_AUTH_FAILED` / `REGISTRY_UNAVAILABLE`). No deploy job.
- Tests: `tests/Feature/Workers/JobCompleteTest.php` (16), `tests/Unit/Workers/RegistryGatewayTest.php`,
  state-machine deploying tests. `JobCompleteTest` defines its own credential helper (standalone-runnable);
  the DF-018 cross-file `workerWithCredential()` gap is unchanged.

## 3. Build worker (as implemented)

- `src/push.js`: `resolveImageReference` (repo/tag validation; payload `image.registry` must equal
  `REGISTRY_HOST`, fail-closed), `pushImage` (re-runs `buildctl` with the build's exact inputs →
  `type=image,name=<host>/<repo>:<tag>,push=true`), `pushAndComplete`.
- Credentials only via an `mkdtemp` docker-config dir **outside** the workspace (`os.tmpdir()`, dir 0700/file
  0600 `wx`, lstat-verified, removed in `finally` on every path — see §4.1 for why it must never sit inside the
  build context) referenced by child-env `DOCKER_CONFIG`. Never argv/logs/errors; output redacted before
  classification. Digest read back via `GET /v2/{repo}/manifests/{tag}` (`Docker-Content-Digest`, else sha256 of
  body; Basic auth, or Bearer after a `WWW-Authenticate` challenge on GHCR-style registries; 30 s timeout,
  1 MiB body cap).
- Local digest: minimal ustar reader extracts `manifests[0].digest` from the OCI tar `index.json`; mismatch with
  the registry digest → `DIGEST_MISMATCH` before push is reported succeeded. Unreadable tar → `manifest_sha256`
  omitted (control plane still verifies against the registry).
- Retries: timeout 600 s (`REGISTRY_PUSH_TIMEOUT_MS`); retriable (`REGISTRY_UNAVAILABLE`, `PUSH_FAILED`,
  timeout) retry `REGISTRY_PUSH_RETRIES` (default 3) times **after** the first attempt — 5/15/45 s abort-aware
  backoff. `REGISTRY_AUTH_FAILED` and `DIGEST_MISMATCH` never retry.
- Config (`loadConfig`): `REGISTRY_HOST` required, `REGISTRY_SCHEME` (derived default), both-or-neither
  `REGISTRY_USERNAME`/`REGISTRY_PASSWORD`, optional `REGISTRY_REPOSITORY_PREFIX` (validated; payload repository
  authoritative), push timeout/retries. `buildImage` now also returns the normalized `spec` (additive).
- Runner: post-build default is `pushAndComplete` (push running → push → push succeeded `{duration_ms,
  image_digest}` → `completeJob` with the exact contract payload); outcome `{status:'completed', …}`.
  `deps.pushImage` replaces the whole flow in tests; `deps.afterBuild` still wins when injected.
  Registry password + base64 blob join the redaction secrets.
- Tests: `workers/build-worker/test/push.test.js` (16 new) + updated config/runner/http-client/cli/build tests.

## 4. Verification (lead re-run after integration)

- Workers feature+unit in `control-plane:dev` container: **245 passed (1620 assertions)** — includes
  `JobCompleteTest`, `RegistryGatewayTest`, contract harness.
- Worker: `node --test` **113 / 113** (84 baseline + 29 new). Pint **299 files PASS**; PHPStan L8 clean.

## 4.1 Review findings (REQUEST CHANGES -> fixed)

Independent reviewer returned **REQUEST CHANGES** (1 CRITICAL, 3 HIGH, 4 MEDIUM, 4 LOW); all fixed in a second
round by the same agents and re-verified by the lead (262 PHP workers, 112 worker, Pint, PHPStan):

- **CRITICAL — docker config inside build context.** Credentials were written to
  `<workspace>/.df-docker-config/`, inside the default `.` context: `COPY . .` would bake them into the pushed
  image (and planted paths defeated the file modes). Now `mkdtemp` in `os.tmpdir()` (lstat-verified
  non-symlink, outside-workspace guard, `wx` create), removed in `finally` on every path; tests assert
  placement outside the workspace, cleanup on success/failure/cancel, and that a pre-planted
  `<workspace>/.df-docker-config` is ignored.
- **HIGH — worker GHCR read-back.** Implemented the `WWW-Authenticate: Bearer` challenge exchange (token from
  realm with Basic when configured, one manifest retry with Bearer). 401 without a challenge stays terminal auth.
- **HIGH — `GhcrRegistry` host binding.** Non-`ghcr.io` parsed hosts are rejected (`RegistryNotAllowed`) before
  any network call, even when allowlisted.
- **HIGH — `/complete` payload binding.** Reported host/repository must match `payload.image` (when present);
  mismatch → 422 no state change.
- **MEDIUM — lease-before-registry.** Short pre-check transaction (lease, replay branch, binding) before any
  registry call; tests prove zero gateway calls for lease failures and completed replays.
- **MEDIUM — CP verification retry.** `RegistryUnavailable` retried 3 attempts total (200/600 ms backoff);
  auth/mismatch never retried. `FakeRegistryGateway::failUnavailableTimes()`.
- **MEDIUM — read-back timeout/body cap; streamed tar reads.** 30 s `AbortSignal.timeout` combined with the
  caller signal (timeout → retriable unavailable, caller abort → cancel); body capped at 1 MiB while streaming;
  OCI tar read via fd header seeks (only `index.json` ≤ 1 MiB materialized).
- **LOW — classification regexes** word-bounded with near-miss tests; **PHP clients** disable redirects (3xx →
  unavailable) and take scheme from explicit `REGISTRY_SCHEME` config (derived http only for
  localhost/`*.local`/`*.test`/`*.internal`/private-loopback IPs); **worker `Accept`** gained the Docker
  manifest-list type; **verified completion asserts `status === pushing`** before persisting the digest.
- Full Pest on this host's container mount reports pre-existing failures in unrelated areas
  (e.g. `TenantIsolationTest` 5 failed / 3 passed); the **identical result reproduces on clean DF-018 HEAD**
  (4815bfb) in the same setup — environment artifact of the host bind-mount, not a DF-019 regression. CI on the
  pushed PR is the authoritative full-suite gate.
- `git diff --check` clean.

## 5. Follow-ups for the next pass

1. Review/merge the stack #14 → #15 → #16 → #17, then DF-019 PR (base `feat/DF-018-build-worker`).
2. DF-020: `deployment_logs` + `/logs` ingestion (redaction, S3, retention, cursor read) + worker log streaming.
3. DF-021: `deployment_events` + outbox `deployment.deploy_requested` written in the same transaction as
   `pushing -> deploying` (I-7) — until then, DF-019 deployments rest in `deploying` with the verified digest.
4. ~~E2E exit proof (FT-06/07) needs a real rootless BuildKit + local `registry:2` run; confirm empirically
   whether the registry tag digest differs from the tar's local manifest digest.~~ **Resolved 2026-12-20:**
   ran the real worker code (`buildImage` + `pushImage` in the worker image) against rootless BuildKit
   (tcp) + local `registry:2`. BuildKit pushes a single Docker-v2 manifest whose digest differs from the OCI
   tar index digest (same config+layers, different media types) — so the original manifest-digest compare
   would have failed every real push. Fixed on `feat/DF-019-digest-fix`: compare config digests, report the
   registry manifest digest as `manifest_sha256`. Re-ran E2E green (`MATCH true`) and verified the control
   plane's `LocalRegistry` resolves the pushed digest live. Remaining E2E gap: a full `/complete` round-trip
   needs a claimed job (payload builders land in DF-021; PHP feature tests cover that leg with fakes).
