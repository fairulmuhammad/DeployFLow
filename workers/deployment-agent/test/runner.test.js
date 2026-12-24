import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import { mkdtempSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { FakeDockerRuntime, environmentShortId } from '../src/docker.js';
import { writeEnvFile } from '../src/envfile.js';
import { createLogger } from '../src/logger.js';
import { HttpError, LeaseLostError, StateConflictError } from '../src/http-client.js';
import { CancelledError, DeployError } from '../src/errors.js';
import { runJob, runLoop, runOnce } from '../src/runner.js';

const HEX = 'a'.repeat(64);
const DIGEST = `sha256:${HEX}`;
const SECRET_ENV = 'postgres://user:s3cr3t-value@db.internal:5432/app';
const ENV_ID = '0192f0c4-1111-4222-8333-444455556666';
const ENV_SHORT = environmentShortId(ENV_ID);
const NETWORK_NAME = `df-env-${ENV_SHORT}`;

function makeJob(overrides = {}) {
  return {
    job_id: '0192f0c4-2222-4333-8444-555566667777',
    job_type: 'deploy',
    contract_version: 1,
    lease_token: '0192f0c4-3333-4444-8555-666677778888',
    lease_expires_at: '2026-12-20T00:00:00Z',
    deployment_id: '0192f0c4-4444-4555-8666-777788889999',
    organization_id: '0192f0c4-5555-4666-8777-88889999aaaa',
    attempt: 1,
    max_attempts: 3,
    environment: { id: ENV_ID, name: 'staging', public_host: 'api.staging.deployflow.test' },
    image: { uri: `registry:5000/acme/api@${DIGEST}`, digest: DIGEST },
    runtime: {
      container_port: 8080,
      env_keys: ['APP_ENV', 'DATABASE_URL'],
      resources: { cpu: 0.5, memory_mb: 512, pids: 128 },
      read_only_rootfs: true,
      user: '1000:1000',
    },
    health: {
      path: '/healthz',
      port: 8080,
      interval_seconds: 1,
      timeout_seconds: 1,
      retries: 2,
      startup_grace_seconds: 0,
      success_statuses: [200],
    },
    strategy: { type: 'blue_green', slots: ['blue', 'green'], previous_release: null },
    callback: { base_url: 'https://deployflow.internal' },
    ...overrides,
  };
}

function makeConfigData(overrides = {}) {
  return {
    env: { APP_ENV: 'staging', DATABASE_URL: SECRET_ENV },
    health: {
      path: '/healthz',
      port: 8080,
      interval_seconds: 1,
      timeout_seconds: 1,
      retries: 2,
      startup_grace_seconds: 0,
      success_statuses: [200],
    },
    container_port: 8080,
    ...overrides,
  };
}

const BASE_CONFIG = {
  workerSecret: 'dfw_test_secret_value',
  registryHost: 'registry:5000',
  heartbeatIntervalMs: 60_000,
  traefikHost: 'traefik',
  traefikPort: 80,
  slotRetentionSeconds: 900,
};

class FakeClient {
  constructor(options = {}) {
    this.options = options;
    this.claimCalls = [];
    this.startCalls = [];
    this.configCalls = [];
    this.stepCalls = [];
    this.heartbeatCalls = [];
    this.failCalls = [];
    this.completeCalls = [];
    this.workerHeartbeatCalls = [];
    this._claimQueue = [...(options.claimQueue ?? [])];
    this._completeErrors = [...(options.completeErrors ?? [])];
    this._stepFailures = [...(options.stepFailures ?? [])];
    this.stepAttempts = [];
  }

  async claimJob(types, capacity) {
    this.claimCalls.push({ types, capacity });
    return this._claimQueue.length > 0 ? this._claimQueue.shift() : null;
  }

  async startJob(jobId, leaseToken) {
    this.startCalls.push({ jobId, leaseToken });
    if (this.options.startError) throw this.options.startError;
    return null;
  }

  async getJobConfig(jobId) {
    this.configCalls.push({ jobId });
    if (this.options.configError) throw this.options.configError;
    return this.options.configData ?? makeConfigData();
  }

  async reportStep(jobId, payload) {
    this.stepAttempts.push({ jobId, payload });
    const idx = this._stepFailures.findIndex(
      (f) => f.step === payload.step && f.status === payload.status,
    );
    if (idx >= 0) {
      const [failure] = this._stepFailures.splice(idx, 1);
      throw failure.error;
    }
    this.stepCalls.push({ jobId, payload });
    return null;
  }

  async heartbeatJob(jobId, leaseToken, progress) {
    this.heartbeatCalls.push({ jobId, leaseToken, progress });
    if (typeof this.options.heartbeatResponse === 'function') {
      return this.options.heartbeatResponse(this.heartbeatCalls.length);
    }
    return this.options.heartbeatResponse ?? {};
  }

  async failJob(jobId, payload) {
    this.failCalls.push({ jobId, payload });
    return null;
  }

  async completeJob(jobId, payload) {
    this.completeCalls.push({ jobId, payload });
    if (this._completeErrors.length > 0) throw this._completeErrors.shift();
    if (this.options.completeError) throw this.options.completeError;
    return null;
  }

  async workerHeartbeat(payload) {
    this.workerHeartbeatCalls.push(payload);
    return { worker_id: 'w', status: 'online', last_heartbeat_at: null };
  }
}

function makeDeps(options = {}) {
  const logLines = [];
  const stream = { write: (chunk) => { logLines.push(String(chunk)); } };
  const log = createLogger({ stream, level: 'debug', secrets: ['dfw_test_secret_value'] });
  const probeCalls = [];
  const probeHealth = options.probeHealth ?? (async (probeOptions) => {
    probeCalls.push(probeOptions);
    return { attempts: 1, status: 200 };
  });
  const verifyCalls = [];
  const verifyRoute = options.verifyRoute ?? (async (verifyOptions) => {
    verifyCalls.push(verifyOptions);
    return { attempts: 1, status: 200 };
  });
  const traefikDir = options.traefikDir
    ?? mkdtempSync(path.join(os.tmpdir(), 'df-agent-traefik-'));
  return {
    deps: {
      docker: options.docker ?? new FakeDockerRuntime(),
      probeHealth,
      verifyRoute,
      traefikDir,
      sleep: async () => {},
      log,
      ...(options.extraDeps ?? {}),
    },
    logLines,
    probeCalls,
    verifyCalls,
    traefikDir,
  };
}

/** @param {FakeClient} client */
function stepSummary(client) {
  return client.stepCalls.map(({ payload }) => `${payload.step}:${payload.status}`);
}

test('happy path completes: activate writes config, verifies, reports succeeded, completes job', async () => {
  const docker = new FakeDockerRuntime();
  const { deps, logLines, probeCalls, verifyCalls, traefikDir } = makeDeps({ docker });
  const envFileModes = [];
  let envContentDuringCreate = null;
  docker.hooks.create = async ({ spec }) => {
    envContentDuringCreate = await fs.readFile(spec.envFile, 'utf8');
    const stat = await fs.stat(spec.envFile);
    envFileModes.push(stat.mode & 0o777);
  };
  const client = new FakeClient();
  const job = makeJob();

  const outcome = await runJob({ job, client, config: BASE_CONFIG, deps });

  assert.equal(outcome.status, 'completed');
  // No previous release (makeJob default): first deploy takes green,
  // matching the control-plane activation rule (DF-025).
  assert.equal(outcome.slot, 'green');
  assert.equal(outcome.container_id, docker.startCalls[0].id);
  assert.equal(client.failCalls.length, 0, 'no failure reported on the happy path');

  // start -> config -> pull (already running server-side) -> deploy ->
  // health_check -> activate running -> activate succeeded -> complete.
  assert.equal(client.startCalls.length, 1);
  assert.equal(client.configCalls.length, 1);
  assert.deepEqual(stepSummary(client), [
    'pull:succeeded',
    'deploy:running',
    'deploy:succeeded',
    'health_check:running',
    'health_check:succeeded',
    'activate:running',
    'activate:succeeded',
  ]);
  assert.ok(!stepSummary(client).includes('pull:running'), 'pull running is seeded by start, not re-reported');

  // Complete payload pinned by workers/contracts/deploy-complete.schema.json.
  assert.equal(client.completeCalls.length, 1);
  assert.deepEqual(client.completeCalls[0].payload, {
    lease_token: job.lease_token,
    slot: 'green',
    container_id: docker.startCalls[0].id,
    health: { status: 'succeeded', attempts: 1 },
  });

  // Traefik config written for the new container and route verified.
  const written = await fs.readFile(path.join(traefikDir, `${ENV_ID}.yml`), 'utf8');
  assert.ok(written.includes('rule: Host(`api.staging.deployflow.test`)'));
  assert.ok(written.includes('- url: http://172.28.0.2:8080'));
  assert.equal(verifyCalls.length, 1);
  assert.equal(verifyCalls[0].publicHost, 'api.staging.deployflow.test');
  assert.equal(verifyCalls[0].traefikHost, 'traefik');

  // Docker interactions
  assert.equal(docker.pullCalls.length, 1);
  assert.equal(docker.pullCalls[0].imageUri, `registry:5000/acme/api@${DIGEST}`);
  assert.equal(docker.networkCalls.length, 1);
  assert.equal(docker.networkCalls[0].name, NETWORK_NAME);
  assert.equal(docker.networkCalls[0].labels['deployflow.managed'], 'true');
  assert.equal(docker.networkCalls[0].labels['deployflow.environment'], ENV_ID);
  assert.equal(docker.createCalls.length, 1);
  const createSpec = docker.createCalls[0].spec;
  assert.equal(createSpec.name, `df-${ENV_SHORT}-green`);
  assert.equal(createSpec.network, NETWORK_NAME);
  assert.equal(createSpec.imageUri, `registry:5000/acme/api@${DIGEST}`);
  assert.equal(createSpec.memoryMb, 512);
  assert.equal(createSpec.cpus, 0.5);
  assert.equal(createSpec.pids, 128);
  assert.equal(createSpec.readOnlyRootfs, true);
  assert.equal(createSpec.user, '1000:1000');
  assert.deepEqual(createSpec.labels, {
    'deployflow.managed': 'true',
    'deployflow.organization': job.organization_id,
    'deployflow.environment': ENV_ID,
    'deployflow.release': job.deployment_id,
    'deployflow.slot': 'green',
  });
  assert.equal(docker.startCalls.length, 1);
  assert.equal(docker.inspectCalls.length, 1);
  assert.equal(probeCalls.length, 1);
  assert.equal(probeCalls[0].host, '172.28.0.2');
  assert.equal(probeCalls[0].port, 8080);

  // Env file existed during create (with values) and is deleted afterwards.
  assert.ok(envContentDuringCreate.includes(`DATABASE_URL=${SECRET_ENV}\n`));
  if (process.platform !== 'win32') assert.equal(envFileModes[0], 0o600);
  await assert.rejects(() => fs.stat(createSpec.envFile), /ENOENT/);

  // Success keeps the new container running for the previous slot beside it.
  assert.equal(docker.stopCalls.length, 0);
  assert.equal(docker.removeCalls.length, 0);
  assert.equal(docker.containers.size, 1);
  assert.ok(docker.containers.has(docker.startCalls[0].id));

  // No secret leakage anywhere observable.
  assert.ok(!logLines.join('').includes(SECRET_ENV), 'secret env value must not appear in logs');
  assert.ok(!JSON.stringify(client.stepCalls).includes(SECRET_ENV));
  assert.ok(!JSON.stringify(client.failCalls).includes(SECRET_ENV));
  assert.ok(!JSON.stringify(docker.createCalls).includes(SECRET_ENV), 'env values never in create spec/argv inputs');
});

test('slot flips to green when previous release occupies blue', async () => {
  const docker = new FakeDockerRuntime();
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();
  const job = makeJob({
    strategy: {
      type: 'blue_green',
      slots: ['blue', 'green'],
      previous_release: {
        release_id: '0192f0c4-6666-4777-8888-9999aaaabbbb',
        slot: 'blue',
        image_uri: `registry:5000/acme/api@${DIGEST}`,
      },
    },
  });
  const outcome = await runJob({ job, client, config: BASE_CONFIG, deps });
  assert.equal(outcome.status, 'completed');
  assert.equal(outcome.slot, 'green');
  assert.equal(docker.createCalls[0].spec.name, `df-${ENV_SHORT}-green`);
  assert.equal(docker.createCalls[0].spec.labels['deployflow.slot'], 'green');
});

test('slot flips to blue when previous release occupies green', async () => {
  const docker = new FakeDockerRuntime();
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();
  const job = makeJob({
    strategy: {
      type: 'blue_green',
      slots: ['blue', 'green'],
      previous_release: {
        release_id: '0192f0c4-6666-4777-8888-9999aaaabbbb',
        slot: 'green',
        image_uri: `registry:5000/acme/api@${DIGEST}`,
      },
    },
  });
  const outcome = await runJob({ job, client, config: BASE_CONFIG, deps });
  assert.equal(outcome.status, 'completed');
  assert.equal(outcome.slot, 'blue');
  assert.equal(docker.createCalls[0].spec.name, `df-${ENV_SHORT}-blue`);
  assert.equal(docker.createCalls[0].spec.labels['deployflow.slot'], 'blue');
});

test('wrapped {data} config responses are unwrapped', async () => {
  const docker = new FakeDockerRuntime();
  const { deps } = makeDeps({ docker });
  const client = new FakeClient({ configData: { data: makeConfigData() } });
  const outcome = await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.status, 'completed');
});

