/**
 * Safe git checkout at an immutable commit SHA.
 *
 * - Every git invocation is an argument array through spawn (no shell).
 * - Auth is a per-command git config `http.https://github.com/.extraHeader`
 *   with a base64 x-access-token credential, supplied to the git child through
 *   `GIT_CONFIG_COUNT` / `GIT_CONFIG_KEY_0` / `GIT_CONFIG_VALUE_0` environment
 *   variables only. It is never placed in argv (visible in /proc/<pid>/cmdline),
 *   never persisted in the remote URL or `.git/config`, and never logged.
 *   Remote URL is the fixed, credential-free `https://github.com/<owner>/<repo>.git`
 *   built from a validated repository.
 * - Retries transient fetch failures (timeout/network) up to 2 times with
 *   5 s / 15 s backoff (WORKER-CONTRACTS §11, FT-01).
 * - Auth/404/permission failures map to GIT_AUTH_FAILED without retry (FT-02).
 * - Unknown commits map to COMMIT_NOT_FOUND without retry.
 */

import { CloneError, CancelledError } from './errors.js';
import { minimalEnv, runCommand, sleep as defaultSleep } from './process.js';

const REPOSITORY_RE = /^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/;
const COMMIT_SHA_RE = /^[0-9a-f]{40}$/;
const DEFAULT_CLONE_TIMEOUT_MS = 300_000;
const DEFAULT_RETRIES = 2;
const DEFAULT_BACKOFF_MS = [5000, 15000];

/**
 * Validate the build job source payload.
 *
 * @param {any} source
 * @returns {{ provider: 'github', installationId: number, repository: string, commitSha: string, ref: unknown }}
 */
export function validateSource(source) {
  if (!source || typeof source !== 'object' || Array.isArray(source)) {
    throw new CloneError('GIT_CLONE_FAILED', 'Invalid source payload.', { retriable: false });
  }

  if (source.provider !== 'github') {
    throw new CloneError('GIT_CLONE_FAILED', 'Unsupported source provider.', { retriable: false });
  }

  if (!Number.isInteger(source.installation_id) || source.installation_id < 1) {
    throw new CloneError('GIT_CLONE_FAILED', 'Invalid GitHub installation id.', { retriable: false });
  }

  const repository = source.repository;
  if (typeof repository !== 'string' || repository.length === 0 || repository.length > 200
    || !REPOSITORY_RE.test(repository)) {
    throw new CloneError('GIT_CLONE_FAILED', 'Invalid repository name.', { retriable: false });
  }

  const segments = repository.split('/');
  if (segments.length !== 2 || segments.some((segment) => segment === '.' || segment === '..')) {
    throw new CloneError('GIT_CLONE_FAILED', 'Invalid repository name.', { retriable: false });
  }

  if (typeof source.commit_sha !== 'string' || !COMMIT_SHA_RE.test(source.commit_sha)) {
    throw new CloneError('GIT_CLONE_FAILED', 'Invalid commit SHA.', { retriable: false });
  }

  // `source.ref` is metadata only; checkout is always by commit_sha.
  return {
    provider: 'github',
    installationId: source.installation_id,
    repository,
    commitSha: source.commit_sha,
    ref: source.ref,
  };
}

/**
 * Classify a failed git command from its combined output.
 *
 * @param {string} output
 * @returns {'auth' | 'not_found' | 'transient'}
 */
export function classifyGitFailure(output) {
  const text = String(output ?? '').toLowerCase();

  const commitNotFoundPatterns = [
    /not our ref/,
    /couldn't find remote ref/,
    /unadvertised object/,
    /no such remote ref/,
    /invalid ref/,
    /does not point to a commit/,
    /not a tree/,
  ];
  if (commitNotFoundPatterns.some((pattern) => pattern.test(text))) {
    return 'not_found';
  }

  const authPatterns = [
    /authentication failed/,
    /could not read username/,
    /could not read password/,
    /terminal prompts disabled/,
    /invalid username or password/,
    /http basic: access denied/,
    /permission denied/,
    /access denied/,
    /repository not found/,
    /returned error: 401/,
    /returned error: 403/,
    /returned error: 404/,
    /returned error: 407/,
    /the requested url returned error: 40[1347]/,
    /\b401 unauthorized\b/,
    /\b403 forbidden\b/,
    /\b404 not found\b/,
    /remote: not found/,
    /remote: repository not found/,
  ];
  if (authPatterns.some((pattern) => pattern.test(text))) {
    return 'auth';
  }

  return 'transient';
}

