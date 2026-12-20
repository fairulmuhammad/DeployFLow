/**
 * Build log capture + redaction + streaming upload (DF-020).
 *
 * Buffers per-step/per-stream process output, slices it into UTF-8-safe
 * segments of at most `maxBytes` bytes (contract default 65536), redacts each
 * segment with the live secret list at emit time, and uploads them to
 * `POST /internal/jobs/{job}/logs` over a queued promise chain. Sequences
 * are monotonic per deployment: attempt N starts at (N-1)*SEQUENCE_STRIDE
 * (DF-020 review H1), so a requeued/reclaimed retry never restarts at 0 and
 * collides with the previous attempt's chunks.
 *
 * Log upload NEVER fails the job: `write()` is synchronous and never throws,
 * `flush()`/`drain()` never reject, uploads retry only transient errors and
 * otherwise drop the chunk (counted in `stats` and logged without content).
 */

import { LeaseLostError } from './http-client.js';
import { redactString } from './logger.js';
import { sleep as defaultSleep } from './process.js';

export const DEFAULT_MAX_LOG_BYTES = 65536;
export const DEFAULT_LOG_BUFFER_CAP_BYTES = 4 * 1024 * 1024;
export const DEFAULT_LOG_UPLOAD_RETRIES = 2;
export const DEFAULT_LOG_BACKOFF_MS = Object.freeze([1000, 2000, 4000]);
export const SEQUENCE_STRIDE = 1_000_000;
export const DEFAULT_FLUSH_TIMEOUT_MS = 15000;
export const MAX_RETRY_AFTER_MS = 60000;

const VALID_STREAMS = new Set(['stdout', 'stderr']);
const VALID_STEPS = new Set(['clone', 'build', 'push']);

/** @param {string} text */
function byteLength(text) {
  return Buffer.byteLength(text, 'utf8');
}

/**
 * Slice text into at most `maxBytes` UTF-8 bytes without splitting a
 * multi-byte codepoint: cut at `maxBytes`, then back off while the byte AT
 * the cut is a UTF-8 continuation byte (0x80..0xBF), i.e. while the char
 * straddling the cut is incomplete.
 *
 * @param {string} text
 * @param {number} maxBytes
 * @returns {{ head: string, rest: string }}
 */
export function sliceByBytes(text, maxBytes) {
  const str = String(text ?? '');
  if (!Number.isInteger(maxBytes) || maxBytes < 1) {
    throw new TypeError('maxBytes must be a positive integer.');
  }
  const buf = Buffer.from(str, 'utf8');
  if (buf.length <= maxBytes) {
    return { head: str, rest: '' };
  }
  let cut = maxBytes;
  while (cut > 0 && cut < buf.length && (buf[cut] & 0xc0) === 0x80) {
    cut -= 1;
  }
  return {
    head: buf.subarray(0, cut).toString('utf8'),
    rest: buf.subarray(cut).toString('utf8'),
  };
}

/**
 * Keep only the last `capBytes` bytes of text (UTF-8-safe start by skipping
 * any continuation bytes at the new head).
 *
 * @param {string} text
 * @param {number} capBytes
 * @returns {{ text: string, droppedBytes: number }}
 */
export function keepLastBytes(text, capBytes) {
  const buf = Buffer.from(String(text ?? ''), 'utf8');
  if (buf.length <= capBytes) {
    return { text: String(text ?? ''), droppedBytes: 0 };
  }
  let start = buf.length - capBytes;
  while (start < buf.length && (buf[start] & 0xc0) === 0x80) {
    start += 1;
  }
  return {
    text: buf.subarray(start).toString('utf8'),
    droppedBytes: start,
  };
}

/** @param {unknown} error */
function isLeaseLost(error) {
  if (error instanceof LeaseLostError) return true;
  if (!error || typeof error !== 'object') return false;
  if (error.name === 'LeaseLostError') return true;
  return error.code === 'LEASE_LOST';
}

/** @param {unknown} error */
function isTransient(error) {
  if (!error || typeof error !== 'object') return true;
  const code = typeof error.code === 'string' ? error.code : null;
  const status = typeof error.status === 'number' ? error.status : null;
  if (code === 'NETWORK_ERROR' || code === 'REQUEST_TIMEOUT') return true;
  if (status !== null && (status === 429 || status >= 500)) return true;
  // Plain Errors without code/status (e.g. a raw fetch rejection wrapped by a
  // fake client) are treated as transient transport failures. Typed HTTP
  // errors (422/409 conflict/401/...) carry a code or status and drop.
  if (code === null && status === null) return true;
  if (status === 0) return true;
  return false;
}

