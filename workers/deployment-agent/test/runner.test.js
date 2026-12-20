import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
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
  registryScheme: 'http',
  heartbeatIntervalMs: 60_000,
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
    this.workerHeartbeatCalls = [];
    this._claimQueue = [...(options.claimQueue ?? [])];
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
  return {
    deps: {
      docker: options.docker ?? new FakeDockerRuntime(),
      probeHealth,
      sleep: async () => {},
      log,
      ...(options.extraDeps ?? {}),
    },
    logLines,
    probeCalls,
  };
}

/** @param {FakeClient} client */
function stepSummary(client) {
  return client.stepCalls.map(({ payload }) => `${payload.step}:${payload.status}`);
}

test('happy path reaches the DF-025 activate seam, fails TRAFFIC_SWITCH_FAILED, cleans up', async () => {
  const docker = new FakeDockerRuntime();
  const { deps, logLines, probeCalls } = makeDeps({ docker });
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

  assert.equal(outcome.status, 'failed');
  assert.equal(outcome.failure.code, 'TRAFFIC_SWITCH_FAILED');
  assert.equal(outcome.failure.step, 'activate');
  assert.equal(outcome.failure.retriable, true);
  assert.equal(outcome.failure.message, 'Traffic activation is not yet implemented (DF-025).');

  // start -> config -> pull (already running server-side) -> deploy ->
  // health_check -> activate running -> activate failed.
  assert.equal(client.startCalls.length, 1);
  assert.equal(client.configCalls.length, 1);
  assert.deepEqual(stepSummary(client), [
    'pull:succeeded',
    'deploy:running',
    'deploy:succeeded',
    'health_check:running',
    'health_check:succeeded',
    'activate:running',
    'activate:failed',
  ]);
  assert.ok(!stepSummary(client).includes('pull:running'), 'pull running is seeded by start, not re-reported');

  // fail payload (step failure reported BEFORE /fail, both recorded)
  assert.equal(client.failCalls.length, 1);
  assert.deepEqual(client.failCalls[0].payload, {
    lease_token: job.lease_token,
    code: 'TRAFFIC_SWITCH_FAILED',
    message: 'Traffic activation is not yet implemented (DF-025).',
    step: 'activate',
    retriable: true,
  });

  // Docker interactions
  assert.equal(docker.pullCalls.length, 1);
  assert.equal(docker.pullCalls[0].imageUri, `registry:5000/acme/api@${DIGEST}`);
  assert.equal(docker.networkCalls.length, 1);
  assert.equal(docker.networkCalls[0].name, NETWORK_NAME);
  assert.equal(docker.networkCalls[0].labels['deployflow.managed'], 'true');
  assert.equal(docker.networkCalls[0].labels['deployflow.environment'], ENV_ID);
  assert.equal(docker.createCalls.length, 1);
  const createSpec = docker.createCalls[0].spec;
  assert.equal(createSpec.name, `df-${ENV_SHORT}-blue`);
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
    'deployflow.slot': 'blue',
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

  // Failure cleanup: created container stopped + force-removed.
  assert.equal(docker.stopCalls.length, 1);
  assert.equal(docker.stopCalls[0].id, docker.startCalls[0].id);
  assert.equal(docker.removeCalls.length, 1);
  assert.equal(docker.removeCalls[0].id, docker.startCalls[0].id);
  assert.equal(docker.removeCalls[0].force, true);
  assert.equal(docker.containers.size, 0);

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
  await runJob({ job, client, config: BASE_CONFIG, deps });
  assert.equal(docker.createCalls[0].spec.name, `df-${ENV_SHORT}-green`);
  assert.equal(docker.createCalls[0].spec.labels['deployflow.slot'], 'green');
});

test('wrapped {data} config responses are unwrapped', async () => {
  const docker = new FakeDockerRuntime();
  const { deps } = makeDeps({ docker });
  const client = new FakeClient({ configData: { data: makeConfigData() } });
  const outcome = await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps });
  assert.equal(outcome.failure.code, 'TRAFFIC_SWITCH_FAILED');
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
  assert.equal(outcome.failure.code, 'TRAFFIC_SWITCH_FAILED', 'reached the activate seam');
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
  assert.equal(docker.createCalls[0].spec.name, `df-${environmentShortId(twinId)}-blue`);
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

test('H2: own orphan is reconciled (stop+rm) and the job proceeds to the seam', async () => {
  const docker = new FakeDockerRuntime();
  const job = makeJob();
  docker.seedContainer({
    id: 'orphan-1',
    name: `df-${ENV_SHORT}-blue`,
    imageUri: `registry:5000/acme/api@${DIGEST}`,
    labels: {
      'deployflow.managed': 'true',
      'deployflow.organization': job.organization_id,
      'deployflow.environment': ENV_ID,
      'deployflow.slot': 'blue',
    },
  });
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();
  const outcome = await runJob({ job, client, config: BASE_CONFIG, deps });

  assert.equal(outcome.failure.code, 'TRAFFIC_SWITCH_FAILED', 'reached the activate seam after reconciliation');
  assert.ok(docker.stopCalls.some((c) => c.id === 'orphan-1'), 'orphan stopped');
  assert.ok(docker.removeCalls.some((c) => c.id === 'orphan-1' && c.force === true), 'orphan force-removed');
  assert.equal(docker.createCalls.length, 1, 'fresh container created');
  assert.equal(docker.containers.has('orphan-1'), false);
  assert.equal(docker.containers.size, 0, 'new container cleaned up at the seam too');
});

test('H2: foreign orphan (label mismatch) hard-fails and is never touched', async () => {
  const docker = new FakeDockerRuntime();
  docker.seedContainer({
    id: 'foreign-1',
    name: `df-${ENV_SHORT}-blue`,
    imageUri: `registry:5000/acme/api@${DIGEST}`,
    labels: {
      'deployflow.managed': 'true',
      'deployflow.environment': 'some-other-environment',
      'deployflow.slot': 'blue',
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
    name: `df-${ENV_SHORT}-blue`,
    imageUri: `registry:5000/acme/api@sha256:${'b'.repeat(64)}`,
    labels: {
      'deployflow.managed': 'true',
      'deployflow.environment': ENV_ID,
      'deployflow.slot': 'blue',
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

  assert.equal(outcome.failure.code, 'TRAFFIC_SWITCH_FAILED', 'cleanup hiccup must not fail the deploy flow');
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

test('activate seam: container cleanup still runs after TRAFFIC_SWITCH_FAILED', async () => {
  const docker = new FakeDockerRuntime();
  const { deps } = makeDeps({ docker });
  const client = new FakeClient();
  await runJob({ job: makeJob(), client, config: BASE_CONFIG, deps });
  assert.equal(docker.containers.size, 0);
  assert.equal(docker.stopCalls.length, 1);
  assert.equal(docker.removeCalls[0].force, true);
});

test('runOnce claims deploy+rollback with capacity 1', async () => {
  const docker = new FakeDockerRuntime();
  const { deps } = makeDeps({ docker });
  const client = new FakeClient({ claimQueue: [makeJob()] });

  const outcome = await runOnce({ client, config: BASE_CONFIG, deps });
  assert.deepEqual(client.claimCalls, [{ types: ['deploy', 'rollback'], capacity: 1 }]);
  assert.equal(outcome.status, 'failed');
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
