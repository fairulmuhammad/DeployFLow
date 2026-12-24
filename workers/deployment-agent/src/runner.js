/**
 * Deployment-agent job runner (DF-023).
 *
 * Claims a deploy/rollback job, ack-starts it (the control plane seeds the
 * `pull` step running at start, DF-022), fetches the runtime config
 * (GET /internal/jobs/{job}/config — env VALUES arrive only here and only
 * for the lease holder), validates the image reference against the
 * digest + allowlisted registry host, then:
 *
 *   pull (25%) -> deploy (60%) -> health_check (85%) -> activate (95%)
 *
 * DF-024: `health_check` is the real HTTP gate (src/health.js). DF-025:
 * `activate` renders+writes the Traefik config (src/traefik.js), verifies
 * the public route, reports succeeded, then completes the job via
 * /complete. Every failure path removes the container this attempt created
 * (the previous healthy release is never touched) and the per-job env file.
 *
 * Config-validation pin: fetched env values are validated right after the
 * config fetch, before the pull executes, while `pull` is the running step.
 * Invalid env (bad key grammar, non-string value, `\n`/`\r` in a value)
 * fails step `pull` with INTERNAL_ERROR (an any-step code) — documented
 * here because IMAGE_PULL_FAILED would misdescribe a config problem.
 */

import { DockerCliRuntime, environmentShortId, validateImageReference } from './docker.js';
import { HEALTH_PATH_RE, probeHealth } from './health.js';
import {
  PUBLIC_HOST_RE,
  buildTraefikConfig,
  removeTraefikConfig,
  verifyRoute,
  writeTraefikConfig,
} from './traefik.js';
import { writeEnvFile } from './envfile.js';
import { runCommand, sleep as defaultSleep } from './process.js';
import { AuthError, LeaseLostError, StateConflictError } from './http-client.js';
import { CancelledError, DeployError } from './errors.js';
import { createLogger, redactString, sanitizeFailureMessage } from './logger.js';
import { mapStepFailure, reportStep } from './steps.js';

const CLAIM_TYPES = Object.freeze(['deploy', 'rollback']);
const DEFAULT_HEARTBEAT_INTERVAL_MS = 30_000;
const DEFAULT_LOOP_IDLE_MS = 1000;
const DEFAULT_LOOP_ERROR_BACKOFF_MS = 1000;
const MAX_LOOP_ERROR_BACKOFF_MS = 30_000;

const PERCENT = Object.freeze({ pull: 25, deploy: 60, health_check: 85, activate: 95 });
const CONTAINER_STOP_TIMEOUT_SEC = 10;

class LeaseLostAbort extends Error {
  constructor() {
    super('Lease lost.');
    this.name = 'LeaseLostAbort';
  }
}

/**
 * Registry secret values that must join every redaction list. Never logged.
 *
 * @param {any} config
 * @returns {string[]}
 */
function registrySecrets(config) {
  const secrets = [];
  const password = typeof config?.registryPassword === 'string' ? config.registryPassword : '';
  const username = typeof config?.registryUsername === 'string' ? config.registryUsername : '';
  if (password) {
    secrets.push(password);
    if (username) {
      secrets.push(Buffer.from(`${username}:${password}`, 'utf8').toString('base64'));
    }
  }
  return secrets;
}

// DF-024: the HTTP health gate lives in src/health.js (probeHealth);
// the DF-023 TCP-listen probe is gone.

/**
 * Validate fetched env values before any pull/create work. Throws
 * INTERNAL_ERROR at step `pull` (see module pin). Values are never echoed.
 *
 * @param {unknown} env
 * @returns {Record<string, string>}
 */
export function validateFetchedEnv(env) {
  const invalid = () => new DeployError('INTERNAL_ERROR', 'Runtime configuration is invalid.', {
    step: 'pull',
    retriable: false,
  });
  // Tolerate a JSON [] empty-env encoding from older control planes.
  if (Array.isArray(env) && env.length === 0) return {};
  if (!env || typeof env !== 'object' || Array.isArray(env)) throw invalid();
  for (const [key, value] of Object.entries(env)) {
    if (!/^[A-Z_][A-Z0-9_]*$/.test(key) || key.length > 255) throw invalid();
    if (typeof value !== 'string' || /[\n\r]/.test(value)) throw invalid();
  }
  return env;
}

/**
 * Strict payload validation at the config-validation stage (DF-023 review
 * L5, expanded DF-024). Present-but-invalid fields fail step `pull` with
 * INTERNAL_ERROR; absent non-health fields keep their existing defaults
 * downstream (normalizeRuntime). Bounds: cpu finite (0, 64], memory_mb int
 * [1, 262144], pids int [1, 1048576]; health block (required — from the
 * config fetch or the job payload) must carry a SEC-16-safe path, port
 * 1..65535, non-empty success_statuses of ints 100..599, and timing fields
 * finite non-negative ints (retries <= 1000) when present;
 * `previous_release.slot` in {blue, green, null/absent}.
 *
 * @param {{ job: any, configData: any }} input
 */