test('tag-only image uri -> IMAGE_NOT_ALLOWED at pull, before any docker pull', async () => {
  const docker = new FakeDockerRuntime();
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();
  const job = makeJob({ image: { uri: 'registry:5000/acme/api:v1.2.3', digest: DIGEST } });

  const outcome = await runJob({ job, client, config: BASE_CONFIG, deps });
  assert.equal(outcome.status, 'failed');
  assert.equal(outcome.failure.code, 'IMAGE_NOT_ALLOWED');
  assert.equal(outcome.failure.step, 'pull');
  assert.equal(outcome.failure.retriable, false);
  assert.equal(docker.pullCalls.length, 0);
  assert.equal(docker.createCalls.length, 0);
  assert.deepEqual(stepSummary(client), ['pull:failed']);
});

test('registry host mismatch -> IMAGE_NOT_ALLOWED at pull', async () => {
  const docker = new FakeDockerRuntime();
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();
  const job = makeJob({ image: { uri: `evil.example.com/acme/api@${DIGEST}`, digest: DIGEST } });

  const outcome = await runJob({ job, client, config: BASE_CONFIG, deps });
  assert.equal(outcome.failure.code, 'IMAGE_NOT_ALLOWED');
  assert.equal(outcome.failure.step, 'pull');
  assert.equal(docker.pullCalls.length, 0);
});

