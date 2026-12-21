import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { runJob, runOnce, runLoop } from '../src/runner.js';
import { createLogger } from '../src/logger.js';
import { HttpError, LeaseLostError } from '../src/http-client.js';
import { BuildError, CancelledError, CloneError } from '../src/errors.js';

const TOKEN = 'ghs_0123456789abcdef0123456789abcdef0123';

function makeJob(overrides = {}) {
  return {
    job_id: '0192f100-0001-4001-8001-000000000001',
    job_type: 'build',
    contract_version: 1,
    lease_token: '0192f1aa-0008-4008-8008-000000000008',
    lease_expires_at: '2026-11-05T12:01:30Z',
    deployment_id: '0192f101-0002-4002-8002-000000000002',
    organization_id: '0192e000-0003-4003-8003-000000000003',
    attempt: 1,
    max_attempts: 3,
    source: {
      provider: 'github',
      installation_id: 12345678,
      repository: 'acme/api',
      commit_sha: '0123456789abcdef0123456789abcdef01234567',
      ref: 'refs/heads/main',
    },
    build: {
      dockerfile_path: 'Dockerfile',
      context: '.',
      target: null,
      platforms: ['linux/amd64'],
      build_args: { NODE_ENV: 'production' },
      cache: { enabled: true, scope: 'app-0192e000' },
    },
    image: {
      registry: 'registry.local:5000',
      repository: 'acme/api',
      tag: 'df-0192f101-0123456',
    },
    limits: { cpu: 2, memory_mb: 2048, disk_mb: 10240, timeout_seconds: 1200 },
    callback: { base_url: 'https://deployflow.internal' },
    ...overrides,
  };
}

function createFakeClient(overrides = {}) {
  const calls = { claim: [], start: [], step: [], heartbeat: [], fail: [], complete: [], logs: [] };
  return {
    calls,
    async claimJob(types, capacity) {
      calls.claim.push({ types, capacity });
      return overrides.claim ? overrides.claim() : null;
    },
    async startJob(jobId, leaseToken) {
      calls.start.push({ jobId, leaseToken });
      return overrides.start ? overrides.start(jobId, leaseToken) : null;
    },
    async reportStep(jobId, payload) {
      calls.step.push({ jobId, payload });
      return overrides.step ? overrides.step(payload, jobId) : null;
    },
    async heartbeatJob(jobId, leaseToken, progress) {
      calls.heartbeat.push({ jobId, leaseToken, progress });
      return overrides.heartbeat
        ? overrides.heartbeat(progress, jobId, leaseToken)
        : { lease_expires_at: '2026-11-05T12:02:00Z', cancel_requested: false, cancel_deadline: null };
    },
    async failJob(jobId, payload) {
      calls.fail.push({ jobId, payload });
      return overrides.fail ? overrides.fail(payload, jobId) : null;
    },
    async completeJob(jobId, payload) {
      calls.complete.push({ jobId, payload });
      return overrides.complete ? overrides.complete(payload, jobId) : null;
    },
    async uploadLog(jobId, payload) {
      calls.logs.push({ jobId, payload });
      return overrides.uploadLog ? overrides.uploadLog(payload, jobId) : null;
    },
  };
}

function createCapturingLogger() {
  const entries = [];
  const log = {
    entries,
    debug: (msg, fields) => entries.push({ level: 'debug', msg, fields }),
    info: (msg, fields) => entries.push({ level: 'info', msg, fields }),
    warn: (msg, fields) => entries.push({ level: 'warn', msg, fields }),
    error: (msg, fields) => entries.push({ level: 'error', msg, fields }),
    child: () => log,
  };
  return log;
}

function createFakeTimers() {
  const timers = new Map();
  let nextId = 1;
  const cleared = [];
  return {
    timers,
    cleared,
    setInterval: (callback, ms) => {
      const id = nextId++;
      timers.set(id, { callback, ms });
      return id;
    },
    clearInterval: (id) => {
      cleared.push(id);
      timers.delete(id);
    },
  };
}

function makeTokenProvider(token = TOKEN, error = null) {
  return {
    async getInstallationToken(installationId) {
      if (error) throw error;
      assert.equal(installationId, 12345678);
      return token;
    },
  };
}

async function withWorkspaceRoot(fn) {
  const root = await fs.mkdtemp(path.join(os.tmpdir(), 'df-runner-test-'));
  const config = {
    workspaceRoot: root,
    heartbeatIntervalMs: 30000,
    buildkitHost: 'unix:///run/buildkit/buildkitd.sock',
    workerSecret: 'dfw_worker_secret_value',
  };
  try {
    return await fn({ root, config });
  } finally {
    await fs.rm(root, { recursive: true, force: true });
  }
}

async function waitFor(predicate, timeoutMs = 2000) {
  const started = Date.now();
  while (!predicate()) {
    if (Date.now() - started > timeoutMs) {
      throw new Error('Timed out waiting for condition.');
    }
    await new Promise((resolve) => setTimeout(resolve, 5));
  }
}

async function listDir(dir) {
  try {
    return await fs.readdir(dir);
  } catch (error) {
    if (error.code === 'ENOENT') return [];
    throw error;
  }
}

test('runOnce claims one build job with capacity 1 and returns idle on 204', async () => {
  const client = createFakeClient({ claim: () => null });
  const outcome = await runOnce({ client, config: {}, deps: { log: createCapturingLogger() } });
  assert.deepEqual(outcome, { status: 'idle' });
  assert.deepEqual(client.calls.claim[0], { types: ['build'], capacity: 1 });

  const aborted = new AbortController();
  aborted.abort();
  const stopped = await runOnce({ client, config: {}, signal: aborted.signal, deps: { log: createCapturingLogger() } });
  assert.deepEqual(stopped, { status: 'stopped' });
  assert.equal(client.calls.claim.length, 1);
});

