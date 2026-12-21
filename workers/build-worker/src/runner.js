/**
 * Build worker job runner (DF-018 + DF-019).
 *
 * This runner claims a build job, starts it, clones at the exact commit SHA,
 * reports the clone/build step transitions, builds the image into an OCI
 * tar with rootless BuildKit, then pushes it to the registry, reads the
 * digest back, and completes the job (POST /complete).
 *
 * The post-build phase defaults to `pushAndComplete` (src/push.js). It can
 * be replaced for tests/extensions in two ways, which keep working:
 * - `deps.afterBuild(context)`: full custom post-build strategy, or
 * - `deps.pushImage(context)`: replacement for the whole push+complete flow
 *   (same context/result contract as `pushAndComplete`).
 * The ephemeral workspace (including the OCI tar and any docker config) is
 * removed in the finally block, as required for every job path.
 */

import os from 'node:os';
import path from 'node:path';
import { cloneAtCommit, validateSource } from './clone.js';
import { buildImage, validateBuildSpec } from './build.js';
import { createWorkspace } from './workspace.js';
import { runCommand, sleep as defaultSleep } from './process.js';
import { AuthError, LeaseLostError, StateConflictError } from './http-client.js';
import { CancelledError, CloneError } from './errors.js';
import { createLogger, redactString, sanitizeFailureMessage } from './logger.js';
import { mapStepFailure, reportStep } from './steps.js';
import { pushAndComplete } from './push.js';
import { LogStreamer } from './log-stream.js';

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

const CLAIM_TYPES = Object.freeze(['build']);
const CLONE_TIMEOUT_MS = 300_000;
const CLONE_RETRIES = 2;
const CLONE_BACKOFF_MS = Object.freeze([5000, 15_000]);
const DEFAULT_HEARTBEAT_INTERVAL_MS = 30_000;
const DEFAULT_LOOP_IDLE_MS = 1000;
const DEFAULT_LOOP_ERROR_BACKOFF_MS = 1000;
const MAX_LOOP_ERROR_BACKOFF_MS = 30_000;

class LeaseLostAbort extends Error {
  constructor() {
    super('Lease lost.');
    this.name = 'LeaseLostAbort';
  }
}

/**
 * Run one claimed build job.
 *
 * @param {{
 *   job: any,
 *   client: any,
 *   config: any,
 *   deps?: {
 *     tokenProvider: { getInstallationToken: (installationId: number) => Promise<string> },
 *     run?: typeof runCommand,
 *     sleep?: (ms: number, signal?: AbortSignal) => Promise<void>,
 *     log?: ReturnType<typeof createLogger>,
 *     now?: () => number,
 *     createWorkspace?: typeof createWorkspace,
 *     cloneAtCommit?: typeof cloneAtCommit,
 *     buildImage?: typeof buildImage,
 *     afterBuild?: (context: any) => Promise<any>,
 *     pushImage?: (context: any) => Promise<any>,
 *     fetchImpl?: typeof fetch,
 *     setInterval?: typeof setInterval,
 *     clearInterval?: typeof clearInterval,
 *     onOutput?: (stream: 'stdout' | 'stderr', chunk: string) => void,
 *     logStreamer?: { write: (step: string, stream: string, chunk: string) => void, flush: (step?: string) => Promise<void>, stats?: any },
 *   },
 *   signal?: AbortSignal,
 * }} options
 * @returns {Promise<{ status: string, job_id?: string, failure?: any, [key: string]: any }>}
 */
