/**
 * HTTP health gate probe (DF-024, WORKER-CONTRACTS §6 health block).
 *
 * Replaces the DF-023 TCP-listen probe with real HTTP semantics:
 * GET `http://<container-ip>:<port><path>` until the response status is in
 * `successStatuses`, the attempt budget (`retries + 1`) is exhausted, or the
 * caller aborts. Redirects are NOT followed (`redirect: 'manual'`) — a 3xx
 * counts by its own status code against `successStatuses`.
 *
 * Exhaustion mapping (all non-retriable, step `health_check`, pinned):
 * - any HTTP response seen (none successful)        -> HEALTH_CHECK_FAILED
 * - no response, every failure a per-attempt timeout -> HEALTH_CHECK_TIMEOUT
 * - otherwise (connect errors, incl. mixed)          -> PORT_NOT_LISTENING
 *
 * Response bodies are never read or logged; they are cancelled best-effort
 * to free sockets.
 */

import { CancelledError, DeployError } from './errors.js';
import { sleep as defaultSleep } from './process.js';

/**
 * Health path grammar (SEC-16 path injection): absolute path only — no
 * scheme/authority (`//evil`), no complete `..` segments, no whitespace or
 * control characters, no backslash, no query/fragment. Based on the
 * contract pattern in common.schema.json, plus a leading-slash guard so
 * `//host/...` is rejected too.
 */
export const HEALTH_PATH_RE = /^\/(?!\/)(?!(?:[^/]*\/)*\.\.(?:\/|$))[^\s?#\\\x00-\x1f\x7f]*$/;

/** Health-gate failure pinned to the health_check step, never retriable. */
export class HealthProbeError extends DeployError {
  /**
   * @param {string} code HEALTH_CHECK_FAILED | HEALTH_CHECK_TIMEOUT | PORT_NOT_LISTENING
   * @param {string} message
   * @param {{ cause?: unknown }} [options]
   */
  constructor(code, message, options = {}) {
    super(code, message, { step: 'health_check', retriable: false, ...options });
  }
}

/**
 * @param {AbortSignal | undefined} signal
 * @returns {CancelledError}
 */
function cancelled(signal) {
  return new CancelledError('Job was cancelled.', { step: 'health_check', cause: signal });
}

/**
 * Probe the container HTTP health endpoint until success or exhaustion.
 *
 * @param {{
 *   host: string,
 *   port: number,
 *   path: string,
 *   intervalSeconds: number,
 *   timeoutSeconds: number,
 *   retries: number,
 *   startupGraceSeconds: number,
 *   successStatuses: number[],
 *   signal?: AbortSignal,
 *   fetchImpl?: typeof fetch,
 *   sleep?: (ms: number, signal?: AbortSignal) => Promise<void>,
 *   now?: () => number,
 * }} options
 * @returns {Promise<{ attempts: number, status: number }>} attempts used (1-based)
 * @throws {HealthProbeError} on exhaustion; {CancelledError} on caller abort.
 */
export async function probeHealth(options) {
  const {
    host,
    port,
    path,
    intervalSeconds = 1,
    timeoutSeconds = 1,
    retries = 0,
    startupGraceSeconds = 0,
    successStatuses = [200],
    signal,
    fetchImpl = globalThis.fetch,
    sleep = defaultSleep,
  } = options ?? {};

  const fetchFn = typeof fetchImpl === 'function' ? fetchImpl : globalThis.fetch;
  const sleepFn = typeof sleep === 'function' ? sleep : defaultSleep;
  const statuses = Array.isArray(successStatuses) ? successStatuses : [];
  const totalAttempts = (Number.isInteger(retries) && retries >= 0 ? retries : 0) + 1;
  const intervalMs = Number.isFinite(intervalSeconds) && intervalSeconds > 0 ? intervalSeconds * 1000 : 0;
  const timeoutMs = Number.isFinite(timeoutSeconds) && timeoutSeconds > 0 ? timeoutSeconds * 1000 : 1000;
  const graceMs = Number.isFinite(startupGraceSeconds) && startupGraceSeconds > 0 ? startupGraceSeconds * 1000 : 0;
  const hostPart = String(host).includes(':') && !String(host).startsWith('[') ? `[${host}]` : String(host);
  const url = `http://${hostPart}:${port}${path}`;

  // Abortable startup grace first: gives the fresh container time to boot
  // before the first probe.
  if (graceMs > 0) {
    await sleepFn(graceMs, signal);
  }
  if (signal?.aborted) {
    throw cancelled(signal);
  }

  let sawHttpResponse = false;
  let sawTimeout = false;
  let sawConnectError = false;

  for (let attempt = 0; attempt < totalAttempts; attempt += 1) {
    if (signal?.aborted) {
      throw cancelled(signal);
    }

    // Per-attempt timeout: manual controller + REF'D timer combined with
    // the caller signal (push.js readback pattern — an unref'd timer could
    // let the event loop drain mid-probe). Timer cleared on settle.
    const controller = new AbortController();
    let timedOut = false;
    const timer = setTimeout(() => {
      timedOut = true;
      controller.abort();
    }, timeoutMs);
    const onCallerAbort = () => controller.abort();
    if (signal) {
      if (signal.aborted) {
        clearTimeout(timer);
        throw cancelled(signal);
      }
      signal.addEventListener('abort', onCallerAbort, { once: true });
    }

    let response;
    let fetchError;
    try {
      response = await fetchFn(url, {
        method: 'GET',
        redirect: 'manual',
        headers: { Accept: 'application/json' },
        signal: controller.signal,
      });
    } catch (error) {
      fetchError = error;
    } finally {
      clearTimeout(timer);
      signal?.removeEventListener('abort', onCallerAbort);
    }

    if (fetchError) {
      if (signal?.aborted) {
        throw cancelled(signal);
      }
      if (timedOut || controller.signal.aborted) {
        sawTimeout = true;
      } else {
        sawConnectError = true;
      }
    } else if (response && typeof response.status === 'number') {
      const status = response.status;
      try {
        await response.body?.cancel?.();
      } catch {
        // Best-effort socket cleanup only; the body is never read/logged.
      }
      if (timedOut) {
        // Late resolution after the attempt deadline (signal-ignoring
        // fetch): the attempt timed out — never count it as a response.
        sawTimeout = true;
      } else {
        sawHttpResponse = true;
        if (statuses.includes(status)) {
          return { attempts: attempt + 1, status };
        }
      }
    } else {
      // A fetchImpl resolved with no usable response: treat as a
      // connect-side failure (no HTTP response was observed).
      sawConnectError = true;
    }

    if (signal?.aborted) {
      throw cancelled(signal);
    }
    if (attempt < totalAttempts - 1 && intervalMs > 0) {
      await sleepFn(intervalMs, signal);
      if (signal?.aborted) {
        throw cancelled(signal);
      }
    }
  }

  // Exhaustion precedence (pinned): HTTP seen -> FAILED; else all-timeout
  // -> TIMEOUT; else (any connect error) -> PORT_NOT_LISTENING.
  if (sawHttpResponse) {
    throw new HealthProbeError('HEALTH_CHECK_FAILED', 'Health check failed.');
  }
  if (sawTimeout && !sawConnectError) {
    throw new HealthProbeError('HEALTH_CHECK_TIMEOUT', 'Health check timed out.');
  }
  throw new HealthProbeError('PORT_NOT_LISTENING', 'Container port is not listening.');
}