test('digest segment differing from payload digest -> IMAGE_NOT_ALLOWED at pull', async () => {
  const docker = new FakeDockerRuntime();
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();
  const job = makeJob({
    image: { uri: `registry:5000/acme/api@sha256:${'b'.repeat(64)}`, digest: DIGEST },
  });

  const outcome = await runJob({ job, client, config: BASE_CONFIG, deps });
  assert.equal(outcome.failure.code, 'IMAGE_NOT_ALLOWED');
  assert.equal(outcome.failure.step, 'pull');
  assert.equal(docker.pullCalls.length, 0);
});

test('pull failure (auth-ish output) -> IMAGE_PULL_FAILED retriable in fail payload', async () => {
  // The CLI runtime maps raw registry output to a generic message (covered
  // in docker.test.js); here the fake throws a plain error and the runner
  // must still map it to IMAGE_PULL_FAILED/retriable at step pull.
  const docker = new FakeDockerRuntime({ failures: { pull: new Error('unauthorized: authentication required') } });
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();

  const outcome = await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.failure.code, 'IMAGE_PULL_FAILED');
  assert.equal(outcome.failure.step, 'pull');
  assert.equal(outcome.failure.retriable, true);
  assert.equal(client.failCalls[0].payload.code, 'IMAGE_PULL_FAILED');
  assert.equal(client.failCalls[0].payload.retriable, true);
  assert.equal(docker.createCalls.length, 0);
  assert.deepEqual(stepSummary(client), ['pull:failed']);
});

test('pull timeout -> IMAGE_PULL_FAILED retriable', async () => {
  const docker = new FakeDockerRuntime({
    failures: { pull: new DeployError('IMAGE_PULL_FAILED', 'Pulling the image timed out.', { step: 'pull', retriable: true }) },
  });
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();

  const outcome = await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.failure.code, 'IMAGE_PULL_FAILED');
  assert.equal(outcome.failure.step, 'pull');
  assert.ok(outcome.failure.message.includes('timed out'));
});

test('create failure -> CONTAINER_START_FAILED at deploy, nothing to clean, env file removed', async () => {
  const docker = new FakeDockerRuntime({ failures: { create: 'docker daemon exploded' } });
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();

  const outcome = await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.failure.code, 'CONTAINER_START_FAILED');
  assert.equal(outcome.failure.step, 'deploy');
  assert.equal(docker.startCalls.length, 0);
  assert.equal(docker.stopCalls.length, 0, 'no container was created, so no cleanup stop');
  assert.equal(docker.removeCalls.length, 0);
  const envFile = docker.createCalls[0].spec.envFile;
  await assert.rejects(() => fs.stat(envFile), /ENOENT/, 'env file removed on create failure');
  assert.deepEqual(stepSummary(client), ['pull:succeeded', 'deploy:running', 'deploy:failed']);
});

test('DF-024: probeHealth HEALTH_CHECK_FAILED -> fail payload at health_check, container cleaned', async () => {
  const docker = new FakeDockerRuntime();
  const probeCalls = [];
  const { deps } = makeDeps({
    docker,
    probeHealth: async (probeOptions) => {
      probeCalls.push(probeOptions);
      throw new DeployError('HEALTH_CHECK_FAILED', 'Health check failed.', { step: 'health_check', retriable: false });
    },
  });
  const client = new FakeClient();

  const outcome = await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.failure.code, 'HEALTH_CHECK_FAILED');
  assert.equal(outcome.failure.step, 'health_check');
  assert.equal(outcome.failure.retriable, false);
  assert.equal(client.failCalls[0].payload.code, 'HEALTH_CHECK_FAILED');
  assert.equal(client.failCalls[0].payload.step, 'health_check');
  assert.equal(probeCalls.length, 1, 'runner delegates the whole attempt budget to probeHealth');
  assert.equal(docker.stopCalls.length, 1);
  assert.equal(docker.removeCalls.length, 1);
  assert.deepEqual(stepSummary(client), [
    'pull:succeeded', 'deploy:running', 'deploy:succeeded', 'health_check:running', 'health_check:failed',
  ]);
});

test('DF-024: probeHealth result metadata carries attempts + status', async () => {
  const docker = new FakeDockerRuntime();
  const probeCalls = [];
  const { deps } = makeDeps({
    docker,
    probeHealth: async (probeOptions) => {
      probeCalls.push(probeOptions);
      return { attempts: 3, status: 200 };
    },
  });
  const client = new FakeClient();

  const outcome = await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.status, 'completed');
  assert.equal(client.completeCalls[0].payload.health.attempts, 3, 'health attempts flow into /complete');
  assert.equal(probeCalls.length, 1);
  assert.equal(probeCalls[0].host, '172.28.0.2');
  assert.equal(probeCalls[0].port, 8080);
  assert.equal(probeCalls[0].path, '/healthz');
  assert.deepEqual(probeCalls[0].successStatuses, [200]);
  assert.equal(probeCalls[0].retries, 2);
  const healthSucceeded = client.stepCalls.find((c) => c.payload.step === 'health_check' && c.payload.status === 'succeeded');
  assert.equal(healthSucceeded.payload.metadata.attempts, 3);
  assert.equal(healthSucceeded.payload.metadata.status, 200);
});

test('config fetch 409 LEASE_LOST discards silently (no steps, no fail, no pull)', async () => {
  const docker = new FakeDockerRuntime();
  const { deps } = makeDeps({ docker });
  const client = new FakeClient({ configError: new LeaseLostError() });

  const outcome = await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.status, 'lease_lost');
  assert.equal(client.failCalls.length, 0);
  assert.equal(client.stepCalls.length, 0);
  assert.equal(docker.pullCalls.length, 0);
});

test('config fetch STATE_CONFLICT fails pull with INTERNAL_ERROR', async () => {
  const docker = new FakeDockerRuntime();
  const { deps } = makeDeps({ docker });
  const client = new FakeClient({ configError: new StateConflictError() });

  const outcome = await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.failure.code, 'INTERNAL_ERROR');
  assert.equal(outcome.failure.step, 'pull');
  assert.equal(docker.pullCalls.length, 0);
  assert.deepEqual(stepSummary(client), ['pull:failed']);
});