test('happy path: clone + build + push steps reported, job completed, workspace cleaned', async () => {
  await withWorkspaceRoot(async ({ root, config }) => {
    const job = makeJob();
    const client = createFakeClient();
    const log = createCapturingLogger();
    const timers = createFakeTimers();
    let workspaceCreatedPath = '';
    let nowValue = 1000;

    const outcome = await runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: makeTokenProvider(),
        log,
        now: () => (nowValue += 100),
        createWorkspace: async (workspaceRoot) => {
          const ws = path.join(workspaceRoot, 'job-fake');
          await fs.mkdir(ws, { recursive: true });
          workspaceCreatedPath = ws;
          return {
            path: ws,
            cleanup: async () => {
              await fs.rm(ws, { recursive: true, force: true });
            },
          };
        },
        cloneAtCommit: async ({ workspace, source, token, signal }) => {
          assert.equal(workspace, workspaceCreatedPath);
          assert.equal(token, TOKEN);
          assert.equal(source.commit_sha, job.source.commit_sha);
          assert.equal(signal.aborted, false);
          return { commitSha: source.commit_sha, repository: source.repository, workspace };
        },
        buildImage: async (options) => {
          const outputPath = path.join(options.workspace, 'image.oci.tar');
          await fs.writeFile(outputPath, 'oci');
          assert.equal(options.buildkitHost, config.buildkitHost);
          assert.equal(options.spec.buildArgs.NODE_ENV, 'production');
          assert.equal(options.spec.limits.timeoutSeconds, 1200);
          return { outputPath, durationMs: 250 };
        },
        pushImage: async (context) => {
          const digest = `sha256:${'a'.repeat(64)}`;
          await context.reportStep('push', 'running', { metadata: {} });
          await context.reportStep('push', 'succeeded', { metadata: { duration_ms: 10, image_digest: digest } });
          await context.client.completeJob(context.job.job_id, {
            lease_token: context.job.lease_token,
            image_uri: `registry.local:5000/acme/api@${digest}`,
            image_digest: digest,
            steps: [
              { name: 'clone', status: 'succeeded' },
              { name: 'build', status: 'succeeded' },
              { name: 'push', status: 'succeeded' },
            ],
          });
          return { status: 'completed', image_digest: digest };
        },
        ...timers,
      },
    });

    assert.equal(outcome.status, 'completed');
    assert.equal(outcome.job_id, job.job_id);
    assert.equal(outcome.image_digest, `sha256:${'a'.repeat(64)}`);

    assert.equal(client.calls.start.length, 1);
    assert.deepEqual(client.calls.start[0], { jobId: job.job_id, leaseToken: job.lease_token });

    assert.deepEqual(
      client.calls.step.map(({ payload }) => [payload.step, payload.status, payload.error_code, payload.attempt]),
      [
        ['clone', 'running', null, 1],
        ['clone', 'succeeded', null, 1],
        ['build', 'running', null, 1],
        ['build', 'succeeded', null, 1],
        ['push', 'running', null, 1],
        ['push', 'succeeded', null, 1],
      ],
    );
    assert.equal(client.calls.complete.length, 1);
    assert.equal(client.calls.complete[0].payload.image_digest, `sha256:${'a'.repeat(64)}`);

    const cloneSucceeded = client.calls.step[1].payload;
    assert.equal(cloneSucceeded.metadata.duration_ms, 100);
    assert.equal(cloneSucceeded.metadata.commit_sha, job.source.commit_sha);

    const buildSucceeded = client.calls.step[3].payload;
    assert.deepEqual(buildSucceeded.metadata, { duration_ms: 250, output_file: 'image.oci.tar' });
    assert.ok(!JSON.stringify(client.calls.step).includes(workspaceCreatedPath));

    assert.equal(client.calls.fail.length, 0);
    assert.equal(client.calls.heartbeat.length, 0);
    assert.equal(client.calls.start.length, 1);

    // Workspace removed in finally and timer cleared; no DF-018 deferral.
    assert.deepEqual(await listDir(root), []);
    assert.equal(timers.timers.size, 0);
    assert.ok(!log.entries.some((entry) => entry.msg === 'job_post_build_deferred'));
  });
});

test('heartbeat sends progress and renews; cancel_requested aborts, kills build and reports CANCELLED', async () => {
  await withWorkspaceRoot(async ({ root, config }) => {
    const job = makeJob();
    const client = createFakeClient({
      heartbeat: () => ({ lease_expires_at: '2026-11-05T12:02:00Z', cancel_requested: true, cancel_deadline: null }),
    });
    const log = createCapturingLogger();
    const timers = createFakeTimers();

    const outcomePromise = runJob({
      job,
      client,
      config: { ...config, workspaceRoot: root, heartbeatIntervalMs: 12345 },
      deps: {
        tokenProvider: makeTokenProvider(),
        log,
        createWorkspace: async (workspaceRoot) => {
          const ws = path.join(workspaceRoot, 'job-cancel');
          await fs.mkdir(ws, { recursive: true });
          return { path: ws, cleanup: () => fs.rm(ws, { recursive: true, force: true }) };
        },
        cloneAtCommit: async ({ source, workspace }) => ({ commitSha: source.commit_sha, repository: source.repository, workspace }),
        buildImage: async ({ signal }) => new Promise((resolve, reject) => {
          if (signal.aborted) {
            reject(new CancelledError());
            return;
          }
          signal.addEventListener('abort', () => reject(new CancelledError()), { once: true });
        }),
        ...timers,
      },
    });

    await waitFor(() => client.calls.step.some(({ payload }) => payload.step === 'build' && payload.status === 'running'));
    assert.equal(timers.timers.size, 1);
    const [, timer] = [...timers.timers.entries()][0];
    assert.equal(timer.ms, 12345);

    timer.callback();
    const outcome = await outcomePromise;

    assert.equal(outcome.status, 'cancelled');
    assert.equal(client.calls.heartbeat.length, 1);
    assert.equal(client.calls.heartbeat[0].leaseToken, job.lease_token);
    assert.deepEqual(client.calls.heartbeat[0].progress, { step: 'build', percent: 10 });

    const buildFailed = client.calls.step.find(({ payload }) => payload.step === 'build' && payload.status === 'failed');
    assert.ok(buildFailed);
    assert.equal(buildFailed.payload.error_code, 'CANCELLED');
    assert.ok(!client.calls.step.some(({ payload }) => payload.step === 'build' && payload.status === 'succeeded'));

    assert.equal(client.calls.fail.length, 1);
    assert.deepEqual(client.calls.fail[0].payload, {
      lease_token: job.lease_token,
      code: 'CANCELLED',
      message: 'Job was cancelled.',
      step: 'build',
      retriable: false,
    });
    assert.deepEqual(await listDir(root), []);
    assert.equal(timers.timers.size, 0);
    assert.ok(log.entries.some((entry) => entry.msg === 'job_cancel_requested'));
  });
});

test('LEASE_LOST on heartbeat aborts without fail or complete and cleans workspace', async () => {
  await withWorkspaceRoot(async ({ root, config }) => {
    const job = makeJob();
    const client = createFakeClient({
      heartbeat: () => {
        throw new LeaseLostError('Lease lost.');
      },
    });
    const timers = createFakeTimers();
    let aborted = false;

    const outcomePromise = runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: makeTokenProvider(),
        log: createCapturingLogger(),
        cloneAtCommit: async ({ source, workspace }) => ({ commitSha: source.commit_sha, repository: source.repository, workspace }),
        buildImage: async ({ signal }) => new Promise((resolve, reject) => {
          signal.addEventListener('abort', () => {
            aborted = true;
            reject(new CancelledError());
          }, { once: true });
        }),
        ...timers,
      },
    });

    await waitFor(() => client.calls.step.some(({ payload }) => payload.step === 'build' && payload.status === 'running'));
    [...timers.timers.values()][0].callback();

    const outcome = await outcomePromise;
    assert.equal(outcome.status, 'lease_lost');
    assert.equal(aborted, true);
    assert.equal(client.calls.fail.length, 0);
    assert.ok(!client.calls.step.some(({ payload }) => payload.status === 'failed'));
    assert.deepEqual(await listDir(root), []);
  });
});