export function validatePayloadStrictness({ job, configData }) {
  const invalid = () => new DeployError('INTERNAL_ERROR', 'Deployment payload is invalid.', {
    step: 'pull',
    retriable: false,
  });

  const resources = job?.runtime?.resources;
  if (resources !== undefined && resources !== null) {
    if (typeof resources !== 'object' || Array.isArray(resources)) throw invalid();
    if (resources.cpu !== undefined
      && (!Number.isFinite(resources.cpu) || resources.cpu <= 0 || resources.cpu > 64)) throw invalid();
    if (resources.memory_mb !== undefined
      && (!Number.isInteger(resources.memory_mb) || resources.memory_mb < 1 || resources.memory_mb > 262_144)) throw invalid();
    if (resources.pids !== undefined
      && (!Number.isInteger(resources.pids) || resources.pids < 1 || resources.pids > 1_048_576)) throw invalid();
  }

  const healthBlocks = [configData?.health, job?.health]
    .filter((block) => block !== undefined && block !== null);
  // The config fetch guarantees a health block (CP builder); an agent-side
  // absence from both payloads means the gate cannot run — invalid.
  if (healthBlocks.length === 0) throw invalid();
  for (const health of healthBlocks) {
    if (typeof health !== 'object' || Array.isArray(health)) throw invalid();
    // SEC-16 path injection: absolute paths only, no `..` segments, no
    // scheme/authority, whitespace/control, backslash, query, or fragment.
    if (typeof health.path !== 'string' || !HEALTH_PATH_RE.test(health.path)) throw invalid();
    if (!Number.isInteger(health.port) || health.port < 1 || health.port > 65_535) throw invalid();
    if (!Array.isArray(health.success_statuses) || health.success_statuses.length === 0
      || health.success_statuses.some((s) => !Number.isInteger(s) || s < 100 || s > 599)) throw invalid();
    const timingCaps = { interval_seconds: 300, timeout_seconds: 300, retries: 1000, startup_grace_seconds: 3600 };
    for (const field of ['interval_seconds', 'timeout_seconds', 'retries', 'startup_grace_seconds']) {
      const value = health[field];
      if (value !== undefined && (!Number.isInteger(value) || value < 0 || value > timingCaps[field])) throw invalid();
    }
  }

  const previousRelease = job?.strategy?.previous_release;
  if (previousRelease !== undefined && previousRelease !== null) {
    const slot = previousRelease?.slot;
    if (slot !== undefined && slot !== null && slot !== 'blue' && slot !== 'green') throw invalid();
  }

  // DF-025 activation inputs (pinned at the same config-validation stage):
  // a routable public host and the blue-green strategy. Anything else is a
  // contract violation by the payload builder, not a runtime failure.
  const publicHost = job?.environment?.public_host;
  if (typeof publicHost !== 'string' || !PUBLIC_HOST_RE.test(publicHost)) throw invalid();
  if (job?.strategy?.type !== 'blue_green') throw invalid();
}

/**
 * Normalize deploy runtime resources; invalid limits fail the deploy step
 * before any container is created.
 *
 * @param {any} runtime
 * @returns {{ cpu: number, memoryMb: number, pids: number, readOnlyRootfs: boolean, user: string | undefined }}
 */
function normalizeRuntime(runtime) {
  const resources = runtime?.resources;
  const cpu = resources?.cpu;
  const memoryMb = resources?.memory_mb;
  const pids = resources?.pids;
  if (!Number.isFinite(cpu) || cpu <= 0
    || !Number.isInteger(memoryMb) || memoryMb < 1
    || !Number.isInteger(pids) || pids < 1) {
    throw new DeployError('CONTAINER_START_FAILED', 'Container resource limits are invalid.', {
      step: 'deploy',
      retriable: false,
    });
  }
  return {
    cpu,
    memoryMb,
    pids,
    readOnlyRootfs: runtime.read_only_rootfs === true,
    user: typeof runtime.user === 'string' && runtime.user !== '' ? runtime.user : undefined,
  };
}

/**
 * Normalize the DF-024 HTTP health gate configuration. Presence/shape were
 * already enforced by validatePayloadStrictness at the pull stage; these
 * defaults only cover absent timing fields.
 *
 * @param {{ health: any, fallback: any }} input
 * @returns {{ port: number, path: string, intervalSeconds: number, timeoutSeconds: number, retries: number, startupGraceSeconds: number, successStatuses: number[] }}
 */
function normalizeHealth({ health, fallback }) {
  const source = health && typeof health === 'object' ? health : (fallback ?? {});
  const port = source?.port;
  if (!Number.isInteger(port) || port < 1 || port > 65_535) {
    throw new DeployError('PORT_NOT_LISTENING', 'Health check port configuration is invalid.', {
      step: 'health_check',
      retriable: false,
    });
  }
  const positiveInt = (/** @type {any} */ value, /** @type {number} */ dflt) =>
    (Number.isInteger(value) && value >= 1 ? value : dflt);
  const nonNegativeInt = (/** @type {any} */ value, /** @type {number} */ dflt) =>
    (Number.isInteger(value) && value >= 0 ? value : dflt);
  return {
    port,
    path: typeof source.path === 'string' && source.path !== '' ? source.path : '/healthz',
    intervalSeconds: positiveInt(source.interval_seconds, 1),
    timeoutSeconds: positiveInt(source.timeout_seconds, 1),
    retries: nonNegativeInt(source.retries, 0),
    startupGraceSeconds: nonNegativeInt(source.startup_grace_seconds, 0),
    successStatuses: Array.isArray(source.success_statuses) && source.success_statuses.length > 0
      ? [...source.success_statuses]
      : [200],
  };
}

/**
 * Run one claimed deploy/rollback job.
 *
 * @param {{
 *   job: any,
 *   client: any,
 *   config: any,
 *   deps?: {
 *     docker?: any,
 *     run?: typeof runCommand,
 *     writeEnvFile?: typeof writeEnvFile,
 *     probeHealth?: (options: { host: string, port: number, path: string, intervalSeconds: number, timeoutSeconds: number, retries: number, startupGraceSeconds: number, successStatuses: number[], signal?: AbortSignal, sleep?: (ms: number, signal?: AbortSignal) => Promise<void> }) => Promise<{ attempts: number, status: number }>,
 *     sleep?: (ms: number, signal?: AbortSignal) => Promise<void>,
 *     log?: ReturnType<typeof createLogger>,
 *     now?: () => number,
 *     setInterval?: typeof setInterval,
 *     clearInterval?: typeof clearInterval,
 *     onOutput?: (stream: 'stdout' | 'stderr', chunk: string) => void,
 *   },
 *   signal?: AbortSignal,
 * }} options
 * @returns {Promise<{ status: string, job_id?: string, failure?: any, [key: string]: any }>}
 */
