/**
 * Build worker configuration loaded from environment variables.
 *
 * Validation fails closed with clear messages and NEVER prints secret values
 * (WORKER_SECRET, private key path contents, etc.).
 */

import os from 'node:os';
import path from 'node:path';
import { ConfigError } from './errors.js';

export const WORKER_VERSION = '0.1.0';
export const DEFAULT_WORKSPACE_ROOT = path.join(os.tmpdir(), 'deployflow-build-worker');
export const DEFAULT_BUILDKIT_HOST = 'unix:///run/buildkit/buildkitd.sock';

const UUID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

export const DEFAULT_REGISTRY_PUSH_TIMEOUT_MS = 600_000;
export const DEFAULT_REGISTRY_PUSH_RETRIES = 3;
export const DEFAULT_REGISTRY_SCHEME = 'https';

const HOST_LABEL_RE = /^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/i;
export const REGISTRY_REPOSITORY_RE = /^[a-z0-9]+(?:[._-]+[a-z0-9]+)*(?:\/[a-z0-9]+(?:[._-]+[a-z0-9]+)*)*$/;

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
 * Default registry scheme for a host: plain http only for local registries
 * (localhost, *.local, *.test, *.internal, loopback/private IP literals),
 * https otherwise. A port (e.g. :5000) never implies http — mirrors the
 * control-plane LocalRegistry derivation.
 *
 * @param {string} host Validated `host[:port]`.
 * @returns {'http' | 'https'}
 */
export function defaultRegistryScheme(host) {
  const normalized = String(host ?? '').toLowerCase();
  const hostname = normalized.startsWith('[')
    ? normalized.slice(1, normalized.indexOf(']'))
    : normalized.split(':')[0];
  if (hostname === 'localhost'
    || hostname.endsWith('.local')
    || hostname.endsWith('.test')
    || hostname.endsWith('.internal')) {
    return 'http';
  }
  if (/^127\./.test(hostname) || hostname === '::1') return 'http';
  if (/^10\./.test(hostname) || /^192\.168\./.test(hostname)) return 'http';
  const private172 = /^172\.(\d+)\./.exec(hostname);
  if (private172 && Number(private172[1]) >= 16 && Number(private172[1]) <= 31) return 'http';
  return DEFAULT_REGISTRY_SCHEME;
}

/**
 * Resolve the registry scheme: an explicit 'http'/'https' wins, otherwise
 * the local-vs-remote default applies.
 *
 * @param {string} host
 * @param {string | undefined | null} explicit
 * @returns {'http' | 'https'}
 */
export function resolveRegistryScheme(host, explicit) {
  if (explicit === 'http' || explicit === 'https') return explicit;
  return defaultRegistryScheme(host);
}

/** @param {unknown} value */
function isBlank(value) {
  return typeof value !== 'string' || value.trim() === '';
}

/**
 * Validate that BUILDKIT_HOST points at a rootless BuildKit daemon, never a
 * Docker socket.
 *
 * @param {string} raw
 * @returns {string}
 */
