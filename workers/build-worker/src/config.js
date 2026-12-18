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
  const githubAppId = typeof env.GITHUB_APP_ID === 'string' ? env.GITHUB_APP_ID.trim() : '';
  if (githubAppId === '') {
    errors.push('GITHUB_APP_ID is required.');
  } else if (!/^[1-9][0-9]*$/.test(githubAppId)) {
    errors.push('GITHUB_APP_ID must be a positive integer.');
  }

  let githubAppPrivateKeyPath = '';
  const rawPrivateKeyPath = typeof env.GITHUB_APP_PRIVATE_KEY_PATH === 'string'
    ? env.GITHUB_APP_PRIVATE_KEY_PATH.trim()
    : '';
  if (rawPrivateKeyPath === '') {
    errors.push('GITHUB_APP_PRIVATE_KEY_PATH is required.');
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
    buildkitHost,
    maxConcurrency,
    heartbeatIntervalMs,
    leaseSeconds,
    requestTimeoutMs,
  };
}
