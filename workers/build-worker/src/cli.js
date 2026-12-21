#!/usr/bin/env node
/**
 * Build worker entrypoint (DF-018).
 *
 * - Loads and validates configuration from the environment (fail closed).
 * - Registers liveness through the signed worker heartbeat every 30 s
 *   (WORKER-CONTRACTS §2) and advertises the build capabilities.
 * - Claims and runs build jobs through the runner loop.
 * - On SIGTERM/SIGINT stops claiming, aborts the in-flight job so it reports
 *   CANCELLED within the cancellation deadline, cleans workspaces (inside the
 *   runner's finally block), and exits. A hard-kill safety timer bounds the
 *   shutdown to 125 s (WORKER-CONTRACTS §11: 120 s cancellation window).
 *
 * Never logs WORKER_SECRET, GitHub tokens, signatures, headers, or env values.
 */

import { pathToFileURL } from 'node:url';
import { loadConfig, WORKER_VERSION } from './config.js';
import { createLogger, redactString, sanitizeValue } from './logger.js';
import { WorkerClient } from './http-client.js';
import { createGitHubTokenProvider } from './github-token.js';
import { runLoop, runOnce } from './runner.js';
import { ConfigError } from './errors.js';

const SHUTDOWN_GRACE_MS = 125_000;

/**
 * Parse CLI arguments. Only `--once`, `--help`/`-h`, and `--version` exist.
 *
 * @param {string[]} argv
 * @returns {{ once: boolean, help: boolean, version: boolean }}
 */
export function parseArgs(argv = []) {
  const args = {
    once: false,
    help: false,
    version: false,
  };

  for (const raw of argv) {
    if (raw === '--once') {
      args.once = true;
    } else if (raw === '--help' || raw === '-h') {
      args.help = true;
    } else if (raw === '--version' || raw === '-v') {
      args.version = true;
    } else {
      throw new ConfigError(`Unknown argument: ${raw}. Supported: --once, --help, --version.`);
    }
  }

  return args;
}

const HELP_TEXT = [
  'DeployFlow build worker (DF-018)',
  '',
  'Usage: node src/cli.js [--once] [--help] [--version]',
  '',
  '  --once       Claim and run at most one job, then exit (dry/CI mode)',
  '  --help, -h   Show this help',
  '  --version    Print the worker version',
  '',
  'Environment: CONTROL_PLANE_URL, WORKER_ID, WORKER_SECRET, WORKER_TYPE=build,',
  '  WORKSPACE_ROOT, GITHUB_APP_ID, GITHUB_APP_PRIVATE_KEY_PATH, BUILDKIT_HOST,',
  '  REGISTRY_HOST, REGISTRY_SCHEME, REGISTRY_USERNAME, REGISTRY_PASSWORD,',
  '  REGISTRY_REPOSITORY_PREFIX, REGISTRY_PUSH_TIMEOUT_MS, REGISTRY_PUSH_RETRIES,',
  '  WORKER_MAX_CONCURRENCY, HEARTBEAT_INTERVAL_MS, LEASE_SECONDS, REQUEST_TIMEOUT_MS',
].join('\n');

/**
 * Create the runtime dependencies used by `main`.
 *
 * @param {ReturnType<typeof loadConfig>} config
 * @param {{ stream?: { write: (chunk: string) => unknown } }} [options]
 */
/**
 * Registry secret values (password + base64 basic-auth blob) for redaction.
 * Never logged.
 *
 * @param {ReturnType<typeof loadConfig>} config
 * @returns {string[]}
 */
function registrySecrets(config) {
  const secrets = [];
  if (config?.registryPassword) {
    secrets.push(config.registryPassword);
    if (config?.registryUsername) {
      secrets.push(Buffer.from(`${config.registryUsername}:${config.registryPassword}`, 'utf8').toString('base64'));
    }
  }
  return secrets;
}

