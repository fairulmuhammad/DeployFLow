/**
 * Signed control-plane HTTP client (WORKER-CONTRACTS §3, copied from the
 * build worker with GET support for the DF-022 config fetch added).
 *
 * Reproduces app/Infrastructure/Execution/WorkerRequestVerifier.php byte for
 * byte:
 *
 *   canonical = METHOD.toUpperCase() + "\n"
 *             + PATH (no leading slash, no query) + "\n"
 *             + TIMESTAMP + "\n"
 *             + NONCE + "\n"
 *             + sha256_hex(RAW_BODY)
 *
 * Headers:
 *   X-Worker-Id, X-Worker-Timestamp, X-Worker-Nonce, X-Worker-Signature
 */

import { createHash, createHmac, randomUUID } from 'node:crypto';
import { redactString } from './logger.js';

export const WORKER_HEADERS = Object.freeze({
  id: 'X-Worker-Id',
  timestamp: 'X-Worker-Timestamp',
  nonce: 'X-Worker-Nonce',
  signature: 'X-Worker-Signature',
});

export class HttpError extends Error {
  /**
   * @param {string} message Sanitized message (no secrets)
   * @param {{ status?: number, code?: string, requestId?: string | null, cause?: unknown, retryAfterMs?: number | null }} [details]
   */
  constructor(message, details = {}) {
    super(message);
    this.name = 'HttpError';
    this.status = details.status ?? 0;
    this.code = details.code ?? 'HTTP_ERROR';
    this.requestId = details.requestId ?? null;
    this.retryAfterMs = typeof details.retryAfterMs === 'number' && Number.isFinite(details.retryAfterMs)
      ? details.retryAfterMs
      : null;
    if (details.cause !== undefined) {
      this.cause = details.cause;
    }
  }
}

export class LeaseLostError extends HttpError {
  constructor(message = 'Lease lost.', details = {}) {
    super(message, { status: 409, code: 'LEASE_LOST', ...details });
    this.name = 'LeaseLostError';
  }
}

export class StateConflictError extends HttpError {
  constructor(message = 'State conflict.', details = {}) {
    super(message, { status: 409, code: 'STATE_CONFLICT', ...details });
    this.name = 'StateConflictError';
  }
}

export class AuthError extends HttpError {
  constructor(message = 'Worker authentication failed.', details = {}) {
    super(message, { status: 401, code: 'WORKER_UNAUTHORIZED', ...details });
    this.name = 'AuthError';
  }
}

/**
 * @param {string | Buffer | Uint8Array | null | undefined} body
 * @returns {string}
 */
export function sha256Hex(body) {
  const hash = createHash('sha256');
  if (body !== undefined && body !== null) {
    hash.update(typeof body === 'string' || Buffer.isBuffer(body) || body instanceof Uint8Array
      ? body
      : String(body));
  }
  return hash.digest('hex');
}

/**
 * Normalize an internal API path for the canonical string: no leading slash,
 * no query/fragment, no backslash, no empty/parent segments.
 *
 * @param {string} requestPath
 * @returns {string}
 */
