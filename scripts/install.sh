#!/usr/bin/env bash
# DeployFlow installer for Linux, macOS and WSL2.
#
# Automates the README "manual" first run: preflight checks, .env creation
# with generated secrets, an (optional) placeholder GitHub App key file,
# base Compose build/up (production-shaped: no dev override bind mount),
# migrations, and optionally demo seeding + build/deploy worker
# registration and startup.
#
# What it deliberately does NOT do (a human must, see README):
#   - create/install a GitHub App (browser flow at github.com),
#   - edit your hosts file unless --add-hosts is passed,
#   - production DNS/TLS/registry/secrets (see docs/CONFIGURATION.md).
#
# Usage:
#   bash scripts/install.sh [--with-workers] [--demo] [--public-clone]
#                           [--add-hosts] [--dry-run] [--force]
#
# Idempotent: re-running keeps existing .env values and already-issued
# worker credentials.

set -euo pipefail

WITH_WORKERS=0
DEMO=0
PUBLIC_CLONE=0
ADD_HOSTS=0
DRY_RUN=0
FORCE=0

usage() {
  sed -n '2,20p' "$0" | sed 's/^# \{0,1\}//'
  exit 0
}

while [ $# -gt 0 ]; do
  case "$1" in
    --with-workers) WITH_WORKERS=1 ;;
    --demo) DEMO=1 ;;
    --public-clone) PUBLIC_CLONE=1 ;;
    --add-hosts) ADD_HOSTS=1 ;;
    --dry-run) DRY_RUN=1 ;;
    --force) FORCE=1 ;;
    -h|--help) usage ;;
    *) echo "Unknown option: $1 (try --help)" >&2; exit 2 ;;
  esac
  shift
done

info() { printf '\n==> %s\n' "$*"; }
warn() { printf 'WARN: %s\n' "$*" >&2; }
die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }
plan() { printf '  %s\n' "$*"; }

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT_DIR" || die "cannot cd to $ROOT_DIR"
[ -f docker-compose.yml ] || die "docker-compose.yml not found in $ROOT_DIR — run this from a DeployFlow clone."

# ---------------------------------------------------------------- platform
OS="$(uname -s 2>/dev/null || echo unknown)"
IS_WSL=0
case "$OS" in
  Linux)
    if [ -r /proc/version ] && grep -qi microsoft /proc/version 2>/dev/null; then
      IS_WSL=1
    fi
    ;;
  Darwin) ;;
  *) die "Unsupported OS '$OS'. On Windows, run scripts/install.ps1 in PowerShell instead (or use WSL2 and run this script inside your distro)." ;;
esac

env_get() {
  # env_get KEY [file] -> last value assigned to KEY (may be empty)
  local key="$1" file="${2:-.env}"
  [ -f "$file" ] || return 0
  grep -E "^${key}=" "$file" 2>/dev/null | tail -n 1 | cut -d= -f2- || true
}

env_set() {
  # env_set KEY VALUE [file] — portable (GNU/BSD sed safe) in-place update
  local key="$1" value="$2" file="${3:-.env}"
  touch "$file"
  if grep -q "^${key}=" "$file" 2>/dev/null; then
    awk -v k="$key" -v v="$value" '
      BEGIN { p = k "=" }
      index($0, p) == 1 { print k "=" v; done=1; next }
      { print }
    ' "$file" > "$file.tmp.$$" && mv "$file.tmp.$$" "$file"
  else
    printf '%s=%s\n' "$key" "$value" >> "$file"
  fi
}

random_b64_32() {
  if command -v openssl >/dev/null 2>&1; then
    openssl rand -base64 32 | tr -d '\n'
  elif command -v python3 >/dev/null 2>&1; then
    python3 -c 'import secrets,base64;print(base64.b64encode(secrets.token_bytes(32)).decode())'
  else
    head -c 32 /dev/urandom | base64 | tr -d '\n'
  fi
}

random_hex_24() {
  if command -v openssl >/dev/null 2>&1; then
    openssl rand -hex 24 | tr -d '\n'
  elif command -v python3 >/dev/null 2>&1; then
    python3 -c 'import secrets;print(secrets.token_hex(24))'
  else
    head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n'
  fi
}

