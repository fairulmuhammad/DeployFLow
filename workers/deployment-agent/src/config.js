/**
 * Deployment-agent configuration loaded from environment variables (DF-023).
 *
 * Validation fails closed with clear messages and NEVER prints secret values
 * (WORKER_SECRET, registry password, etc.).
 *
 * Unlike the build worker this service MAY talk to a Docker socket
 * (DOCKER_HOST, default unix:///run/docker.sock): per docs/DEPLOYMENT.md §6
 * and WORKER-CONTRACTS §13 the deployment agent is the only service allowed
 * docker access, and the socket is its trust boundary.
 */

import os from 'node:os';
import path from 'node:path';
import { ConfigError } from './errors.js';

export const WORKER_VERSION = '0.1.0';
export const DEFAULT_DOCKER_HOST = 'unix:///run/docker.sock';

// No REGISTRY_SCHEME: the Docker daemon performs pulls, so an http/https
// scheme derived here would be unused. Plain-http registries are a daemon
// concern (loopback names, insecure-registries), not an agent setting.

const UUID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const HOST_LABEL_RE = /^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/i;
export const REGISTRY_REPOSITORY_RE = /^[a-z0-9]+(?:[._-]+[a-z0-9]+)*(?:\/[a-z0-9]+(?:[._-]+[a-z0-9]+)*)*$/;

/** @param {unknown} value */
function isBlank(value) {
  return typeof value !== 'string' || value.trim() === '';
}

/**
 * Validate REGISTRY_HOST: a bare `host[:port]` with no scheme, path,
 * credentials, whitespace, or control characters. Returns the lowercased
 * host (hostnames are case-insensitive).
 *
 * @param {string} raw
 * @returns {string}
 */
export function validateRegistryHost(raw) {
  if (isBlank(raw)) {
    throw new ConfigError('REGISTRY_HOST is required (e.g. registry.local:5000 or ghcr.io).');
  }
  const host = raw.trim();
  if (/[\s\x00-\x1f\x7f]/.test(host)) {
    throw new ConfigError('REGISTRY_HOST must not contain whitespace or control characters.');
  }
  if (host.includes('://') || host.includes('/') || host.includes('\\') || host.includes('@')
    || host.includes('?') || host.includes('#')) {
    throw new ConfigError('REGISTRY_HOST must be a bare host[:port] without scheme, path, or credentials.');
  }
  const colonParts = host.split(':');
  if (colonParts.length > 2) {
    throw new ConfigError('REGISTRY_HOST must be a bare host[:port].');
  }
  let hostname = host;
  if (colonParts.length === 2) {
    hostname = colonParts[0];
    const portRaw = colonParts[1];
    if (!/^\d+$/.test(portRaw)) {
      throw new ConfigError('REGISTRY_HOST port must be a number.');
    }
    const port = Number.parseInt(portRaw, 10);
    if (!Number.isSafeInteger(port) || port < 1 || port > 65_535) {
      throw new ConfigError('REGISTRY_HOST port must be between 1 and 65535.');
    }
  }
  if (hostname.length === 0 || hostname.length > 253) {
    throw new ConfigError('REGISTRY_HOST must be a bare host[:port].');
  }
  const labels = hostname.split('.');
  if (labels.some((label) => label.length === 0 || label.length > 63 || !HOST_LABEL_RE.test(label))) {
    throw new ConfigError('REGISTRY_HOST must be a bare host[:port] with valid hostname labels.');
  }
  return host.toLowerCase();
}

/**
 * Validate an optional REGISTRY_PULL_HOST alias: when set, it must be a
 * bare `host[:port]` like REGISTRY_HOST. The daemon pulls via this host
 * while validation/canonical refs keep using REGISTRY_HOST.
 *
 * @param {string} raw
 * @returns {string}
 */
export function validateRegistryPullHost(raw) {
  try {
    return validateRegistryHost(raw);
  } catch {
    throw new ConfigError('REGISTRY_PULL_HOST must be a bare host[:port] without scheme, path, or credentials.');
  }
}