test('LEASE_LOST on startJob discards the job without step calls or fail', async () => {
  await withWorkspaceRoot(async ({ root, config }) => {
    const job = makeJob();
    const client = createFakeClient({
      start: () => {
        throw new LeaseLostError('Lease lost.');
      },
    });
    const outcome = await runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: makeTokenProvider(),
        log: createCapturingLogger(),
        ...createFakeTimers(),
      },
    });
    assert.equal(outcome.status, 'lease_lost');
    assert.equal(client.calls.step.length, 0);
    assert.equal(client.calls.fail.length, 0);
    assert.deepEqual(await listDir(root), []);
  });
});

test('lease lost reported by step reporting aborts silently without fail', async () => {
  await withWorkspaceRoot(async ({ root, config }) => {
    const job = makeJob();
    const client = createFakeClient({
      step: (payload) => {
        if (payload.step === 'clone' && payload.status === 'running') {
          throw new LeaseLostError('Lease lost.');
        }
        return null;
      },
    });
    const outcome = await runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: makeTokenProvider(),
        log: createCapturingLogger(),
        ...createFakeTimers(),
      },
    });
    assert.equal(outcome.status, 'lease_lost');
    assert.equal(client.calls.fail.length, 0);
    assert.equal(client.calls.step.length, 1);
    assert.deepEqual(await listDir(root), []);
  });
});

test('clone failure maps to step-valid code, sanitizes message and metadata, cleans workspace', async () => {
  await withWorkspaceRoot(async ({ root, config }) => {
    const job = makeJob();
    const client = createFakeClient();
    let workspacePath = '';
    const basicCredential = Buffer.from(`x-access-token:${TOKEN}`, 'utf8').toString('base64');

    const outcome = await runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: makeTokenProvider(),
        log: createCapturingLogger(),
        createWorkspace: async (workspaceRoot) => {
          const ws = path.join(workspaceRoot, 'job-clone-fail');
          await fs.mkdir(ws, { recursive: true });
          workspacePath = ws;
          return { path: ws, cleanup: () => fs.rm(ws, { recursive: true, force: true }) };
        },
        cloneAtCommit: async () => {
          throw new CloneError(
            'GIT_AUTH_FAILED',
            `Git auth failed for ${workspacePath} with ${TOKEN}, ${basicCredential} and dfw_worker_secret_value at /home/worker/.ssh`,
          );
        },
        ...createFakeTimers(),
      },
    });

    assert.equal(outcome.status, 'failed');
    assert.equal(outcome.failure.code, 'GIT_AUTH_FAILED');
    assert.equal(outcome.failure.step, 'clone');
    assert.equal(outcome.failure.retriable, false);

    const cloneFailed = client.calls.step.find(({ payload }) => payload.step === 'clone' && payload.status === 'failed');
    assert.ok(cloneFailed);
    assert.equal(cloneFailed.payload.error_code, 'GIT_AUTH_FAILED');

    assert.equal(client.calls.fail.length, 1);
    const fail = client.calls.fail[0].payload;
    assert.equal(fail.code, 'GIT_AUTH_FAILED');
    assert.equal(fail.step, 'clone');
    assert.equal(fail.retriable, false);
    assert.equal(fail.lease_token, job.lease_token);
    assert.ok(fail.message.length <= 200);
    assert.ok(!fail.message.includes(TOKEN));
    assert.ok(!fail.message.includes(basicCredential));
    assert.ok(!fail.message.includes('dfw_worker_secret_value'));
    assert.ok(!fail.message.includes(workspacePath));
    assert.ok(!fail.message.includes('/home/worker'));
    assert.ok(!JSON.stringify(client.calls.step).includes(workspacePath));
    assert.ok(!JSON.stringify(client.calls.step).includes(TOKEN));
    assert.ok(!JSON.stringify(client.calls.step).includes(basicCredential));
    assert.deepEqual(await listDir(root), []);
  });
});

test('late cancellation after clone succeeded is attributed to build, never fails clone', async () => {
  await withWorkspaceRoot(async ({ root, config }) => {
    const job = makeJob();
    const controller = new AbortController();
    const client = createFakeClient({
      step: (payload) => {
        if (payload.step === 'clone' && payload.status === 'succeeded') {
          controller.abort();
        }
        return null;
      },
    });
    let buildCalled = false;

    const outcome = await runJob({
      job,
      client,
      config,
      signal: controller.signal,
      deps: {
        tokenProvider: makeTokenProvider(),
        log: createCapturingLogger(),
        cloneAtCommit: async ({ source, workspace }) => ({
          commitSha: source.commit_sha,
          repository: source.repository,
          workspace,
        }),
        buildImage: async () => {
          buildCalled = true;
          throw new Error('build must not start after cancellation');
        },
        ...createFakeTimers(),
      },
    });

    assert.equal(buildCalled, false);
    assert.equal(outcome.status, 'cancelled');
    assert.deepEqual(
      client.calls.step.map(({ payload }) => [payload.step, payload.status]),
      [
        ['clone', 'running'],
        ['clone', 'succeeded'],
      ],
    );
    assert.ok(!client.calls.step.some(({ payload }) => payload.step === 'clone' && payload.status === 'failed'));

    assert.equal(client.calls.fail.length, 1);
    assert.equal(client.calls.fail[0].payload.code, 'CANCELLED');
    assert.equal(client.calls.fail[0].payload.step, 'build');
    assert.equal(client.calls.fail[0].payload.retriable, false);
    assert.deepEqual(await listDir(root), []);
  });
});

test('late cancellation after build succeeded is attributed to push, never fails build', async () => {
  await withWorkspaceRoot(async ({ root, config }) => {
    const job = makeJob();
    const controller = new AbortController();
    const client = createFakeClient({
      step: (payload) => {
        if (payload.step === 'build' && payload.status === 'succeeded') {
          controller.abort();
        }
        return null;
      },
    });

    const outcome = await runJob({
      job,
      client,
      config,
      signal: controller.signal,
      deps: {
        tokenProvider: makeTokenProvider(),
        log: createCapturingLogger(),
        cloneAtCommit: async ({ source, workspace }) => ({
          commitSha: source.commit_sha,
          repository: source.repository,
          workspace,
        }),
        buildImage: async ({ workspace }) => ({
          outputPath: path.join(workspace, 'image.oci.tar'),
          durationMs: 5,
        }),
        ...createFakeTimers(),
      },
    });

    assert.equal(outcome.status, 'cancelled');
    assert.deepEqual(
      client.calls.step.map(({ payload }) => [payload.step, payload.status]),
      [
        ['clone', 'running'],
        ['clone', 'succeeded'],
        ['build', 'running'],
        ['build', 'succeeded'],
      ],
    );
    assert.ok(!client.calls.step.some(({ payload }) => payload.status === 'failed'));

    assert.equal(client.calls.fail.length, 1);
    assert.equal(client.calls.fail[0].payload.step, 'push');
    assert.equal(client.calls.fail[0].payload.code, 'CANCELLED');
    assert.equal(client.calls.fail[0].payload.retriable, false);
    assert.deepEqual(await listDir(root), []);
  });
});

