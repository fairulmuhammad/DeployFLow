# DeployFlow

DeployFlow is a self-hosted deployment control plane for applications you own. Connect a GitHub repository, trigger a deployment, and DeployFlow builds an immutable container image, deploys it beside the currently healthy release, verifies its HTTP health endpoint, and only then switches traffic to it. If anything fails, the previous release keeps serving — and you can roll back to it directly from the dashboard.

In short: **push code → DeployFlow builds it in isolation → health-checks the new version → switches traffic only when it is healthy → keeps the old version for rollback.**

> **Status:** v1.0.0 is released. The end-to-end pipeline (GitHub App + webhooks, organizations/RBAC, encrypted environment variables, isolated rootless builds, digest-verified registry pushes, leased workers, blue-green deployment, log viewer, rollback, notifications, observability, and the completed audit trail) is implemented and covered by automated tests. The live staging rehearsal (deploy → broken variant rejected with the previous release untouched → rollback) is proven end-to-end; a production deployment and second-person acceptance remain as the final DF-034 steps. See [`docs/ROADMAP.md`](docs/ROADMAP.md), [`docs/TASKS.md`](docs/TASKS.md), [`docs/releases/v1.0.0.md`](docs/releases/v1.0.0.md), and [`docs/agents/DF-034-step-by-step.md`](docs/agents/DF-034-step-by-step.md).

---

## What DeployFlow is for

DeployFlow is for a developer or small team who wants safer deployments on infrastructure they control, without assembling a fragile chain of CI scripts, registry commands, Docker commands, proxy edits, and manual health checks for every release.

It provides:

- GitHub repository connection through a GitHub App (no long-lived personal access tokens pasted into the product).
- Manual deployments by immutable commit SHA and webhook-driven deployments for supported GitHub events.
- Isolated, rootless container builds.
- Digest-pinned promotion: a deployment records the exact image digest that was built and verified.
- Blue-green releases with an HTTP health gate before traffic switches.
- One-click rollback to a previously verified digest — without rebuilding.
- Organization/role-based access, tenant isolation, encrypted environment variables, deployment history, redacted build/deploy logs, notifications, and audit records.
- Structured logs, Prometheus metrics, alerts, and Horizon/queue visibility for operators.

### What it is not

DeployFlow is deliberately **not**:

- Kubernetes or a general container orchestrator.
- A public multi-tenant PaaS for arbitrary third-party code.
- A shell-in-the-browser.
- A billing product.
- A multi-region deployment platform.
- A replacement for application-level tests, backups, monitoring of the deployed app itself, or infrastructure provisioning.

See [`docs/PRD.md`](docs/PRD.md) §Non-Goals.

---

## How it works

```text
GitHub ──webhook──▶ Control plane (Laravel + Inertia/React)
                        │  state machine, policies, transactional outbox
                        ├──▶ PostgreSQL (source of truth) · Redis (queues/locks)
                        │
                        ├──▶ Build worker ──rootless BuildKit──▶ Registry (image digest)
                        │
                        └──▶ Deployment agent ──▶ Docker ──▶ blue/green app containers
                                   └── HTTP health gate ──▶ Traefik route switch
```

The important safety boundaries are:

1. **The control plane never runs repository code and never mounts `docker.sock`.**
2. **Builds run in a separate worker** with rootless BuildKit and its own credentials.
3. **Only the deployment agent talks to Docker**, and only for DeployFlow-managed containers.
4. **Deployments reference an immutable commit SHA and image digest**, never just a mutable tag.
5. **Traffic moves only after health checks pass**; the previous healthy release remains available until the new release is verified.
6. **Secrets are write-only from the UI/API perspective**: environment-variable values are encrypted, are not returned by normal endpoints, and are disclosed only to the lease-holding deployment agent at runtime.

Full detail: [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md), [`docs/STATE-MACHINES.md`](docs/STATE-MACHINES.md), [`docs/WORKER-CONTRACTS.md`](docs/WORKER-CONTRACTS.md), and [`docs/SECURITY.md`](docs/SECURITY.md).

---

## Choose your starting path

There are two different goals, and they need different amounts of setup:

