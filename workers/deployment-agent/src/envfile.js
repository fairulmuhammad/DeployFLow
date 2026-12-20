/**
 * Per-job environment file for `docker create --env-file` (DF-023).
 *
 * - Created with `fs.mkdtemp(dir, 'df-env-')` inside the configured parent
 *   (DEPLOY_ENV_DIR; a tmpfs in compose), file `env` written `wx`/0600.
 * - Content: `KEY=value` lines, keys sorted, trailing newline.
 * - Keys must match /^[A-Z_][A-Z0-9_]*$/; values must be strings without
 *   `\n` or `\r` (a newline would inject extra variables into the file).
 * - `cleanup()` removes the whole temp directory recursively and is
 *   idempotent. The runner calls it after `docker create` returns and again
 *   (safely) from its finally block on every path.
 * - Values are never placed in argv or logs; only the file path is.
 */

import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { DeployError } from './errors.js';

export const ENV_KEY_RE = /^[A-Z_][A-Z0-9_]*$/;

/**
 * @param {unknown} message
 * @returns {DeployError}
 */
function envFileError(message) {
  return new DeployError('CONTAINER_START_FAILED', message, { step: 'deploy', retriable: false });
}

/**
 * Validate env values (also used by the runner before the pull step).
 * Throws DeployError on the first invalid key/value. Values themselves are
 * never included in the message.
 *
 * @param {unknown} values
 * @returns {Record<string, string>}
 */
export function validateEnvValues(values) {
  if (!values || typeof values !== 'object' || Array.isArray(values)) {
    throw envFileError('Runtime environment configuration is invalid.');
  }
  for (const [key, value] of Object.entries(values)) {
    if (!ENV_KEY_RE.test(key) || key.length > 255) {
      throw envFileError('Runtime environment variable name is invalid.');
    }
    if (typeof value !== 'string') {
      throw envFileError('Runtime environment values must be strings.');
    }
    if (/[\n\r]/.test(value)) {
      throw envFileError('Runtime environment values must not contain newlines.');
    }
  }
  return values;
}

/**
 * Write `values` to a fresh 0600 env file inside a mkdtemp directory.
 * `options.rm` (default `fs.rm`) is injectable for failure-injection tests.
 *
 * @param {Record<string, string>} values
 * @param {{ dir?: string, rm?: (path: string, options?: any) => Promise<void> }} [options]
 * @returns {Promise<{ path: string, dir: string, cleanup: () => Promise<void> }>}
 */
export async function writeEnvFile(values, options = {}) {
  const checked = validateEnvValues(values);
  const parent = typeof options.dir === 'string' && options.dir !== ''
    ? options.dir
    : os.tmpdir();
  const rmFn = typeof options.rm === 'function' ? options.rm : fs.rm;

  let dirPath = null;
  try {
    dirPath = await fs.mkdtemp(path.join(parent, 'df-env-'));
    const keys = Object.keys(checked).sort();
    const content = keys.length > 0
      ? `${keys.map((key) => `${key}=${checked[key]}`).join('\n')}\n`
      : '';
    const filePath = path.join(dirPath, 'env');
    await fs.writeFile(filePath, content, { flag: 'wx', mode: 0o600 });
    // mkdtemp already creates 0700; keep the file itself 0600 regardless of
    // umask surprises on exotic filesystems.
    try {
      await fs.chmod(filePath, 0o600);
    } catch {
      // Best-effort: wx+mode above is the primary guard.
    }

    let cleanupPromise = null;
    const cleanup = () => {
      if (cleanupPromise) return cleanupPromise;
      cleanupPromise = (async () => {
        try {
          await rmFn(dirPath, { recursive: true, force: true, maxRetries: 3, retryDelay: 50 });
        } catch (error) {
          if (error && typeof error === 'object' && error.code === 'ENOENT') return;
          // RESET the memo on rejection: a later cleanup() call (e.g. the
          // runner's finally retry) must re-attempt the removal instead of
          // replaying this failure forever and leaking secret values.
          cleanupPromise = null;
          throw error;
        }
      })();
      return cleanupPromise;
    };

    return { path: filePath, dir: dirPath, cleanup };
  } catch (error) {
    if (dirPath) {
      try {
        await rmFn(dirPath, { recursive: true, force: true });
      } catch {
        // Never mask the original write failure.
      }
    }
    if (error instanceof DeployError) throw error;
    throw envFileError('Unable to write the runtime environment file.');
  }
}