test('startJob LEASE_LOST discards before any config fetch', async () => {
  const docker = new FakeDockerRuntime();
  const { deps } = makeDeps({ docker });
  const client = new FakeClient({ startError: new LeaseLostError() });

  const outcome = await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.status, 'lease_lost');
  assert.equal(client.configCalls.length, 0);
  assert.equal(client.failCalls.length, 0);
});

test('cancel during pull aborts docker and fails CANCELLED at pull', async () => {
  const docker = new FakeDockerRuntime();
  const external = new AbortController();
  docker.hooks.pull = async ({ options }) => {
    external.abort();
    await new Promise((resolve) => {
      if (options.signal.aborted) resolve();
      else options.signal.addEventListener('abort', resolve, { once: true });
    });
    throw new CancelledError('Job was cancelled.', { step: 'pull' });
  };
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();

  const outcome = await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps, signal: external.signal });
  assert.equal(outcome.status, 'cancelled');
  assert.equal(outcome.failure.code, 'CANCELLED');
  assert.equal(outcome.failure.step, 'pull');
  assert.equal(client.failCalls[0].payload.code, 'CANCELLED');
  assert.equal(client.failCalls[0].payload.step, 'pull');
  assert.equal(docker.pullCalls.length, 1);
  assert.equal(docker.createCalls.length, 0);
  assert.deepEqual(stepSummary(client), ['pull:failed']);
});

test('heartbeat cancel_requested cancels the in-flight job', async () => {
  const docker = new FakeDockerRuntime();
  let tick = null;
  docker.hooks.pull = async ({ options }) => {
    await tick();
    if (options.signal.aborted) {
      throw new CancelledError('Job was cancelled.', { step: 'pull' });
    }
  };
  const client = new FakeClient({ heartbeatResponse: { cancel_requested: true } });
  const { deps } = makeDeps({
    docker,
    extraDeps: {
      setInterval: (fn) => { tick = fn; return 1; },
      clearInterval: () => {},
    },
  });

  const outcome = await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.status, 'cancelled');
  assert.equal(client.heartbeatCalls.length, 1);
  assert.equal(client.heartbeatCalls[0].progress.step, 'pull');
  assert.equal(client.heartbeatCalls[0].progress.percent, 25);
});

test('env value with newline -> INTERNAL_ERROR at pull, before pull and create', async () => {
  const docker = new FakeDockerRuntime();
  const { deps, logLines } = makeDeps({ docker });
  const client = new FakeClient({
    configData: makeConfigData({ env: { BAD_SECRET: 'line1\nline2-secret' } }),
  });

  const outcome = await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.failure.code, 'INTERNAL_ERROR');
  assert.equal(outcome.failure.step, 'pull');
  assert.equal(docker.pullCalls.length, 0);
  assert.equal(docker.createCalls.length, 0);
  assert.ok(!JSON.stringify(client.failCalls).includes('line2-secret'), 'invalid value must not be echoed');
  assert.ok(!logLines.join('').includes('line2-secret'));
  assert.deepEqual(stepSummary(client), ['pull:failed']);
});

test('L5: out-of-bounds resources -> INTERNAL_ERROR at pull (config-validation stage)', async () => {
  const docker = new FakeDockerRuntime();
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();
  const job = makeJob({
    runtime: { container_port: 8080, env_keys: [], resources: { cpu: 0, memory_mb: 512, pids: 128 } },
  });

  const outcome = await runJob({ job, client, config: BASE_CONFIG, deps });
  assert.equal(outcome.failure.code, 'INTERNAL_ERROR');
  assert.equal(outcome.failure.step, 'pull');
  assert.equal(docker.pullCalls.length, 0, 'validation happens before pull');
  assert.equal(docker.createCalls.length, 0);
  assert.deepEqual(stepSummary(client), ['pull:failed']);
});

test('L5: cpu above bound -> INTERNAL_ERROR at pull', async () => {
  const docker = new FakeDockerRuntime();
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();
  const job = makeJob({
    runtime: { container_port: 8080, env_keys: [], resources: { cpu: 1000, memory_mb: 512, pids: 128 } },
  });
  const outcome = await runJob({ job, client, config: BASE_CONFIG, deps });
  assert.equal(outcome.failure.code, 'INTERNAL_ERROR');
  assert.equal(docker.pullCalls.length, 0);
});

test('L5: invalid health timing fields -> INTERNAL_ERROR at pull', async () => {
  const docker = new FakeDockerRuntime();
  const { deps } = makeDeps({ docker });
  const client = new FakeClient({
    configData: makeConfigData({
      health: {
        path: '/healthz', port: 8080, interval_seconds: 1, timeout_seconds: 1,
        retries: -1, startup_grace_seconds: 0, success_statuses: [200],
      },
    }),
  });
  const outcome = await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.failure.code, 'INTERNAL_ERROR');
  assert.equal(outcome.failure.step, 'pull');
  assert.equal(docker.pullCalls.length, 0);
});

test('L5: unknown previous_release slot -> INTERNAL_ERROR at pull', async () => {
  const docker = new FakeDockerRuntime();
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();
  const job = makeJob({
    strategy: {
      type: 'blue_green',
      slots: ['blue', 'green'],
      previous_release: {
        release_id: '0192f0c4-6666-4777-8888-9999aaaabbbb',
        slot: 'purple',
        image_uri: `registry:5000/acme/api@${DIGEST}`,
      },
    },
  });
  const outcome = await runJob({ job, client, config: BASE_CONFIG, deps });
  assert.equal(outcome.failure.code, 'INTERNAL_ERROR');
  assert.equal(outcome.failure.step, 'pull');
  assert.equal(docker.pullCalls.length, 0);
});

test('L6: config fetch 500 -> INTERNAL_ERROR retriable at pull (never IMAGE_PULL_FAILED)', async () => {
  const docker = new FakeDockerRuntime();
  const { deps } = makeDeps({ docker });
  const client = new FakeClient({
    configError: new HttpError('Control plane request failed.', { status: 500, code: 'HTTP_500' }),
  });
  const outcome = await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.failure.code, 'INTERNAL_ERROR');
  assert.equal(outcome.failure.step, 'pull');
  assert.equal(outcome.failure.retriable, true);
  assert.equal(client.failCalls[0].payload.code, 'INTERNAL_ERROR');
  assert.equal(client.failCalls[0].payload.retriable, true);
  assert.equal(docker.pullCalls.length, 0);
});

test('H1: network/env names use sha256 short id, never the UUIDv7 prefix', async () => {
  const docker = new FakeDockerRuntime();
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();
  // Twin sharing the 0192f0c4 timestamp prefix with ENV_ID.
  const twinId = '0192f0c4-9999-4888-8777-666655554444';
  const job = makeJob({
    environment: { id: twinId, name: 'staging', public_host: 'api.staging.deployflow.test' },
  });
  await runJob({ job, client, config: BASE_CONFIG, deps });
  const expectedName = `df-env-${environmentShortId(twinId)}`;
  assert.equal(docker.networkCalls[0].name, expectedName);
  assert.notEqual(docker.networkCalls[0].name, NETWORK_NAME);
  assert.ok(!docker.networkCalls[0].name.includes('0192f0c4'), 'timestamp prefix must not appear');
  assert.equal(docker.createCalls[0].spec.name, `df-${environmentShortId(twinId)}-green`);
});