export async function runJob({ job, client, config = {}, deps = {}, signal: externalSignal }) {
  if (!job || typeof job !== 'object' || typeof job.job_id !== 'string' || typeof job.lease_token !== 'string') {
    throw new TypeError('runJob requires a claimed job payload.');
  }
  if (job.job_type !== undefined && job.job_type !== 'deploy' && job.job_type !== 'rollback') {
    throw new TypeError('Deployment agent only executes deploy/rollback jobs.');
  }
  if (!client || typeof client.startJob !== 'function' || typeof client.reportStep !== 'function'
    || typeof client.heartbeatJob !== 'function' || typeof client.failJob !== 'function'
    || typeof client.getJobConfig !== 'function' || typeof client.completeJob !== 'function') {
    throw new TypeError('runJob requires a worker client with getJobConfig and completeJob.');
  }

  /** @type {Record<string, string>} fetched at config stage; feeds redaction */
  let fetchedEnv = {};

  const docker = deps.docker ?? new DockerCliRuntime({
    run: typeof deps.run === 'function' ? deps.run : runCommand,
    dockerHost: config?.dockerHost,
    registryHost: config?.registryHost,
    pullHost: config?.registryPullHost,
    envDir: config?.deployEnvDir,
    registryUsername: config?.registryUsername,
    registryPassword: config?.registryPassword,
  });
  const writeEnvFileFn = typeof deps.writeEnvFile === 'function' ? deps.writeEnvFile : writeEnvFile;
  const probeHealthFn = typeof deps.probeHealth === 'function' ? deps.probeHealth : probeHealth;
  const verifyRouteFn = typeof deps.verifyRoute === 'function' ? deps.verifyRoute : verifyRoute;
  const writeTraefikConfigFn = typeof deps.writeTraefikConfig === 'function'
    ? deps.writeTraefikConfig
    : writeTraefikConfig;
  const removeTraefikConfigFn = typeof deps.removeTraefikConfig === 'function'
    ? deps.removeTraefikConfig
    : removeTraefikConfig;
  const traefikDir = typeof deps.traefikDir === 'string' && deps.traefikDir !== ''
    ? deps.traefikDir
    : (typeof config?.traefikDynamicDir === 'string' && config.traefikDynamicDir !== ''
      ? config.traefikDynamicDir
      : '/etc/traefik/dynamic');
  const slotRetentionSeconds = Number.isInteger(config?.slotRetentionSeconds) && config.slotRetentionSeconds >= 0
    ? config.slotRetentionSeconds
    : 900;
  const sleepFn = typeof deps.sleep === 'function' ? deps.sleep : defaultSleep;
  const now = typeof deps.now === 'function' ? deps.now : () => Date.now();
  const baseLog = deps.log ?? createLogger({
    secrets: [config?.workerSecret, ...registrySecrets(config)].filter(Boolean),
    // Env values are fetched after logger creation; re-read them per write
    // so later log lines redact values that did not exist at startup.
    secretsFn: () => [...Object.values(fetchedEnv)],
  });
  const setIntervalFn = typeof deps.setInterval === 'function' ? deps.setInterval : setInterval;
  const clearIntervalFn = typeof deps.clearInterval === 'function' ? deps.clearInterval : clearInterval;
  const envDir = typeof config?.deployEnvDir === 'string' && config.deployEnvDir !== ''
    ? config.deployEnvDir
    : undefined;

  const jobId = job.job_id;
  const leaseToken = job.lease_token;

  // DF-032: job-scoped log lines carry job_id + deployment_id.
  const log = typeof baseLog.child === 'function'
    ? baseLog.child({ job_id: jobId, deployment_id: job.deployment_id ?? null })
    : baseLog;

  let leaseLost = false;
  let cancelled = false;
  let finished = false;
  let activeStep = 'pull';
  let startedStep = null;
  let percent = PERCENT.pull;
  let containerId = null;
  // DF-025 will report this in the /complete payload as health.attempts.
  /** @type {number | null} */
  let lastHealthAttempts = null;
  /** @type {{ path: string, cleanup: () => Promise<void> } | null} */
  let envHandle = null;
  let heartbeatTimer = null;
  let heartbeatPromise = null;

  const controller = new AbortController();
  const currentSecrets = () => [
    config?.workerSecret,
    ...registrySecrets(config),
    ...Object.values(fetchedEnv),
  ].filter((value) => typeof value === 'string' && value.length > 0);
  const currentWorkspace = () => undefined;

  const report = (step, status, options = {}) => reportStep({
    client,
    job,
    step,
    status,
    errorCode: options.errorCode ?? null,
    metadata: options.metadata ?? {},
    workspace: currentWorkspace(),
    secrets: currentSecrets(),
  });

  const abortJob = () => {
    if (!controller.signal.aborted) controller.abort();
  };

  const markCancelled = (/** @type {string} */ reason) => {
    if (!cancelled) {
      cancelled = true;
      log.info('job_cancel_requested', { job_id: jobId, step: activeStep, reason });
    }
    abortJob();
  };

  const onExternalAbort = () => {
    markCancelled('shutdown');
  };

  if (externalSignal) {
    if (externalSignal.aborted) {
      cancelled = true;
      controller.abort();
    } else {
      externalSignal.addEventListener('abort', onExternalAbort, { once: true });
    }
  }

  const assertActive = () => {
    if (leaseLost) throw new LeaseLostAbort();
    if (cancelled || externalSignal?.aborted) {
      cancelled = true;
      throw new CancelledError('Job was cancelled.');
    }
  };

  // 1. Acknowledge job start. The control plane seeds `pull` running here;
  // a lost lease means discard silently.
  try {
    await client.startJob(jobId, leaseToken);
  } catch (error) {
    if (error instanceof LeaseLostError) {
      leaseLost = true;
      log.warn('job_lease_lost', { job_id: jobId, phase: 'start' });
      externalSignal?.removeEventListener?.('abort', onExternalAbort);
      return { status: 'lease_lost', job_id: jobId };
    }
    const message = sanitizeFailureMessage(error instanceof Error ? error.message : 'Unable to start job.', {
      secrets: currentSecrets(),
      fallback: 'Unable to start job.',
    });
    log.error('job_start_failed', { job_id: jobId, code: error?.code ?? null, error: message });
    externalSignal?.removeEventListener?.('abort', onExternalAbort);
    return { status: 'error', job_id: jobId, error: message };
  }

  // `pull` is already running server-side (seeded by start); track it
  // locally so failures can be reported against it. Do NOT re-report
  // `pull` running.
  startedStep = 'pull';

  // 2. Heartbeat timer: renews the lease and pulls cancellation requests.
  const heartbeatTick = async () => {
    if (finished || leaseLost || cancelled || heartbeatPromise) return;

    const progress = {
      step: activeStep,
      percent: Math.max(0, Math.min(100, Number.isFinite(percent) ? Math.round(percent) : 0)),
    };

    heartbeatPromise = (async () => {
      try {
        const response = await client.heartbeatJob(jobId, leaseToken, progress);
        if (finished || leaseLost) return;
        const heartbeat = response && typeof response === 'object'
          && response.data && typeof response.data === 'object'
          && Object.prototype.hasOwnProperty.call(response.data, 'cancel_requested')
          ? response.data
          : response;

        if (heartbeat && heartbeat.cancel_requested === true) {
          markCancelled('control_plane');
        }
      } catch (error) {
        if (finished) return;
        if (error instanceof LeaseLostError) {
          if (!leaseLost) {
            leaseLost = true;
            log.warn('job_lease_lost', { job_id: jobId, phase: 'heartbeat', step: activeStep });
          }
          abortJob();
          return;
        }
        const message = redactString(
          error instanceof Error ? error.message : 'Heartbeat failed.',
          currentSecrets(),
        );
        log.warn('job_heartbeat_failed', { job_id: jobId, code: error?.code ?? null, error: message });
      } finally {
        heartbeatPromise = null;
      }
    })();

    await heartbeatPromise;
  };

  heartbeatTimer = setIntervalFn(() => {
    void heartbeatTick();
  }, Number.isFinite(config?.heartbeatIntervalMs) && config.heartbeatIntervalMs > 0
    ? Math.floor(config.heartbeatIntervalMs)
    : DEFAULT_HEARTBEAT_INTERVAL_MS);

  let outcome;

  const reportFailure = async (/** @type {any} */ failure) => {
    try {
      await client.failJob(jobId, {
        lease_token: leaseToken,
        code: failure.code,
        message: failure.message,
        step: failure.step,
        retriable: Boolean(failure.retriable),
      });
      log.info('job_failed', { job_id: jobId, step: failure.step, code: failure.code });
      return {
        status: failure.code === 'CANCELLED' ? 'cancelled' : 'failed',
        job_id: jobId,
        failure,
      };
    } catch (error) {
      if (error instanceof LeaseLostError) {
        leaseLost = true;
        log.warn('job_lease_lost', { job_id: jobId, phase: 'fail' });
        return { status: 'lease_lost', job_id: jobId };
      }
      const message = sanitizeFailureMessage(
        error instanceof Error ? error.message : 'Unable to report job failure.',
        { secrets: currentSecrets(), workspace: currentWorkspace(), fallback: 'Unable to report job failure.' },
      );
      log.error('job_fail_report_failed', { job_id: jobId, error: message });
      return {
        status: failure.code === 'CANCELLED' ? 'cancelled' : 'failed',
        job_id: jobId,
        failure,
        report_error: message,
      };
    }
  };

  const reportStepFailedIfNeeded = async (/** @type {string} */ errorCode) => {
    if (!startedStep) return true;
    const stepToFail = startedStep;
    try {
      await report(stepToFail, 'failed', { errorCode, metadata: {} });
      startedStep = null;
      return true;
    } catch (error) {
      if (error instanceof LeaseLostError) {
        leaseLost = true;
        log.warn('job_lease_lost', { job_id: jobId, phase: 'step_failed_report' });
        return false;
      }
      const message = sanitizeFailureMessage(
        error instanceof Error ? error.message : 'Step report failed.',
        { secrets: currentSecrets(), workspace: currentWorkspace(), fallback: 'Step report failed.' },
      );
      log.warn('job_step_report_failed', { job_id: jobId, step: stepToFail, error: message });
      return true;
    }
  };

  const cleanupContainer = async () => {
    if (!containerId) return;
    const id = containerId;
    containerId = null;
    try {
      await docker.stopContainer(id, CONTAINER_STOP_TIMEOUT_SEC);
    } catch {
      // Best-effort cleanup: removal is attempted regardless.
    }
    try {
      await docker.removeContainer(id, true);
    } catch (error) {
      const message = sanitizeFailureMessage(
        error instanceof Error ? error.message : 'Container cleanup failed.',
        { secrets: currentSecrets(), fallback: 'Container cleanup failed.' },
      );
      log.warn('job_container_cleanup_failed', { job_id: jobId, error: message });
    }
  };

  try {
    assertActive();

    // 3. Fetch runtime config (env values, lease-holder only). A 409
    // LEASE_LOST here discards the job silently via the catch below.
    activeStep = 'pull';
    percent = PERCENT.pull;
    let fetched;
    try {
      fetched = await client.getJobConfig(jobId);
    } catch (error) {
      // LEASE_LOST still discards silently (handled in the outer catch).
      // Every other config-fetch failure (500, STATE_CONFLICT, network…)
      // fails step `pull` with INTERNAL_ERROR retriable — never
      // IMAGE_PULL_FAILED, which would misdescribe the stage.
      if (error instanceof LeaseLostError || error instanceof CancelledError || error?.code === 'CANCELLED') {
        throw error;
      }
      throw new DeployError('INTERNAL_ERROR', 'Runtime configuration is unavailable.', {
        step: 'pull',
        retriable: true,
      });
    }
    assertActive();

    const configData = fetched && typeof fetched === 'object'
      && fetched.data && typeof fetched.data === 'object' && 'env' in fetched.data
      ? fetched.data
      : fetched;
    if (!configData || typeof configData !== 'object' || Array.isArray(configData)) {
      throw new DeployError('INTERNAL_ERROR', 'Runtime configuration is invalid.', {
        step: 'pull',
        retriable: false,
      });
    }

    // Config validation pin: invalid env fails `pull` with INTERNAL_ERROR
    // before pull execution (see module docblock).
    fetchedEnv = validateFetchedEnv(configData.env);
    validatePayloadStrictness({ job, configData });

    // 4. Validate the image reference BEFORE any pull: digest-pinned,
    // digest segment must equal the payload digest, host must equal the
    // configured REGISTRY_HOST (case-insensitive). A missing/invalid
    // payload digest fails closed here (never a tautological compare).
    if (typeof job.image?.digest !== 'string' || !/^sha256:[0-9a-f]{64}$/.test(job.image.digest)) {
      throw new DeployError('IMAGE_NOT_ALLOWED', 'Image digest is invalid.', {
        step: 'pull',
        retriable: false,
      });
    }
    const registryHost = typeof config?.registryHost === 'string' ? config.registryHost : undefined;
    const imageRef = validateImageReference(job.image?.uri, {
      digest: job.image?.digest,
      ...(registryHost ? { registryHost } : {}),
    });
    assertActive();

    // 5. Pull. `pull` has been running since start; it only succeeds now.
    const pullStartedAt = now();
    await docker.pull(imageRef.imageUri, { signal: controller.signal, digest: imageRef.digest });
    assertActive();
    await report('pull', 'succeeded', {
      metadata: {
        duration_ms: Math.round(Math.max(0, now() - pullStartedAt)),
        image_digest: imageRef.digest,
      },
    });
    startedStep = null;
    activeStep = 'deploy';
    percent = PERCENT.deploy;
    assertActive();

    // 6. Environment network + container.
    const environmentId = typeof job.environment?.id === 'string' ? job.environment.id : '';
    if (environmentId === '') {
      throw new DeployError('CONTAINER_START_FAILED', 'Deployment environment is invalid.', {
        step: 'deploy',
        retriable: false,
      });
    }
    // SHA-256-derived (never a UUIDv7 prefix — timestamps collide, H1).
    const envShort = environmentShortId(environmentId);
    const networkName = `df-env-${envShort}`;
    // Idle slot mirrors the control-plane activation rule (CompleteJob,
    // DF-025): opposite the active release, or `green` for the first
    // deploy to an environment (previous_release null). Reporting any
    // other slot is rejected STATE_CONFLICT at /complete.
    const previousSlot = job.strategy?.previous_release?.slot;
    const slot = previousSlot === 'blue' ? 'green' : previousSlot === 'green' ? 'blue' : 'green';
    const containerName = `df-${envShort}-${slot}`;
    const organizationId = typeof job.organization_id === 'string' ? job.organization_id : '';
    const networkLabels = {
      'deployflow.managed': 'true',
      ...(organizationId ? { 'deployflow.organization': organizationId } : {}),
      'deployflow.environment': environmentId,
    };
    await docker.ensureNetwork(networkName, networkLabels, { signal: controller.signal });
    assertActive();

    // DF-034: Traefik must reach app containers on this network.
    // On Linux bridges route natively; on Docker Desktop the proxy
    // container must join the env network explicitly (best-effort).
    if (docker && typeof docker.attachTraefikToNetwork === 'function') {
      try {
        await docker.attachTraefikToNetwork(
          networkName,
          typeof config?.traefikHost === 'string' && config.traefikHost !== '' ? config.traefikHost : 'traefik',
          { signal: controller.signal },
        );
      } catch {
        if (controller.signal.aborted) throw new CancelledError('Job was cancelled.', { step: 'deploy' });
      }
    }
    assertActive();

    await report('deploy', 'running', { metadata: {} });
    startedStep = 'deploy';
    assertActive();

    // Pre-create reconciliation (H2): a leftover container wedges its slot
    // name forever (docker create name-conflict). Reuse only proven-own
    // orphans: labels must match (managed + environment + slot) and the
    // image digest must match when inspect carries a digest ref. Foreign
    // containers are NEVER touched — hard fail instead.
    if (typeof docker.inspectByName === 'function') {
      const existing = await docker.inspectByName(containerName, { signal: controller.signal });
      assertActive();
      if (existing) {
        const existingLabels = existing.labels && typeof existing.labels === 'object' ? existing.labels : {};
        const labelsMatch = existingLabels['deployflow.managed'] === 'true'
          && existingLabels['deployflow.environment'] === environmentId
          && existingLabels['deployflow.slot'] === slot;
        let digestMatches = true;
        const existingImage = typeof existing.image === 'string' ? existing.image : '';
        const at = existingImage.lastIndexOf('@');
        if (at > 0) {
          const suffix = existingImage.slice(at + 1);
          if (/^sha256:[0-9a-f]{64}$/.test(suffix) && suffix !== imageRef.digest) {
            digestMatches = false;
          }
          // Bare image-id refs (sha256:<64hex> without @) skip the compare.
        }
        if (!labelsMatch || !digestMatches) {
          throw new DeployError('CONTAINER_START_FAILED', 'Existing container with the target name is not managed by this deployment.', {
            step: 'deploy',
            retriable: false,
          });
        }
        const orphanId = typeof existing.id === 'string' && existing.id !== '' ? existing.id : containerName;
        log.warn('job_container_reconciled_orphan', { job_id: jobId, step: 'deploy', container_name: containerName });
        try {
          await docker.stopContainer(orphanId, CONTAINER_STOP_TIMEOUT_SEC);
        } catch {
          // Best-effort: the force-remove below is the real reconciliation;
          // a transient stop failure must not leave the wedge in place.
          log.warn('job_container_orphan_stop_failed', { job_id: jobId, step: 'deploy', container_name: containerName });
        }
        assertActive();
        await docker.removeContainer(orphanId, true);
        assertActive();
      }
    }

    const runtime = normalizeRuntime(job.runtime);
    envHandle = await writeEnvFileFn(fetchedEnv, envDir ? { dir: envDir } : {});
    assertActive();

    const createdId = await docker.createContainer({
      name: containerName,
      imageUri: imageRef.imageUri,
      network: networkName,
      envFile: envHandle.path,
      labels: {
        'deployflow.managed': 'true',
        ...(organizationId ? { 'deployflow.organization': organizationId } : {}),
        'deployflow.environment': environmentId,
        ...(typeof job.deployment_id === 'string' && job.deployment_id !== ''
          ? { 'deployflow.release': job.deployment_id }
          : {}),
        'deployflow.slot': slot,
      },
      memoryMb: runtime.memoryMb,
      cpus: runtime.cpu,
      pids: runtime.pids,
      readOnlyRootfs: runtime.readOnlyRootfs,
      user: runtime.user,
      restartPolicy: 'unless-stopped',
    }, { signal: controller.signal });
    containerId = typeof createdId === 'string' && createdId !== '' ? createdId : String(createdId ?? '');

    // Env values were consumed by `docker create`; delete the file now.
    // On failure KEEP the handle so the finally block retries removal
    // (envfile cleanup resets its memo on rejection) instead of leaking
    // secret values on disk.
    try {
      await envHandle.cleanup();
      envHandle = null;
    } catch (error) {
      const message = sanitizeFailureMessage(
        error instanceof Error ? error.message : 'Environment file cleanup failed.',
        { secrets: currentSecrets(), fallback: 'Environment file cleanup failed.' },
      );
      log.warn('job_envfile_cleanup_deferred', { job_id: jobId, error: message });
    }
    assertActive();

    await docker.startContainer(containerId, { signal: controller.signal });
    assertActive();
    await report('deploy', 'succeeded', {
      metadata: { container_name: containerName, slot },
    });
    startedStep = null;
    activeStep = 'health_check';
    percent = PERCENT.health_check;
    assertActive();

    // 7. DF-024 HTTP health gate: GET the container IP on health.port/
    // health.path until a success status, exhaustion, or abort.
    await report('health_check', 'running', { metadata: {} });
    startedStep = 'health_check';
    assertActive();

    const health = normalizeHealth({ health: configData.health, fallback: job.health });
    // Probe ONLY the environment-network address (never another network's
    // IP), and fail fast — without probing — when the container is not
    // running or has no address on that network.
    const inspected = await docker.inspectContainer(containerId, {
      signal: controller.signal,
      network: networkName,
    });
    assertActive();
    const ipAddress = typeof inspected?.ipAddress === 'string' && inspected.ipAddress !== ''
      ? inspected.ipAddress
      : null;
    if (!inspected || inspected.running !== true || !ipAddress) {
      throw new DeployError('PORT_NOT_LISTENING', 'Container port is not listening.', {
        step: 'health_check',
        retriable: false,
      });
    }

    // DF-034: join the env network first so the probe can reach the
    // container IP even when the agent sits on another subnet
    // (Docker Desktop cross-network probes time out otherwise).
    // Best-effort: probe outcome remains authoritative.
    if (docker && typeof docker.attachToNetwork === 'function') {
      try {
        await docker.attachToNetwork(networkName, { signal: controller.signal });
      } catch {
        // Intentionally swallowed (CancelledError rethrown by assertActive below via aborted check).
        if (controller.signal.aborted) throw new CancelledError('Job was cancelled.', { step: 'health_check' });
      }
    }

    const healthStartedAt = now();
    const healthResult = await probeHealthFn({
      host: ipAddress,
      port: health.port,
      path: health.path,
      intervalSeconds: health.intervalSeconds,
      timeoutSeconds: health.timeoutSeconds,
      retries: health.retries,
      startupGraceSeconds: health.startupGraceSeconds,
      successStatuses: health.successStatuses,
      signal: controller.signal,
      sleep: sleepFn,
    });
    assertActive();
    lastHealthAttempts = Number.isInteger(healthResult?.attempts) ? healthResult.attempts : null;
    await report('health_check', 'succeeded', {
      metadata: {
        duration_ms: Math.round(Math.max(0, now() - healthStartedAt)),
        attempts: healthResult?.attempts,
        status: healthResult?.status,
      },
    });
    startedStep = null;
    activeStep = 'activate';
    percent = PERCENT.activate;
    assertActive();

    // 8. DF-025 activation: render+write the Traefik config for the new
    // slot, verify the public route through Traefik, report `activate`
    // succeeded, then complete the job. On any switch/verify failure the
    // previous route is restored (or the env config removed) BEFORE the
    // failure path cleans up the new container; the previous release's
    // container is never touched.
    await report('activate', 'running', { metadata: {} });
    startedStep = 'activate';
    assertActive();

    const activateStartedAt = now();
    const trafficFailed = (/** @type {string} */ message) => new DeployError(
      'TRAFFIC_SWITCH_FAILED',
      message,
      { step: 'activate', retriable: false },
    );
    const publicHost = job.environment.public_host;
    const routerName = `df-${envShort}`;
    const containerPort = Number.isInteger(configData.container_port) && configData.container_port >= 1
      ? configData.container_port
      : (Number.isInteger(job.runtime?.container_port) && job.runtime.container_port >= 1
        ? job.runtime.container_port
        : health.port);

    const restorePreviousRoute = async () => {
      try {
        let restored = false;
        const prevSlot = job.strategy?.previous_release?.slot;
        if ((prevSlot === 'blue' || prevSlot === 'green') && typeof docker.inspectByName === 'function') {
          const previous = await docker.inspectByName(`df-${envShort}-${prevSlot}`, { network: networkName });
          // Restore onto the PREVIOUS container's own exposed TCP port —
          // it may differ from the new container's port. No exposed port
          // (or uninspectable) means we cannot route safely: remove below.
          const previousPort = Array.isArray(previous?.exposedPorts) && previous.exposedPorts.length > 0
            && Number.isInteger(previous.exposedPorts[0])
            ? previous.exposedPorts[0]
            : null;
          if (previous && previous.running === true && previousPort !== null
            && typeof previous.ipAddress === 'string' && previous.ipAddress !== '') {
            await writeTraefikConfigFn(traefikDir, environmentId, buildTraefikConfig({
              routerName,
              publicHost,
              serviceUrl: `http://${previous.ipAddress}:${previousPort}`,
            }));
            restored = true;
          }
        }
        if (!restored) {
          await removeTraefikConfigFn(traefikDir, environmentId);
        }
      } catch (error) {
        const message = sanitizeFailureMessage(
          error instanceof Error ? error.message : 'Restoring the previous route failed.',
          { secrets: currentSecrets(), fallback: 'Restoring the previous route failed.' },
        );
        log.warn('job_traefik_restore_failed', { job_id: jobId, step: 'activate', error: message });
      }
    };

    try {
      if (!ipAddress) {
        throw trafficFailed('Traffic activation failed.');
      }
      const serviceUrl = `http://${ipAddress}:${containerPort}`;
      const renderedConfig = buildTraefikConfig({
        routerName,
        publicHost,
        serviceUrl,
      });
      await writeTraefikConfigFn(traefikDir, environmentId, renderedConfig);
      assertActive();
      await verifyRouteFn({
        // DF-034: re-touch (rewrite) the config between verify
        // retries so watcher-less bind mounts converge.
        onRetry: async () => {
          await writeTraefikConfigFn(traefikDir, environmentId, renderedConfig);
        },
        traefikHost: typeof config?.traefikHost === 'string' && config.traefikHost !== ''
          ? config.traefikHost
          : 'traefik',
        traefikPort: Number.isInteger(config?.traefikPort) && config.traefikPort >= 1
          ? config.traefikPort
          : 80,
        publicHost,
        path: health.path,
        successStatuses: health.successStatuses,
        retries: health.retries,
        intervalSeconds: health.intervalSeconds,
        timeoutSeconds: health.timeoutSeconds,
        signal: controller.signal,
        sleep: sleepFn,
      });
      assertActive();
    } catch (error) {
      // Restore first (best-effort, swallowed inside), then surface the
      // activation failure through the existing runner failure path.
      await restorePreviousRoute();
      if (error instanceof CancelledError || error?.code === 'CANCELLED' || cancelled || externalSignal?.aborted) {
        throw error instanceof CancelledError ? error : new CancelledError('Job was cancelled.', { step: 'activate' });
      }
      if (error instanceof LeaseLostError || leaseLost) {
        throw error;
      }
      if (error instanceof DeployError
        && (error.code === 'TRAFFIC_SWITCH_FAILED' || error.code === 'ROUTE_VERIFY_FAILED')) {
        throw error;
      }
      throw trafficFailed('Traffic activation failed.');
    }

    // Slot retention (DF-025c, H1/I-10): runs ONLY after /complete has
    // activated the new release — before that the previous container is
    // still the active rollback target and must never be deleted. The
    // sweep is label-verified, age-gated, and warn-only on any failure.
    const runRetentionSweep = async () => {
      const previousSlot = job.strategy?.previous_release?.slot;
      if (!((previousSlot === 'blue' || previousSlot === 'green')
        && previousSlot !== slot
        && typeof docker.inspectByName === 'function')) {
        return;
      }
      try {
        const previousName = `df-${envShort}-${previousSlot}`;
        const previous = await docker.inspectByName(previousName, { signal: controller.signal });
        if (!previous) return;
        const prevLabels = previous.labels && typeof previous.labels === 'object' ? previous.labels : {};
        const labelsMatch = prevLabels['deployflow.managed'] === 'true'
          && prevLabels['deployflow.environment'] === environmentId
          && prevLabels['deployflow.slot'] === previousSlot;
        const createdMs = typeof previous.createdAt === 'string' ? Date.parse(previous.createdAt) : NaN;
        const ageSeconds = Number.isFinite(createdMs) ? (now() - createdMs) / 1000 : null;
        if (!labelsMatch || ageSeconds === null || ageSeconds <= slotRetentionSeconds) return;
        const previousId = typeof previous.id === 'string' && previous.id !== '' ? previous.id : previousName;
        log.info('job_previous_slot_retention_expired', {
          job_id: jobId, step: 'activate', container_name: previousName, age_seconds: Math.round(ageSeconds),
        });
        try {
          await docker.stopContainer(previousId, CONTAINER_STOP_TIMEOUT_SEC);
        } catch (error) {
          const message = sanitizeFailureMessage(
            error instanceof Error ? error.message : 'Previous container stop failed.',
            { secrets: currentSecrets(), fallback: 'Previous container stop failed.' },
          );
          log.warn('job_previous_slot_stop_failed', { job_id: jobId, error: message });
        }
        try {
          await docker.removeContainer(previousId, true);
        } catch (error) {
          const message = sanitizeFailureMessage(
            error instanceof Error ? error.message : 'Previous container removal failed.',
            { secrets: currentSecrets(), fallback: 'Previous container removal failed.' },
          );
          log.warn('job_previous_slot_remove_failed', { job_id: jobId, error: message });
        }
      } catch (error) {
        const message = sanitizeFailureMessage(
          error instanceof Error ? error.message : 'Previous slot retention check failed.',
          { secrets: currentSecrets(), fallback: 'Previous slot retention check failed.' },
        );
        log.warn('job_previous_slot_retention_failed', { job_id: jobId, step: 'activate', error: message });
      }
    };

    // Post-verify tail (H2/I-10): the route now targets the NEW container.
    // Any failure below must restore the previous route BEFORE the outer
    // failure path removes the new container — never delete a container
    // the route still points at.
    const isTransientHttpError = (/** @type {any} */ error) => {
      if (!error || typeof error !== 'object') return false;
      if (typeof error.status === 'number') return error.status === 0 || error.status >= 500;
      return error.code === 'NETWORK_ERROR' || error.code === 'REQUEST_TIMEOUT';
    };
    const isLeaseLostError = (/** @type {any} */ error) => leaseLost
      || error instanceof LeaseLostError || error instanceof LeaseLostAbort;
    const isCancelledTailError = (/** @type {any} */ error) => cancelled || externalSignal?.aborted
      || error instanceof CancelledError || error?.code === 'CANCELLED';

    try {
      // Report activate succeeded (server requires this DB state before
      // /complete). Transient failure: retry exactly once.
      const succeededMetadata = {
        slot,
        container_id: containerId,
        duration_ms: Math.round(Math.max(0, now() - activateStartedAt)),
      };
      try {
        await report('activate', 'succeeded', { metadata: succeededMetadata });
      } catch (error) {
        if (isLeaseLostError(error) || isCancelledTailError(error) || !isTransientHttpError(error)) {
          throw error;
        }
        log.warn('job_activate_report_retry', {
          job_id: jobId, step: 'activate', code: error?.code ?? null,
        });
        await sleepFn(1000, controller.signal);
        if (controller.signal.aborted) {
          throw new CancelledError('Job was cancelled.', { step: 'activate' });
        }
        await report('activate', 'succeeded', { metadata: succeededMetadata });
      }
      startedStep = null;
      assertActive();

      // Complete with bounded retries on TRANSIENT errors only (network /
      // timeout / 5xx): 3 attempts total, 1s/2s backoff between them.
      // Definitive errors (409 STATE_CONFLICT, other 4xx) never retry.
      const completePayload = {
        lease_token: leaseToken,
        slot,
        container_id: containerId,
        health: {
          status: 'succeeded',
          ...(Number.isInteger(lastHealthAttempts) && lastHealthAttempts >= 1
            ? { attempts: lastHealthAttempts }
            : {}),
        },
      };
      const completeBackoffs = [1000, 2000, 4000];
      for (let attempt = 0; ; attempt += 1) {
        try {
          await client.completeJob(jobId, completePayload);
          break;
        } catch (error) {
          if (isLeaseLostError(error) || isCancelledTailError(error)) {
            throw error;
          }
          if (!isTransientHttpError(error) || attempt >= 2) {
            throw error;
          }
          log.warn('job_complete_retry', {
            job_id: jobId, step: 'activate', attempt: attempt + 1, code: error?.code ?? null,
          });
          await sleepFn(completeBackoffs[attempt] ?? 4000, controller.signal);
          if (controller.signal.aborted) {
            throw new CancelledError('Job was cancelled.', { step: 'activate' });
          }
        }
      }
    } catch (error) {
      // Restore FIRST (best-effort inside), then let the outer failure
      // path clean up the new container. LeaseLost propagates for the
      // existing silent-discard semantics; everything else surfaces as
      // TRAFFIC_SWITCH_FAILED at activate.
      await restorePreviousRoute();
      if (isLeaseLostError(error)) {
        throw error;
      }
      if (isCancelledTailError(error)) {
        throw error instanceof CancelledError
          ? error
          : new CancelledError('Job was cancelled.', { step: 'activate' });
      }
      throw trafficFailed('Traffic activation failed.');
    }

    // Retention sweep: only now is the previous slot inactive (H1/I-10).
    await runRetentionSweep();
    outcome = { status: 'completed', job_id: jobId, slot, container_id: containerId };
  } catch (error) {
    // Failure cleanup first (DF-023c): remove the container this attempt
    // created on every failure path — including cancellation and lease
    // loss — before any failure reporting. The previous release (other
    // slot) is never touched.
    await cleanupContainer();

    if (leaseLost || error instanceof LeaseLostError || error instanceof LeaseLostAbort) {
      leaseLost = true;
      log.warn('job_aborted_lease_lost', { job_id: jobId, step: activeStep });
      outcome = { status: 'lease_lost', job_id: jobId };
    } else if (cancelled || externalSignal?.aborted || error instanceof CancelledError || error?.code === 'CANCELLED') {
      cancelled = true;
      const failure = mapStepFailure({
        step: activeStep,
        error,
        cancelled: true,
        secrets: currentSecrets(),
        workspace: currentWorkspace(),
      });
      const canReport = await reportStepFailedIfNeeded('CANCELLED');
      if (canReport && !leaseLost) {
        outcome = await reportFailure(failure);
      } else {
        outcome = { status: 'lease_lost', job_id: jobId };
      }
    } else {
      const failure = mapStepFailure({
        step: activeStep,
        error,
        cancelled: false,
        secrets: currentSecrets(),
        workspace: currentWorkspace(),
      });
      log.warn('job_step_failed', {
        job_id: jobId,
        step: failure.step,
        code: failure.code,
        message: failure.message,
      });
      const canReport = await reportStepFailedIfNeeded(failure.code);
      if (canReport && !leaseLost) {
        outcome = await reportFailure(failure);
      } else {
        outcome = { status: 'lease_lost', job_id: jobId };
      }
    }
  } finally {
    finished = true;
    if (heartbeatTimer !== null) {
      try {
        clearIntervalFn(heartbeatTimer);
      } catch {
        // Ignore timer cleanup errors.
      }
      heartbeatTimer = null;
    }
    if (heartbeatPromise) {
      try {
        await heartbeatPromise;
      } catch {
        // Heartbeat handles its own errors.
      }
    }
    if (envHandle) {
      try {
        await envHandle.cleanup();
      } catch (error) {
        const message = sanitizeFailureMessage(
          error instanceof Error ? error.message : 'Environment file cleanup failed.',
          { secrets: currentSecrets(), fallback: 'Environment file cleanup failed.' },
        );
        log.warn('job_envfile_cleanup_failed', { job_id: jobId, error: message });
      }
      envHandle = null;
    }
    externalSignal?.removeEventListener?.('abort', onExternalAbort);
  }

  return outcome ?? { status: 'completed', job_id: jobId };
}