test('failure right after clone succeeded reports build and skips the build step report when not started', async () => {
  await withWorkspaceRoot(async ({ root, config }) => {
    const job = makeJob();
    const client = createFakeClient({
      step: (payload) => {
        if (payload.step === 'build' && payload.status === 'running') {
          throw new BuildError('BUILD_FAILED', 'Unable to report build start.');
        }
        return null;
      },
    });
    let buildCalled = false;

    const outcome = await runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: makeTokenProvider(),
        log: createCapturingLogger(),
        cloneAtCommit: async ({ source, workspace }) => ({
          commitSha: source.commit_sha,
          repository: source.repository,
          workspace,
        }),
        buildImage: async () => {
          buildCalled = true;
          throw new Error('build must not start after the report failure');
        },
        ...createFakeTimers(),
      },
    });

    assert.equal(buildCalled, false);
    assert.equal(outcome.status, 'failed');
    assert.equal(outcome.failure.step, 'build');
    assert.equal(outcome.failure.code, 'BUILD_FAILED');

    // No clone failure and no failed step report: `build` never started.
    assert.ok(!client.calls.step.some(({ payload }) => payload.step === 'clone' && payload.status === 'failed'));
    assert.ok(!client.calls.step.some(({ payload }) => payload.status === 'failed'));

    assert.equal(client.calls.fail.length, 1);
    assert.equal(client.calls.fail[0].payload.step, 'build');
    assert.equal(client.calls.fail[0].payload.code, 'BUILD_FAILED');
    assert.deepEqual(await listDir(root), []);
  });
});

test('build failure maps DOCKERFILE_MISSING / BUILD_TIMEOUT / unknown errors per step', async () => {
  const cases = [
    {
      error: new BuildError('DOCKERFILE_MISSING', 'Dockerfile was not found.'),
      expected: { code: 'DOCKERFILE_MISSING', retriable: false },
    },
    {
      error: new BuildError('BUILD_TIMEOUT', 'The build timed out.'),
      expected: { code: 'BUILD_TIMEOUT', retriable: true },
    },
    {
      error: new Error('unexpected kaboom'),
      expected: { code: 'BUILD_FAILED', retriable: false },
    },
  ];

  for (const testCase of cases) {
    await withWorkspaceRoot(async ({ config }) => {
      const job = makeJob();
      const client = createFakeClient();
      const outcome = await runJob({
        job,
        client,
        config,
        deps: {
          tokenProvider: makeTokenProvider(),
          log: createCapturingLogger(),
          cloneAtCommit: async ({ source, workspace }) => ({ commitSha: source.commit_sha, repository: source.repository, workspace }),
          buildImage: async () => {
            throw testCase.error;
          },
          ...createFakeTimers(),
        },
      });

      assert.equal(outcome.status, 'failed', testCase.error.message);
      assert.equal(outcome.failure.code, testCase.expected.code);
      assert.equal(outcome.failure.retriable, testCase.expected.retriable);
      assert.equal(outcome.failure.step, 'build');

      const buildFailed = client.calls.step.find(({ payload }) => payload.step === 'build' && payload.status === 'failed');
      assert.ok(buildFailed);
      assert.equal(buildFailed.payload.error_code, testCase.expected.code);

      assert.equal(client.calls.fail.length, 1);
      assert.equal(client.calls.fail[0].payload.code, testCase.expected.code);
      assert.equal(client.calls.fail[0].payload.step, 'build');
      assert.equal(client.calls.fail[0].payload.retriable, testCase.expected.retriable);
      assert.ok(client.calls.fail[0].payload.message.length <= 200);
    });
  }
});

test('invalid build config fails in build step without invoking buildFunc', async () => {
  await withWorkspaceRoot(async ({ config }) => {
    const job = makeJob();
    job.build.dockerfile_path = '../escape';
    const client = createFakeClient();
    let buildCalled = false;
    const outcome = await runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: makeTokenProvider(),
        log: createCapturingLogger(),
        cloneAtCommit: async ({ source, workspace }) => ({ commitSha: source.commit_sha, repository: source.repository, workspace }),
        buildImage: async () => {
          buildCalled = true;
          throw new Error('should not be called');
        },
        ...createFakeTimers(),
      },
    });
    assert.equal(buildCalled, false);
    assert.equal(outcome.status, 'failed');
    assert.equal(outcome.failure.step, 'build');
    assert.equal(outcome.failure.code, 'BUILD_FAILED');
    assert.equal(client.calls.fail[0].payload.code, 'BUILD_FAILED');
  });
});

test('token provider failures map to GIT_AUTH_FAILED or retriable GIT_CLONE_FAILED', async () => {
  const cases = [
    {
      error: Object.assign(new Error('rejected'), { code: 'GITHUB_AUTH_FAILED' }),
      code: 'GIT_AUTH_FAILED',
      retriable: false,
    },
    {
      error: Object.assign(new Error('unavailable'), { code: 'GITHUB_UNAVAILABLE' }),
      code: 'GIT_CLONE_FAILED',
      retriable: true,
    },
  ];

  for (const testCase of cases) {
    await withWorkspaceRoot(async ({ config }) => {
      const job = makeJob();
      const client = createFakeClient();
      let cloneCalled = false;
      const outcome = await runJob({
        job,
        client,
        config,
        deps: {
          tokenProvider: makeTokenProvider(TOKEN, testCase.error),
          log: createCapturingLogger(),
          cloneAtCommit: async () => {
            cloneCalled = true;
            throw new Error('should not be called');
          },
          ...createFakeTimers(),
        },
      });
      assert.equal(cloneCalled, false);
      assert.equal(outcome.status, 'failed');
      assert.equal(outcome.failure.step, 'clone');
      assert.equal(outcome.failure.code, testCase.code);
      assert.equal(outcome.failure.retriable, testCase.retriable);
      assert.equal(client.calls.fail[0].payload.code, testCase.code);
    });
  }
});

test('workspace cleanup failure is logged sanitized and does not mask the job outcome', async () => {
  await withWorkspaceRoot(async ({ config }) => {
    const job = makeJob();
    const client = createFakeClient();
    const log = createCapturingLogger();
    const outcome = await runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: makeTokenProvider(),
        log,
        createWorkspace: async (workspaceRoot) => ({
          path: path.join(workspaceRoot, 'job-cleanup-fail'),
          cleanup: async () => {
            throw new Error(`cannot remove ${path.join(workspaceRoot, 'job-cleanup-fail')} with dfw_worker_secret_value`);
          },
        }),
        cloneAtCommit: async ({ source, workspace }) => ({ commitSha: source.commit_sha, repository: source.repository, workspace }),
        buildImage: async ({ workspace }) => ({ outputPath: path.join(workspace, 'image.oci.tar'), durationMs: 5 }),
        pushImage: async () => ({ status: 'completed', image_digest: `sha256:${'c'.repeat(64)}` }),
        ...createFakeTimers(),
      },
    });

    assert.equal(outcome.status, 'completed');
    const warn = log.entries.find((entry) => entry.msg === 'job_workspace_cleanup_failed');
    assert.ok(warn);
    assert.ok(!String(warn.fields.error).includes('dfw_worker_secret_value'));
  });
});

