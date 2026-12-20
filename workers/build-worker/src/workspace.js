/**
 * Ephemeral per-job workspace lifecycle.
 *
 * Workspaces live under an isolated volume (`WORKSPACE_ROOT`) and are always
 * removed by the caller's finally block. Refuses dangerous roots so a bad
 * configuration can never lead to recursively deleting `/` or a drive root.
 */

import fs from 'node:fs/promises';
import path from 'node:path';

/**
 * @param {string} root
 * @returns {string}
 */
export function validateWorkspaceRoot(root) {
  if (typeof root !== 'string' || root.trim() === '') {
    throw new Error('Workspace root must be a non-empty directory path.');
  }

  if (/[\x00-\x1f\x7f]/.test(root)) {
    throw new Error('Workspace root must not contain control characters.');
  }

  const resolved = path.resolve(root);

  if (resolved === path.parse(resolved).root) {
    throw new Error('Workspace root must not be a filesystem root.');
  }

  return resolved;
}

/**
 * Create a fresh ephemeral workspace under `root`.
 *
 * @param {string} root
 * @returns {Promise<{ path: string, cleanup: () => Promise<void> }>}
 */
export async function createWorkspace(root) {
  const resolvedRoot = validateWorkspaceRoot(root);

  await fs.mkdir(resolvedRoot, { recursive: true, mode: 0o700 });
  const workspacePath = await fs.mkdtemp(path.join(resolvedRoot, 'job-'));

  let cleanupPromise = null;

  const cleanup = () => {
    if (cleanupPromise) return cleanupPromise;

    cleanupPromise = (async () => {
      try {
        await fs.rm(workspacePath, { recursive: true, force: true, maxRetries: 3, retryDelay: 50 });
      } catch (error) {
        // ENOENT is fine (already gone or never fully created); everything
        // else surfaces so the runner can log a warning without masking the
        // job outcome.
        if (error && typeof error === 'object' && error.code === 'ENOENT') {
          return;
        }
        throw error;
      }
    })();

    return cleanupPromise;
  };

  return { path: workspacePath, cleanup };
}
