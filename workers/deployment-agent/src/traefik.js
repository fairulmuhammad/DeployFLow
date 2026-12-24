/**
 * Traefik traffic activation primitives (DF-025, WORKER-CONTRACTS §13).
 *
 * - `buildTraefikConfig` renders the per-environment dynamic config (file
 *   provider): one Host router -> one loadBalancer service pointing at the
 *   freshly deployed container (`http://<container-ip>:<container-port>`).
 * - `writeTraefikConfig` applies it atomically: write a temp file in the
 *   SAME directory, fsync, then rename over `<environmentId>.yml` (Traefik
 *   watches the directory and picks the rename up atomically). Any failure
 *   removes the temp file best-effort and leaves the previous config
 *   intact, then throws TRAFFIC_SWITCH_FAILED at step `activate`.
 * - `verifyRoute` polls the public route through Traefik with an explicit
 *   `Host:` header until a success status, exhaustion, or abort.
 * - `removeTraefikConfig` deletes the environment file (restore path when
 *   no previous release exists).
 *
 * Every activation failure is a DeployError TRAFFIC_SWITCH_FAILED pinned
 * to step `activate` (non-retriable unless stated); caller aborts surface
 * as CancelledError at `activate`.
 */

import { randomUUID } from 'node:crypto';
import fs from 'node:fs/promises';
import http from 'node:http';
import https from 'node:https';
import path from 'node:path';
import { CancelledError, DeployError } from './errors.js';
import { sleep as defaultSleep } from './process.js';

/** Public host grammar (contracts: `^[A-Za-z0-9.-]+$`). */
export const PUBLIC_HOST_RE = /^[A-Za-z0-9.-]+$/;

/** Environment id grammar (same UUID shape as config.js validates). */
const ENVIRONMENT_ID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

/**
 * @param {string} message
 * @returns {DeployError}
 */
function trafficFailed(message) {
  return new DeployError('TRAFFIC_SWITCH_FAILED', message, { step: 'activate', retriable: false });
}

/**
 * Route-verification exhaustion (distinct from write/switch failures):
 * the config was written but the public route never answered successfully.
 *
 * @param {string} message
 * @returns {DeployError}
 */
function routeVerifyFailed(message) {
  return new DeployError('ROUTE_VERIFY_FAILED', message, { step: 'activate', retriable: true });
}

/**
 * Render the per-environment Traefik dynamic config (pure).
 *
 * @param {{ routerName: string, publicHost: string, serviceUrl: string }} input
 * @returns {string} YAML document (trailing newline included)
 */
export function buildTraefikConfig({ routerName, publicHost, serviceUrl } = {}) {
  if (typeof routerName !== 'string' || !/^df-[a-z0-9]+$/.test(routerName)) {
    throw trafficFailed('Traffic router name is invalid.');
  }
  if (typeof publicHost !== 'string' || !PUBLIC_HOST_RE.test(publicHost)) {
    throw trafficFailed('Public host is invalid.');
  }
  if (typeof serviceUrl !== 'string' || !/^http:\/\/[^\s]+$/.test(serviceUrl)) {
    throw trafficFailed('Service URL is invalid.');
  }
  return [
    'http:',
    '  routers:',
    `    ${routerName}:`,
    `      rule: Host(\`${publicHost}\`)`,
    '      entryPoints:',
    '        - web',
    `      service: ${routerName}`,
    '  services:',
    `    ${routerName}:`,
    '      loadBalancer:',
    '        servers:',
    `          - url: ${serviceUrl}`,
    '',
  ].join('\n');
}

/**
 * Atomically write `<dir>/<environmentId>.yml` (temp + fsync + rename).
 *
 * @param {string} dir Traefik dynamic config directory (shared with Traefik)
 * @param {string} environmentId Environment UUID (file basename)
 * @param {string} content YAML from buildTraefikConfig
 * @param {{ renameFn?: (from: string, to: string) => Promise<void>, random?: () => string }} [deps]
 * @returns {Promise<string>} final path
 * @throws {DeployError} TRAFFIC_SWITCH_FAILED on any failure (previous file intact)
 */