test('H1: existing network with foreign labels hard-fails, creates nothing', async () => {
  const docker = new FakeDockerRuntime();
  docker.seedNetwork(NETWORK_NAME, {
    'deployflow.managed': 'true',
    'deployflow.organization': 'foreign-org',
    'deployflow.environment': ENV_ID,
  });
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();
  const outcome = await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.failure.code, 'CONTAINER_START_FAILED');
  assert.equal(outcome.failure.step, 'deploy');
  assert.equal(docker.pullCalls.length, 1, 'pull succeeded before deploy');
  assert.equal(docker.createCalls.length, 0);
});

test('H2: own orphan is reconciled (stop+rm) and the job completes', async () => {
  const docker = new FakeDockerRuntime();
  const job = makeJob();
  docker.seedContainer({
    id: 'orphan-1',
    name: `df-${ENV_SHORT}-green`,
    imageUri: `registry:5000/acme/api@${DIGEST}`,
    labels: {
      'deployflow.managed': 'true',
      'deployflow.organization': job.organization_id,
      'deployflow.environment': ENV_ID,
      'deployflow.slot': 'green',
    },
  });
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();
  const outcome = await runJob({ job, client, config: BASE_CONFIG, deps });

  assert.equal(outcome.status, 'completed', 'reconciliation unblocked completion');
  assert.ok(docker.stopCalls.some((c) => c.id === 'orphan-1'), 'orphan stopped');
  assert.ok(docker.removeCalls.some((c) => c.id === 'orphan-1' && c.force === true), 'orphan force-removed');
  assert.equal(docker.createCalls.length, 1, 'fresh container created');
  assert.equal(docker.containers.has('orphan-1'), false);
  assert.equal(docker.containers.size, 1, 'only the new container remains');
});

test('H2: foreign orphan (label mismatch) hard-fails and is never touched', async () => {
  const docker = new FakeDockerRuntime();
  docker.seedContainer({
    id: 'foreign-1',
    name: `df-${ENV_SHORT}-green`,
    imageUri: `registry:5000/acme/api@${DIGEST}`,
    labels: {
      'deployflow.managed': 'true',
      'deployflow.environment': 'some-other-environment',
      'deployflow.slot': 'green',
    },
  });
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();
  const outcome = await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps });

  assert.equal(outcome.failure.code, 'CONTAINER_START_FAILED');
  assert.equal(outcome.failure.step, 'deploy');
  assert.equal(docker.createCalls.length, 0);
  assert.equal(docker.stopCalls.length, 0, 'foreign container must not be stopped');
  assert.equal(docker.removeCalls.length, 0, 'foreign container must not be removed');
  assert.ok(docker.containers.has('foreign-1'), 'foreign container untouched');
});

test('H2: orphan with matching labels but different image digest hard-fails untouched', async () => {
  const docker = new FakeDockerRuntime();
  const job = makeJob();
  docker.seedContainer({
    id: 'orphan-2',
    name: `df-${ENV_SHORT}-green`,
    imageUri: `registry:5000/acme/api@sha256:${'b'.repeat(64)}`,
    labels: {
      'deployflow.managed': 'true',
      'deployflow.environment': ENV_ID,
      'deployflow.slot': 'green',
    },
  });
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();
  const outcome = await runJob({ job, client, config: BASE_CONFIG, deps });
  assert.equal(outcome.failure.code, 'CONTAINER_START_FAILED');
  assert.equal(docker.createCalls.length, 0);
  assert.ok(docker.containers.has('orphan-2'));
});

test('M1 (runner): post-create env cleanup failure keeps the handle; finally retry removes the file', async () => {
  const docker = new FakeDockerRuntime();
  let rmCalls = 0;
  const flakyRm = async (p, o) => {
    rmCalls += 1;
    if (rmCalls === 1) throw new Error('rm boom');
    return fs.rm(p, o);
  };
  const { deps, logLines } = makeDeps({
    docker,
    extraDeps: {
      writeEnvFile: (values, opts) => writeEnvFile(values, { ...(opts ?? {}), rm: flakyRm }),
    },
  });
  const client = new FakeClient();
  const outcome = await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps });

  assert.equal(outcome.status, 'completed', 'cleanup hiccup must not fail the deploy flow');
  assert.ok(rmCalls >= 2, 'finally retried the removal');
  const envFile = docker.createCalls[0].spec.envFile;
  await assert.rejects(() => fs.stat(envFile), /ENOENT/, 'env file gone after finally retry');
  assert.ok(logLines.join('').includes('job_envfile_cleanup_deferred'));
});

test('M2: not-running container fails PORT_NOT_LISTENING fast, without probing', async () => {
  const docker = new FakeDockerRuntime({ running: false, state: 'created' });
  const { deps, probeCalls } = makeDeps({ docker });
  const client = new FakeClient();
  const outcome = await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.failure.code, 'PORT_NOT_LISTENING');
  assert.equal(outcome.failure.step, 'health_check');
  assert.equal(probeCalls.length, 0, 'no probe attempts when not running');
});

test('M2: null IP on the environment network fails fast, without probing', async () => {
  const docker = new FakeDockerRuntime({ ipAddress: null });
  const { deps, probeCalls } = makeDeps({ docker });
  const client = new FakeClient();
  const outcome = await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.failure.code, 'PORT_NOT_LISTENING');
  assert.equal(outcome.failure.step, 'health_check');
  assert.equal(probeCalls.length, 0);
  // Runner must have inspected with the environment network selected.
  assert.equal(docker.inspectCalls.at(-1).options.network, NETWORK_NAME);
});

test('DF-025 happy path: new container kept running after completion', async () => {
  const docker = new FakeDockerRuntime();
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();
  const outcome = await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.status, 'completed');
  assert.equal(docker.containers.size, 1);
  assert.equal(docker.stopCalls.length, 0);
  assert.equal(docker.removeCalls.length, 0);
});

test('runOnce claims deploy+rollback with capacity 1', async () => {
  const docker = new FakeDockerRuntime();
  const { deps } = makeDeps({ docker });
  const client = new FakeClient({ claimQueue: [makeJob()] });

  const outcome = await runOnce({ client, config: BASE_CONFIG, deps });
  assert.deepEqual(client.claimCalls, [{ types: ['deploy', 'rollback'], capacity: 1 }]);
  assert.equal(outcome.status, 'completed');
  assert.equal(client.completeCalls.length, 1);
});

test('runOnce returns idle when no job is claimed', async () => {
  const { deps } = makeDeps({});
  const client = new FakeClient();
  const outcome = await runOnce({ client, config: BASE_CONFIG, deps });
  assert.deepEqual(outcome, { status: 'idle' });
});