port_busy() {
  local port="$1"
  (exec 3<>"/dev/tcp/127.0.0.1/$port") >/dev/null 2>&1 && return 0 || return 1
}

compose() { docker compose -f docker-compose.yml "$@"; }

http_get_ok() {
  local url="$1"
  if command -v curl >/dev/null 2>&1; then
    curl -fsS -m 5 -o /dev/null "$url" >/dev/null 2>&1
  elif command -v wget >/dev/null 2>&1; then
    wget -q -T 5 -O /dev/null "$url" >/dev/null 2>&1
  else
    return 1
  fi
}

# ---------------------------------------------------------------- preflight
info "Preflight checks"
plan "OS: $OS$( [ "$IS_WSL" = 1 ] && echo ' (WSL2)' )  dir: $ROOT_DIR"

FAILURES=0
check_cmd() {
  local name="$1" hint="$2"
  if command -v "$name" >/dev/null 2>&1; then
    plan "ok      $name"
  else
    warn "missing $name — $hint"
    FAILURES=$((FAILURES + 1))
  fi
}

check_cmd git "install git (e.g. apt install git / brew install git)"
check_cmd docker "install Docker Engine (Linux) or Docker Desktop (macOS/WSL2): https://docs.docker.com/get-docker/"
if command -v docker >/dev/null 2>&1; then
  if docker compose version >/dev/null 2>&1; then
    plan "ok      docker compose v2"
  else
    warn "Docker Compose v2 plugin not found ('docker compose' unavailable) — https://docs.docker.com/compose/install/"
    FAILURES=$((FAILURES + 1))
  fi
  if docker info >/dev/null 2>&1; then
    plan "ok      docker daemon reachable"
  else
    warn "Docker daemon not reachable — start Docker (systemctl start docker / open Docker Desktop) and, on Linux, add your user to the docker group: sudo usermod -aG docker \$USER (then re-login)"
    FAILURES=$((FAILURES + 1))
  fi
fi