export async function writeTraefikConfig(dir, environmentId, content, deps = {}) {
  const renameFn = typeof deps.renameFn === 'function' ? deps.renameFn : fs.rename;
  const randomFn = typeof deps.random === 'function' ? deps.random : () => randomUUID();
  if (typeof dir !== 'string' || dir === ''
    || typeof environmentId !== 'string' || !ENVIRONMENT_ID_RE.test(environmentId)
    || typeof content !== 'string' || content === '') {
    throw trafficFailed('Traffic configuration is invalid.');
  }
  const finalPath = path.join(dir, `${environmentId}.yml`);

  // One atomic publish: temp file in the same directory, fsync, rename.
  // On any failure the temp file is removed and the previous config (or
  // its absence) is left untouched.
  const publishOnce = async () => {
    const tmpPath = path.join(dir, `.${environmentId}.yml.tmp-${randomFn()}`);
    let handle = null;
    try {
      handle = await fs.open(tmpPath, 'w', 0o644);
      await handle.writeFile(content);
      await handle.sync();
      await handle.close();
      handle = null;
      await renameFn(tmpPath, finalPath);
    } catch (error) {
      if (handle) {
        try {
          await handle.close();
        } catch {
          // Best-effort only.
        }
      }
      try {
        await fs.rm(tmpPath, { force: true });
      } catch {
        // Best-effort: the temp file must not linger as a half-written config.
      }
      throw error;
    }
  };

  try {
    await publishOnce();
  } catch {
    throw trafficFailed('Writing the traffic configuration failed.');
  }
  // DF-034 rehearsal: some file watchers (Docker Desktop bind mounts)
  // miss the first rename event, so Traefik kept 404ing during
  // activation. Publishing the same content a second time atomically
  // (never truncate-in-place: a watcher could observe an empty config
  // mid-rewrite, and a failed in-place rewrite could strand a partial
  // file) makes the config visible to watchers that only fire on the
  // second event. Best-effort: the first publish already landed
  // atomically, so a second-publish failure leaves a valid config.
  try {
    await publishOnce();
  } catch {
    // Ignore: first publish succeeded atomically.
  }
  return finalPath;
}

/**
 * Remove `<dir>/<environmentId>.yml` (best-effort, idempotent).
 *
 * @param {string} dir
 * @param {string} environmentId
 * @param {{ rmFn?: (path: string, options?: any) => Promise<void> }} [deps]
 */
export async function removeTraefikConfig(dir, environmentId, deps = {}) {
  const rmFn = typeof deps.rmFn === 'function' ? deps.rmFn : fs.rm;
  if (typeof dir !== 'string' || dir === ''
    || typeof environmentId !== 'string' || !ENVIRONMENT_ID_RE.test(environmentId)) {
    throw trafficFailed('Traffic configuration is invalid.');
  }
  try {
    await rmFn(path.join(dir, `${environmentId}.yml`), { force: true });
  } catch {
    // Best-effort restore helper: never mask the original failure.
  }
}

/**
 * Default route-verify transport: a minimal fetch-shaped HTTP client.
 *
 * Node's global `fetch` (undici) treats `Host` as a forbidden header and
 * silently drops caller-supplied values, so a request built with
 * `fetch(url, { headers: { Host } })` reaches Traefik with
 * `Host: <traefikHost>:<port>` and the `Host(<publicHost>)` router rule
 * never matches (DF-034 live rehearsal: every activation exhausted with
 * ROUTE_VERIFY_FAILED/404 while the rendered config was correct and
 * loaded). `node:http` honors the explicit Host header. Redirects are
 * never followed; the returned body is discard-only ({ cancel }).
 * Supported init surface: method, plain-object headers, abort signal.
 * Other fetch init options (redirect mode, body, credentials) are not
 * implemented here; the only caller (verifyRoute) needs none of them.
 *
 * @param {string} url Absolute http(s) URL
 * @param {{ method?: string, headers?: Record<string, string>, signal?: AbortSignal }} [init]
 * @returns {Promise<{ status: number, body: { cancel: () => Promise<void> } }>}
 */
export function hostHeaderFetch(url, init = {}) {
  return new Promise((resolve, reject) => {
    let target;
    try {
      target = new URL(url);
    } catch (error) {
      reject(error);
      return;
    }
    const isHttps = target.protocol === 'https:';
    const request = (isHttps ? https : http).request({
      protocol: target.protocol,
      hostname: target.hostname.replace(/^\[(.*)\]$/, '$1'),
      port: target.port === '' ? (isHttps ? 443 : 80) : Number(target.port),
      path: `${target.pathname}${target.search}`,
      method: typeof init.method === 'string' ? init.method : 'GET',
      headers: init.headers ?? {},
      signal: init.signal,
    }, (res) => {
      res.on('error', () => {});
      resolve({
        status: res.statusCode ?? 0,
        body: {
          cancel: async () => {
            res.destroy();
          },
        },
      });
    });
    request.on('error', reject);
    request.end();
  });
}