export function normalizeCanonicalPath(requestPath) {
  if (typeof requestPath !== 'string' || requestPath.length === 0) {
    throw new TypeError('Request path must be a non-empty string.');
  }
  if (/[?#\s\x00-\x1f\x7f\\]/.test(requestPath)) {
    throw new TypeError('Request path must not contain query, fragment, whitespace, control characters, or backslashes.');
  }

  const normalized = requestPath.replace(/^\/+/, '');

  if (normalized.length === 0) {
    throw new TypeError('Request path must not be empty.');
  }

  const segments = normalized.split('/');
  if (segments.some((segment) => segment === '' || segment === '.' || segment === '..')) {
    throw new TypeError('Request path must contain only concrete path segments.');
  }

  return normalized;
}

/**
 * Pure canonical string matching WorkerRequestVerifier::canonicalString().
 *
 * @param {{
 *   method: string,
 *   path: string,
 *   timestamp: string | number,
 *   nonce: string,
 *   body?: string | Buffer | Uint8Array,
 * }} input
 * @returns {string}
 */
export function canonicalString({ method, path, timestamp, nonce, body = '' }) {
  if (typeof method !== 'string' || method.length === 0) {
    throw new TypeError('method is required.');
  }
  if (typeof timestamp !== 'string' && typeof timestamp !== 'number') {
    throw new TypeError('timestamp is required.');
  }
  if (typeof nonce !== 'string' || nonce.length === 0) {
    throw new TypeError('nonce is required.');
  }

  return [
    method.toUpperCase(),
    normalizeCanonicalPath(path),
    String(timestamp),
    nonce,
    sha256Hex(body),
  ].join('\n');
}

/**
 * Pure request signer. Used by the client and pinned by unit tests.
 *
 * @param {{
 *   method: string,
 *   path: string,
 *   body?: string | Buffer | Uint8Array,
 *   workerId: string,
 *   workerSecret: string,
 *   timestamp?: string | number,
 *   nonce?: string,
 * }} input
 */
export function signRequest({
  method,
  path,
  body = '',
  workerId,
  workerSecret,
  timestamp = String(Math.floor(Date.now() / 1000)),
  nonce = randomUUID(),
}) {
  if (typeof workerId !== 'string' || workerId.length === 0) {
    throw new TypeError('workerId is required.');
  }
  if (typeof workerSecret !== 'string' || workerSecret.length === 0) {
    throw new TypeError('workerSecret is required.');
  }

  const timestampString = String(timestamp);
  const canonical = canonicalString({ method, path, timestamp: timestampString, nonce, body });
  const signature = createHmac('sha256', workerSecret).update(canonical, 'utf8').digest('hex');

  return {
    canonical,
    signature,
    timestamp: timestampString,
    nonce,
    headers: {
      [WORKER_HEADERS.id]: workerId,
      [WORKER_HEADERS.timestamp]: timestampString,
      [WORKER_HEADERS.nonce]: nonce,
      [WORKER_HEADERS.signature]: signature,
    },
  };
}

/** @param {unknown} value */
function sanitizeServerMessage(value) {
  const text = typeof value === 'string' && value.trim() !== '' ? value.trim() : '';
  return text.length > 300 ? text.slice(0, 300) : text;
}

/** @param {number} status */
function defaultStatusMessage(status) {
  if (status === 401) return 'Worker authentication failed.';
  if (status === 403) return 'Worker request was forbidden.';
  if (status === 404) return 'Control plane resource was not found.';
  if (status === 409) return 'Control plane reported a conflict.';
  if (status === 422) return 'Control plane rejected the request.';
  if (status === 429) return 'Control plane rate limit exceeded.';
  if (status >= 500) return 'Control plane request failed.';
  return 'Control plane rejected the request.';
}

/**
 * Parse a `Retry-After` response header into milliseconds: delta-seconds
 * integer, or HTTP-date relative to `nowMs`. Null when absent/invalid.
 *
 * @param {any} response
 * @param {number} nowMs
 * @returns {number | null}
 */
export function parseRetryAfterMs(response, nowMs) {
  let raw = null;
  try {
    raw = response?.headers?.get?.('Retry-After') ?? null;
    if (raw === null && response?.headers && typeof response.headers === 'object') {
      for (const [key, value] of Object.entries(response.headers)) {
        if (key.toLowerCase() === 'retry-after') { raw = value; break; }
      }
    }
  } catch {
    return null;
  }
  if (typeof raw !== 'string' || raw.trim() === '') return null;
  const value = raw.trim();
  if (/^\d+$/.test(value)) {
    const seconds = Number.parseInt(value, 10);
    return Number.isSafeInteger(seconds) ? seconds * 1000 : null;
  }
  const dateMs = Date.parse(value);
  if (Number.isFinite(dateMs) && Number.isFinite(nowMs)) {
    return Math.max(0, dateMs - nowMs);
  }
  return null;
}

export class WorkerClient {
  /**
   * @param {{
   *   baseUrl: string,
   *   workerId: string,
   *   workerSecret: string,
   *   fetchImpl?: typeof fetch,
   *   timeoutMs?: number,
   *   now?: () => number,
   *   nonceFn?: () => string,
   * }} options
   */
  constructor({
    baseUrl,
    workerId,
    workerSecret,
    fetchImpl = globalThis.fetch,
    timeoutMs = 15_000,
    now = () => Date.now(),
    nonceFn = () => randomUUID(),
  }) {
    if (typeof baseUrl !== 'string' || baseUrl.trim() === '') {
      throw new TypeError('baseUrl is required.');
    }
    if (typeof workerId !== 'string' || workerId.length === 0) {
      throw new TypeError('workerId is required.');
    }
    if (typeof workerSecret !== 'string' || workerSecret.length === 0) {
      throw new TypeError('workerSecret is required.');
    }
    if (typeof fetchImpl !== 'function') {
      throw new TypeError('fetchImpl must be a function.');
    }

    this.baseUrl = baseUrl.trim().replace(/\/+$/, '');
    this.workerId = workerId;
    this.workerSecret = workerSecret;
    this.fetchImpl = fetchImpl;
    this.timeoutMs = timeoutMs;
    this.now = now;
    this.nonceFn = nonceFn;
  }

  /**
   * Send a signed JSON request and map the control-plane response.
   *
   * @param {'POST' | 'GET'} method
   * @param {string} path
   * @param {unknown} [payload]
   * @param {{ signal?: AbortSignal }} [options]
   * @returns {Promise<any>}
   */
  async request(method, path, payload = {}, options = {}) {
    const canonicalPath = normalizeCanonicalPath(path);
    const isGet = String(method).toUpperCase() === 'GET';
    // GET sends no body: the canonical string signs sha256('').
    const body = isGet ? '' : (typeof payload === 'string' ? payload : JSON.stringify(payload ?? {}));
    const timestamp = String(Math.floor(this.now() / 1000));
    const nonce = this.nonceFn();

    const signed = signRequest({
      method,
      path: canonicalPath,
      body,
      workerId: this.workerId,
      workerSecret: this.workerSecret,
      timestamp,
      nonce,
    });

    const controller = new AbortController();
    let didTimeout = false;
    const timer = this.timeoutMs > 0
      ? setTimeout(() => {
        didTimeout = true;
        controller.abort();
      }, this.timeoutMs)
      : undefined;
    // Kept ref'd: a pending request must not let the event loop drain before
    // the timeout can fire (CI failure: cancelledByParent on Node 22 Linux).

    const externalSignal = options.signal;
    const onExternalAbort = () => controller.abort();
    if (externalSignal) {
      if (externalSignal.aborted) {
        controller.abort();
      } else {
        externalSignal.addEventListener('abort', onExternalAbort, { once: true });
      }
    }

    let response;
    try {
      response = await this.fetchImpl(`${this.baseUrl}/${canonicalPath}`, {
        method: method.toUpperCase(),
        headers: {
          ...signed.headers,
          ...(isGet ? {} : { 'Content-Type': 'application/json' }),
          Accept: 'application/json',
        },
        ...(isGet ? {} : { body }),
        redirect: 'manual',
        signal: controller.signal,
      });
    } catch (error) {
      if (didTimeout) {
        throw new HttpError('Control plane request timed out.', {
          status: 0,
          code: 'REQUEST_TIMEOUT',
          cause: error,
        });
      }
      if (externalSignal?.aborted) {
        throw new HttpError('Control plane request was aborted.', {
          status: 0,
          code: 'REQUEST_ABORTED',
          cause: error,
        });
      }
      throw new HttpError('Control plane request failed.', {
        status: 0,
        code: 'NETWORK_ERROR',
        cause: error,
      });
    } finally {
      if (timer) clearTimeout(timer);
      if (externalSignal) externalSignal.removeEventListener('abort', onExternalAbort);
    }

    if (response.status === 204) {
      // Drain/cancel any unexpected body so sockets are not left open.
      try {
        await response.body?.cancel?.();
      } catch {
        // Ignore.
      }
      return null;
    }

    let rawBody = '';
    try {
      rawBody = await response.text();
    } catch {
      rawBody = '';
    }

    if (response.ok) {
      if (rawBody.trim() === '') {
        return null;
      }
      let parsed;
      try {
        parsed = JSON.parse(rawBody);
      } catch (error) {
        throw new HttpError('Control plane returned an invalid JSON response.', {
          status: response.status,
          code: 'INVALID_RESPONSE',
          cause: error,
        });
      }
      if (parsed && typeof parsed === 'object' && Object.prototype.hasOwnProperty.call(parsed, 'data')) {
        return parsed.data ?? null;
      }
      return null;
    }

    let errorCode = `HTTP_${response.status}`;
    let errorMessage = '';
    let requestId = null;

    if (rawBody.trim() !== '') {
      try {
        const parsed = JSON.parse(rawBody);
        if (parsed && typeof parsed === 'object') {
          if (parsed.error && typeof parsed.error === 'object') {
            if (typeof parsed.error.code === 'string' && parsed.error.code.length > 0) {
              errorCode = parsed.error.code;
            }
            if (typeof parsed.error.message === 'string') {
              errorMessage = parsed.error.message;
            }
          }
          if (parsed.meta && typeof parsed.meta === 'object' && typeof parsed.meta.request_id === 'string') {
            requestId = parsed.meta.request_id;
          }
        }
      } catch {
        // Non-JSON error bodies are never echoed back.
      }
    }

    const sanitized = redactString(
      sanitizeServerMessage(errorMessage) || defaultStatusMessage(response.status),
      [this.workerSecret],
    );
    const retryAfterMs = parseRetryAfterMs(response, this.now());

    if (response.status === 409 && errorCode === 'LEASE_LOST') {
      throw new LeaseLostError(sanitized, { requestId, retryAfterMs });
    }
    if (response.status === 409 && errorCode === 'STATE_CONFLICT') {
      throw new StateConflictError(sanitized, { requestId, retryAfterMs });
    }
    if (response.status === 401) {
      throw new AuthError(sanitized, { code: errorCode === `HTTP_401` ? 'WORKER_UNAUTHORIZED' : errorCode, requestId, retryAfterMs });
    }

    throw new HttpError(sanitized, {
      status: response.status,
      code: errorCode,
      requestId,
      retryAfterMs,
    });
  }

  /** @param {string[]} types @param {number} [capacity] */
  async claimJob(types, capacity = 1) {
    return this.request('POST', 'internal/jobs/claim', { types, capacity });
  }

  /** @param {string} jobId @param {string} leaseToken */
  async startJob(jobId, leaseToken) {
    const id = encodeURIComponent(requireJobId(jobId));
    return this.request('POST', `internal/jobs/${id}/start`, { lease_token: leaseToken });
  }

  /** @param {string} jobId @param {Record<string, unknown>} payload */
  async reportStep(jobId, payload) {
    const id = encodeURIComponent(requireJobId(jobId));
    return this.request('POST', `internal/jobs/${id}/step`, payload);
  }

  /** @param {string} jobId @param {string} leaseToken @param {{step: string, percent: number}} [progress] */
  async heartbeatJob(jobId, leaseToken, progress) {
    const id = encodeURIComponent(requireJobId(jobId));
    const body = { lease_token: leaseToken };
    if (progress !== undefined && progress !== null) {
      body.progress = progress;
    }
    return this.request('POST', `internal/jobs/${id}/heartbeat`, body);
  }

  /** @param {string} jobId @param {Record<string, unknown>} payload */
  async failJob(jobId, payload) {
    const id = encodeURIComponent(requireJobId(jobId));
    return this.request('POST', `internal/jobs/${id}/fail`, payload);
  }

  /**
   * Fetch runtime configuration for a leased deploy/rollback job (DF-022,
   * WORKER-CONTRACTS §7). Signed GET with an empty body; the response is the
   * only worker-contract payload that may contain secret values in `env`.
   * 409 LEASE_LOST maps to LeaseLostError via request() like every endpoint.
   *
   * @param {string} jobId
   */
  async getJobConfig(jobId) {
    const id = encodeURIComponent(requireJobId(jobId));
    return this.request('GET', `internal/jobs/${id}/config`);
  }

  /**
   * Complete a deploy/rollback job after successful activation (DF-025).
   * Payload: `{lease_token, slot, container_id, health:{status, attempts?}}`
   * (workers/contracts/deploy-complete.schema.json). 409 LEASE_LOST maps to
   * LeaseLostError and 409 STATE_CONFLICT to StateConflictError via
   * request() like every endpoint; the runner treats a conflict as an
   * activation failure.
   *
   * @param {string} jobId @param {Record<string, unknown>} payload
   */
  async completeJob(jobId, payload) {
    const id = encodeURIComponent(requireJobId(jobId));
    return this.request('POST', `internal/jobs/${id}/complete`, payload);
  }

  /** @param {Record<string, unknown>} [payload] */
  async workerHeartbeat(payload = {}) {
    return this.request('POST', 'internal/workers/heartbeat', payload);
  }
}

/** @param {unknown} jobId */
function requireJobId(jobId) {
  if (typeof jobId !== 'string' || jobId.length === 0) {
    throw new TypeError('jobId is required.');
  }
  return jobId;
}

export { sanitizeServerMessage };