/**
 * @param {any} result
 */
function isSuccess(result) {
  return Boolean(result) && result.exitCode === 0 && !result.timedOut && !result.aborted;
}

/**
 * Minimal, allowlisted git environment without any credential.
 *
 * @returns {Record<string, string>}
 */
function gitEnv() {
  return minimalEnv({
    GIT_TERMINAL_PROMPT: '0',
    GIT_CONFIG_NOSYSTEM: '1',
    GCM_INTERACTIVE: 'never',
    GIT_LFS_SKIP_SMUDGE: '1',
  });
}

/**
 * Clone a repository and check out exactly `source.commit_sha`.
 *
 * @param {{
 *   workspace: string,
 *   source: any,
 *   token: string,
 *   run?: typeof runCommand,
 *   timeoutMs?: number,
 *   retries?: number,
 *   backoffMs?: number[],
 *   sleep?: (ms: number, signal?: AbortSignal) => Promise<void>,
 *   signal?: AbortSignal,
 *   onOutput?: (stream: 'stdout' | 'stderr', chunk: string) => void,
 * }} options
 * @returns {Promise<{ commitSha: string, repository: string, workspace: string }>}
 */
export async function cloneAtCommit(options) {
  const {
    workspace,
    source,
    token,
    run = runCommand,
    timeoutMs = DEFAULT_CLONE_TIMEOUT_MS,
    retries = DEFAULT_RETRIES,
    backoffMs = DEFAULT_BACKOFF_MS,
    sleep = defaultSleep,
    signal,
    onOutput,
  } = options;

  if (typeof workspace !== 'string' || workspace.trim() === '') {
    throw new CloneError('GIT_CLONE_FAILED', 'Workspace path is required.', { retriable: false });
  }

  const validated = validateSource(source);

  // DF-034: anonymous fallback ONLY when the operator explicitly opted in
  // via token === null (GIT_PUBLIC_CLONE). A present-but-empty/failed token
  // still fails closed as GIT_AUTH_FAILED; the fallback never injects a
  // credential header and only works for public repositories (git itself
  // enforces that — private repos return 404, mapped below).
  const anonymous = token === null;
  if (!anonymous && (typeof token !== 'string' || token.length === 0)) {
    throw new CloneError('GIT_AUTH_FAILED', 'GitHub installation token is unavailable.', { retriable: false });
  }

  const runFn = typeof run === 'function' ? run : runCommand;
  const maxRetries = Number.isInteger(retries) && retries >= 0 ? retries : DEFAULT_RETRIES;
  const delays = Array.isArray(backoffMs) && backoffMs.length > 0 ? backoffMs : DEFAULT_BACKOFF_MS;
  const remoteUrl = `https://github.com/${validated.repository}.git`;
  const env = gitEnv();
  // Only the network-touching fetch receives the credential, through the git
  // child's environment (not argv). Local commands (init/remote/checkout/
  // rev-parse) never see it. Anonymous mode sends no credential at all.
  const networkEnv = anonymous
    ? env
    : {
      ...env,
      GIT_CONFIG_COUNT: '1',
      GIT_CONFIG_KEY_0: 'http.https://github.com/.extraHeader',
      GIT_CONFIG_VALUE_0: `AUTHORIZATION: basic ${Buffer.from(`x-access-token:${token}`, 'utf8').toString('base64')}`,
    };

  // Output callbacks must never break the clone lifecycle; the caller's
  // handler (log streaming, DF-020) redacts before upload.
  const safeOnOutput = typeof onOutput === 'function'
    ? (stream, chunk) => {
      try {
        onOutput(stream, chunk);
      } catch {
        // Ignore output-handler errors.
      }
    }
    : undefined;

  const invoke = async (args, commandEnv = env) => {
    if (signal?.aborted) {
      throw new CancelledError('Job was cancelled.');
    }

    try {
      const result = await runFn({
        file: 'git',
        args,
        cwd: workspace,
        env: commandEnv,
        timeoutMs,
        signal,
        ...(safeOnOutput ? { onOutput: safeOnOutput } : {}),
      });
      return result && typeof result === 'object'
        ? result
        : { exitCode: null, signal: null, stdout: '', stderr: '', timedOut: false, aborted: false };
    } catch (error) {
      if (error instanceof CancelledError) throw error;
      if (signal?.aborted) throw new CancelledError('Job was cancelled.');
      // Spawn/network error from the runner: transient, never echo raw error.
      return {
        exitCode: null,
        signal: null,
        stdout: '',
        stderr: '',
        timedOut: false,
        aborted: false,
        spawnFailed: true,
      };
    }
  };

  const throwIfAborted = (result) => {
    if (result?.aborted || signal?.aborted) {
      throw new CancelledError('Job was cancelled.');
    }
  };

  // 1. Initialise the fresh workspace and configure the credential-free remote.
  const init = await invoke(['init', '--quiet']);
  throwIfAborted(init);
  if (!isSuccess(init)) {
    throw new CloneError('GIT_CLONE_FAILED', 'Unable to initialise the repository workspace.', { retriable: false });
  }

  const remoteAdd = await invoke(['remote', 'add', 'origin', remoteUrl]);
  throwIfAborted(remoteAdd);
  if (!isSuccess(remoteAdd)) {
    throw new CloneError('GIT_CLONE_FAILED', 'Unable to configure the repository remote.', { retriable: false });
  }

  const fetchArgs = ['fetch', '--depth=1', '--no-tags', 'origin', validated.commitSha];

  const handleClassification = (result) => {
    const output = `${result.stdout ?? ''}\n${result.stderr ?? ''}`;
    const kind = classifyGitFailure(output);

    if (kind === 'auth') {
      throw new CloneError('GIT_AUTH_FAILED', 'Git authentication failed.', { retriable: false });
    }
    if (kind === 'not_found') {
      throw new CloneError('COMMIT_NOT_FOUND', 'Requested commit was not found in the repository.', { retriable: false });
    }
  };

  for (let attempt = 0; attempt <= maxRetries; attempt += 1) {
    if (signal?.aborted) {
      throw new CancelledError('Job was cancelled.');
    }

    const fetchResult = await invoke(fetchArgs, networkEnv);
    throwIfAborted(fetchResult);

    if (!isSuccess(fetchResult)) {
      // Auth/not-found are deterministic and never retried.
      handleClassification(fetchResult);

      if (attempt < maxRetries) {
        const delay = delays[Math.min(attempt, delays.length - 1)];
        await sleep(delay, signal);
        continue;
      }

      const message = fetchResult.timedOut
        ? 'Cloning repository timed out.'
        : 'Cloning repository failed.';
      throw new CloneError('GIT_CLONE_FAILED', message, { retriable: true });
    }

    const checkout = await invoke(['checkout', '--detach', 'FETCH_HEAD']);
    throwIfAborted(checkout);
    if (!isSuccess(checkout)) {
      handleClassification(checkout);
      if (checkout.timedOut && attempt < maxRetries) {
        const delay = delays[Math.min(attempt, delays.length - 1)];
        await sleep(delay, signal);
        continue;
      }
      throw new CloneError('GIT_CLONE_FAILED', 'Unable to check out the requested commit.', { retriable: false });
    }

    const revParse = await invoke(['rev-parse', 'HEAD']);
    throwIfAborted(revParse);
    if (!isSuccess(revParse)) {
      throw new CloneError('GIT_CLONE_FAILED', 'Unable to verify the checked out commit.', { retriable: false });
    }

    const head = String(revParse.stdout ?? '').trim().toLowerCase();
    if (head !== validated.commitSha) {
      throw new CloneError('GIT_CLONE_FAILED', 'Checked out commit does not match the requested commit.', {
        retriable: false,
      });
    }

    return {
      commitSha: validated.commitSha,
      repository: validated.repository,
      workspace,
    };
  }

  // Unreachable: the loop either returns or throws.
  throw new CloneError('GIT_CLONE_FAILED', 'Cloning repository failed.', { retriable: true });
}