export function createRuntime(config, options = {}) {
  const log = createLogger({
    stream: options.stream,
    secrets: [config.workerSecret, ...registrySecrets(config)],
    // DF-032: every worker log line carries worker identity.
    base: { worker_id: config.workerId, worker_type: 'build' },
  });

  let tokenProvider;
  try {
    tokenProvider = createGitHubTokenProvider({
      appId: config.githubAppId,
      privateKeyPath: config.githubAppPrivateKeyPath,
    });
  } catch (error) {
    // DF-034: GIT_PUBLIC_CLONE=true (validated in config.js) permits
    // anonymous cloning of public repos without an App key — staging /
    // rehearsal only. The sentinel provider always throws, and the
    // runner's anonymous fallback catches it (allowAnonymous).
    if (config.gitPublicClone !== true) throw error;
    tokenProvider = {
      allowAnonymous: true,
      async getInstallationToken() {
        throw new Error('Anonymous public clone mode (GIT_PUBLIC_CLONE=true).');
      },
    };
  }

  const client = new WorkerClient({
    baseUrl: config.controlPlaneUrl,
    workerId: config.workerId,
    workerSecret: config.workerSecret,
    timeoutMs: config.requestTimeoutMs,
  });

  return { log, tokenProvider, client };
}

/**
 * @param {{
 *   argv?: string[],
 *   env?: Record<string, string | undefined>,
 *   deps?: Record<string, unknown>,
 *   signal?: AbortSignal,
 *   stream?: { write: (chunk: string) => unknown },
 *   errorStream?: { write: (chunk: string) => unknown },
 * }} [options]
 * @returns {Promise<number>} process exit code
 */
