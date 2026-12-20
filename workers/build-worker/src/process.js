/**
 * Safe process execution: spawn with argument arrays only, never a shell.
 *
 * - POSIX: spawn detached so the child is its own process-group leader; on
 *   timeout/abort send SIGTERM to the whole group, then SIGKILL after grace.
 * - Windows: kill the process tree with taskkill /T (argument array, no shell).
 * - Captured stdout/stderr buffers are bounded.
 */

import { spawn } from 'node:child_process';
import { StringDecoder } from 'node:string_decoder';

export const DEFAULT_MAX_BUFFER_BYTES = 1024 * 1024; // 1 MiB per stream
export const DEFAULT_KILL_GRACE_MS = 2000;

/**
 * Abort-aware sleep used for retry backoff. Resolves early when `signal`
 * aborts so shutdown/cancellation is not delayed by a 5 s / 15 s backoff.
 *
 * @param {number} ms
 * @param {AbortSignal} [signal]
 * @returns {Promise<void>}
 */
export function sleep(ms, signal) {
  const delay = Number.isFinite(ms) && ms > 0 ? ms : 0;
  if (delay === 0) return Promise.resolve();

  return new Promise((resolve) => {
    if (signal?.aborted) {
      resolve();
      return;
    }

    const timer = setTimeout(done, delay);

    function done() {
      clearTimeout(timer);
      signal?.removeEventListener('abort', done);
      resolve();
    }

    signal?.addEventListener('abort', done, { once: true });
  });
}

/**
 * Minimal environment allowlist. Workers never pass their own credential env
 * (WORKER_SECRET, GITHUB_APP_*, AWS_*, etc.) to external tools.
 *
 * @param {Record<string, string | undefined>} [overrides]
 * @returns {Record<string, string>}
 */
export function minimalEnv(overrides = {}) {
  /** @type {Record<string, string>} */
  const env = {};
  const allow = [
    'PATH',
    'HOME',
    'USERPROFILE',
    'SYSTEMROOT',
    'WINDIR',
    'COMSPEC',
    'TEMP',
    'TMP',
    'TMPDIR',
    'LANG',
    'LC_ALL',
  ];

  for (const key of allow) {
    const value = process.env[key];
    if (typeof value === 'string' && value.length > 0) {
      env[key] = value;
    }
  }

  for (const [key, value] of Object.entries(overrides)) {
    if (typeof value === 'string') {
      env[key] = value;
    }
  }

  return env;
}

/**
 * Kill a child process and its descendants/process group.
 *
 * @param {import('node:child_process').ChildProcess} child
 * @param {'SIGTERM' | 'SIGKILL'} signal
 */
export function killProcessTree(child, signal = 'SIGTERM') {
  if (!child || child.pid === undefined || child.exitCode !== null || child.signalCode !== null) {
    return;
  }

  if (process.platform === 'win32') {
    // taskkill has no graceful console-process signal; /T kills the tree.
    try {
      const killer = spawn('taskkill', ['/pid', String(child.pid), '/T', '/F'], {
        windowsHide: true,
        stdio: 'ignore',
        shell: false,
      });
      killer.on('error', () => {
        try {
          child.kill();
        } catch {
          // Already gone.
        }
      });
    } catch {
      try {
        child.kill();
      } catch {
        // Already gone.
      }
    }
    return;
  }

  try {
    process.kill(-child.pid, signal);
  } catch {
    try {
      child.kill(signal);
    } catch {
      // Already gone.
    }
  }
}

/**
 * Run an external command without a shell.
 *
 * @param {{
 *   file: string,
 *   args?: string[],
 *   cwd?: string,
 *   env?: Record<string, string>,
 *   timeoutMs?: number,
 *   signal?: AbortSignal,
 *   onOutput?: (stream: 'stdout' | 'stderr', chunk: string) => void,
 *   maxBufferBytes?: number,
 *   killGraceMs?: number,
 * }} options
 * @returns {Promise<{
 *   exitCode: number | null,
 *   signal: string | null,
 *   stdout: string,
 *   stderr: string,
 *   timedOut: boolean,
 *   aborted: boolean,
 *   stdoutTruncated: boolean,
 *   stderrTruncated: boolean,
 * }>}
 */
