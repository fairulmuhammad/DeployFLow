<#
.SYNOPSIS
  DeployFlow installer for Windows (PowerShell 5.1 or 7+).

.DESCRIPTION
  Mirror of scripts/install.sh: preflight checks, .env creation with
  generated secrets, an (optional) placeholder GitHub App key file, base
  Compose build/up (production-shaped: no dev override bind mount),
  migrations, and optionally demo seeding + build/deploy worker
  registration and startup.

  Deliberately NOT automated (a human must, see README):
    - creating/installing a GitHub App (browser flow at github.com),
    - editing the hosts file unless -AddHosts is passed (needs admin),
    - production DNS/TLS/registry/secrets (see docs/CONFIGURATION.md).

  Run from an unrestricted prompt if needed, e.g.:
    powershell -ExecutionPolicy Bypass -File scripts\install.ps1 -WithWorkers -Demo

  Idempotent: re-running keeps existing .env values and already-issued
  worker credentials.

.PARAMETER WithWorkers
  Register build-01/deploy-01 workers and start BuildKit + workers.
.PARAMETER Demo
  Seed demo data (demo@deployflow.test / DemoPassword123!, local only).
.PARAMETER PublicClone
  Set GIT_PUBLIC_CLONE=true (local rehearsal against PUBLIC repos only).
.PARAMETER AddHosts
  Append 127.0.0.1 hosts entries for the deploy base domain (admin required).
.PARAMETER DryRun
  Preflight + plan only; makes no changes.
.PARAMETER Force
  Continue despite warnings (e.g. unusual checkout location).
#>
param(
    [switch]$WithWorkers,
    [switch]$Demo,
    [switch]$PublicClone,
    [switch]$AddHosts,
    [switch]$DryRun,
    [switch]$Force
)

$ErrorActionPreference = 'Stop'

function Step($msg) { Write-Host "`n==> $msg" -ForegroundColor Cyan }
function Plan($msg) { Write-Host "  $msg" }
function Warn($msg) { Write-Host "WARN: $msg" -ForegroundColor Yellow }
function Die($msg) { throw "ERROR: $msg" }

$RootDir = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
Set-Location $RootDir
if (-not (Test-Path docker-compose.yml)) {
    Die "docker-compose.yml not found in $RootDir - run this from a DeployFlow clone."
}

# If pwsh is running inside WSL, steer to the bash installer instead:
# paths/permissions/ports behave differently across the boundary.
if ($env:WSL_DISTRO_NAME) {
    Warn "You appear to be inside WSL2. Prefer: bash scripts/install.sh (runs against the WSL-native Docker Engine)."
    if (-not $Force -and -not $DryRun) { Die "Re-run inside WSL with install.sh, or pass -Force to continue here." }
}

function EnvGet([string]$Key, [string]$File = '.env') {
    if (-not (Test-Path $File)) { return '' }
    $line = Get-Content $File | Where-Object { $_ -match "^$([regex]::Escape($Key))=" } | Select-Object -Last 1
    if ($null -eq $line) { return '' }
    return $line.Substring($Key.Length + 1)
}

function EnvSet([string]$Key, [string]$Value, [string]$File = '.env') {
    $lines = @()
    if (Test-Path $File) { $lines = @(Get-Content $File) }
    $found = $false
    for ($i = 0; $i -lt $lines.Count; $i++) {
        if ($lines[$i] -match "^$([regex]::Escape($Key))=") {
            $lines[$i] = "$Key=$Value"
            $found = $true
        }
    }
    if (-not $found) { $lines += "$Key=$Value" }
    $utf8NoBom = New-Object System.Text.UTF8Encoding($false)
    [System.IO.File]::WriteAllLines((Join-Path $RootDir $File), [string[]]$lines, $utf8NoBom)
}