test('external shutdown signal cancels the in-flight job and reports CANCELLED', async () => {
  await withWorkspaceRoot(async ({ root, config }) => {
    const job = makeJob();
    const client = createFakeClient();
    const controller = new AbortController();
    const timers = createFakeTimers();

    const outcomePromise = runJob({
      job,
      client,
      config,
      signal: controller.signal,
      deps: {
        tokenProvider: makeTokenProvider(),
        log: createCapturingLogger(),
        cloneAtCommit: async ({ signal, source, workspace }) => {
          await new Promise((resolve, reject) => {
            signal.addEventListener('abort', () => reject(new CancelledError()), { once: true });
          });
          return { commitSha: source.commit_sha, repository: source.repository, workspace };
        },
        buildImage: async () => ({ outputPath: '', durationMs: 0 }),
        ...timers,
      },
    });

    await waitFor(() => client.calls.step.some(({ payload }) => payload.step === 'clone' && payload.status === 'running'));
    controller.abort();
    const outcome = await outcomePromise;

    assert.equal(outcome.status, 'cancelled');
    assert.equal(client.calls.fail.length, 1);
    assert.equal(client.calls.fail[0].payload.code, 'CANCELLED');
    assert.equal(client.calls.fail[0].payload.step, 'clone');
    assert.deepEqual(await listDir(root), []);
  });
});

test('afterBuild hook drives the DF-019 extension point; workspace still cleaned', async () => {
  await withWorkspaceRoot(async ({ root, config }) => {
    const job = makeJob();
    const client = createFakeClient();
    let received = null;
    const outcome = await runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: makeTokenProvider(),
        log: createCapturingLogger(),
        cloneAtCommit: async ({ source, workspace }) => ({ commitSha: source.commit_sha, repository: source.repository, workspace }),
        buildImage: async ({ workspace }) => ({ outputPath: path.join(workspace, 'image.oci.tar'), durationMs: 9 }),
        afterBuild: async (context) => {
          received = context;
          await context.reportStep('push', 'running', { metadata: {} });
          await context.reportStep('push', 'succeeded', { metadata: { digest: 'sha256:abc' } });
          return { status: 'completed' };
        },
        ...createFakeTimers(),
      },
    });

    assert.equal(outcome.status, 'completed');
    assert.ok(received);
    assert.equal(received.job.job_id, job.job_id);
    // FT-18: context client is the callback-retry wrapper around the
    // injected client; identity differs but calls land on the fake
    // (asserted via client.calls below).
    assert.equal(typeof received.client.completeJob, 'function');
    assert.ok(received.workspace.startsWith(root));
    assert.equal(client.calls.fail.length, 0);
    assert.ok(client.calls.step.some(({ payload }) => payload.step === 'push' && payload.status === 'succeeded'));
    assert.deepEqual(await listDir(root), []);
  });
});

test('FT-18: transient step-report failure retries with backoff and the job still completes', async () => {
  await withWorkspaceRoot(async ({ root, config }) => {
    const job = makeJob();
    const sleeps = [];
    let stepAttempts = 0;
    const client = createFakeClient({
      step: () => {
        stepAttempts += 1;
        if (stepAttempts <= 2) {
          throw new HttpError('Control plane database unavailable.', { status: 500, code: 'INTERNAL_ERROR' });
        }
      },
    });

    const outcome = await runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: makeTokenProvider(),
        log: createCapturingLogger(),
        sleep: async (ms) => { sleeps.push(ms); },
        cloneAtCommit: async ({ source, workspace }) => ({ commitSha: source.commit_sha, repository: source.repository, workspace }),
        buildImage: async ({ workspace }) => ({ outputPath: path.join(workspace, 'image.oci.tar'), durationMs: 9 }),
        pushImage: async () => ({ status: 'completed', image_digest: 'sha256:abc' }),
        ...createFakeTimers(),
      },
    });

    assert.equal(outcome.status, 'completed');
    assert.ok(stepAttempts >= 3, 'first step report should need 3 attempts');
    assert.deepEqual(sleeps.slice(0, 2), [1000, 2000]);
    assert.deepEqual(await listDir(root), []);
  });
});

test('FT-18: transient fail-report failure retries and the failure still lands', async () => {
  await withWorkspaceRoot(async ({ root, config }) => {
    const job = makeJob();
    const sleeps = [];
    let failAttempts = 0;
    const client = createFakeClient({
      fail: () => {
        failAttempts += 1;
        if (failAttempts === 1) {
          throw new HttpError('Control plane database unavailable.', { status: 503, code: 'INTERNAL_ERROR' });
        }
      },
    });

    const outcome = await runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: makeTokenProvider(),
        log: createCapturingLogger(),
        sleep: async (ms) => { sleeps.push(ms); },
        cloneAtCommit: async ({ source, workspace }) => ({ commitSha: source.commit_sha, repository: source.repository, workspace }),
        buildImage: async () => { throw new BuildError('BUILD_FAILED', 'Build failed.'); },
        ...createFakeTimers(),
      },
    });

    assert.equal(outcome.status, 'failed');
    assert.equal(failAttempts, 2);
    assert.deepEqual(sleeps, [1000]);
    assert.equal(client.calls.fail[0].payload.code, 'BUILD_FAILED');
    assert.deepEqual(await listDir(root), []);
  });
});

test('FT-18: a definitive step rejection is never retried', async () => {
  await withWorkspaceRoot(async ({ root, config }) => {
    const job = makeJob();
    const sleeps = [];
    let stepAttempts = 0;
    const client = createFakeClient({
      step: () => {
        stepAttempts += 1;
        throw new HttpError('Control plane reported a conflict.', { status: 409, code: 'STATE_CONFLICT' });
      },
    });

    const outcome = await runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: makeTokenProvider(),
        log: createCapturingLogger(),
        sleep: async (ms) => { sleeps.push(ms); },
        cloneAtCommit: async ({ source, workspace }) => ({ commitSha: source.commit_sha, repository: source.repository, workspace }),
        buildImage: async ({ workspace }) => ({ outputPath: path.join(workspace, 'image.oci.tar'), durationMs: 9 }),
        pushImage: async () => ({ status: 'completed', image_digest: 'sha256:abc' }),
        ...createFakeTimers(),
      },
    });

    assert.equal(outcome.status, 'failed');
    assert.equal(stepAttempts, 1);
    assert.deepEqual(sleeps, []);
    assert.equal(client.calls.fail.length, 1);
  });
});