export function runCommand(options) {
  const {
    file,
    args = [],
    cwd,
    env,
    timeoutMs,
    signal,
    onOutput,
    maxBufferBytes = DEFAULT_MAX_BUFFER_BYTES,
    killGraceMs = DEFAULT_KILL_GRACE_MS,
  } = options;

  if (typeof file !== 'string' || file.length === 0) {
    return Promise.reject(new TypeError('runCommand requires a non-empty file.'));
  }
  if (!Array.isArray(args) || args.some((arg) => typeof arg !== 'string')) {
    return Promise.reject(new TypeError('runCommand args must be an array of strings.'));
  }
  if (signal?.aborted) {
    return Promise.resolve({
      exitCode: null,
      signal: null,
      stdout: '',
      stderr: '',
      timedOut: false,
      aborted: true,
      stdoutTruncated: false,
      stderrTruncated: false,
    });
  }

  return new Promise((resolve, reject) => {
    let child;
    try {
      child = spawn(file, args, {
        cwd,
        env,
        shell: false,
        detached: process.platform !== 'win32',
        windowsHide: true,
        stdio: ['ignore', 'pipe', 'pipe'],
      });
    } catch (error) {
      reject(error);
      return;
    }

    const limit = Number.isFinite(maxBufferBytes) && maxBufferBytes > 0
      ? Math.floor(maxBufferBytes)
      : DEFAULT_MAX_BUFFER_BYTES;

    /** @type {{chunks: Buffer[], bytes: number, truncated: boolean}} */
    const out = { chunks: [], bytes: 0, truncated: false };
    /** @type {{chunks: Buffer[], bytes: number, truncated: boolean}} */
    const err = { chunks: [], bytes: 0, truncated: false };

    /** @type {NodeJS.Timeout | undefined} */
    let timeoutTimer;
    /** @type {NodeJS.Timeout | undefined} */
    let killTimer;
    let timedOut = false;
    let aborted = false;
    let settled = false;

    const clearTimers = () => {
      if (timeoutTimer) clearTimeout(timeoutTimer);
      if (killTimer) clearTimeout(killTimer);
      timeoutTimer = undefined;
      killTimer = undefined;
    };

    const terminate = () => {
      if (settled) return;
      killProcessTree(child, 'SIGTERM');
      if (!killTimer) {
        killTimer = setTimeout(() => {
          killProcessTree(child, 'SIGKILL');
        }, Math.max(1, killGraceMs));
        killTimer.unref?.();
      }
    };

    const onAbort = () => {
      if (aborted || settled) return;
      aborted = true;
      terminate();
    };

    // M1: decode onOutput text per stream with StringDecoder so a multibyte
    // codepoint straddling pipe reads is held until complete instead of
    // becoming U+FFFD. Captured stdout/stderr Buffers are unchanged.
    const outDecoder = new StringDecoder('utf8');
    const errDecoder = new StringDecoder('utf8');
    const emitOutput = (decoder, streamName, bufferChunk) => {
      if (!onOutput) return;
      try {
        const text = decoder.write(bufferChunk);
        if (text !== '') onOutput(streamName, text);
      } catch {
        // Output callbacks must never break the command lifecycle.
      }
    };
    const flushDecoders = () => {
      if (!onOutput) return;
      for (const [decoder, streamName] of [[outDecoder, 'stdout'], [errDecoder, 'stderr']]) {
        try {
          const rest = decoder.end();
          if (rest !== '') onOutput(streamName, rest);
        } catch {
          // Output callbacks must never break the command lifecycle.
        }
      }
    };

    const append = (target, chunk, streamName, decoder) => {
      const remaining = limit - target.bytes;
      if (remaining > 0) {
        if (chunk.length > remaining) {
          target.truncated = true;
          target.chunks.push(chunk.subarray(0, remaining));
          target.bytes += remaining;
        } else {
          target.chunks.push(chunk);
          target.bytes += chunk.length;
        }
      } else if (chunk.length > 0) {
        target.truncated = true;
      }
      emitOutput(decoder, streamName, chunk);
    };

    child.stdout?.on('data', (chunk) => append(out, Buffer.isBuffer(chunk) ? chunk : Buffer.from(chunk), 'stdout', outDecoder));
    child.stderr?.on('data', (chunk) => append(err, Buffer.isBuffer(chunk) ? chunk : Buffer.from(chunk), 'stderr', errDecoder));

    const attach = () => {
      if (typeof timeoutMs === 'number' && Number.isFinite(timeoutMs) && timeoutMs > 0) {
        timeoutTimer = setTimeout(() => {
          if (settled) return;
          timedOut = true;
          terminate();
        }, timeoutMs);
        timeoutTimer.unref?.();
      }

      if (signal) {
        if (signal.aborted) {
          onAbort();
        } else {
          signal.addEventListener('abort', onAbort, { once: true });
        }
      }
    };
    attach();

    const detach = () => {
      if (signal) {
        signal.removeEventListener('abort', onAbort);
      }
      clearTimers();
    };

    child.on('error', (error) => {
      if (settled) return;
      settled = true;
      detach();
      reject(error);
    });

    child.on('close', (code, closeSignal) => {
      if (settled) return;
      settled = true;
      detach();
      flushDecoders();

      resolve({
        exitCode: typeof code === 'number' ? code : null,
        signal: closeSignal ?? null,
        stdout: Buffer.concat(out.chunks).toString('utf8'),
        stderr: Buffer.concat(err.chunks).toString('utf8'),
        timedOut,
        aborted,
        stdoutTruncated: out.truncated,
        stderrTruncated: err.truncated,
      });
    });
  });
}