export function validateBuildkitHost(raw) {
  if (isBlank(raw)) {
    throw new ConfigError('BUILDKIT_HOST is required (e.g. unix:///run/buildkit/buildkitd.sock).');
  }

  const host = raw.trim();

  if (/[\s\x00-\x1f\x7f]/.test(host)) {
    throw new ConfigError('BUILDKIT_HOST must not contain whitespace or control characters.');
  }

  const lower = host.toLowerCase();

  if (!(lower.startsWith('unix://') || lower.startsWith('tcp://'))) {
    throw new ConfigError('BUILDKIT_HOST must use the rootless buildkit unix:// or tcp:// transport.');
  }

  if (lower.includes('docker.sock') || lower.includes('/var/run/docker')) {
    throw new ConfigError('BUILDKIT_HOST must never point at the Docker socket.');
  }

  if (lower.startsWith('unix://')) {
    const socketPath = host.slice('unix://'.length);
    if (socketPath.length === 0 || !socketPath.startsWith('/')) {
      throw new ConfigError('BUILDKIT_HOST unix:// must include an absolute socket path.');
    }
  } else {
    const address = host.slice('tcp://'.length);
    if (address.length === 0) {
      throw new ConfigError('BUILDKIT_HOST tcp:// must include a host and port.');
    }
  }

  return host;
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
 *   workerType: 'build',
 *   workspaceRoot: string,
 *   githubAppId: string,
 *   githubAppPrivateKeyPath: string,
 *   buildkitHost: string,
 *   registryHost: string,
 *   registryPushHost: string | null,
 *   registryScheme: 'http' | 'https',
 *   registryUsername: string | null,
 *   registryPassword: string | null,
 *   registryRepositoryPrefix: string | null,
 *   registryPushTimeoutMs: number,
 *   registryPushRetries: number,
 *   maxConcurrency: number,
 *   heartbeatIntervalMs: number,
 *   leaseSeconds: number,
 *   requestTimeoutMs: number,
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
    ? 'build'
    : env.WORKER_TYPE.trim();
  if (rawWorkerType !== 'build') {
    errors.push("WORKER_TYPE must be 'build' for the build worker.");
  }

  // --- WORKSPACE_ROOT ----------------------------------------------------
  let workspaceRoot = '';
  const rawWorkspaceRoot = env.WORKSPACE_ROOT;
  const candidateRoot = isBlank(rawWorkspaceRoot) ? DEFAULT_WORKSPACE_ROOT : rawWorkspaceRoot.trim();
  if (/[\x00-\x1f\x7f]/.test(candidateRoot)) {
    errors.push('WORKSPACE_ROOT must not contain control characters.');
  } else {
    const resolved = path.resolve(candidateRoot);
    if (resolved === path.parse(resolved).root) {
      errors.push('WORKSPACE_ROOT must not be a filesystem root.');
    } else {
      workspaceRoot = resolved;
    }
  }

  // --- GitHub App credentials -------------------------------------------
  // DF-034: GIT_PUBLIC_CLONE=true opts into anonymous cloning of PUBLIC
  // repositories only (staging rehearsals without an App key). Default
  // (unset) keeps the fail-closed App requirement. The flag is read in
  // cli.js too; keep both in sync.
  const publicClone = env.GIT_PUBLIC_CLONE === 'true';
  const githubAppId = typeof env.GITHUB_APP_ID === 'string' ? env.GITHUB_APP_ID.trim() : '';
  if (githubAppId === '') {
    if (!publicClone) errors.push('GITHUB_APP_ID is required.');
  } else if (!/^[1-9][0-9]*$/.test(githubAppId)) {
    errors.push('GITHUB_APP_ID must be a positive integer.');
  }

  let githubAppPrivateKeyPath = '';
  const rawPrivateKeyPath = typeof env.GITHUB_APP_PRIVATE_KEY_PATH === 'string'
    ? env.GITHUB_APP_PRIVATE_KEY_PATH.trim()
    : '';
  if (rawPrivateKeyPath === '') {
    if (!publicClone) errors.push('GITHUB_APP_PRIVATE_KEY_PATH is required.');
  } else if (/[\x00-\x1f\x7f]/.test(rawPrivateKeyPath)) {
    errors.push('GITHUB_APP_PRIVATE_KEY_PATH must not contain control characters.');
  } else {
    githubAppPrivateKeyPath = path.resolve(rawPrivateKeyPath);
  }

  // --- BUILDKIT_HOST -----------------------------------------------------
  let buildkitHost = '';
  try {
    buildkitHost = validateBuildkitHost(env.BUILDKIT_HOST ?? '');
  } catch (error) {
    errors.push(error instanceof Error ? error.message : 'BUILDKIT_HOST is invalid.');
  }

  // --- Registry (DF-019 push) --------------------------------------------
  // REGISTRY_HOST is required in DF-019 because the worker pushes by digest
  // and fails closed when the job's image.registry does not match it.
  let registryHost = '';
  try {
    registryHost = validateRegistryHost(env.REGISTRY_HOST ?? '');
  } catch (error) {
    errors.push(error instanceof Error ? error.message : 'REGISTRY_HOST is invalid.');
  }

  // Optional push-target alias: when the canonical registry host is not
  // loopback-named, rootless BuildKit may still need a loopback alias for
  // plain-HTTP pushes (e.g. canonical registry:5000, push via
  // localhost:5000). The reported image_uri always uses REGISTRY_HOST.
  let registryPushHost = null;
  if (typeof env.REGISTRY_PUSH_HOST === 'string' && env.REGISTRY_PUSH_HOST.trim() !== '') {
    try {
      registryPushHost = validateRegistryHost(env.REGISTRY_PUSH_HOST);
    } catch {
      errors.push('REGISTRY_PUSH_HOST is invalid.');
    }
  }

  let registryScheme = '';
  const rawRegistryScheme = typeof env.REGISTRY_SCHEME === 'string' ? env.REGISTRY_SCHEME.trim().toLowerCase() : '';
  if (rawRegistryScheme !== '') {
    if (rawRegistryScheme !== 'http' && rawRegistryScheme !== 'https') {
      errors.push('REGISTRY_SCHEME must be http or https.');
    } else {
      registryScheme = rawRegistryScheme;
    }
  } else if (registryHost !== '') {
    registryScheme = defaultRegistryScheme(registryHost);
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

  // Optional repository prefix. The job payload repository stays
  // authoritative: the prefix is validated here but NOT enforced against
  // the payload (see README).
  let registryRepositoryPrefix = null;
  const rawRegistryRepositoryPrefix = typeof env.REGISTRY_REPOSITORY_PREFIX === 'string'
    ? env.REGISTRY_REPOSITORY_PREFIX.trim()
    : '';
  if (rawRegistryRepositoryPrefix !== '') {
    if (rawRegistryRepositoryPrefix.length > 255 || !REGISTRY_REPOSITORY_RE.test(rawRegistryRepositoryPrefix)) {
      errors.push('REGISTRY_REPOSITORY_PREFIX must be a lowercase repository path.');
    } else {
      registryRepositoryPrefix = rawRegistryRepositoryPrefix;
    }
  }

  const registryPushTimeoutMs = readInt(
    env, 'REGISTRY_PUSH_TIMEOUT_MS', DEFAULT_REGISTRY_PUSH_TIMEOUT_MS, 1, 3_600_000, errors,
  );
  const registryPushRetries = readInt(
    env, 'REGISTRY_PUSH_RETRIES', DEFAULT_REGISTRY_PUSH_RETRIES, 0, 10, errors,
  );

  // --- Numeric limits ----------------------------------------------------
  const maxConcurrency = readInt(env, 'WORKER_MAX_CONCURRENCY', 1, 1, 1000, errors);
  const heartbeatIntervalMs = readInt(env, 'HEARTBEAT_INTERVAL_MS', 30_000, 1, 3_600_000, errors);
  const leaseSeconds = readInt(env, 'LEASE_SECONDS', 90, 1, 3_600, errors);
  const requestTimeoutMs = readInt(env, 'REQUEST_TIMEOUT_MS', 15_000, 1, 300_000, errors);

  if (errors.length > 0) {
    throw new ConfigError(`Invalid worker configuration: ${errors.join(' ')}`);
  }

  return {
    controlPlaneUrl,
    workerId,
    workerSecret,
    workerType: 'build',
    workspaceRoot,
    githubAppId,
    githubAppPrivateKeyPath,
    gitPublicClone: publicClone,
    buildkitHost,
    registryHost,
    registryPushHost,
    registryScheme: /** @type {'http' | 'https'} */ (registryScheme),
    registryUsername,
    registryPassword,
    registryRepositoryPrefix,
    registryPushTimeoutMs,
    registryPushRetries,
    maxConcurrency,
    heartbeatIntervalMs,
    leaseSeconds,
    requestTimeoutMs,
  };
}