# WSL2: the clone must live on the Linux filesystem, not /mnt/<drive>.
if [ "$IS_WSL" = 1 ]; then
  case "$PWD" in
    /mnt/*)
      warn "This clone is on a Windows drive ($PWD). Bind mounts from /mnt use virtiofs/9p: file watching for Traefik config is unreliable and container uid mapping breaks file permissions."
      warn "Recommended: git clone https://github.com/fairulmuhammad/DeployFlow.git ~/DeployFlow and run the installer there."
      if [ "$FORCE" != 1 ] && [ "$DRY_RUN" != 1 ]; then
        die "Re-run from your WSL home directory, or pass --force to continue anyway."
      fi
      ;;
    *) plan "ok      WSL2 native filesystem path" ;;
  esac
fi

# Memory hint (first build + full stack wants room to breathe).
if [ "$OS" = Linux ] && command -v free >/dev/null 2>&1; then
  MEM_MB="$(free -m 2>/dev/null | awk '/^Mem:/ {print $2}' | head -n1)"
  if [ -n "${MEM_MB:-}" ] && [ "$MEM_MB" -lt 4096 ] 2>/dev/null; then
    warn "Only ~${MEM_MB} MB RAM visible. 4 GB is the practical minimum, 8 GB recommended. In WSL2 set memory in %USERPROFILE%\\.wslconfig ([wsl2] memory=8GB) then 'wsl --shutdown'."
  fi
fi

APP_PORT_VALUE="${APP_PORT:-8000}"
TRAEFIK_HTTP_VALUE="${TRAEFIK_HTTP_PORT:-80}"
TRAEFIK_HTTPS_VALUE="${TRAEFIK_HTTPS_PORT:-443}"
for p in "$APP_PORT_VALUE" "$TRAEFIK_HTTP_VALUE" "$TRAEFIK_HTTPS_VALUE"; do
  if port_busy "$p"; then
    warn "port $p already in use on this host. Free it, or set APP_PORT / TRAEFIK_HTTP_PORT / TRAEFIK_HTTPS_PORT in .env (or the environment) to alternatives."
  fi
done
plan "ports: app=$APP_PORT_VALUE traefik=$TRAEFIK_HTTP_VALUE/$TRAEFIK_HTTPS_VALUE (override via TRAEFIK_HTTP_PORT/TRAEFIK_HTTPS_PORT) registry=5000 (loopback) s3mock=9000"

if [ "$DRY_RUN" = 1 ]; then
  info "Dry run — planned actions (no changes made)"
  plan "1. Create .env from .env.example if missing; generate APP_KEY/bootstrap token (fresh installs also get DB/Redis passwords)."
  plan "2. Create .secrets/github-app.pem placeholder if missing (real GitHub App key replaces it)."
  plan "3. docker compose -f docker-compose.yml up -d --build  (base file only: no dev override bind mount)"
  plan "4. Run migrations (tools profile) and wait for /healthz on port $APP_PORT_VALUE."
  [ "$DEMO" = 1 ] && plan "5. Seed demo data (DemoSeeder: demo@deployflow.test / DemoPassword123!)."
  [ "$WITH_WORKERS" = 1 ] && plan "6. Register build-01 (build) + deploy-01 (deploy) workers, store credentials in .env, start buildkit/build-worker/deployment-agent."
  [ "$PUBLIC_CLONE" = 1 ] && plan "7. Set GIT_PUBLIC_CLONE=true (local rehearsal against PUBLIC repos only)."
  [ "$ADD_HOSTS" = 1 ] && plan "8. Append 127.0.0.1 hosts entries for the base domain (sudo)."
  if [ "$FAILURES" != 0 ]; then
    warn "$FAILURES preflight check(s) failed — fix them before a real run."
  fi
  exit 0
fi

[ "$FAILURES" = 0 ] || die "Preflight failed ($FAILURES issue(s) above). Fix them and re-run."

# ---------------------------------------------------------------- .env
info "Environment (.env)"
FRESH_ENV=0
if [ ! -f .env ]; then
  cp .env.example .env
  FRESH_ENV=1
  info "Created .env from .env.example"
fi

if [ -z "$(env_get APP_KEY)" ]; then
  env_set APP_KEY "base64:$(random_b64_32)"
  info "Generated APP_KEY"
fi

if [ -z "$(env_get WORKER_BOOTSTRAP_TOKEN)" ]; then
  env_set WORKER_BOOTSTRAP_TOKEN "$(random_hex_24)"
  info "Generated WORKER_BOOTSTRAP_TOKEN (rotate it after worker provisioning; see README Step 5)"
fi

if [ "$FRESH_ENV" = 1 ]; then
  # Redis password is runtime-only auth (safe to (re)generate). The
  # Postgres app-user password is baked into the database on FIRST init
  # of its volume and can never be rotated from .env afterwards — so only
  # generate it when no volume exists yet. (The compose project name is
  # pinned to 'deployflow', hence the volume name below.)
  env_set REDIS_PASSWORD "$(random_hex_24)"
  COMPOSE_PROJECT="$(docker compose -f docker-compose.yml config 2>/dev/null | grep -m1 '^name:' | awk '{print $2}')"
  [ -n "$COMPOSE_PROJECT" ] || COMPOSE_PROJECT="$(basename "$ROOT_DIR" | tr '[:upper:]' '[:lower:]' | sed 's/[^a-z0-9_-]/-/g')"
  PG_VOLUME="${COMPOSE_PROJECT}_postgres-data"
  if docker volume inspect "$PG_VOLUME" >/dev/null 2>&1; then
    warn "Existing Postgres volume '$PG_VOLUME' found: keeping DB_PASSWORD from .env.example. If Postgres auth fails, this volume was initialized with a different DB_PASSWORD — restore that value in .env, or intentionally reset everything with 'docker compose down -v' (DELETES ALL DATA)."
  else
    env_set DB_PASSWORD "$(random_hex_24)"
    env_set POSTGRES_ADMIN_PASSWORD "$(random_hex_24)"
    info "Generated database passwords (the new Postgres volume will be initialized with them)"
  fi
  info "Generated Redis password (fresh install)"
else
  plan "Existing .env kept as-is (passwords/secrets are never rotated by re-runs)."
fi

if [ "$PUBLIC_CLONE" = 1 ]; then
  env_set GIT_PUBLIC_CLONE true
  warn "GIT_PUBLIC_CLONE=true: anonymous cloning of PUBLIC repositories only (local rehearsal). Private repos fail closed; unset it for real use."
fi

chmod 600 .env 2>/dev/null || true

# GitHub App private key mount point. The file MUST exist (even empty):
# otherwise Docker creates a DIRECTORY at .secrets/github-app.pem on
# Linux/WSL and the later real key mount breaks.
mkdir -p .secrets
if [ ! -f .secrets/github-app.pem ]; then
  : > .secrets/github-app.pem
  info "Created placeholder .secrets/github-app.pem (empty). For real GitHub App deploys, replace it with your App private key (.pem) — see README Step 4."
else
  if [ -s .secrets/github-app.pem ] && [ "$OS" = Linux ]; then
    warn "On Linux, containers read this bind mount as uid 82 (www-data) / 1000 (node). If GitHub auth fails with permission errors, chmod 644 .secrets/github-app.pem (local dev only) or use a dedicated group."
  fi
fi

APP_PORT_VALUE="$(env_get APP_PORT)"
[ -n "$APP_PORT_VALUE" ] || APP_PORT_VALUE="${APP_PORT:-8000}"
BASE_DOMAIN="$(env_get DEPLOY_BASE_DOMAIN)"
[ -n "$BASE_DOMAIN" ] || BASE_DOMAIN="apps.deployflow.test"

# ---------------------------------------------------------------- stack up
info "Building and starting the control plane (base compose file; first build can take several minutes)"
plan "Using docker-compose.yml only — the dev override (docker-compose.override.yml) is NOT loaded, so no bind-mounted host tree / public/build pitfalls."
compose up -d --build
info "Running migrations"
compose --profile tools run --rm migrate

info "Waiting for http://127.0.0.1:$APP_PORT_VALUE/healthz"
READY=0
for _ in $(seq 1 60); do
  if http_get_ok "http://127.0.0.1:$APP_PORT_VALUE/healthz"; then READY=1; break; fi
  sleep 3
done
[ "$READY" = 1 ] || die "App did not become healthy in ~3 minutes. Inspect: docker compose -f docker-compose.yml logs --tail=100 app"
plan "Control plane is up."

# ---------------------------------------------------------------- demo seed
if [ "$DEMO" = 1 ]; then
  info "Seeding demo data (demo@deployflow.test / DemoPassword123! — local only, documented in README)"
  compose exec -T app php artisan db:seed --class=DemoSeeder
fi

# ---------------------------------------------------------------- workers
if [ "$WITH_WORKERS" = 1 ]; then
  info "Registering workers"
  command -v curl >/dev/null 2>&1 || die "curl is required for worker registration (--with-workers). Install curl or register workers manually (README Step 5)."
  BOOTSTRAP="$(env_get WORKER_BOOTSTRAP_TOKEN)"
  [ -n "$BOOTSTRAP" ] || die "WORKER_BOOTSTRAP_TOKEN is empty in .env — cannot register workers."

  register_worker() {
    # register_worker NAME TYPE CAPABILITIES_JSON -> echoes "id secret"
    local name="$1" type="$2" caps="$3" resp
    resp="$(curl -fsS -X POST "http://127.0.0.1:$APP_PORT_VALUE/internal/workers/register" \
      -H "X-Bootstrap-Token: $BOOTSTRAP" -H 'Content-Type: application/json' \
      -d "{\"name\":\"$name\",\"type\":\"$type\",\"version\":\"0.1.0\",\"capabilities\":$caps,\"labels\":{\"host\":\"local-docker\"},\"max_concurrency\":1}")" \
      || die "Worker registration failed for $name (is the app healthy on port $APP_PORT_VALUE?)"
    local wid wsecret
    wid="$(printf '%s' "$resp" | sed -n 's/.*"worker_id"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' | head -n1)"
    wsecret="$(printf '%s' "$resp" | sed -n 's/.*"worker_secret"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' | head -n1)"
    [ -n "$wid" ] && [ -n "$wsecret" ] || die "Could not parse registration response for $name."
    printf '%s %s' "$wid" "$wsecret"
  }

  if [ -z "$(env_get BUILD_WORKER_ID)" ]; then
    read -r BW_ID BW_SECRET <<EOF
$(register_worker "build-01" "build" '{"buildkit":"rootless","platforms":["linux/amd64"]}')
EOF
    env_set BUILD_WORKER_ID "$BW_ID"
    env_set BUILD_WORKER_SECRET "$BW_SECRET"
    plan "Registered build worker build-01 (credentials stored in .env)"
  else
    plan "Build worker already registered (BUILD_WORKER_ID present); skipping."
  fi

  if [ -z "$(env_get DEPLOY_AGENT_ID)" ]; then
    read -r DA_ID DA_SECRET <<EOF
$(register_worker "deploy-01" "deploy" '{"docker":"cli","platforms":["linux/amd64"]}')
EOF
    env_set DEPLOY_AGENT_ID "$DA_ID"
    env_set DEPLOY_AGENT_SECRET "$DA_SECRET"
    plan "Registered deployment agent deploy-01 (credentials stored in .env)"
  else
    plan "Deployment agent already registered (DEPLOY_AGENT_ID present); skipping."
  fi

  chmod 600 .env 2>/dev/null || true
  info "Starting BuildKit + build worker + deployment agent"
  compose --profile workers up -d --build buildkit build-worker deployment-agent
  sleep 15
  compose --profile workers logs deployment-agent 2>/dev/null | grep -q worker_started \
    && plan "ok      deployment-agent started" \
    || warn "deployment-agent start not seen in logs yet — check: docker compose -f docker-compose.yml --profile workers logs deployment-agent"
  compose --profile workers logs build-worker 2>/dev/null | grep -q worker_started \
    && plan "ok      build-worker started" \
    || warn "build-worker start not seen in logs yet — check: docker compose -f docker-compose.yml --profile workers logs build-worker"
fi

# ---------------------------------------------------------------- hosts hints
info "Deployed-app hostnames"
plan "Deployed apps get hostnames like <env>.<app>.$BASE_DOMAIN (demo: staging.demo.$BASE_DOMAIN)."
plan "Your OS resolver must map them to 127.0.0.1 (hosts files have no wildcards — one line per hostname):"
plan "  127.0.0.1 $BASE_DOMAIN"
[ "$DEMO" = 1 ] && plan "  127.0.0.1 staging.demo.$BASE_DOMAIN"
if [ "$ADD_HOSTS" = 1 ]; then
  HOSTS_LINES="127.0.0.1 $BASE_DOMAIN"
  [ "$DEMO" = 1 ] && HOSTS_LINES="$HOSTS_LINES
127.0.0.1 staging.demo.$BASE_DOMAIN"
  printf '%s\n' "$HOSTS_LINES" | sudo tee -a /etc/hosts >/dev/null \
    && info "Appended hosts entries to /etc/hosts" \
    || warn "Could not append to /etc/hosts — add the lines above manually with sudo."
else
  plan "Re-run with --add-hosts to append these to /etc/hosts automatically (sudo)."
fi

# ---------------------------------------------------------------- summary
info "DeployFlow is installed"
plan "Dashboard:  http://localhost:$APP_PORT_VALUE"
[ "$DEMO" = 1 ] && plan "Demo login: demo@deployflow.test / DemoPassword123! (seeded, local only)"
plan "Logs:       docker compose -f docker-compose.yml logs -f --tail=100"
plan "Stop:       docker compose -f docker-compose.yml down"
plan ""
plan "Still manual (see README):"
plan "  1. GitHub App: create + install it, put its .pem at .secrets/github-app.pem and"
plan "     GITHUB_APP_* values in .env, then recreate app services (README Step 4)."
plan "  2. Webhooks: GitHub must reach your instance (public host or tunnel); localhost alone receives none."
plan "  3. Production: real domain/DNS/TLS, registry choice (GHCR), rotated secrets,"
plan "     METRICS_ENABLED + METRICS_TOKEN, PLATFORM_ADMIN_EMAILS (docs/CONFIGURATION.md)."
[ "$WITH_WORKERS" != 1 ] && plan "  4. Workers: re-run with --with-workers (or follow README Steps 5-6 manually)."