export class LogStreamer {
  /**
   * @param {{
   *   client: any,
   *   job: { job_id: string, lease_token: string },
   *   secretsFn?: () => string[],
   *   sleep?: (ms: number) => Promise<void>,
   *   log?: any,
   *   maxBytes?: number,
   *   bufferCapBytes?: number,
   *   uploadRetries?: number,
   *   backoffMs?: number[],
   *   attempt?: number,
   *   flushTimeoutMs?: number,
   *   now?: () => number,
   * }} options
   */
  constructor({
    client,
    job,
    secretsFn,
    sleep,
    log,
    maxBytes = DEFAULT_MAX_LOG_BYTES,
    bufferCapBytes = DEFAULT_LOG_BUFFER_CAP_BYTES,
    uploadRetries = DEFAULT_LOG_UPLOAD_RETRIES,
    backoffMs = DEFAULT_LOG_BACKOFF_MS,
    attempt,
    flushTimeoutMs = DEFAULT_FLUSH_TIMEOUT_MS,
    now,
  } = {}) {
    if (!Number.isInteger(maxBytes) || maxBytes < 16) {
      throw new TypeError('maxBytes must be an integer of at least 16.');
    }
    if (!Number.isInteger(bufferCapBytes) || bufferCapBytes < 16) {
      throw new TypeError('bufferCapBytes must be an integer of at least 16.');
    }
    if (bufferCapBytes < maxBytes) {
      throw new TypeError('bufferCapBytes must be at least maxBytes.');
    }
    if (!job || typeof job.job_id !== 'string' || job.job_id.length === 0
      || typeof job.lease_token !== 'string' || job.lease_token.length === 0) {
      throw new TypeError('LogStreamer requires a job with job_id and lease_token.');
    }

    this.client = client ?? null;
    this.jobId = job.job_id;
    this.leaseToken = job.lease_token;
    this.secretsFn = typeof secretsFn === 'function' ? secretsFn : () => [];
    this.sleep = typeof sleep === 'function' ? sleep : (ms) => defaultSleep(ms);
    this.log = log ?? null;
    this.maxBytes = maxBytes;
    this.bufferCapBytes = bufferCapBytes;
    this.uploadRetries = Number.isInteger(uploadRetries) && uploadRetries >= 0
      ? uploadRetries
      : DEFAULT_LOG_UPLOAD_RETRIES;
    this.backoffMs = Array.isArray(backoffMs) && backoffMs.length > 0
      ? [...backoffMs]
      : [...DEFAULT_LOG_BACKOFF_MS];
    this.now = typeof now === 'function' ? now : () => Date.now();
    const rawAttempt = attempt ?? job?.attempt;
    this.attempt = Number.isInteger(rawAttempt) && rawAttempt >= 1 ? rawAttempt : 1;
    this.flushTimeoutMs = Number.isFinite(flushTimeoutMs) && flushTimeoutMs >= 0
      ? flushTimeoutMs
      : DEFAULT_FLUSH_TIMEOUT_MS;

    /** @type {Map<string, { step: string, stream: string, text: string, truncatedPending: boolean }>} */
    this.buffers = new Map();
    this.nextSequence = (this.attempt - 1) * SEQUENCE_STRIDE;
    this.chain = Promise.resolve();
    this.uploadedCount = 0;
    this.droppedCount = 0;
    this.droppedBytesCount = 0;
    this.pendingBytes = 0;
    this.leaseLost = false;
  }

  /** @returns {boolean} whether uploads can be attempted at all. */
  get enabled() {
    return Boolean(this.client) && typeof this.client.uploadLog === 'function';
  }

  /** @returns {{ uploaded: number, dropped: number, droppedChunks: number, droppedBytes: number, pendingBytes: number }} */
  get stats() {
    return {
      uploaded: this.uploadedCount,
      dropped: this.droppedCount,
      droppedChunks: this.droppedCount,
      droppedBytes: this.droppedBytesCount,
      pendingBytes: this.pendingBytes,
    };
  }

  /** @returns {string[]} live secret list (never throws). */
  currentSecrets() {
    try {
      const value = this.secretsFn();
      return Array.isArray(value)
        ? value.filter((item) => typeof item === 'string' && item.length > 0)
        : [];
    } catch {
      return [];
    }
  }