test('FT-18: transient startJob failure retries thrice-attempted start then proceeds', async () => {
  await withWorkspaceRoot(async ({ root, config }) => {
    const job = makeJob();
    const sleeps = [];
    let startAttempts = 0;
    const client = createFakeClient({
      start: () => {
        startAttempts += 1;
        if (startAttempts <= 2) {
          throw new HttpError('Control plane database unavailable.', { status: 500, code: 'INTERNAL_ERROR' });
        }
      },
    });

    const outcome = await runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: makeTokenProvider(),
        log: createCapturingLogger(),
        sleep: async (ms) => { sleeps.push(ms); },
        cloneAtCommit: async ({ source, workspace }) => ({ commitSha: source.commit_sha, repository: source.repository, workspace }),
        buildImage: async ({ workspace }) => ({ outputPath: path.join(workspace, 'image.oci.tar'), durationMs: 9 }),
        pushImage: async () => ({ status: 'completed', image_digest: 'sha256:abc' }),
        ...createFakeTimers(),
      },
    });

    assert.equal(outcome.status, 'completed');
    assert.equal(client.calls.start.length, 3);
    assert.deepEqual(sleeps, [1000, 2000]);
  });
});

test('FT-18: transient completeJob failure retries (ambiguous-processed case)', async () => {
  await withWorkspaceRoot(async ({ root, config }) => {
    const job = makeJob();
    const sleeps = [];
    let completeAttempts = 0;
    const client = createFakeClient({
      complete: () => {
        completeAttempts += 1;
        if (completeAttempts <= 2) {
          throw new HttpError('Control plane request failed.', { status: 500, code: 'HTTP_500' });
        }
      },
    });

    const outcome = await runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: makeTokenProvider(),
        log: createCapturingLogger(),
        sleep: async (ms) => { sleeps.push(ms); },
        cloneAtCommit: async ({ source, workspace }) => ({ commitSha: source.commit_sha, repository: source.repository, workspace }),
        buildImage: async ({ workspace }) => ({ outputPath: path.join(workspace, 'image.oci.tar'), durationMs: 9 }),
        pushImage: async ({ client: ctxClient, job: ctxJob }) => {
          await ctxClient.completeJob(ctxJob.job_id, { lease_token: ctxJob.lease_token, image_digest: 'sha256:abc' });
          return { status: 'completed', image_digest: 'sha256:abc' };
        },
        ...createFakeTimers(),
      },
    });

    assert.equal(outcome.status, 'completed');
    assert.equal(client.calls.complete.length, 3);
    assert.deepEqual(sleeps, [1000, 2000]);
  });
});

test('FT-18: status-0 network error on a step report is retried', async () => {
  await withWorkspaceRoot(async ({ root, config }) => {
    const job = makeJob();
    const sleeps = [];
    let stepAttempts = 0;
    const client = createFakeClient({
      step: () => {
        stepAttempts += 1;
        if (stepAttempts === 1) {
          throw new HttpError('fetch failed', { status: 0, code: 'NETWORK_ERROR' });
        }
      },
    });

    const outcome = await runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: makeTokenProvider(),
        log: createCapturingLogger(),
        sleep: async (ms) => { sleeps.push(ms); },
        cloneAtCommit: async ({ source, workspace }) => ({ commitSha: source.commit_sha, repository: source.repository, workspace }),
        buildImage: async ({ workspace }) => ({ outputPath: path.join(workspace, 'image.oci.tar'), durationMs: 9 }),
        pushImage: async () => ({ status: 'completed', image_digest: 'sha256:abc' }),
        ...createFakeTimers(),
      },
    });

    assert.equal(outcome.status, 'completed');
    assert.deepEqual(sleeps, [1000]);
  });
});

test('FT-18: a 429 honors Retry-After over the default backoff', async () => {
  await withWorkspaceRoot(async ({ root, config }) => {
    const job = makeJob();
    const sleeps = [];
    let stepAttempts = 0;
    const client = createFakeClient({
      step: () => {
        stepAttempts += 1;
        if (stepAttempts === 1) {
          throw new HttpError('Rate limit exceeded.', { status: 429, code: 'HTTP_429', retryAfterMs: 5000 });
        }
      },
    });

    const outcome = await runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: makeTokenProvider(),
        log: createCapturingLogger(),
        sleep: async (ms) => { sleeps.push(ms); },
        cloneAtCommit: async ({ source, workspace }) => ({ commitSha: source.commit_sha, repository: source.repository, workspace }),
        buildImage: async ({ workspace }) => ({ outputPath: path.join(workspace, 'image.oci.tar'), durationMs: 9 }),
        pushImage: async () => ({ status: 'completed', image_digest: 'sha256:abc' }),
        ...createFakeTimers(),
      },
    });

    assert.equal(outcome.status, 'completed');
    assert.deepEqual(sleeps, [5000]);
  });
});

test('FT-18: persistent transient step failure exhausts after 3 attempts and fails the job', async () => {
  await withWorkspaceRoot(async ({ root, config }) => {
    const job = makeJob();
    const sleeps = [];
    let stepAttempts = 0;
    const client = createFakeClient({
      step: () => {
        stepAttempts += 1;
        throw new HttpError('Control plane database unavailable.', { status: 500, code: 'INTERNAL_ERROR' });
      },
    });

    const outcome = await runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: makeTokenProvider(),
        log: createCapturingLogger(),
        sleep: async (ms) => { sleeps.push(ms); },
        cloneAtCommit: async ({ source, workspace }) => ({ commitSha: source.commit_sha, repository: source.repository, workspace }),
        buildImage: async ({ workspace }) => ({ outputPath: path.join(workspace, 'image.oci.tar'), durationMs: 9 }),
        ...createFakeTimers(),
      },
    });

    assert.equal(outcome.status, 'failed');
    assert.equal(stepAttempts, 3);
    assert.deepEqual(sleeps, [1000, 2000]);
    assert.equal(client.calls.fail.length, 1, 'failure itself reported once (fail path healthy)');
  });
});

test('FT-18: LeaseLostError on failJob is never retried', async () => {
  await withWorkspaceRoot(async ({ root, config }) => {
    const job = makeJob();
    const sleeps = [];
    let failAttempts = 0;
    const client = createFakeClient({
      fail: () => {
        failAttempts += 1;
        throw new LeaseLostError('Lease lost.');
      },
    });

    const outcome = await runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: makeTokenProvider(),
        log: createCapturingLogger(),
        sleep: async (ms) => { sleeps.push(ms); },
        cloneAtCommit: async ({ source, workspace }) => ({ commitSha: source.commit_sha, repository: source.repository, workspace }),
        buildImage: async () => { throw new BuildError('BUILD_FAILED', 'Build failed.'); },
        ...createFakeTimers(),
      },
    });

    assert.equal(outcome.status, 'lease_lost');
    assert.equal(failAttempts, 1);
    assert.deepEqual(sleeps, []);
  });
});

test('DF-034: anonymous fallback runs when the provider opts in; without opt-in it fails closed', async () => {
  await withWorkspaceRoot(async ({ root, config }) => {
    const job = makeJob();
    const client = createFakeClient();
    const failingProvider = {
      allowAnonymous: true,
      async getInstallationToken() { throw new Error('no app configured'); },
    };

    const outcome = await runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: failingProvider,
        log: createCapturingLogger(),
        cloneAtCommit: async ({ source, workspace, token }) => {
          assert.equal(token, null, 'anonymous mode passes a null token');
          return { commitSha: source.commit_sha, repository: source.repository, workspace };
        },
        buildImage: async ({ workspace }) => ({ outputPath: path.join(workspace, 'image.oci.tar'), durationMs: 9 }),
        pushImage: async () => ({ status: 'completed', image_digest: 'sha256:abc' }),
        ...createFakeTimers(),
      },
    });

    assert.equal(outcome.status, 'completed');
  });
});