export async function runJob({ job, client, config = {}, deps = {}, signal: externalSignal }) {
  if (!job || typeof job !== 'object' || typeof job.job_id !== 'string' || typeof job.lease_token !== 'string') {
    throw new TypeError('runJob requires a claimed job payload.');
  }
  if (job.job_type !== undefined && job.job_type !== 'build') {
    throw new TypeError('Build worker only executes build jobs.');
  }
  if (!client || typeof client.startJob !== 'function' || typeof client.reportStep !== 'function'
    || typeof client.heartbeatJob !== 'function' || typeof client.failJob !== 'function') {
    throw new TypeError('runJob requires a worker client.');
  }
  // The default DF-019 push flow completes the job; require completeJob up
  // front unless a custom afterBuild/pushImage strategy replaces that flow.
  if (typeof deps.afterBuild !== 'function' && typeof deps.pushImage !== 'function'
    && typeof client.completeJob !== 'function') {
    throw new TypeError('runJob requires a worker client with completeJob for the default push flow.');
  }

  const tokenProvider = deps.tokenProvider;
  if (!tokenProvider || typeof tokenProvider.getInstallationToken !== 'function') {
    throw new TypeError('runJob requires deps.tokenProvider.');
  }

  const runFn = typeof deps.run === 'function' ? deps.run : runCommand;
  const sleepFn = typeof deps.sleep === 'function' ? deps.sleep : defaultSleep;
  const now = typeof deps.now === 'function' ? deps.now : () => Date.now();
  const baseLog = deps.log ?? createLogger({
    secrets: [config?.workerSecret, ...registrySecrets(config)].filter(Boolean),
  });
  const createWorkspaceFn = typeof deps.createWorkspace === 'function' ? deps.createWorkspace : createWorkspace;
  const cloneFn = typeof deps.cloneAtCommit === 'function' ? deps.cloneAtCommit : cloneAtCommit;
  const buildFn = typeof deps.buildImage === 'function' ? deps.buildImage : buildImage;
  const setIntervalFn = typeof deps.setInterval === 'function' ? deps.setInterval : setInterval;
  const clearIntervalFn = typeof deps.clearInterval === 'function' ? deps.clearInterval : clearInterval;

  const workspaceRoot = typeof config.workspaceRoot === 'string' && config.workspaceRoot.trim() !== ''
    ? config.workspaceRoot
    : path.join(os.tmpdir(), 'deployflow-build-worker');
  const heartbeatIntervalMs = Number.isFinite(config.heartbeatIntervalMs) && config.heartbeatIntervalMs > 0
    ? Math.floor(config.heartbeatIntervalMs)
    : DEFAULT_HEARTBEAT_INTERVAL_MS;
  const buildkitHost = typeof config.buildkitHost === 'string' && config.buildkitHost.length > 0
    ? config.buildkitHost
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
  let activeStep = 'clone';
  let startedStep = null;
  let percent = 0;
  let installationToken = '';
  /** @type {{ path: string, cleanup: () => Promise<void> } | null} */
  let workspaceHandle = null;
  let workspacePath = null;
  let heartbeatTimer = null;
  let heartbeatPromise = null;

  const controller = new AbortController();

  // FT-18 (DF-031): control-plane callback retry. A transient CP
  // failure (DB outage -> 5xx, network reset -> status 0, 429) during
  // start/step/fail/complete must not lose the report: retry up to 3
  // attempts total (1s/2s backoff, Retry-After honored when larger),
  // mirroring the deployment agent's /complete retry. Definitive
  // errors (409 LEASE_LOST/STATE_CONFLICT, other 4xx) never retry;
  // CP handlers are idempotent so a replayed report is safe. Lease
  // renewal (heartbeat) and log uploads keep their own retry paths.
  // Known cosmetic edge: if CP processed a /complete verification
  // FAILURE but the response was lost, the retry meets a Failed job
  // (LEASE_LOST) and this worker reports lease_lost, not failed —
  // CP state and the single audit row are still correct.
  const CALLBACK_RETRY_BACKOFFS_MS = [1000, 2000];
  const isTransientCallbackError = (/** @type {any} */ error) => {
    if (!error || typeof error !== 'object') return false;
    if (error instanceof LeaseLostError) return false;
    if (typeof error.status === 'number') {
      return error.status === 0 || error.status === 429 || error.status >= 500;
    }
    return error.code === 'NETWORK_ERROR' || error.code === 'REQUEST_TIMEOUT';
  };
  const withCallbackRetry = async (/** @type {string} */ phase, /** @type {() => Promise<any>} */ operation) => {
    for (let attempt = 0; ; attempt += 1) {
      try {
        return await operation();
      } catch (error) {
        if (!isTransientCallbackError(error) || attempt >= CALLBACK_RETRY_BACKOFFS_MS.length || controller.signal.aborted) {
          throw error;
        }
        const retryAfterMs = Number.isFinite(error?.retryAfterMs) ? error.retryAfterMs : 0;
        // Cap honored Retry-After at 60s (CP throttles are <=60s
        // windows; heartbeat keeps renewing the lease meanwhile).
        const delayMs = Math.min(Math.max(CALLBACK_RETRY_BACKOFFS_MS[attempt], retryAfterMs), 60_000);
        log.warn('job_callback_retry', {
          job_id: jobId, phase, attempt: attempt + 1, code: error?.code ?? null, delay_ms: delayMs,
        });
        try {
          await sleepFn(delayMs, controller.signal);
        } catch {
          throw error;
        }
        if (controller.signal.aborted) throw error;
      }
    }
  };
  const CALLBACK_METHODS = new Set(['startJob', 'reportStep', 'failJob', 'completeJob']);
  const retryClient = new Proxy(client, {
    get(target, prop) {
      const value = Reflect.get(target, prop, target);
      if (typeof value !== 'function') return value;
      if (CALLBACK_METHODS.has(String(prop))) {
        return (/** @type {any[]} */ ...args) => withCallbackRetry(String(prop), () => value.apply(target, args));
      }
      return value.bind(target);
    },
  });

  const currentSecrets = () => {
    const basicCredential = installationToken
      ? Buffer.from(`x-access-token:${installationToken}`, 'utf8').toString('base64')
      : '';
    return [config?.workerSecret, installationToken, basicCredential, ...registrySecrets(config)]
      .filter((value) => typeof value === 'string' && value.length > 0);
  };
  const currentWorkspace = () => workspacePath ?? undefined;

  // DF-020 log streaming: created after startJob succeeds (or injected via
  // deps.logStreamer). Disabled when the client has no uploadLog so older
  // fakes keep working. Log uploads must never fail the job, so every use
  // below is guarded and best-effort.
  /** @type {any} */
  let logStreamer = deps.logStreamer
    && typeof deps.logStreamer.write === 'function'
    && typeof deps.logStreamer.flush === 'function'
    ? deps.logStreamer
    : null;

  const handleOutput = (stream, chunk) => {
    try {
      if (logStreamer && typeof logStreamer.write === 'function') {
        logStreamer.write(activeStep, stream, chunk);
      }
    } catch {
      // Log capture must never break the step producing output.
    }
    if (typeof deps.onOutput === 'function') {
      try {
        // Clone output has no redaction wrapper upstream, so redact here
        // before handing chunks to the legacy deps.onOutput hook.
        deps.onOutput(stream, redactString(chunk, currentSecrets()));
      } catch {
        // Output callbacks must never break the job.
      }
    }
  };

  const flushLogsFor = async (step) => {
    try {
      if (logStreamer && typeof logStreamer.flush === 'function') {
        await logStreamer.flush(step);
      }
    } catch {
      // Log upload must never fail the job.
    }
  };

  const report = (step, status, options = {}) => reportStep({
    client: retryClient,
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

  const markCancelled = (reason) => {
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

  // 1. Acknowledge job start. A lost lease here means discard silently.
  try {
    await retryClient.startJob(jobId, leaseToken);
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

  // DF-020: stream clone/build/push output to POST /internal/jobs/{job}/logs.
  if (!logStreamer && typeof client.uploadLog === 'function') {
    try {
      logStreamer = new LogStreamer({
        client,
        job: { job_id: jobId, lease_token: leaseToken },
        // H1: sequences are per-deployment; attempt N starts at
        // (N-1)*SEQUENCE_STRIDE so a reclaimed retry never collides.
        attempt: Number.isInteger(job.attempt) && job.attempt >= 1 ? job.attempt : 1,
        secretsFn: currentSecrets,
        sleep: sleepFn,
        log,
      });
    } catch {
      logStreamer = null;
    }
  }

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
  }, heartbeatIntervalMs);

  let outcome;
  let started = false;

  const reportFailure = async (failure) => {
    try {
      await retryClient.failJob(jobId, {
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

  const reportStepFailedIfNeeded = async (errorCode) => {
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

  try {
    // 3. Workspace + clone at the exact commit SHA.
    assertActive();

    activeStep = 'clone';
    percent = 0;
    await report('clone', 'running', { metadata: {} });
    startedStep = 'clone';
    assertActive();

    workspaceHandle = await createWorkspaceFn(workspaceRoot);
    workspacePath = workspaceHandle.path;
    assertActive();

    // validateSource happens inside cloneAtCommit too; validate early so an
    // invalid payload never reaches the GitHub token endpoint.
    const validatedSource = validateSource(job.source);

    try {
      installationToken = await tokenProvider.getInstallationToken(validatedSource.installationId);
    } catch (error) {
      // DF-034: explicit public-clone opt-in (GIT_PUBLIC_CLONE=true in cli)
      // falls back to anonymous cloning. Any other token failure stays
      // fail-closed; anonymous mode sends no credential (clone.js).
      if (tokenProvider.allowAnonymous === true) {
        log.warn('job_clone_anonymous_fallback', { job_id: jobId, step: 'clone' });
        installationToken = null;
      } else if (error && typeof error === 'object' && error.code === 'GITHUB_UNAVAILABLE') {
        throw new CloneError('GIT_CLONE_FAILED', 'GitHub token service is unavailable.', { retriable: true });
      } else if (error && typeof error === 'object' && error.code === 'GITHUB_AUTH_FAILED') {
        throw new CloneError('GIT_AUTH_FAILED', 'GitHub authentication failed.', { retriable: false });
      } else {
        throw new CloneError('GIT_AUTH_FAILED', 'GitHub installation token request failed.', { retriable: false });
      }
    }
    assertActive();

    const cloneStartedAt = now();
    const cloneResult = await cloneFn({
      workspace: workspacePath,
      source: job.source,
      token: installationToken,
      run: runFn,
      timeoutMs: CLONE_TIMEOUT_MS,
      retries: CLONE_RETRIES,
      backoffMs: [...CLONE_BACKOFF_MS],
      sleep: sleepFn,
      signal: controller.signal,
      onOutput: handleOutput,
    });
    assertActive();
    await flushLogsFor('clone');
    const cloneDurationMs = Math.max(0, now() - cloneStartedAt);
    await report('clone', 'succeeded', {
      metadata: {
        duration_ms: Math.round(cloneDurationMs),
        commit_sha: cloneResult?.commitSha ?? validatedSource.commitSha,
      },
    });
    startedStep = null;
    percent = 10;
    // Attribute a late cancellation/failure to the next step: `clone` has
    // already been reported as succeeded and must never be failed afterwards.
    activeStep = 'build';
    assertActive();

    // 4. Build into an OCI tar with rootless BuildKit.
    await report('build', 'running', { metadata: {} });
    startedStep = 'build';
    assertActive();

    const spec = validateBuildSpec({ build: job.build, limits: job.limits });
    const buildStartedAt = now();
    const buildResult = await buildFn({
      workspace: workspacePath,
      spec,
      image: job.image,
      limits: job.limits,
      buildkitHost,
      run: runFn,
      timeoutMs: spec.limits.timeoutSeconds * 1000,
      signal: controller.signal,
      onOutput: handleOutput,
      cacheDir: typeof deps.cacheDir === 'string' ? deps.cacheDir : undefined,
    });
    assertActive();
    await flushLogsFor('build');

    const buildDurationMs = Number.isFinite(buildResult?.durationMs)
      ? Math.max(0, buildResult.durationMs)
      : Math.max(0, now() - buildStartedAt);
    const outputFile = buildResult?.outputPath
      ? path.relative(workspacePath, buildResult.outputPath).replace(/\\/g, '/') || 'image.oci.tar'
      : 'image.oci.tar';

    await report('build', 'succeeded', {
      metadata: {
        duration_ms: Math.round(buildDurationMs),
        output_file: outputFile,
      },
    });
    startedStep = null;
    percent = 95;
    // `build` has succeeded; a late cancellation/failure belongs to `push`.
    activeStep = 'push';
    assertActive();

    // 5. Post-build phase (DF-019): push the image by digest, read the
    // digest back from the registry, and complete the job. `afterBuild`
    // (full custom strategy) and `pushImage` (replacement push+complete
    // flow) keep working for tests/extensions; the default is
    // `pushAndComplete`. `activeStep` is already 'push', so failures and
    // late cancellations here are attributed to (and failed as) push.
    const trackedReportStep = async (step, status, options = {}) => {
      if (status === 'running') startedStep = step;
      const result = await report(step, status, options);
      if (status === 'succeeded' && startedStep === step) startedStep = null;
      return result;
    };

    if (typeof deps.afterBuild === 'function') {
      const afterResult = await deps.afterBuild({
        job,
        client: retryClient,
        workspace: workspacePath,
        token: installationToken,
        buildResult,
        signal: controller.signal,
        reportStep: trackedReportStep,
        log,
        config,
        onOutput: handleOutput,
        flushLogs: async () => { await flushLogsFor('push'); },
        flushLog: async () => { await flushLogsFor('push'); },
      });
      assertActive();
      const afterDigest = afterResult?.image_digest ?? afterResult?.imageDigest ?? afterResult?.digest;
      outcome = {
        status: typeof afterResult?.status === 'string' ? afterResult.status : 'completed',
        job_id: jobId,
        ...(typeof afterDigest === 'string' ? { image_digest: afterDigest } : {}),
      };
    } else {
      const pushFlow = typeof deps.pushImage === 'function' ? deps.pushImage : pushAndComplete;
      const pushResult = await pushFlow({
        job,
        client: retryClient,
        workspace: workspacePath,
        token: installationToken,
        buildResult,
        spec: buildResult?.spec ?? spec,
        config,
        run: runFn,
        sleep: sleepFn,
        log,
        signal: controller.signal,
        reportStep: trackedReportStep,
        fetchImpl: deps.fetchImpl,
        secrets: currentSecrets(),
        onOutput: handleOutput,
        flushLogs: async () => { await flushLogsFor('push'); },
        flushLog: async () => { await flushLogsFor('push'); },
      });
      assertActive();
      const imageDigest = pushResult?.image_digest ?? pushResult?.imageDigest ?? pushResult?.digest;
      outcome = {
        status: typeof pushResult?.status === 'string' ? pushResult.status : 'completed',
        job_id: jobId,
        ...(typeof imageDigest === 'string' ? { image_digest: imageDigest } : {}),
      };
    }
  } catch (error) {
    // DF-020: best-effort flush of buffered logs before reporting failure.
    // Never on lease loss (uploads would only be dropped); never throws.
    if (!leaseLost && !(error instanceof LeaseLostError) && !(error instanceof LeaseLostAbort)) {
      await flushLogsFor();
    }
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
    if (workspaceHandle) {
      try {
        await workspaceHandle.cleanup();
      } catch (error) {
        const message = sanitizeFailureMessage(
          error instanceof Error ? error.message : 'Workspace cleanup failed.',
          { secrets: currentSecrets(), fallback: 'Workspace cleanup failed.' },
        );
        log.warn('job_workspace_cleanup_failed', { job_id: jobId, error: message });
      }
      workspaceHandle = null;
    }
    externalSignal?.removeEventListener?.('abort', onExternalAbort);
  }

  try {
    const stats = typeof logStreamer?.stats === 'function' ? logStreamer.stats() : logStreamer?.stats;
    const dropped = stats?.dropped ?? stats?.droppedChunks ?? 0;
    if (dropped > 0) {
      log.warn('job_logs_dropped', {
        job_id: jobId,
        dropped_chunks: dropped,
        dropped_bytes: stats?.droppedBytes ?? 0,
      });
    }
  } catch {
    // Logging stats must never affect the job outcome.
  }

  return outcome ?? { status: 'completed', job_id: jobId };
}

/**
 * Claim at most one build job and execute it.
 */
export async function runOnce({ client, config, deps = {}, signal } = {}) {
  if (signal?.aborted) {
    return { status: 'stopped' };
  }
  const job = await client.claimJob([...CLAIM_TYPES], 1);
  if (job === null || job === undefined) {
    return { status: 'idle' };
  }
  return runJob({ job, client, config, deps, signal });
}

/**
 * Claim/execute loop. Stops claiming when `signal` aborts; an in-flight job is
 * cancelled through its own AbortController and reports CANCELLED (or stops
 * silently on LEASE_LOST) before the loop returns.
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