/**
 * Poll the public route through Traefik until a success status appears.
 * Each attempt sends an explicit `Host: <publicHost>` header (the agent
 * reaches Traefik directly on the internal network, not via DNS), does not
 * follow redirects, and is bounded by a per-attempt timeout (manual
 * controller + ref'd timer combined with the caller signal).
 *
 * @param {{
 *   traefikHost: string,
 *   traefikPort?: number,
 *   publicHost: string,
 *   path: string,
 *   successStatuses: number[],
 *   retries: number,
 *   intervalSeconds: number,
 *   timeoutSeconds: number,
 *   signal?: AbortSignal,
 *   fetchImpl?: (url: string, init?: object) => Promise<{ status: number, body?: { cancel?: () => Promise<void> } }>,
 *   sleep?: (ms: number, signal?: AbortSignal) => Promise<void>,
 *   onRetry?: (attempt: number) => Promise<void> | void,
 * }} options
 * @returns {Promise<{ attempts: number, status: number }>}
 * @throws {DeployError} ROUTE_VERIFY_FAILED (retriable) on exhaustion
 * @throws {CancelledError} on caller abort (step activate)
 */
export async function verifyRoute(options) {
  const {
    traefikHost,
    traefikPort = 80,
    publicHost,
    path: routePath,
    successStatuses = [200],
    retries = 0,
    intervalSeconds = 1,
    timeoutSeconds = 1,
    signal,
    fetchImpl = hostHeaderFetch,
    sleep = defaultSleep,
    onRetry,
  } = options ?? {};

  const fetchFn = typeof fetchImpl === 'function' ? fetchImpl : hostHeaderFetch;
  const sleepFn = typeof sleep === 'function' ? sleep : defaultSleep;
  const statuses = Array.isArray(successStatuses) ? successStatuses : [];
  const totalAttempts = (Number.isInteger(retries) && retries >= 0 ? retries : 0) + 1;
  const intervalMs = Number.isFinite(intervalSeconds) && intervalSeconds > 0 ? intervalSeconds * 1000 : 0;
  const timeoutMs = Number.isFinite(timeoutSeconds) && timeoutSeconds > 0 ? timeoutSeconds * 1000 : 1000;
  const hostPart = String(traefikHost).includes(':') && !String(traefikHost).startsWith('[')
    ? `[${traefikHost}]`
    : String(traefikHost);
  const url = `http://${hostPart}:${traefikPort}${routePath}`;

  for (let attempt = 0; attempt < totalAttempts; attempt += 1) {
    if (signal?.aborted) {
      throw new CancelledError('Job was cancelled.', { step: 'activate' });
    }

    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), timeoutMs);
    const onCallerAbort = () => controller.abort();
    if (signal) {
      if (signal.aborted) {
        clearTimeout(timer);
        throw new CancelledError('Job was cancelled.', { step: 'activate' });
      }
      signal.addEventListener('abort', onCallerAbort, { once: true });
    }

    let response;
    let fetchError;
    try {
      response = await fetchFn(url, {
        method: 'GET',
        redirect: 'manual',
        headers: { Host: publicHost, Accept: 'application/json' },
        signal: controller.signal,
      });
    } catch (error) {
      fetchError = error;
    } finally {
      clearTimeout(timer);
      signal?.removeEventListener('abort', onCallerAbort);
    }

    if (signal?.aborted) {
      throw new CancelledError('Job was cancelled.', { step: 'activate' });
    }

    if (!fetchError && response && typeof response.status === 'number') {
      const status = response.status;
      try {
        await response.body?.cancel?.();
      } catch {
        // Best-effort socket cleanup only; bodies are never read/logged.
      }
      if (statuses.includes(status)) {
        return { attempts: attempt + 1, status };
      }
    }

    if (attempt < totalAttempts - 1 && intervalMs > 0) {
      // DF-034: give the caller a chance to re-touch the dynamic
      // config between attempts (watchers on some bind mounts miss
      // the initial rename; a rewrite generates a fresh event).
      if (typeof onRetry === 'function') {
        try {
          await onRetry(attempt + 1);
        } catch {
          // Best-effort only; verification outcome stays authoritative.
        }
      }
      await sleepFn(intervalMs, signal);
      if (signal?.aborted) {
        throw new CancelledError('Job was cancelled.', { step: 'activate' });
      }
    }
  }

  throw routeVerifyFailed('Verifying the activated route failed.');
}