test('runLoop stops when signal aborts while idle', async () => {
  const { deps } = makeDeps({ extraDeps: { sleep: async () => {} } });
  const client = new FakeClient();
  const controller = new AbortController();
  // Abort after the first idle claim to terminate the loop deterministically.
  const originalClaim = client.claimJob.bind(client);
  client.claimJob = async (...args) => {
    const result = await originalClaim(...args);
    controller.abort();
    return result;
  };
  const outcome = await runLoop({ client, config: BASE_CONFIG, deps, signal: controller.signal });
  assert.deepEqual(outcome, { status: 'stopped' });
});

test('runJob rejects build jobs and clients without getJobConfig', async () => {
  const { deps } = makeDeps({});
  const client = new FakeClient();
  await assert.rejects(
    () => runJob({ job: makeJob({ job_type: 'build' }), client, config: BASE_CONFIG, deps }),
    TypeError,
  );
  const incomplete = { ...client, getJobConfig: undefined };
  await assert.rejects(
    () => runJob({ job: makeJob(), client: incomplete, config: BASE_CONFIG, deps }),
    TypeError,
  );
});

// ---------- DF-025 activation + retention ----------

function previousBlueJob(overrides = {}) {
  return makeJob({
    strategy: {
      type: 'blue_green',
      slots: ['blue', 'green'],
      previous_release: {
        release_id: '0192f0c4-6666-4777-8888-9999aaaabbbb',
        slot: 'blue',
        image_uri: `registry:5000/acme/api@${DIGEST}`,
      },
    },
    ...overrides,
  });
}

test('DF-025 happy path: exact complete payload (green, attempts=3), config written, container kept', async () => {
  const docker = new FakeDockerRuntime();
  const { deps, traefikDir, verifyCalls } = makeDeps({
    docker,
    probeHealth: async () => ({ attempts: 3, status: 200 }),
  });
  const client = new FakeClient();
  const job = previousBlueJob();

  const outcome = await runJob({ job, client, config: BASE_CONFIG, deps });

  assert.equal(outcome.status, 'completed');
  assert.equal(outcome.slot, 'green');
  assert.equal(client.failCalls.length, 0);
  assert.equal(client.completeCalls.length, 1);
  assert.deepEqual(client.completeCalls[0].payload, {
    lease_token: job.lease_token,
    slot: 'green',
    container_id: docker.startCalls[0].id,
    health: { status: 'succeeded', attempts: 3 },
  });
  const activateSucceeded = client.stepCalls.find(
    (c) => c.payload.step === 'activate' && c.payload.status === 'succeeded',
  );
  assert.ok(activateSucceeded, 'activate succeeded reported BEFORE /complete');
  assert.equal(activateSucceeded.payload.metadata.slot, 'green');
  assert.equal(activateSucceeded.payload.metadata.container_id, docker.startCalls[0].id);
  assert.equal(verifyCalls.length, 1);
  assert.equal(verifyCalls[0].path, '/healthz');

  const written = await fs.readFile(path.join(traefikDir, `${ENV_ID}.yml`), 'utf8');
  assert.ok(written.includes('- url: http://172.28.0.2:8080'));
  assert.equal(docker.containers.size, 1, 'new green container kept running');
  assert.ok(docker.containers.has(docker.startCalls[0].id));
});

test('DF-025/M1/M2 verify failure: ROUTE_VERIFY_FAILED preserved; route restored on PREV exposed port (8080 vs new 80)', async () => {
  const docker = new FakeDockerRuntime();
  docker.seedContainer({
    id: 'prev-1',
    name: `df-${ENV_SHORT}-blue`,
    imageUri: `registry:5000/acme/api@${DIGEST}`,
    network: NETWORK_NAME,
    running: true,
    ipAddress: '172.28.0.99',
    exposedPorts: [8080],
    labels: {
      'deployflow.managed': 'true',
      'deployflow.organization': '0192f0c4-5555-4666-8777-88889999aaaa',
      'deployflow.environment': ENV_ID,
      'deployflow.slot': 'blue',
    },
  });
  const { deps, traefikDir } = makeDeps({
    docker,
    verifyRoute: async () => {
      throw new DeployError('ROUTE_VERIFY_FAILED', 'Verifying the activated route failed.', { step: 'activate', retriable: true });
    },
  });
  // New container serves on 80 (config container_port); prev exposed 8080.
  const client = new FakeClient({ configData: makeConfigData({ container_port: 80 }) });

  const outcome = await runJob({ job: previousBlueJob(), client, config: BASE_CONFIG, deps });

  assert.equal(outcome.failure.code, 'ROUTE_VERIFY_FAILED');
  assert.equal(outcome.failure.step, 'activate');
  assert.equal(outcome.failure.retriable, true);
  assert.equal(client.failCalls[0].payload.code, 'ROUTE_VERIFY_FAILED');
  assert.equal(client.failCalls[0].payload.step, 'activate');
  assert.equal(client.completeCalls.length, 0);
  const restored = await fs.readFile(path.join(traefikDir, `${ENV_ID}.yml`), 'utf8');
  assert.ok(restored.includes('- url: http://172.28.0.99:8080'), `prev route restored, got:\n${restored}`);
  assert.ok(docker.containers.has('prev-1'), 'previous container untouched');
  assert.equal(docker.containers.size, 1, 'new container cleaned up');
  assert.ok(!docker.containers.has(docker.startCalls[0]?.id));
});

test('DF-025 verify failure without previous: env config removed, new container cleaned', async () => {
  const docker = new FakeDockerRuntime();
  const { deps, traefikDir } = makeDeps({
    docker,
    verifyRoute: async () => {
      throw new DeployError('TRAFFIC_SWITCH_FAILED', 'Verifying the activated route failed.', { step: 'activate', retriable: false });
    },
  });
  const client = new FakeClient();

  const outcome = await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.failure.code, 'TRAFFIC_SWITCH_FAILED');
  assert.equal(outcome.failure.step, 'activate');
  assert.equal(client.completeCalls.length, 0);
  await assert.rejects(() => fs.stat(path.join(traefikDir, `${ENV_ID}.yml`)), /ENOENT/);
  assert.equal(docker.containers.size, 0, 'new container cleaned up');
});

test('DF-025/H2 complete 409 STATE_CONFLICT -> route config removed BEFORE new container cleaned', async () => {
  const docker = new FakeDockerRuntime();
  const { deps, traefikDir } = makeDeps({ docker });
  const client = new FakeClient({ completeError: new StateConflictError('slot mismatch') });

  const outcome = await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.status, 'failed');
  assert.equal(outcome.failure.code, 'TRAFFIC_SWITCH_FAILED');
  assert.equal(outcome.failure.step, 'activate');
  assert.equal(client.completeCalls.length, 1);
  assert.equal(client.failCalls.length, 1);
  assert.equal(client.failCalls[0].payload.code, 'TRAFFIC_SWITCH_FAILED');
  assert.equal(client.failCalls[0].payload.step, 'activate');
  // activate succeeded was reported before complete (server ordering pin);
  // the failed step report is skipped for an already-succeeded step.
  assert.ok(stepSummary(client).includes('activate:succeeded'));
  assert.ok(!stepSummary(client).includes('activate:failed'));
  // H2 invariant: route no longer targets the new container before cleanup.
  await assert.rejects(() => fs.stat(path.join(traefikDir, `${ENV_ID}.yml`)), /ENOENT/);
  assert.equal(docker.containers.size, 0, 'new container cleaned up after conflict (post-restore)');
});