  /**
   * Synchronous buffer append for one (step, stream). Emits (enqueues) every
   * full segment already buffered. Never throws.
   *
   * @param {string} step
   * @param {'stdout' | 'stderr'} stream
   * @param {string} chunkText
   */
  write(step, stream, chunkText) {
    try {
      if (!VALID_STEPS.has(step) || !VALID_STREAMS.has(stream)) return;
      const text = chunkText === null || chunkText === undefined ? '' : String(chunkText);
      if (text === '') return;

      if (this.leaseLost) {
        this.droppedBytesCount += byteLength(text);
        return;
      }

      const key = `${step}\n${stream}`;
      let entry = this.buffers.get(key);
      if (!entry) {
        entry = { step, stream, text: '', truncatedPending: false };
        this.buffers.set(key, entry);
      }
      entry.text += text;

      // Overflow: keep only the newest `bufferCapBytes` bytes, count the
      // dropped front bytes, and flag the next emitted chunk truncated.
      // Also burn one sequence number at drop time so the gap is visible
      // in the stored sequence stream (L1).
      let length = byteLength(entry.text);
      if (length > this.bufferCapBytes) {
        const kept = keepLastBytes(entry.text, this.bufferCapBytes);
        entry.text = kept.text;
        this.droppedBytesCount += kept.droppedBytes;
        if (!entry.truncatedPending) {
          entry.truncatedPending = true;
          this.nextSequence += 1;
        }
        length = byteLength(entry.text);
      }

      // Emit every full segment currently buffered (queued on the chain).
      while (length >= this.maxBytes) {
        const { head, rest } = sliceByBytes(entry.text, this.maxBytes);
        if (head === '') break; // defensive: maxBytes >= 16 prevents this
        entry.text = rest;
        const truncated = entry.truncatedPending;
        entry.truncatedPending = false;
        this.emitSegment(entry.step, entry.stream, head, truncated);
        length = byteLength(entry.text);
      }
    } catch {
      // Logging must never break the job.
    }
  }

  /**
   * Redact a raw segment, assign the next sequence, and enqueue its upload.
   * Redaction happens per emitted segment (post-slice); a secret straddling
   * a segment boundary is therefore not matched (documented v1 limitation).
   *
   * @param {string} step
   * @param {string} stream
   * @param {string} segmentText
   * @param {boolean} truncated
   */
  emitSegment(step, stream, segmentText, truncated = false) {
    if (segmentText === '') return;
    let remaining = redactString(segmentText, this.currentSecrets());
    let first = true;
    while (remaining !== '') {
      let head = remaining;
      let rest = '';
      if (byteLength(remaining) > this.maxBytes) {
        // Redaction can expand a segment ([REDACTED]); re-slice so the wire
        // payload still respects the byte cap.
        ({ head, rest } = sliceByBytes(remaining, this.maxBytes));
        if (head === '') break; // defensive
      }
      const payload = {
        lease_token: this.leaseToken,
        sequence: this.nextSequence,
        step,
        stream,
        content: head,
        truncated: first ? Boolean(truncated) : false,
      };
      this.nextSequence += 1;
      first = false;
      remaining = rest;
      this.enqueue(payload);
    }
  }

  /** @param {Record<string, unknown>} payload */
  enqueue(payload) {
    if (this.leaseLost) {
      this.droppedCount += 1;
      return;
    }
    // Bound the queued-but-unsent volume (H2): upload chain holds at most
    // bufferCapBytes of redacted content; excess segments drop immediately.
    const segmentBytes = byteLength(typeof payload.content === 'string' ? payload.content : '');
    if (this.pendingBytes + segmentBytes > this.bufferCapBytes) {
      this.droppedCount += 1;
      this.droppedBytesCount += segmentBytes;
      this.warnDropped(payload, 'QUEUE_FULL');
      return;
    }
    this.pendingBytes += segmentBytes;
    this.chain = this.chain
      .then(async () => {
        try {
          await this.uploadWithRetry(payload);
        } finally {
          this.pendingBytes = Math.max(0, this.pendingBytes - segmentBytes);
        }
      })
      .catch(() => {
        // uploadWithRetry never throws; this guards the chain regardless.
      });
  }