/**
 * Validate DOCKER_HOST: `unix://<absolute-path>` or `tcp://<host>:<port>`
 * only. This service is the one allowed the Docker socket; ssh/npipe/other
 * transports are rejected.
 *
 * @param {string} raw
 * @returns {string}
 */
export function validateDockerHost(raw) {
  if (isBlank(raw)) {
    throw new ConfigError('DOCKER_HOST is required (e.g. unix:///run/docker.sock).');
  }
  const host = raw.trim();
  if (/[\s\x00-\x1f\x7f]/.test(host)) {
    throw new ConfigError('DOCKER_HOST must not contain whitespace or control characters.');
  }
  const lower = host.toLowerCase();
  if (lower.startsWith('unix://')) {
    const socketPath = host.slice('unix://'.length);
    if (socketPath.length === 0 || !socketPath.startsWith('/')) {
      throw new ConfigError('DOCKER_HOST unix:// must include an absolute socket path.');
    }
    return host;
  }
  if (lower.startsWith('tcp://')) {
    const address = host.slice('tcp://'.length);
    const colon = address.lastIndexOf(':');
    if (colon <= 0) {
      throw new ConfigError('DOCKER_HOST tcp:// must include a host and port.');
    }
    const tcpHost = address.slice(0, colon);
    const portRaw = address.slice(colon + 1);
    if (tcpHost.length === 0 || tcpHost.length > 253
      || tcpHost.split('.').some((label) => label.length === 0 || label.length > 63 || !HOST_LABEL_RE.test(label))) {
      throw new ConfigError('DOCKER_HOST tcp:// must include a valid host.');
    }
    if (!/^\d+$/.test(portRaw)) {
      throw new ConfigError('DOCKER_HOST tcp:// port must be a number.');
    }
    const port = Number.parseInt(portRaw, 10);
    if (!Number.isSafeInteger(port) || port < 1 || port > 65_535) {
      throw new ConfigError('DOCKER_HOST tcp:// port must be between 1 and 65535.');
    }
    return host;
  }
  throw new ConfigError('DOCKER_HOST must use the unix:// or tcp:// transport.');
}

/**
 * @param {Record<string, string | undefined>} env
 * @param {string} name
 * @param {number} defaultValue
 * @param {number} min
 * @param {number} max
 * @param {string[]} errors
 */
function readInt(env, name, defaultValue, min, max, errors) {
  const raw = env[name];
  if (raw === undefined || raw === '') return defaultValue;
  if (typeof raw !== 'string' || !/^\d+$/.test(raw.trim())) {
    errors.push(`${name} must be an integer between ${min} and ${max}.`);
    return defaultValue;
  }
  const value = Number.parseInt(raw.trim(), 10);
  if (!Number.isSafeInteger(value) || value < min || value > max) {
    errors.push(`${name} must be an integer between ${min} and ${max}.`);
    return defaultValue;
  }
  return value;
}

/**
 * @param {Record<string, string | undefined>} env
 * @returns {{
 *   controlPlaneUrl: string,
 *   workerId: string,
 *   workerSecret: string,
 *   workerType: 'deploy',
 *   dockerHost: string,
 *   deployEnvDir: string,
 *   registryHost: string,
 *   registryPullHost: string | null,
 *   registryUsername: string | null,
 *   registryPassword: string | null,
 *   maxConcurrency: number,
 *   heartbeatIntervalMs: number,
 *   requestTimeoutMs: number,
 *   traefikDynamicDir: string,
 *   traefikHost: string,
 *   traefikPort: number,
 *   slotRetentionSeconds: number,
 * }}
 */