/**
 * Claim at most one deploy/rollback job and execute it.
 */
export async function runOnce({ client, config, deps = {}, signal } = {}) {
  if (signal?.aborted) {
    return { status: 'stopped' };
  }
  const job = await client.claimJob([...CLAIM_TYPES], 1);
  if (job === null || job === undefined) {
    return { status: 'idle' };
  }
  const outcome = await runJob({ job, client, config, deps, signal });
  // DF-032 review: carry deployment_id so loop-level finish logs correlate.
  return { ...outcome, deployment_id: job.deployment_id ?? null };
}

/**
 * Claim/execute loop. Stops claiming when `signal` aborts; an in-flight job
 * is cancelled through its own AbortController and reports CANCELLED (or
 * stops silently on LEASE_LOST) before the loop returns.
 */
export async function runLoop({
  client,
  config = {},
  deps = {},
  signal,
  idleMs = DEFAULT_LOOP_IDLE_MS,
  errorBackoffMs = DEFAULT_LOOP_ERROR_BACKOFF_MS,
} = {}) {
  const log = deps.log ?? createLogger({
    secrets: [config?.workerSecret, ...registrySecrets(config)].filter(Boolean),
  });
  const sleepFn = typeof deps.sleep === 'function' ? deps.sleep : defaultSleep;
  const resolvedDeps = { ...deps, log };
  const idleDelay = Number.isFinite(idleMs) && idleMs >= 0 ? idleMs : DEFAULT_LOOP_IDLE_MS;
  let backoff = Number.isFinite(errorBackoffMs) && errorBackoffMs > 0 ? errorBackoffMs : DEFAULT_LOOP_ERROR_BACKOFF_MS;

  while (!signal?.aborted) {
    try {
      const outcome = await runOnce({ client, config, deps: resolvedDeps, signal });
      if (outcome.status === 'idle') {
        log.debug('job_claim_idle', {});
        await sleepFn(idleDelay, signal);
      } else {
        log.info('job_run_finished', {
          job_id: outcome.job_id ?? null,
          deployment_id: outcome.deployment_id ?? null,
          status: outcome.status,
          ...(outcome.failure ? { failure_code: outcome.failure.code, failure_step: outcome.failure.step } : {}),
        });
      }
      backoff = Number.isFinite(errorBackoffMs) && errorBackoffMs > 0 ? errorBackoffMs : DEFAULT_LOOP_ERROR_BACKOFF_MS;
    } catch (error) {
      if (signal?.aborted) break;
      if (error instanceof LeaseLostError) {
        log.warn('job_claim_lease_lost', {});
      } else if (error instanceof AuthError) {
        log.error('worker_auth_failed', { code: error.code });
      } else if (error instanceof StateConflictError) {
        log.warn('job_claim_state_conflict', { code: error.code });
      } else {
        const message = sanitizeFailureMessage(
          error instanceof Error ? error.message : 'Worker loop error.',
          { secrets: [config?.workerSecret, ...registrySecrets(config)].filter(Boolean), fallback: 'Worker loop error.' },
        );
        log.error('worker_loop_error', { code: error?.code ?? null, error: message });
      }
      await sleepFn(backoff, signal);
      backoff = Math.min(backoff * 2, MAX_LOOP_ERROR_BACKOFF_MS);
    }
  }

  return { status: 'stopped' };
}