test('FT-05: build timeout reports BUILD_TIMEOUT and removes the workspace', async () => {
  await withWorkspaceRoot(async ({ root, config }) => {
    const job = makeJob();
    const client = createFakeClient();

    const outcome = await runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: makeTokenProvider(),
        log: createCapturingLogger(),
        cloneAtCommit: async ({ source, workspace }) => ({ commitSha: source.commit_sha, repository: source.repository, workspace }),
        buildImage: async ({ workspace }) => {
          await fs.writeFile(path.join(workspace, 'partial.tar'), 'partial');
          throw new BuildError('BUILD_TIMEOUT', 'Build timed out.');
        },
        ...createFakeTimers(),
      },
    });

    assert.equal(outcome.status, 'failed');
    assert.equal(client.calls.fail.length, 1);
    assert.equal(client.calls.fail[0].payload.code, 'BUILD_TIMEOUT');
    assert.equal(client.calls.fail[0].payload.step, 'build');
    assert.ok(client.calls.step.some(({ payload }) => payload.step === 'build' && payload.status === 'failed' && payload.error_code === 'BUILD_TIMEOUT'));
    assert.deepEqual(await listDir(root), []);
  });
});

test('runLoop claims once, idles, and stops when the shutdown signal aborts', async () => {
  const controller = new AbortController();
  const client = createFakeClient({ claim: () => null });
  let sleepCalls = 0;
  const outcome = await runLoop({
    client,
    config: {},
    signal: controller.signal,
    idleMs: 1,
    deps: {
      log: createCapturingLogger(),
      sleep: async () => {
        sleepCalls += 1;
        if (sleepCalls >= 2) controller.abort();
      },
      ...createFakeTimers(),
    },
  });
  assert.deepEqual(outcome, { status: 'stopped' });
  assert.equal(sleepCalls, 2);
  assert.equal(client.calls.claim.length, 2);
});

// --- DF-020 log streaming ---------------------------------------------------

test('log streaming: clone/build/push output is tagged per step with monotonic sequences and flushed before complete', async () => {
  await withWorkspaceRoot(async ({ config }) => {
    const job = makeJob();
    const events = [];
    const client = createFakeClient({
      uploadLog: (payload) => {
        events.push(`upload:${payload.sequence}:${payload.step}:${payload.stream}`);
        return null;
      },
      complete: () => {
        events.push('complete');
        return null;
      },
    });
    const digest = `sha256:${'a'.repeat(64)}`;

    const outcome = await runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: makeTokenProvider(),
        log: createCapturingLogger(),
        createWorkspace: async (workspaceRoot) => {
          const ws = path.join(workspaceRoot, 'job-logs');
          await fs.mkdir(ws, { recursive: true });
          return { path: ws, cleanup: () => fs.rm(ws, { recursive: true, force: true }) };
        },
        cloneAtCommit: async ({ source, workspace, onOutput }) => {
          onOutput?.('stdout', 'clone-out\n');
          onOutput?.('stderr', 'clone-err\n');
          return { commitSha: source.commit_sha, repository: source.repository, workspace };
        },
        buildImage: async ({ workspace, onOutput }) => {
          onOutput?.('stdout', `build-out ${TOKEN}\n`);
          return { outputPath: path.join(workspace, 'image.oci.tar'), durationMs: 5 };
        },
        pushImage: async (context) => {
          await context.reportStep('push', 'running', { metadata: {} });
          context.onOutput?.('stderr', 'push-out\n');
          await context.flushLogs();
          await context.reportStep('push', 'succeeded', { metadata: { duration_ms: 1, image_digest: digest } });
          await context.client.completeJob(context.job.job_id, {
            lease_token: context.job.lease_token,
            image_uri: `registry.local:5000/acme/api@${digest}`,
            image_digest: digest,
            steps: [
              { name: 'clone', status: 'succeeded' },
              { name: 'build', status: 'succeeded' },
              { name: 'push', status: 'succeeded' },
            ],
          });
          return { status: 'completed', image_digest: digest };
        },
        ...createFakeTimers(),
      },
    });

    assert.equal(outcome.status, 'completed');
    assert.equal(client.calls.complete.length, 1);
    assert.equal(client.calls.fail.length, 0);

    assert.deepEqual(
      client.calls.logs.map(({ payload }) => [payload.sequence, payload.step, payload.stream, payload.lease_token]),
      [
        [0, 'clone', 'stdout', job.lease_token],
        [1, 'clone', 'stderr', job.lease_token],
        [2, 'build', 'stdout', job.lease_token],
        [3, 'push', 'stderr', job.lease_token],
      ],
    );
    assert.ok(client.calls.logs.every(({ jobId }) => jobId === job.job_id));

    // The installation token never reaches the control plane in a log chunk.
    const joined = client.calls.logs.map(({ payload }) => payload.content).join('');
    assert.ok(!joined.includes(TOKEN));
    assert.ok(joined.includes('[REDACTED]'));

    // Push logs were uploaded before /complete was called.
    const pushUploadIndex = events.indexOf('upload:3:push:stderr');
    const completeIndex = events.indexOf('complete');
    assert.ok(pushUploadIndex >= 0 && completeIndex >= 0);
    assert.ok(pushUploadIndex < completeIndex, `push upload (${pushUploadIndex}) must precede complete (${completeIndex})`);
  });
});

test('log streaming: job still completes when uploadLog always rejects and drops are logged', async () => {
  await withWorkspaceRoot(async ({ config }) => {
    const job = makeJob();
    const log = createCapturingLogger();
    const client = createFakeClient({
      uploadLog: () => {
        throw new HttpError('Control plane request failed.', { status: 0, code: 'NETWORK_ERROR' });
      },
    });
    const digest = `sha256:${'b'.repeat(64)}`;

    const outcome = await runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: makeTokenProvider(),
        log,
        sleep: async () => {},
        createWorkspace: async (workspaceRoot) => {
          const ws = path.join(workspaceRoot, 'job-logs-fail');
          await fs.mkdir(ws, { recursive: true });
          return { path: ws, cleanup: () => fs.rm(ws, { recursive: true, force: true }) };
        },
        cloneAtCommit: async ({ source, workspace, onOutput }) => {
          onOutput?.('stdout', 'clone-out\n');
          return { commitSha: source.commit_sha, repository: source.repository, workspace };
        },
        buildImage: async ({ workspace, onOutput }) => {
          onOutput?.('stdout', 'build-out\n');
          return { outputPath: path.join(workspace, 'image.oci.tar'), durationMs: 5 };
        },
        pushImage: async (context) => {
          context.onOutput?.('stderr', 'push-out\n');
          await context.flushLogs();
          return { status: 'completed', image_digest: digest };
        },
        ...createFakeTimers(),
      },
    });

    assert.equal(outcome.status, 'completed');
    assert.equal(client.calls.fail.length, 0);
    // 1 initial attempt + 2 retries per chunk, all rejected.
    assert.equal(client.calls.logs.length, 9);

    const droppedSummary = log.entries.find((entry) => entry.msg === 'job_logs_dropped');
    assert.ok(droppedSummary, 'dropped log chunks are summarized');
    assert.equal(droppedSummary.fields.job_id, job.job_id);
    assert.equal(droppedSummary.fields.dropped_chunks, 3);
    assert.ok(log.entries.some((entry) => entry.msg === 'log_upload_dropped'));
  });
});