export function loadConfig(env = process.env) {
  /** @type {string[]} */
  const errors = [];

  // --- CONTROL_PLANE_URL -------------------------------------------------
  let controlPlaneUrl = '';
  const rawControlPlaneUrl = env.CONTROL_PLANE_URL;
  if (isBlank(rawControlPlaneUrl)) {
    errors.push('CONTROL_PLANE_URL is required.');
  } else {
    try {
      const parsed = new URL(rawControlPlaneUrl.trim());
      if (parsed.protocol !== 'https:' && parsed.protocol !== 'http:') {
        errors.push('CONTROL_PLANE_URL must use http or https.');
      } else if (parsed.username !== '' || parsed.password !== '') {
        errors.push('CONTROL_PLANE_URL must not contain embedded credentials.');
      } else if (parsed.search !== '' || parsed.hash !== '') {
        errors.push('CONTROL_PLANE_URL must not contain a query string or fragment.');
      } else if (parsed.pathname !== '/' && parsed.pathname !== '') {
        errors.push('CONTROL_PLANE_URL must be a base URL without a path.');
      } else {
        controlPlaneUrl = parsed.origin;
      }
    } catch {
      errors.push('CONTROL_PLANE_URL must be a valid http(s) URL.');
    }
  }

  // --- WORKER_ID ---------------------------------------------------------
  const workerId = typeof env.WORKER_ID === 'string' ? env.WORKER_ID.trim() : '';
  if (workerId === '') {
    errors.push('WORKER_ID is required.');
  } else if (!UUID_RE.test(workerId)) {
    errors.push('WORKER_ID must be a UUID.');
  }

  // --- WORKER_SECRET -----------------------------------------------------
  const workerSecret = typeof env.WORKER_SECRET === 'string' ? env.WORKER_SECRET : '';
  if (workerSecret === '') {
    errors.push('WORKER_SECRET is required.');
  } else if (/[\x00-\x1f\x7f]/.test(workerSecret)) {
    errors.push('WORKER_SECRET must not contain control characters.');
  } else if (workerSecret.trim() !== workerSecret) {
    errors.push('WORKER_SECRET must not have leading or trailing whitespace.');
  } else if (workerSecret.length > 4096) {
    errors.push('WORKER_SECRET is too long.');
  }

  // --- WORKER_TYPE -------------------------------------------------------
  const rawWorkerType = env.WORKER_TYPE === undefined || env.WORKER_TYPE === ''
    ? 'deploy'
    : env.WORKER_TYPE.trim();
  if (rawWorkerType !== 'deploy') {
    errors.push("WORKER_TYPE must be 'deploy' for the deployment agent.");
  }

  // --- DOCKER_HOST ---------------------------------------------------------
  // This service may use the Docker socket (the trust boundary, §6/§13).
  let dockerHost = DEFAULT_DOCKER_HOST;
  try {
    dockerHost = validateDockerHost(isBlank(env.DOCKER_HOST) ? DEFAULT_DOCKER_HOST : env.DOCKER_HOST);
  } catch (error) {
    errors.push(error instanceof Error ? error.message : 'DOCKER_HOST is invalid.');
  }

  // --- DEPLOY_ENV_DIR ------------------------------------------------------
  // Parent directory for per-job env-file mkdtemp dirs (os.tmpdir() direct;
  // compose points it at a 0700 tmpfs). Never a filesystem root.
  let deployEnvDir = os.tmpdir();
  const rawDeployEnvDir = env.DEPLOY_ENV_DIR;
  const candidateDir = isBlank(rawDeployEnvDir) ? os.tmpdir() : rawDeployEnvDir.trim();
  if (/[\x00-\x1f\x7f]/.test(candidateDir)) {
    errors.push('DEPLOY_ENV_DIR must not contain control characters.');
  } else {
    const resolved = path.resolve(candidateDir);
    if (resolved === path.parse(resolved).root) {
      errors.push('DEPLOY_ENV_DIR must not be a filesystem root.');
    } else {
      deployEnvDir = resolved;
    }
  }

  // --- Registry (pull allowlist + optional pull alias/credentials) -------
  // REGISTRY_HOST is the canonical name images must match. The Docker
  // daemon performs the pull, so REGISTRY_PULL_HOST optionally names the
  // host the *daemon* should fetch from (e.g. localhost:5000 for a local
  // plain-http registry it can reach as loopback) while canonical refs and
  // validation keep using REGISTRY_HOST — same rationale as the build
  // worker's REGISTRY_PUSH_HOST.
  let registryHost = '';
  try {
    registryHost = validateRegistryHost(env.REGISTRY_HOST ?? '');
  } catch (error) {
    errors.push(error instanceof Error ? error.message : 'REGISTRY_HOST is invalid.');
  }

  let registryPullHost = null;
  if (typeof env.REGISTRY_PULL_HOST === 'string' && env.REGISTRY_PULL_HOST.trim() !== '') {
    try {
      registryPullHost = validateRegistryPullHost(env.REGISTRY_PULL_HOST);
    } catch {
      errors.push('REGISTRY_PULL_HOST must be a bare host[:port] without scheme, path, or credentials.');
    }
  }

  // Registry credentials are both-or-neither and are never logged.
  const registryUsername = typeof env.REGISTRY_USERNAME === 'string' && env.REGISTRY_USERNAME !== ''
    ? env.REGISTRY_USERNAME
    : null;
  const registryPassword = typeof env.REGISTRY_PASSWORD === 'string' && env.REGISTRY_PASSWORD !== ''
    ? env.REGISTRY_PASSWORD
    : null;
  if ((registryUsername === null) !== (registryPassword === null)) {
    errors.push('REGISTRY_USERNAME and REGISTRY_PASSWORD must be set together.');
  }
  if (registryUsername !== null && (/[\s\x00-\x1f\x7f]/.test(registryUsername) || registryUsername.length > 1024)) {
    errors.push('REGISTRY_USERNAME must not contain whitespace or control characters.');
  }
  if (registryPassword !== null && (/[\x00-\x1f\x7f]/.test(registryPassword) || registryPassword.length > 4096)) {
    errors.push('REGISTRY_PASSWORD must not contain control characters.');
  }

  // --- Traefik activation (DF-025) -----------------------------------------
  // The agent writes per-environment dynamic config into the directory
  // Traefik watches (shared host dir in compose) and verifies the public
  // route through TRAEFIK_HOST:TRAEFIK_PORT with a Host header.
  let traefikDynamicDir = '/etc/traefik/dynamic';
  const rawTraefikDir = env.TRAEFIK_DYNAMIC_DIR;
  const candidateTraefikDir = isBlank(rawTraefikDir) ? '/etc/traefik/dynamic' : rawTraefikDir.trim();
  if (/[\x00-\x1f\x7f]/.test(candidateTraefikDir)) {
    errors.push('TRAEFIK_DYNAMIC_DIR must not contain control characters.');
  } else {
    const resolved = path.resolve(candidateTraefikDir);
    if (resolved === path.parse(resolved).root) {
      errors.push('TRAEFIK_DYNAMIC_DIR must not be a filesystem root.');
    } else {
      traefikDynamicDir = resolved;
    }
  }

  let traefikHost = 'traefik';
  if (!isBlank(env.TRAEFIK_HOST)) {
    try {
      traefikHost = validateRegistryHost(env.TRAEFIK_HOST);
    } catch {
      errors.push('TRAEFIK_HOST must be a bare host[:port] without scheme, path, or credentials.');
    }
  }

  // --- Numeric limits ----------------------------------------------------
  const maxConcurrency = readInt(env, 'WORKER_MAX_CONCURRENCY', 1, 1, 1000, errors);
  const heartbeatIntervalMs = readInt(env, 'HEARTBEAT_INTERVAL_MS', 30_000, 1, 3_600_000, errors);
  const requestTimeoutMs = readInt(env, 'REQUEST_TIMEOUT_MS', 15_000, 1, 300_000, errors);
  const traefikPort = readInt(env, 'TRAEFIK_PORT', 80, 1, 65_535, errors);
  const slotRetentionSeconds = readInt(env, 'SLOT_RETENTION_SECONDS', 900, 0, 604_800, errors);

  if (errors.length > 0) {
    throw new ConfigError(`Invalid worker configuration: ${errors.join(' ')}`);
  }

  return {
    controlPlaneUrl,
    workerId,
    workerSecret,
    workerType: 'deploy',
    dockerHost,
    deployEnvDir,
    registryHost,
    registryPullHost,
    registryUsername,
    registryPassword,
    maxConcurrency,
    heartbeatIntervalMs,
    requestTimeoutMs,
    traefikDynamicDir,
    traefikHost,
    traefikPort,
    slotRetentionSeconds,
  };
}