  /**
   * Upload one payload with bounded retries. Transient errors
   * (NETWORK_ERROR / REQUEST_TIMEOUT / 429 / 5xx) retry; lease loss drops
   * this chunk and disables further uploads; other 4xx drop without retry.
   * Never throws, never logs content.
   *
   * @param {Record<string, unknown>} payload
   */
  async uploadWithRetry(payload) {
    try {
      if (this.leaseLost) {
        this.droppedCount += 1;
        return;
      }
      if (!this.enabled) {
        this.droppedCount += 1;
        return;
      }

      const attempts = 1 + this.uploadRetries;
      for (let attempt = 0; attempt < attempts; attempt += 1) {
        try {
          await this.client.uploadLog(this.jobId, payload);
          this.uploadedCount += 1;
          return;
        } catch (error) {
          const code = error && typeof error === 'object' && typeof error.code === 'string'
            ? error.code
            : null;

          if (isLeaseLost(error)) {
            this.leaseLost = true;
            this.droppedCount += 1;
            this.warnDropped(payload, code ?? 'LEASE_LOST');
            return;
          }

          if (!isTransient(error) || attempt >= attempts - 1) {
            this.droppedCount += 1;
            this.warnDropped(payload, code);
            return;
          }

          let delay = this.backoffMs[Math.min(attempt, this.backoffMs.length - 1)] ?? 0;
          // M2: honor Retry-After on 429 (at least the backoff, at most 60s).
          const status = error && typeof error === 'object' && typeof error.status === 'number'
            ? error.status
            : null;
          if (status === 429 || code === 'HTTP_429') {
            const retryAfterMs = error && typeof error.retryAfterMs === 'number' && Number.isFinite(error.retryAfterMs)
              ? error.retryAfterMs
              : 0;
            delay = Math.min(MAX_RETRY_AFTER_MS, Math.max(delay, retryAfterMs));
          }
          try {
            await this.sleep(delay);
          } catch {
            // A failing sleep must not break the upload loop or the job.
          }
          if (this.leaseLost) {
            this.droppedCount += 1;
            return;
          }
        }
      }
    } catch {
      // Uploads must never fail the job.
    }
  }

  /** @param {Record<string, unknown>} payload @param {string | null} code */
  warnDropped(payload, code) {
    try {
      this.log?.warn?.('log_upload_dropped', {
        job_id: this.jobId,
        sequence: payload.sequence,
        step: payload.step,
        code: code ?? null,
      });
    } catch {
      // Logging must never break the job.
    }
  }

  /** Await all currently queued uploads. Never rejects. */
  async drain() {
    try {
      await this.chain;
    } catch {
      // The chain never rejects; guard anyway.
    }
  }

  /**
   * Race the current upload chain against a real timer (NOT the injected
   * retry sleep, which tests may stub to resolve immediately).
   *
   * @param {number} timeoutMs
   * @returns {Promise<boolean>} true when the chain settled within budget.
   */
  async raceDrain(timeoutMs) {
    if (!Number.isFinite(timeoutMs)) {
      await this.drain();
      return true;
    }
    /** @type {NodeJS.Timeout | undefined} */
    let timer;
    const timeoutPromise = new Promise((resolve) => {
      timer = setTimeout(() => resolve(false), Math.max(0, timeoutMs));
    });
    try {
      return await Promise.race([
        this.chain.then(() => true, () => true),
        timeoutPromise,
      ]);
    } finally {
      if (timer) clearTimeout(timer);
    }
  }

  /**
   * Drain queued uploads, emit any buffered remainder (redacted whole, so
   * flush-time redaction is exact) for `step` (both streams) or all steps,
   * then drain again — each drain bounded by `timeoutMs` (H2). Returns
   * `false` when a drain exceeds its deadline (queued chunks may still
   * settle in the background; `pendingBytes` accounting continues) and
   * `true` when fully drained. Never throws/rejects.
   *
   * @param {string | number} [step] Step name, or a timeout in ms.
   * @param {number} [timeoutMs]
   * @returns {Promise<boolean>}
   */
  async flush(step, timeoutMs) {
    // Support flush(timeoutMs) as well as flush(step, timeoutMs).
    let effectiveStep = step;
    let effectiveTimeout = timeoutMs;
    if (typeof step === 'number') {
      effectiveStep = undefined;
      effectiveTimeout = step;
    }
    const budget = Number.isFinite(effectiveTimeout) && effectiveTimeout >= 0
      ? effectiveTimeout
      : this.flushTimeoutMs;
    try {
      if (!(await this.raceDrain(budget))) {
        // Deadline hit with remainder still buffered: count it as dropped
        // (and clear) so stats never silently lose bytes at job end.
        for (const entry of this.buffers.values()) {
          if (effectiveStep !== undefined && entry.step !== effectiveStep) continue;
          if (entry.text !== '') {
            const bytes = Buffer.byteLength(entry.text, 'utf8');
            this.droppedBytes += bytes;
            this.droppedChunks += Math.max(1, Math.ceil(bytes / this.maxBytes));
            entry.text = '';
          }
          entry.truncatedPending = false;
        }
        return false;
      }

      const entries = [...this.buffers.values()]
        .filter((entry) => effectiveStep === undefined || entry.step === effectiveStep);
      for (const entry of entries) {
        if (entry.text === '') {
          entry.truncatedPending = false;
          continue;
        }
        const text = entry.text;
        const truncated = entry.truncatedPending;
        entry.text = '';
        entry.truncatedPending = false;
        this.emitSegment(entry.step, entry.stream, text, truncated);
      }

      return await this.raceDrain(budget);
    } catch {
      // Flush must never fail the job.
      return false;
    }
  }
}

// Alias kept for callers that prefer the upload framing.
export { LogStreamer as LogUploader };