test('H2: complete transient 500 twice then success -> completed, NO restore, route stays new', async () => {
  const docker = new FakeDockerRuntime();
  const sleeps = [];
  const { deps, traefikDir } = makeDeps({
    docker,
    extraDeps: { sleep: async (ms) => { sleeps.push(ms); } },
  });
  const transient = () => new HttpError('Control plane request failed.', { status: 500, code: 'HTTP_500' });
  const client = new FakeClient({ completeErrors: [transient(), transient()] });

  const outcome = await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.status, 'completed');
  assert.equal(client.completeCalls.length, 3, '3 attempts total');
  assert.deepEqual(sleeps, [1000, 2000], 'backoff between attempts');
  assert.equal(client.failCalls.length, 0);
  const written = await fs.readFile(path.join(traefikDir, `${ENV_ID}.yml`), 'utf8');
  assert.ok(written.includes('- url: http://172.28.0.2:8080'), 'route still targets the NEW container (no restore)');
  assert.equal(docker.containers.size, 1);
});

test('FT-08: container create failure with previous blue seeded -> blue untouched, no route written', async () => {
  const docker = new FakeDockerRuntime({ failures: { create: 'docker daemon exploded' } });
  seedPrevious(docker, { createdAt: new Date(Date.now() - 60 * 1000).toISOString() });
  const { deps, traefikDir } = makeDeps({ docker });
  const client = new FakeClient();

  const outcome = await runJob({ job: previousBlueJob(), client, config: BASE_CONFIG, deps });

  assert.equal(outcome.status, 'failed');
  assert.equal(outcome.failure.code, 'CONTAINER_START_FAILED');
  assert.equal(outcome.failure.step, 'deploy');
  assert.equal(client.failCalls[0].payload.code, 'CONTAINER_START_FAILED');
  assert.equal(client.completeCalls.length, 0);
  assert.ok(docker.containers.has('prev-1'), 'previous blue container untouched');
  assert.equal(docker.containers.size, 1, 'only previous remains (nothing created)');
  await assert.rejects(() => fs.stat(path.join(traefikDir, `${ENV_ID}.yml`)), /ENOENT/, 'no traffic switch attempted');
});

test('FT-09: health failure with previous blue seeded -> NO traffic switch, previous route byte-identical', async () => {
  const docker = new FakeDockerRuntime();
  seedPrevious(docker, { createdAt: new Date(Date.now() - 60 * 1000).toISOString() });
  const { deps, traefikDir } = makeDeps({
    docker,
    probeHealth: async () => {
      throw new DeployError('HEALTH_CHECK_FAILED', 'Health check failed.', { step: 'health_check', retriable: false });
    },
  });
  const client = new FakeClient();

  // Existing routing for the environment points at previous blue.
  const traefikPath = path.join(traefikDir, `${ENV_ID}.yml`);
  const prevRoute = 'router:\n  loadBalancer:\n    servers:\n    - url: http://172.28.0.99:8080\n';
  await fs.writeFile(traefikPath, prevRoute, 'utf8');

  const outcome = await runJob({ job: previousBlueJob(), client, config: BASE_CONFIG, deps });

  assert.equal(outcome.failure.code, 'HEALTH_CHECK_FAILED');
  assert.equal(outcome.failure.step, 'health_check');
  assert.equal(client.completeCalls.length, 0);
  assert.equal(await fs.readFile(traefikPath, 'utf8'), prevRoute, 'traefik file byte-identical: no switch happened');
  assert.ok(docker.containers.has('prev-1'), 'previous blue container still running');
  assert.equal(docker.containers.size, 1, 'new green container cleaned up');
  assert.ok(!docker.containers.has(docker.startCalls[0]?.id));
});

test('FT-12: complete network disconnect (status 0) then 500 then success -> completed, route stays new', async () => {
  const docker = new FakeDockerRuntime();
  const sleeps = [];
  const { deps, traefikDir } = makeDeps({
    docker,
    extraDeps: { sleep: async (ms) => { sleeps.push(ms); } },
  });
  const client = new FakeClient({
    completeErrors: [
      new HttpError('fetch failed', { status: 0, code: 'NETWORK_ERROR' }),
      new HttpError('Control plane request failed.', { status: 500, code: 'HTTP_500' }),
    ],
  });

  const outcome = await runJob({ job: previousBlueJob(), client, config: BASE_CONFIG, deps });

  assert.equal(outcome.status, 'completed');
  assert.equal(outcome.slot, 'green');
  assert.equal(client.completeCalls.length, 3, 'disconnected completion retried to success');
  assert.deepEqual(sleeps, [1000, 2000]);
  assert.equal(client.failCalls.length, 0, 'no restore/failure path taken');
  const written = await fs.readFile(path.join(traefikDir, `${ENV_ID}.yml`), 'utf8');
  assert.ok(written.includes('- url: http://172.28.0.2:8080'), 'route reconciled to the NEW container');
});

test('H2: complete 409 with previous -> route restored to prev BEFORE new container cleaned', async () => {
  const docker = new FakeDockerRuntime();
  seedPrevious(docker, { createdAt: new Date(Date.now() - 60 * 1000).toISOString() });
  const { deps, traefikDir } = makeDeps({ docker });
  const client = new FakeClient({ completeError: new StateConflictError('slot mismatch') });

  const outcome = await runJob({ job: previousBlueJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.failure.code, 'TRAFFIC_SWITCH_FAILED');
  assert.equal(outcome.failure.step, 'activate');
  const restored = await fs.readFile(path.join(traefikDir, `${ENV_ID}.yml`), 'utf8');
  assert.ok(restored.includes('- url: http://172.28.0.99:8080'), 'prev route restored before cleanup');
  assert.ok(docker.containers.has('prev-1'), 'previous intact');
  assert.equal(docker.containers.size, 1, 'only prev remains (new cleaned after restore)');
  assert.equal(client.completeCalls.length, 1, 'definitive 409 is never retried');
});

test('H2: activate-succeeded report transient failure retried once, then completes', async () => {
  const docker = new FakeDockerRuntime();
  const { deps } = makeDeps({ docker });
  const client = new FakeClient({
    stepFailures: [{
      step: 'activate',
      status: 'succeeded',
      error: new HttpError('Control plane request failed.', { status: 503, code: 'HTTP_503' }),
    }],
  });

  const outcome = await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.status, 'completed');
  const succeededAttempts = client.stepAttempts.filter(
    (c) => c.payload.step === 'activate' && c.payload.status === 'succeeded',
  );
  assert.equal(succeededAttempts.length, 2, 'report retried exactly once');
  assert.equal(client.completeCalls.length, 1);
  assert.equal(client.failCalls.length, 0);
});