function RandomB64([int]$Bytes = 32) {
    $buf = New-Object byte[] $Bytes
    [System.Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($buf)
    return [Convert]::ToBase64String($buf)
}

function RandomHex([int]$Bytes = 24) {
    $buf = New-Object byte[] $Bytes
    [System.Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($buf)
    return ([BitConverter]::ToString($buf) -replace '-', '').ToLower()
}

function Compose([string[]]$Args) {
    & docker compose -f docker-compose.yml @Args
    if ($LASTEXITCODE -ne 0) { Die "docker compose $($Args -join ' ') failed (exit $LASTEXITCODE)." }
}

function Test-PortBusy([int]$Port) {
    $conn = Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue
    return ($null -ne $conn)
}

# ------------------------------------------------------------------ preflight
Step 'Preflight checks'
Plan "OS: Windows (PowerShell $($PSVersionTable.PSVersion))  dir: $RootDir"

$failures = 0
foreach ($cmd in @(@{ Name = 'git'; Hint = 'install Git for Windows: https://git-scm.com/download/win' },
                    @{ Name = 'docker'; Hint = 'install Docker Desktop: https://docs.docker.com/desktop/setup/install/windows-install/' })) {
    if (Get-Command $cmd.Name -ErrorAction SilentlyContinue) {
        Plan "ok      $($cmd.Name)"
    } else {
        Warn "missing $($cmd.Name) - $($cmd.Hint)"
        $failures++
    }
}
if (Get-Command docker -ErrorAction SilentlyContinue) {
    docker compose version *> $null
    if ($LASTEXITCODE -eq 0) { Plan 'ok      docker compose v2' }
    else { Warn 'Docker Compose v2 plugin not found (''docker compose'' unavailable) - enable it in Docker Desktop.'; $failures++ }

    docker info *> $null
    if ($LASTEXITCODE -eq 0) { Plan 'ok      docker daemon reachable' }
    else { Warn 'Docker daemon not reachable - start Docker Desktop and wait for it to finish starting.'; $failures++ }
}

# Windows notes that differ from Linux (see README "Windows vs Linux"):
# - paths in compose must use forward slashes (this repo's compose does);
# - NTFS bind mounts under Docker Desktop can delay Traefik config pickup
#   (the agent re-publishes on verify retries to compensate);
# - ports 80/443 are often taken by IIS/XAMPP - the checks below catch that.
$appPort = 8000
if ($env:APP_PORT) { $appPort = [int]$env:APP_PORT }
$traefikHttpPort = 80
if ($env:TRAEFIK_HTTP_PORT) { $traefikHttpPort = [int]$env:TRAEFIK_HTTP_PORT }
$traefikHttpsPort = 443
if ($env:TRAEFIK_HTTPS_PORT) { $traefikHttpsPort = [int]$env:TRAEFIK_HTTPS_PORT }
foreach ($p in @($appPort, $traefikHttpPort, $traefikHttpsPort)) {
    if (Test-PortBusy $p) {
        Warn "port $p already in use on this host. Free it, or set APP_PORT / TRAEFIK_HTTP_PORT / TRAEFIK_HTTPS_PORT in .env (or the environment) to alternatives."
    }
}
Plan "ports: app=$appPort traefik=$traefikHttpPort/$traefikHttpsPort (override via TRAEFIK_HTTP_PORT/TRAEFIK_HTTPS_PORT) registry=5000 (loopback) s3mock=9000"

if ($DryRun) {
    Step 'Dry run - planned actions (no changes made)'
    Plan '1. Create .env from .env.example if missing; generate APP_KEY/bootstrap token (fresh installs also get DB/Redis passwords).'
    Plan '2. Create .secrets/github-app.pem placeholder if missing (real GitHub App key replaces it).'
    Plan '3. docker compose -f docker-compose.yml up -d --build  (base file only: no dev override bind mount)'
    Plan '4. Run migrations (tools profile) and wait for /healthz.'
    if ($Demo) { Plan '5. Seed demo data (DemoSeeder: demo@deployflow.test / DemoPassword123!).' }
    if ($WithWorkers) { Plan '6. Register build-01 (build) + deploy-01 (deploy) workers, store credentials in .env, start buildkit/build-worker/deployment-agent.' }
    if ($PublicClone) { Plan '7. Set GIT_PUBLIC_CLONE=true (local rehearsal against PUBLIC repos only).' }
    if ($AddHosts) { Plan '8. Append 127.0.0.1 hosts entries for the deploy base domain (admin required).' }
    if ($failures -ne 0) { Warn "$failures preflight check(s) failed - fix them before a real run." }
    exit 0
}

if ($failures -ne 0) { Die "Preflight failed ($failures issue(s) above). Fix them and re-run." }

# ------------------------------------------------------------------ .env
Step 'Environment (.env)'
$freshEnv = $false
if (-not (Test-Path .env)) {
    Copy-Item .env.example .env
    $freshEnv = $true
    Step 'Created .env from .env.example'
}

if (-not (EnvGet 'APP_KEY')) {
    EnvSet 'APP_KEY' ("base64:" + (RandomB64 32))
    Step 'Generated APP_KEY'
}
if (-not (EnvGet 'WORKER_BOOTSTRAP_TOKEN')) {
    EnvSet 'WORKER_BOOTSTRAP_TOKEN' (RandomHex 24)
    Step 'Generated WORKER_BOOTSTRAP_TOKEN (rotate it after worker provisioning; see README Step 5)'
}
if ($freshEnv) {
    # Redis password is runtime-only auth (safe to (re)generate). The
    # Postgres app-user password is baked into the database on FIRST init
    # of its volume and can never be rotated from .env afterwards - only
    # generate it when no volume exists yet. (The compose project name is
    # pinned to 'deployflow', hence the volume name below.)
    EnvSet 'REDIS_PASSWORD' (RandomHex 24)
    $composeProjectLine = docker compose -f docker-compose.yml config 2>$null | Select-String -Pattern '^name:\s*(\S+)' | Select-Object -First 1
    $composeProject = if ($composeProjectLine) { $composeProjectLine.Matches[0].Groups[1].Value } else { (Split-Path $RootDir -Leaf).ToLower() }
    $pgVolume = "${composeProject}_postgres-data"
    docker volume inspect $pgVolume *> $null
    if ($LASTEXITCODE -eq 0) {
        Warn "Existing Postgres volume '$pgVolume' found: keeping DB_PASSWORD from .env.example. If Postgres auth fails, this volume was initialized with a different DB_PASSWORD - restore that value in .env, or intentionally reset everything with 'docker compose down -v' (DELETES ALL DATA)."
    } else {
        EnvSet 'DB_PASSWORD' (RandomHex 24)
        EnvSet 'POSTGRES_ADMIN_PASSWORD' (RandomHex 24)
        Step 'Generated database passwords (the new Postgres volume will be initialized with them)'
    }
    Step 'Generated Redis password (fresh install)'
} else {
    Plan 'Existing .env kept as-is (passwords/secrets are never rotated by re-runs).'
}
if ($PublicClone) {
    EnvSet 'GIT_PUBLIC_CLONE' 'true'
    Warn 'GIT_PUBLIC_CLONE=true: anonymous cloning of PUBLIC repositories only (local rehearsal). Private repos fail closed; unset it for real use.'
}

# GitHub App key mount point: the file MUST exist (even empty), otherwise
# Docker creates a DIRECTORY at that path and the real key mount breaks.
New-Item -ItemType Directory -Force -Path .secrets | Out-Null
$pemPath = Join-Path .secrets 'github-app.pem'
if (-not (Test-Path $pemPath)) {
    New-Item -ItemType File -Path $pemPath | Out-Null
    Step 'Created placeholder .secrets/github-app.pem (empty). For real GitHub App deploys, replace it with your App private key (.pem) - see README Step 4.'
}

$appPortValue = EnvGet 'APP_PORT'
if (-not $appPortValue) { $appPortValue = "$appPort" }
$baseDomain = EnvGet 'DEPLOY_BASE_DOMAIN'
if (-not $baseDomain) { $baseDomain = 'apps.deployflow.test' }

# ------------------------------------------------------------------ stack up
Step 'Building and starting the control plane (base compose file; first build can take several minutes)'
Plan 'Using docker-compose.yml only - the dev override (docker-compose.override.yml) is NOT loaded, so no bind-mounted host tree / public/build pitfalls.'
Compose @('up', '-d', '--build')
Step 'Running migrations'
Compose @('--profile', 'tools', 'run', '--rm', 'migrate')

Step "Waiting for http://127.0.0.1:$appPortValue/healthz"
$ready = $false
for ($i = 0; $i -lt 60; $i++) {
    try {
        $resp = Invoke-WebRequest -UseBasicParsing -TimeoutSec 5 -Uri "http://127.0.0.1:$appPortValue/healthz"
        if ($resp.StatusCode -eq 200) { $ready = $true; break }
    } catch { }
    Start-Sleep -Seconds 3
}
if (-not $ready) { Die "App did not become healthy in ~3 minutes. Inspect: docker compose -f docker-compose.yml logs --tail=100 app" }
Plan 'Control plane is up.'

# ------------------------------------------------------------------ demo seed
if ($Demo) {
    Step 'Seeding demo data (demo@deployflow.test / DemoPassword123! - local only, documented in README)'
    Compose @('exec', '-T', 'app', 'php', 'artisan', 'db:seed', '--class=DemoSeeder')
}

# ------------------------------------------------------------------ workers
if ($WithWorkers) {
    Step 'Registering workers'
    $bootstrap = EnvGet 'WORKER_BOOTSTRAP_TOKEN'
    if (-not $bootstrap) { Die 'WORKER_BOOTSTRAP_TOKEN is empty in .env - cannot register workers.' }

    function Register-Worker([string]$Name, [string]$Type, [hashtable]$Capabilities) {
        $body = @{
            name            = $Name
            type            = $Type
            version         = '0.1.0'
            capabilities    = $Capabilities
            labels          = @{ host = 'local-docker' }
            max_concurrency = 1
        } | ConvertTo-Json -Compress
        try {
            $resp = Invoke-RestMethod -Method Post -TimeoutSec 30 `
                -Uri "http://127.0.0.1:$appPortValue/internal/workers/register" `
                -Headers @{ 'X-Bootstrap-Token' = $bootstrap } `
                -ContentType 'application/json' -Body $body
        } catch {
            Die "Worker registration failed for $Name (is the app healthy on port $appPortValue?): $_"
        }
        if (-not $resp.data.worker_id -or -not $resp.data.worker_secret) {
            Die "Could not parse registration response for $Name."
        }
        return @($resp.data.worker_id, $resp.data.worker_secret)
    }

    if (-not (EnvGet 'BUILD_WORKER_ID')) {
        $bw = Register-Worker 'build-01' 'build' @{ buildkit = 'rootless'; platforms = @('linux/amd64') }
        EnvSet 'BUILD_WORKER_ID' $bw[0]
        EnvSet 'BUILD_WORKER_SECRET' $bw[1]
        Plan 'Registered build worker build-01 (credentials stored in .env)'
    } else {
        Plan 'Build worker already registered (BUILD_WORKER_ID present); skipping.'
    }

    if (-not (EnvGet 'DEPLOY_AGENT_ID')) {
        $da = Register-Worker 'deploy-01' 'deploy' @{ docker = 'cli'; platforms = @('linux/amd64') }
        EnvSet 'DEPLOY_AGENT_ID' $da[0]
        EnvSet 'DEPLOY_AGENT_SECRET' $da[1]
        Plan 'Registered deployment agent deploy-01 (credentials stored in .env)'
    } else {
        Plan 'Deployment agent already registered (DEPLOY_AGENT_ID present); skipping.'
    }

    Step 'Starting BuildKit + build worker + deployment agent'
    Compose @('--profile', 'workers', 'up', '-d', '--build', 'buildkit', 'build-worker', 'deployment-agent')
    Start-Sleep -Seconds 15
    $agentLogs = docker compose -f docker-compose.yml --profile workers logs deployment-agent 2>$null | Out-String
    if ($agentLogs -match 'worker_started') { Plan 'ok      deployment-agent started' }
    else { Warn 'deployment-agent start not seen in logs yet - check: docker compose -f docker-compose.yml --profile workers logs deployment-agent' }
    $buildLogs = docker compose -f docker-compose.yml --profile workers logs build-worker 2>$null | Out-String
    if ($buildLogs -match 'worker_started') { Plan 'ok      build-worker started' }
    else { Warn 'build-worker start not seen in logs yet - check: docker compose -f docker-compose.yml --profile workers logs build-worker' }
}

# ------------------------------------------------------------------ hosts hints
Step 'Deployed-app hostnames'
Plan "Deployed apps get hostnames like <env>.<app>.$baseDomain (demo: staging.demo.$baseDomain)."
Plan 'Your OS resolver must map them to 127.0.0.1 (hosts files have no wildcards - one line per hostname):'
Plan "  127.0.0.1 $baseDomain"
if ($Demo) { Plan "  127.0.0.1 staging.demo.$baseDomain" }
if ($AddHosts) {
    $hostsPath = Join-Path $env:SystemRoot 'System32\drivers\etc\hosts'
    $isAdmin = ([Security.Principal.WindowsPrincipal] [Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
    $existing = Get-Content $hostsPath -Raw
    $toAdd = @()
    if ($existing -notmatch [regex]::Escape($baseDomain)) { $toAdd += "127.0.0.1 $baseDomain" }
    if ($Demo -and $existing -notmatch 'staging\.demo\.') { $toAdd += "127.0.0.1 staging.demo.$baseDomain" }
    if ($toAdd.Count -gt 0) {
        if ($isAdmin) {
            Add-Content -Path $hostsPath -Value $toAdd
            Step 'Appended hosts entries.'
        } else {
            Warn 'Not running as Administrator - add these lines to your hosts file manually (elevated editor):'
            $toAdd | ForEach-Object { Plan $_ }
        }
    } else {
        Plan 'Hosts entries already present.'
    }
} else {
    Plan 'Re-run with -AddHosts (elevated PowerShell) to append these automatically.'
}

# ------------------------------------------------------------------ summary
Step 'DeployFlow is installed'
Plan "Dashboard:  http://localhost:$appPortValue"
if ($Demo) { Plan 'Demo login: demo@deployflow.test / DemoPassword123! (seeded, local only)' }
Plan 'Logs:       docker compose -f docker-compose.yml logs -f --tail=100'
Plan 'Stop:       docker compose -f docker-compose.yml down'
Plan ''
Plan 'Still manual (see README):'
Plan '  1. GitHub App: create + install it, put its .pem at .secrets/github-app.pem and'
Plan '     GITHUB_APP_* values in .env, then recreate app services (README Step 4).'
Plan '  2. Webhooks: GitHub must reach your instance (public host or tunnel); localhost alone receives none.'
Plan '  3. Production: real domain/DNS/TLS, registry choice (GHCR), rotated secrets,'
Plan '     METRICS_ENABLED + METRICS_TOKEN, PLATFORM_ADMIN_EMAILS (docs/CONFIGURATION.md).'
if (-not $WithWorkers) { Plan '  4. Workers: re-run with -WithWorkers (or follow README Steps 5-6 manually).' }