### Path A — Just look at the dashboard

Use this to explore the UI, organizations, applications, environments, and seeded demo data. You do **not** need a GitHub App or workers for this path.

### Path B — Actually deploy an application

Use this when you want a real repository to build and deploy. In addition to the control plane, you need:

- a GitHub App installed on the target repository **or** the public-repository rehearsal exception described below;
- one registered **build worker**;
- one registered **deployment agent**;
- BuildKit and Docker available to those workers;
- a reachable hostname for the deployed application if you want to open it through Traefik.

> ⚠️ The current `make workers` target starts BuildKit and the build worker only. It does **not** start the deployment agent. For a complete local deployment stack, use the explicit Compose command in [Step 6](#step-6--start-both-workers) below.

---

## Prerequisites

For the Docker-based installation:

- Git
- Docker Engine or Docker Desktop 27+ with BuildKit and Docker Compose v2
- GNU Make
  - On Windows, use Git Bash, WSL, or another environment that provides `make`.
- Enough memory/disk for the local stack. The first build downloads several images and can take a while.

Host PHP, Composer, and Node are **not required** for the normal Docker installation. You need them only for:

- the host-only workflow (`make setup` / `make dev-host`);
- running lint, analysis, and tests directly on the host (`make check`).

For a real application deployment, also prepare:

- a GitHub account or organization where you can create/install a GitHub App;
- a target repository with a `Dockerfile`;
- a health endpoint in that application (for example `/health` or `/healthz`);
- the application's container port.

---

## Step 1 — Clone and create `.env`

```bash
git clone https://github.com/fairulmuhammad/DeployFlow.git
cd DeployFlow
cp .env.example .env
```

### Generate `APP_KEY` (required)

Laravel needs `APP_KEY` for encryption and signed state. The supplied `.env.example` leaves it empty, and Compose simply forwards whatever is in `.env`; it does not generate one for you.

If you have PHP on the host, run this **before** `make up`:

```bash
php artisan key:generate
```

If you do **not** have host PHP, generate and save one before starting the stack:

```bash
docker compose run --rm app php artisan key:generate --show
```

Copy the complete printed `base64:...` value into `.env`:

```dotenv
APP_KEY=base64:<generated-value>
```

Then continue with startup. Do not commit `.env` or reuse a key from another installation.

> Why is this explicit? The Makefile's `env` target assumes host PHP exists for `key:generate`. A Docker-only user must generate the key as above; an empty `APP_KEY` is a broken first run, not a login problem.

---

## Step 2 — Start the control plane

```bash
make up
```

Equivalent explicit form:

```bash
docker compose up -d --build
docker compose --profile tools run --rm migrate
```

This starts:

- Traefik
- PostgreSQL
- Redis
- S3Mock for local log storage
- local OCI registry
- Laravel app
- queue worker
- Horizon
- scheduler

It also runs migrations through the one-shot `migrate` service.

Open:

```text
http://localhost:8000
```

If the port is busy, set `APP_PORT` in `.env` before starting Compose.

### Blank-page troubleshooting

The local development override can expose Vite HMR through `public/hot`. If that file exists but no Vite server is running, the browser may load a dead dev-server URL and show a blank page.

For a normal first run, prefer built assets:

- if the page is blank and `public/hot` exists, remove that generated file so Laravel falls back to `public/build`; or
- run the host Vite server (`npm run dev`) when you intentionally want HMR.

In production-shaped Compose (`docker compose -f docker-compose.yml up -d`), the dev override and its bind-mounted host tree are not used.

---

## Step 3 — Create your first user and organization

### Option A: Register your own account

1. Open `http://localhost:8000/register`.
2. Register.
3. Verify your email address.
   - The local default mailer is `log`, so verification mail is written to the application logs instead of being delivered externally.
4. Log in and create an organization.
5. Invite teammates if needed.

### Option B: Seed the disposable demo account

For a quick UI tour only:

```bash
make demo
```

or:

```bash
docker compose exec -T app php artisan db:seed --class=DemoSeeder
```

This creates a local-only demo owner:

```text
Email:    demo@deployflow.test
Password: DemoPassword123!
```

It also creates the `acme` organization, a **fake** GitHub installation/repository, the `acme-api` application, and `staging`, `production`, and disabled `preview` environments (with derived local `public_host` values under `apps.deployflow.test`). This is useful for clicking through screens; it is not a real deployable GitHub repository setup.

Never expose this seeded credential beyond a disposable local database.

---

## Step 4 — Choose how GitHub access will work

You need this only for Path B (real deployments).

### Option 1 (recommended): create a DeployFlow GitHub App

Create a GitHub App in GitHub settings for your account or organization.

Use these DeployFlow URLs, replacing the origin with your instance's public origin:

| GitHub App setting | Value |
|---|---|
| Homepage URL | `http://localhost:8000` for local install testing; your public DeployFlow URL in production |
| Callback / Setup URL | `http://localhost:8000/integrations/github/callback` |
| Webhook URL | `http://localhost:8000/webhooks/github` |
| Webhook secret | A long random secret; store the same value in DeployFlow as `GITHUB_WEBHOOK_SECRET` |

Required repository permissions:

- **Contents: read**
- **Metadata: read**
- **Webhooks: read**

Add **Packages: write** only if you intentionally use the GHCR registry-driver path with GitHub App/installation credentials. Otherwise use the local registry for the local stack or a dedicated registry token for GHCR.

Subscribe the App to the events DeployFlow handles: `push`, `installation`, `installation_repositories`, and `repository`. GitHub must be able to reach the webhook URL; a laptop-only `localhost` instance will not receive real GitHub webhooks from GitHub's servers unless you expose it through a tunnel or deploy it on a reachable host.

Copy these values into `.env`:

```dotenv
GITHUB_APP_ID=
GITHUB_APP_CLIENT_ID=
GITHUB_APP_CLIENT_SECRET=
GITHUB_APP_SLUG=
GITHUB_APP_PRIVATE_KEY_PATH=/run/secrets/github_app.pem
GITHUB_WEBHOOK_SECRET=
```

Important details:

- `GITHUB_APP_SLUG` is required before DeployFlow can redirect you to GitHub's installation page.
- The **control plane** reads its private key from `GITHUB_APP_PRIVATE_KEY_PATH` (default in config: `/run/secrets/github_app.pem`).
- The **build worker** expects the same PEM at `/run/secrets/github-app.pem` in the Compose setup. It must be mounted read-only; setting an environment variable alone does not put the key inside the container. The shipped Compose worker service does not itself declare that PEM mount, so add a read-only mount for your key file when you customize the local stack.
- The private key is a secret. Keep it outside Git, preferably in your secret manager or a restricted file mount. See [`docs/CONFIGURATION.md`](docs/CONFIGURATION.md) §5 and §11.

After saving GitHub settings, restart the control-plane services so the new configuration is loaded:

```bash
docker compose up -d --force-recreate app queue horizon scheduler
```

Then, in DeployFlow:

1. Open your organization.
2. Use the GitHub integration/install action.
3. GitHub redirects through its Apps installation page.
4. Select the repositories DeployFlow may access.
5. GitHub returns to `/integrations/github/callback`.
6. DeployFlow validates the single-use state, verifies the installation, stores it, and synchronizes repositories.

From then on, use the repository list/sync UI to confirm the selected repository appears and is available.

### Option 2 (local rehearsal only): anonymous cloning of a public repository

For a local staging rehearsal against a **public** repository, and only when you deliberately opt in:

```dotenv
GIT_PUBLIC_CLONE=true
```

This lets the build worker clone without an installation token. The fallback is intentionally narrow:

- the exact value must be `true`;
- the build worker sends no credential header in anonymous mode;
- private repositories still fail closed;
- the repository/application/environment records still have to exist in DeployFlow;
- webhook-driven deploys still require a correctly installed GitHub App and a GitHub-reachable webhook URL.

Use the normal GitHub App path for private repositories and for production.

---

## Step 5 — Register both workers

The control plane cannot build or deploy by itself. Register two one-time worker identities before starting the worker containers.

Set a strong bootstrap token in `.env` and recreate the app services if you changed it:

```dotenv
WORKER_BOOTSTRAP_TOKEN=<long-random-secret>
```

Register the build worker:

```bash
curl -X POST http://localhost:8000/internal/workers/register \
  -H "X-Bootstrap-Token: $WORKER_BOOTSTRAP_TOKEN" \
  -H 'Content-Type: application/json' \
  -d '{
    "name": "build-01",
    "type": "build",
    "version": "0.1.0",
    "capabilities": {"buildkit": "rootless", "platforms": ["linux/amd64"]},
    "labels": {"host": "local-docker"},
    "max_concurrency": 1
  }'
```

Register the deployment agent:

```bash
curl -X POST http://localhost:8000/internal/workers/register \
  -H "X-Bootstrap-Token: $WORKER_BOOTSTRAP_TOKEN" \
  -H 'Content-Type: application/json' \
  -d '{
    "name": "deploy-01",
    "type": "deploy",
    "version": "0.1.0",
    "capabilities": {"docker": "cli", "platforms": ["linux/amd64"]},
    "labels": {"host": "local-docker"},
    "max_concurrency": 1
  }'
```

Each response returns `worker_id`, `expires_at`, and the plaintext `worker_secret` **once**. Save them immediately in the gitignored `.env` and never commit them:

```dotenv
BUILD_WORKER_ID=<build worker uuid>
BUILD_WORKER_SECRET=<returned build secret>
DEPLOY_AGENT_ID=<deployment agent uuid>
DEPLOY_AGENT_SECRET=<returned deployment secret>
```

Rotate `WORKER_BOOTSTRAP_TOKEN` after provisioning; existing worker credentials are separate. See [`docs/WORKER-CONTRACTS.md`](docs/WORKER-CONTRACTS.md).

---

## Step 6 — Start both workers

Because `make workers` currently starts only BuildKit and the build worker, use the explicit Compose command for a complete deployment stack:

```bash
docker compose --profile workers up -d --build buildkit build-worker deployment-agent
```

Before starting jobs:

- For the normal GitHub App path, mount the App private key into the build worker at `/run/secrets/github-app.pem` (read-only).
- For the public-repository rehearsal path, keep `GIT_PUBLIC_CLONE=true` in `.env` so Compose passes it to the build worker.
- Keep the deployment agent's Docker socket mount restricted to that service. It is the trust boundary: only the agent may mount `/var/run/docker.sock`; never give the socket to the control plane or build worker.

Verify both workers are heartbeating/online in the UI or worker records before triggering a deployment.

---

## Step 7 — Create the application and environment

1. Open the synced repository in DeployFlow.
2. Create an application for it.
3. Configure:
   - Dockerfile path, normally `Dockerfile`
   - build context, normally `.`
   - container port, for example `8080`
   - health-check path, for example `/healthz`
   - health-check port
4. Create an environment:
   - name such as `staging`
   - Git branch, such as `main`
   - whether it auto-deploys
   - optionally override the public host

If you do not supply `public_host`, DeployFlow derives it as:

```text
<environment>.<application-slug>.<DEPLOY_BASE_DOMAIN>
```

The example base domain is `apps.deployflow.test`. That name is not automatically reachable from your laptop just because Traefik is running. For local browsing of a deployed app, add a hosts entry for the generated hostname pointing to `127.0.0.1`, or configure DNS/tunneling for your environment.

Add runtime environment variables in the environment UI when needed. Their values are write-only in normal responses and are disclosed only to the lease-holding deployment agent.

---

## Step 8 — Trigger the first deployment

Open the environment and deploy a specific commit.

Manual deployments require:

- a full 40-character commit SHA (`commit_sha`);
- an `Idempotency-Key` header (the UI supplies this for browser-triggered deploys; API callers must send it);
- a repository at that SHA whose Dockerfile builds the application;
- a listening container port and health endpoint matching the application/environment configuration;
- at least one online build worker and one online deployment agent — otherwise the deployment will sit queued or fail when no eligible worker picks it up.

Then watch the steps progress:

```text
clone → build → push → pull → deploy → health_check → activate
```

Successful completion means:

- build worker cloned the exact SHA;
- BuildKit produced and pushed an image;
- the registry digest was verified;
- the deployment agent pulled **by digest**, started the new container, and passed the HTTP health gate;
- Traefik switched only after verification;
- the resulting release is recorded as active.

If health or activation fails, the new container is cleaned up and the previous healthy release remains active. Use the deployment detail page's logs and failure code first; rollback is available when a suitable previous verified release exists.

### Try the included demo app

[`demo-app/`](demo-app/README.md) is a zero-dependency example with:

- `GET /` — hello page
- `GET /healthz` — `200 ok`
- `BROKEN=1` — makes `/healthz` return `500`, useful for rehearsing a failed health gate

The canonical public demo repository is [`fairulmuhammad/deployflow-demo`](https://github.com/fairulmuhammad/deployflow-demo). Use it only after deciding between the GitHub App path and the public-clone rehearsal path above.

---

## Development workflows

### Docker development (default)

```bash
make up
```

`docker-compose.override.yml` is loaded automatically for local development. It bind-mounts this working tree into the PHP services, so PHP changes are picked up on the next request. Frontend HMR additionally requires a host Vite server (`npm run dev`) and the generated `public/hot` file.

### Host development

Requires PHP 8.3+ with `pgsql` and `redis`, Composer 2, and Node:

```bash
make setup
make dev-host
```

### Production-shaped Compose

Production should not depend on the development override or bind-mounted source tree:

```bash
docker compose -f docker-compose.yml up -d
```

Use published images/secrets management and the operational guidance in [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md). Never reuse local demo credentials or example secrets outside a disposable local stack.

### Checks

```bash
make check
```

This runs Pint, PHPStan level 8, and the Pest suite. Host execution requires the PHP extensions noted above; CI runs the same gates.

---

## Stack

Laravel 13 (PHP 8.4) · Inertia + React 19 + TypeScript · Tailwind CSS 4 · PostgreSQL 17 · Redis 7 · rootless BuildKit · Traefik 3 · S3-compatible log storage · Pest 4 · Larastan level 8 · Trivy.

---

## Documentation map

| Document | Read it when |
|---|---|
| [`AGENTS.md`](AGENTS.md) | Starting any work — invariants, commands, Definition of Done |
| [`docs/PRD.md`](docs/PRD.md) | Product scope, roles, and acceptance demo |
| [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) | Component boundaries and flows |
| [`docs/DATA-MODEL.md`](docs/DATA-MODEL.md) | Schema, constraints, indexes |
| [`docs/STATE-MACHINES.md`](docs/STATE-MACHINES.md) | Lifecycle rules |
| [`docs/API.md`](docs/API.md) | Routes, conventions, errors |
| [`docs/WORKER-CONTRACTS.md`](docs/WORKER-CONTRACTS.md) | Worker API and job payloads |
| [`docs/SECURITY.md`](docs/SECURITY.md) | Threat model and invariants |
| [`docs/TESTING.md`](docs/TESTING.md) | Test matrix and failure injection |
| [`docs/ROADMAP.md`](docs/ROADMAP.md) / [`docs/TASKS.md`](docs/TASKS.md) | Planning and task IDs |
| [`docs/OPERATIONS.md`](docs/OPERATIONS.md) | Runbooks |
| [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md) | Releasing DeployFlow itself |
| [`docs/CONFIGURATION.md`](docs/CONFIGURATION.md) | Every environment variable and secret |
| [`docs/adr/`](docs/adr/) | Why each decision was made |
| [`blueprint.md`](blueprint.md) | Original specification (historical reference) |

---

## Known v1 limitations

- Single Docker host; no multi-region or autoscaling.
- Dockerfile builds only (no buildpacks or framework auto-detection).
- Trusted repositories only; not a public multi-tenant builder.
- Manual deploys require an explicit commit SHA.
- In-app notifications only; no email/Slack alerting.
- Health checks are HTTP path/port probes, not arbitrary URLs.
- Public-clone mode is a rehearsal exception for public repositories, not a substitute for GitHub App authentication.

---

## License

MIT (proposed).