test('H1: aged previous SURVIVES a failed deploy (retention runs only post-complete)', async () => {
  const docker = new FakeDockerRuntime();
  seedPrevious(docker); // aged way beyond retention
  const { deps, traefikDir } = makeDeps({
    docker,
    verifyRoute: async () => {
      throw new DeployError('ROUTE_VERIFY_FAILED', 'Verifying the activated route failed.', { step: 'activate', retriable: true });
    },
  });
  const client = new FakeClient();

  const outcome = await runJob({ job: previousBlueJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.status, 'failed');
  assert.ok(docker.containers.has('prev-1'), 'aged prev intact after failed deploy (I-10)');
  assert.ok(!docker.stopCalls.some((c) => c.id === 'prev-1'), 'prev never stopped');
  const restored = await fs.readFile(path.join(traefikDir, `${ENV_ID}.yml`), 'utf8');
  assert.ok(restored.includes('- url: http://172.28.0.99:8080'), 'route restored to surviving prev');
});

test('M2: previous without exposed ports -> config file removed on restore', async () => {
  const docker = new FakeDockerRuntime();
  seedPrevious(docker, { exposedPorts: [] });
  const { deps, traefikDir } = makeDeps({
    docker,
    verifyRoute: async () => {
      throw new DeployError('ROUTE_VERIFY_FAILED', 'Verifying the activated route failed.', { step: 'activate', retriable: true });
    },
  });
  const client = new FakeClient();

  const outcome = await runJob({ job: previousBlueJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.failure.code, 'ROUTE_VERIFY_FAILED');
  await assert.rejects(() => fs.stat(path.join(traefikDir, `${ENV_ID}.yml`)), /ENOENT/);
  assert.ok(docker.containers.has('prev-1'), 'prev container itself untouched');
});

function seedPrevious(docker, overrides = {}) {
  docker.seedContainer({
    id: 'prev-1',
    name: `df-${ENV_SHORT}-blue`,
    imageUri: `registry:5000/acme/api@${DIGEST}`,
    network: NETWORK_NAME,
    running: true,
    ipAddress: '172.28.0.99',
    exposedPorts: [8080],
    createdAt: new Date(Date.now() - 10000 * 1000).toISOString(),
    labels: {
      'deployflow.managed': 'true',
      'deployflow.organization': '0192f0c4-5555-4666-8777-88889999aaaa',
      'deployflow.environment': ENV_ID,
      'deployflow.slot': 'blue',
    },
    ...overrides,
  });
}

test('DF-025c retention: aged previous (> retention) removed AFTER successful complete', async () => {
  const docker = new FakeDockerRuntime();
  seedPrevious(docker);
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();

  const outcome = await runJob({ job: previousBlueJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.status, 'completed');
  assert.ok(docker.stopCalls.some((c) => c.id === 'prev-1'), 'aged prev stopped');
  assert.ok(docker.removeCalls.some((c) => c.id === 'prev-1' && c.force === true), 'aged prev removed');
  assert.ok(!docker.containers.has('prev-1'));
  assert.equal(docker.containers.size, 1, 'only the new container remains');
});

test('DF-025c retention: young previous (within retention) is kept', async () => {
  const docker = new FakeDockerRuntime();
  seedPrevious(docker, { createdAt: new Date(Date.now() - 60 * 1000).toISOString() });
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();

  const outcome = await runJob({ job: previousBlueJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.status, 'completed');
  assert.ok(docker.containers.has('prev-1'), 'young prev kept as rollback target');
  assert.ok(!docker.stopCalls.some((c) => c.id === 'prev-1'));
  assert.equal(docker.containers.size, 2);
});

test('DF-025c retention: label-mismatch previous is kept even when aged', async () => {
  const docker = new FakeDockerRuntime();
  seedPrevious(docker, {
    labels: {
      'deployflow.managed': 'true',
      'deployflow.environment': 'some-other-environment',
      'deployflow.slot': 'blue',
    },
  });
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();

  const outcome = await runJob({ job: previousBlueJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.status, 'completed');
  assert.ok(docker.containers.has('prev-1'), 'foreign/old prev untouched');
  assert.ok(!docker.stopCalls.some((c) => c.id === 'prev-1'));
});

test('DF-025c retention: stop failure is swallowed, job still completes', async () => {
  const docker = new FakeDockerRuntime({ failures: { stop: new Error('stop boom') } });
  seedPrevious(docker);
  const { deps, logLines } = makeDeps({ docker });
  const client = new FakeClient();

  const outcome = await runJob({ job: previousBlueJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.status, 'completed');
  assert.ok(logLines.join('').includes('job_previous_slot_stop_failed'));
  assert.ok(!docker.containers.has('prev-1'), 'removal still attempted after stop failure');
});

test('DF-025 strictness: invalid public_host -> INTERNAL_ERROR at pull, no pull call', async () => {
  const docker = new FakeDockerRuntime();
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();
  const job = makeJob({
    environment: { id: ENV_ID, name: 'staging', public_host: 'evil host!' },
  });
  const outcome = await runJob({ job, client, config: BASE_CONFIG, deps });
  assert.equal(outcome.failure.code, 'INTERNAL_ERROR');
  assert.equal(outcome.failure.step, 'pull');
  assert.equal(docker.pullCalls.length, 0);
  assert.equal(client.completeCalls.length, 0);
});

test('DF-025 strictness: non-blue_green strategy -> INTERNAL_ERROR at pull', async () => {
  const docker = new FakeDockerRuntime();
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();
  const job = makeJob({ strategy: { type: 'rolling', slots: ['blue', 'green'], previous_release: null } });
  const outcome = await runJob({ job, client, config: BASE_CONFIG, deps });
  assert.equal(outcome.failure.code, 'INTERNAL_ERROR');
  assert.equal(outcome.failure.step, 'pull');
  assert.equal(docker.pullCalls.length, 0);
});

test('DF-032: job-scoped log lines carry job_id and deployment_id', async () => {
  const docker = new FakeDockerRuntime({ failures: { pull: new Error('registry unreachable') } });
  const { deps, logLines } = makeDeps({ docker });
  const client = new FakeClient();
  const job = makeJob();

  const outcome = await runJob({ job, client, config: BASE_CONFIG, deps });

  assert.equal(outcome.status, 'failed');
  const parsed = logLines.map((line) => {
    try { return JSON.parse(line); } catch { return null; }
  }).filter(Boolean);
  const failedLine = parsed.find((entry) => entry.msg === 'job_failed');

  assert.ok(failedLine, 'job_failed line emitted');
  assert.equal(failedLine.job_id, job.job_id);
  assert.equal(failedLine.deployment_id, job.deployment_id);
});

test('DF-034: agent attaches to the env network before the health probe', async () => {
  const docker = new FakeDockerRuntime();
  seedPrevious(docker, { createdAt: new Date(Date.now() - 60 * 1000).toISOString() });
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();

  const outcome = await runJob({ job: previousBlueJob(), client, config: BASE_CONFIG, deps });

  assert.equal(outcome.status, 'completed');
  assert.deepEqual(docker.attachCalls.map((c) => c.network), [NETWORK_NAME]);
  assert.deepEqual(
    docker.traefikAttachCalls.map((c) => [c.network, c.traefikContainer]),
    [[NETWORK_NAME, 'traefik']],
    'traefik is joined to the env network before activation',
  );
});