export async function main(options = {}) {
  const {
    argv = process.argv.slice(2),
    env = process.env,
    deps = {},
    signal: externalSignal,
    stream = process.stdout,
    errorStream = process.stderr,
  } = options;

  let args;
  try {
    args = parseArgs(argv);
  } catch (error) {
    errorStream.write(`${redactString(error instanceof Error ? error.message : 'Invalid arguments.')}\n`);
    return 2;
  }

  if (args.help) {
    stream.write(`${HELP_TEXT}\n`);
    return 0;
  }

  if (args.version) {
    stream.write(`${WORKER_VERSION}\n`);
    return 0;
  }

  let config;
  try {
    config = loadConfig(env);
  } catch (error) {
    const message = error instanceof Error ? error.message : 'Invalid worker configuration.';
    errorStream.write(`${JSON.stringify(sanitizeValue({ level: 'error', msg: 'config_invalid', error: message }))}\n`);
    return 2;
  }

  const secrets = [config.workerSecret, ...registrySecrets(config)]
    .filter((value) => typeof value === 'string' && value.length > 0);
  let runtime;
  try {
    const injected = Boolean(deps.log && deps.client && deps.tokenProvider);
    runtime = injected
      ? { log: deps.log, client: deps.client, tokenProvider: deps.tokenProvider }
      : { ...createRuntime(config, { stream }), ...deps };
  } catch (error) {
    const message = error instanceof Error ? error.message : 'Unable to initialise worker runtime.';
    errorStream.write(`${JSON.stringify(sanitizeValue({ level: 'error', msg: 'worker_init_failed', error: message }, { secrets }))}\n`);
    return 1;
  }

  const { log, tokenProvider, client } = runtime;

  // --- Shutdown handling -------------------------------------------------
  const shutdownController = new AbortController();
  const onExternalShutdown = () => {
    if (!shutdownController.signal.aborted) {
      log.info('worker_shutdown_requested', {});
      shutdownController.abort();
    }
  };

  if (externalSignal) {
    if (externalSignal.aborted) {
      shutdownController.abort();
    } else {
      externalSignal.addEventListener('abort', onExternalShutdown, { once: true });
    }
  }

  /** @type {NodeJS.Timeout | undefined} */
  let forceExitTimer;
  const armForceExit = () => {
    if (forceExitTimer) return;
    forceExitTimer = setTimeout(() => {
      log.error('worker_shutdown_forced', { grace_ms: SHUTDOWN_GRACE_MS });
      process.exit(1);
    }, SHUTDOWN_GRACE_MS);
    forceExitTimer.unref?.();
  };
  shutdownController.signal.addEventListener('abort', armForceExit, { once: true });

  // --- Worker liveness heartbeat (WORKER-CONTRACTS §2) -------------------
  const heartbeatPayload = {
    version: WORKER_VERSION,
    capabilities: {
      buildkit: 'rootless',
      platforms: ['linux/amd64'],
    },
    max_concurrency: config.maxConcurrency,
  };

  const sendWorkerHeartbeat = async () => {
    if (shutdownController.signal.aborted) return;
    try {
      await client.workerHeartbeat(heartbeatPayload);
      log.debug('worker_heartbeat_sent', {});
    } catch (error) {
      const message = redactString(
        error instanceof Error ? error.message : 'Worker heartbeat failed.',
        secrets,
      );
      log.warn('worker_heartbeat_failed', {
        code: error && typeof error === 'object' && 'code' in error ? error.code : null,
        error: message,
      });
    }
  };

  // First heartbeat is best-effort; failure to reach the control plane is
  // logged but does not crash the worker (it will retry on the interval and
  // on job claim).
  await sendWorkerHeartbeat();

  const workerHeartbeatTimer = setInterval(() => {
    void sendWorkerHeartbeat();
  }, config.heartbeatIntervalMs);
  workerHeartbeatTimer.unref?.();

  const runnerDeps = {
    tokenProvider,
    log,
    ...(deps.sleep ? { sleep: deps.sleep } : {}),
    ...(deps.run ? { run: deps.run } : {}),
    ...(deps.now ? { now: deps.now } : {}),
    ...(deps.afterBuild ? { afterBuild: deps.afterBuild } : {}),
    ...(deps.pushImage ? { pushImage: deps.pushImage } : {}),
    ...(deps.fetchImpl ? { fetchImpl: deps.fetchImpl } : {}),
    ...(deps.createWorkspace ? { createWorkspace: deps.createWorkspace } : {}),
    ...(deps.cloneAtCommit ? { cloneAtCommit: deps.cloneAtCommit } : {}),
    ...(deps.buildImage ? { buildImage: deps.buildImage } : {}),
    ...(deps.onOutput ? { onOutput: deps.onOutput } : {}),
    ...(deps.setInterval ? { setInterval: deps.setInterval } : {}),
    ...(deps.clearInterval ? { clearInterval: deps.clearInterval } : {}),
  };

  log.info('worker_started', {
    worker_id: config.workerId,
    worker_type: config.workerType,
    version: WORKER_VERSION,
    max_concurrency: config.maxConcurrency,
    mode: args.once ? 'once' : 'loop',
  });

  try {
    if (args.once) {
      const outcome = await runOnce({
        client,
        config,
        deps: runnerDeps,
        signal: shutdownController.signal,
      });
      log.info('worker_once_finished', { status: outcome?.status ?? null });
    } else {
      await runLoop({
        client,
        config,
        deps: runnerDeps,
        signal: shutdownController.signal,
        ...(deps.idleMs !== undefined ? { idleMs: deps.idleMs } : {}),
      });
    }
  } catch (error) {
    const message = redactString(
      error instanceof Error ? error.message : 'Worker main loop failed.',
      secrets,
    );
    log.error('worker_loop_failed', { code: error?.code ?? null, error: message });
    cleanup();
    return 1;
  }

  cleanup();
  log.info('worker_stopped', { worker_id: config.workerId });
  return 0;

  function cleanup() {
    clearInterval(workerHeartbeatTimer);
    if (forceExitTimer) {
      clearTimeout(forceExitTimer);
      forceExitTimer = undefined;
    }
    externalSignal?.removeEventListener?.('abort', onExternalShutdown);
    shutdownController.signal.removeEventListener('abort', armForceExit);
  }
}

export { pathToFileURL };

const isEntrypoint = process.argv[1]
  && import.meta.url === pathToFileURL(process.argv[1]).href;

if (isEntrypoint) {
  const shutdown = new AbortController();
  let signalled = false;
  const handleSignal = () => {
    if (signalled) {
      // A second signal is an explicit "stop now".
      process.exit(1);
    }
    signalled = true;
    shutdown.abort();
  };
  process.once('SIGTERM', handleSignal);
  process.once('SIGINT', handleSignal);

  main({ signal: shutdown.signal })
    .then((code) => {
      process.exitCode = code;
    })
    .catch((error) => {
      const message = error instanceof Error ? error.message : 'Fatal worker error.';
      process.stderr.write(`${JSON.stringify({ level: 'error', msg: 'worker_fatal', error: redactString(message) })}\n`);
      process.exitCode = 1;
    });
}