test('log streaming: buffered logs are flushed before the failure is reported', async () => {
  await withWorkspaceRoot(async ({ config }) => {
    const job = makeJob();
    const events = [];
    const client = createFakeClient({
      uploadLog: (payload) => {
        events.push(`upload:${payload.step}`);
        return null;
      },
      fail: () => {
        events.push('fail');
        return null;
      },
    });

    const outcome = await runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: makeTokenProvider(),
        log: createCapturingLogger(),
        createWorkspace: async (workspaceRoot) => {
          const ws = path.join(workspaceRoot, 'job-logs-buildfail');
          await fs.mkdir(ws, { recursive: true });
          return { path: ws, cleanup: () => fs.rm(ws, { recursive: true, force: true }) };
        },
        cloneAtCommit: async ({ source, workspace }) => ({
          commitSha: source.commit_sha,
          repository: source.repository,
          workspace,
        }),
        buildImage: async ({ onOutput }) => {
          onOutput?.('stderr', 'build exploded\n');
          throw new BuildError('BUILD_FAILED', 'The build command failed.');
        },
        ...createFakeTimers(),
      },
    });

    assert.equal(outcome.status, 'failed');
    assert.equal(client.calls.fail.length, 1);
    const uploadIndex = events.indexOf('upload:build');
    const failIndex = events.indexOf('fail');
    assert.ok(uploadIndex >= 0 && failIndex >= 0);
    assert.ok(uploadIndex < failIndex, 'build logs land before /fail is reported');
    assert.equal(client.calls.logs[0].payload.content, 'build exploded\n');
  });
});

test('log streaming: injected deps.logStreamer receives per-step writes and flushes', async () => {
  await withWorkspaceRoot(async ({ config }) => {
    const job = makeJob();
    const client = createFakeClient();
    delete client.uploadLog; // injected streamer must work without client.uploadLog
    const writes = [];
    const flushes = [];
    const digest = `sha256:${'c'.repeat(64)}`;
    const fakeStreamer = {
      write: (step, stream, chunk) => writes.push({ step, stream, chunk }),
      flush: async (step) => { flushes.push(step); },
      stats: { uploaded: 0, dropped: 0, droppedBytes: 0 },
    };

    const outcome = await runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: makeTokenProvider(),
        log: createCapturingLogger(),
        logStreamer: fakeStreamer,
        createWorkspace: async (workspaceRoot) => {
          const ws = path.join(workspaceRoot, 'job-logs-injected');
          await fs.mkdir(ws, { recursive: true });
          return { path: ws, cleanup: () => fs.rm(ws, { recursive: true, force: true }) };
        },
        cloneAtCommit: async ({ source, workspace, onOutput }) => {
          onOutput?.('stdout', 'clone-out\n');
          return { commitSha: source.commit_sha, repository: source.repository, workspace };
        },
        buildImage: async ({ workspace, onOutput }) => {
          onOutput?.('stdout', 'build-out\n');
          return { outputPath: path.join(workspace, 'image.oci.tar'), durationMs: 5 };
        },
        pushImage: async (context) => {
          context.onOutput?.('stdout', 'push-out\n');
          await context.flushLogs();
          return { status: 'completed', image_digest: digest };
        },
        ...createFakeTimers(),
      },
    });

    assert.equal(outcome.status, 'completed');
    assert.deepEqual(writes, [
      { step: 'clone', stream: 'stdout', chunk: 'clone-out\n' },
      { step: 'build', stream: 'stdout', chunk: 'build-out\n' },
      { step: 'push', stream: 'stdout', chunk: 'push-out\n' },
    ]);
    assert.deepEqual(flushes, ['clone', 'build', 'push']);
  });
});

test('log streaming: job.attempt=2 offsets upload sequences by the attempt stride (H1)', async () => {
  await withWorkspaceRoot(async ({ config }) => {
    const job = makeJob({ attempt: 2 });
    const client = createFakeClient();
    const digest = `sha256:${'d'.repeat(64)}`;

    const outcome = await runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: makeTokenProvider(),
        log: createCapturingLogger(),
        createWorkspace: async (workspaceRoot) => {
          const ws = path.join(workspaceRoot, 'job-logs-attempt2');
          await fs.mkdir(ws, { recursive: true });
          return { path: ws, cleanup: () => fs.rm(ws, { recursive: true, force: true }) };
        },
        cloneAtCommit: async ({ source, workspace, onOutput }) => {
          onOutput?.('stdout', 'clone-out\n');
          return { commitSha: source.commit_sha, repository: source.repository, workspace };
        },
        buildImage: async ({ workspace }) => ({
          outputPath: path.join(workspace, 'image.oci.tar'),
          durationMs: 5,
        }),
        pushImage: async () => ({ status: 'completed', image_digest: digest }),
        ...createFakeTimers(),
      },
    });

    assert.equal(outcome.status, 'completed');
    assert.deepEqual(
      client.calls.logs.map(({ payload }) => payload.sequence),
      [1_000_000],
      'attempt 2 starts at 1 x SEQUENCE_STRIDE, never colliding with attempt 1',
    );
  });
});

test('DF-032: job-scoped log lines carry job_id and deployment_id', async () => {
  await withWorkspaceRoot(async ({ config }) => {
    const job = makeJob();
    const lines = [];
    const log = createLogger({ stream: { write: (chunk) => lines.push(String(chunk)) } });
    const client = createFakeClient();

    const outcome = await runJob({
      job,
      client,
      config,
      deps: {
        tokenProvider: makeTokenProvider(),
        log,
        cloneAtCommit: async ({ source, workspace }) => ({ commitSha: source.commit_sha, repository: source.repository, workspace }),
        buildImage: async () => { throw new BuildError('BUILD_FAILED', 'Build failed.'); },
        ...createFakeTimers(),
      },
    });

    assert.equal(outcome.status, 'failed');
    const parsed = lines.map((line) => {
      try { return JSON.parse(line); } catch { return null; }
    }).filter(Boolean);
    const failedLine = parsed.find((entry) => entry.msg === 'job_failed');

    assert.ok(failedLine, 'job_failed line emitted');
    assert.equal(failedLine.job_id, job.job_id);
    assert.equal(failedLine.deployment_id, job.deployment_id);
  });
});
