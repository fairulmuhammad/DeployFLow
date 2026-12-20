import test from 'node:test';
import assert from 'node:assert/strict';
import { HEALTH_PATH_RE, HealthProbeError, probeHealth } from '../src/health.js';
import { validateFetchedEnv, validatePayloadStrictness } from '../src/runner.js';
import { DeployError } from '../src/errors.js';

function fakeResponse(status) {
  return { status, body: { cancel: async () => {} } };
}

function sleepRecorder() {
  const sleeps = [];
  const sleep = async (ms) => { sleeps.push(ms); };
  sleep.sleeps = sleeps;
  return sleep;
}

function baseOptions(overrides = {}) {
  return {
    host: '172.28.0.2',
    port: 8080,
    path: '/healthz',
    intervalSeconds: 2,
    timeoutSeconds: 1,
    retries: 2,
    startupGraceSeconds: 0,
    successStatuses: [200, 204],
    fetchImpl: async () => fakeResponse(200),
    sleep: sleepRecorder(),
    ...overrides,
  };
}

test('success on first try: attempts=1, status echoed, no sleeps', async () => {
  const sleep = sleepRecorder();
  const calls = [];
  const result = await probeHealth(baseOptions({
    sleep,
    fetchImpl: async (url, init) => { calls.push({ url, init }); return fakeResponse(204); },
  }));
  assert.deepEqual(result, { attempts: 1, status: 204 });
  assert.deepEqual(sleep.sleeps, []);
  assert.equal(calls.length, 1);
  assert.equal(calls[0].url, 'http://172.28.0.2:8080/healthz');
  assert.equal(calls[0].init.method, 'GET');
  assert.equal(calls[0].init.redirect, 'manual');
});

test('success after failures: grace sleep first, then interval sleeps between attempts', async () => {
  const sleep = sleepRecorder();
  const statuses = [503, 503, 200];
  const result = await probeHealth(baseOptions({
    sleep,
    startupGraceSeconds: 3,
    fetchImpl: async () => fakeResponse(statuses.shift()),
  }));
  assert.deepEqual(result, { attempts: 3, status: 200 });
  assert.deepEqual(sleep.sleeps, [3000, 2000, 2000], 'grace first, interval between attempts, none after last');
});

test('wrong-status exhaustion -> HEALTH_CHECK_FAILED (HTTP responses seen)', async () => {
  let calls = 0;
  await assert.rejects(
    () => probeHealth(baseOptions({
      retries: 1,
      fetchImpl: async () => { calls += 1; return fakeResponse(503); },
    })),
    (error) => {
      assert.ok(error instanceof HealthProbeError);
      assert.equal(error.code, 'HEALTH_CHECK_FAILED');
      assert.equal(error.step, 'health_check');
      assert.equal(error.retriable, false);
      return true;
    },
  );
  assert.equal(calls, 2, 'retries=1 -> 2 attempts');
});

test('connection-refused exhaustion (fetch throws) -> PORT_NOT_LISTENING', async () => {
  let calls = 0;
  await assert.rejects(
    () => probeHealth(baseOptions({
      fetchImpl: async () => { calls += 1; throw new TypeError('fetch failed'); },
    })),
    (error) => error.code === 'PORT_NOT_LISTENING' && error.step === 'health_check' && error.retriable === false,
  );
  assert.equal(calls, 3);
});

test('hanging fetch + per-attempt timeout -> HEALTH_CHECK_TIMEOUT; attempt signals fire', async () => {
  const signals = [];
  const fetchImpl = (url, init) => new Promise((resolve, reject) => {
    signals.push(init.signal);
    init.signal.addEventListener('abort', () => {
      const err = new Error('The operation was aborted.');
      err.name = 'AbortError';
      reject(err);
    }, { once: true });
  });
  await assert.rejects(
    () => probeHealth(baseOptions({
      timeoutSeconds: 0.05,
      retries: 1,
      fetchImpl,
    })),
    (error) => error.code === 'HEALTH_CHECK_TIMEOUT' && error.step === 'health_check' && error.retriable === false,
  );
  assert.equal(signals.length, 2);
  assert.ok(signals.every((s) => s.aborted), 'per-attempt timeout aborted every fetch signal');
});

test('mixed timeout + connect error, no HTTP -> PORT_NOT_LISTENING (precedence)', async () => {
  let call = 0;
  const fetchImpl = (url, init) => {
    call += 1;
    if (call === 1) {
      return new Promise((resolve, reject) => {
        init.signal.addEventListener('abort', () => reject(new Error('aborted')), { once: true });
      });
    }
    return Promise.reject(new TypeError('fetch failed'));
  };
  await assert.rejects(
    () => probeHealth(baseOptions({ timeoutSeconds: 0.05, retries: 1, fetchImpl })),
    (error) => error.code === 'PORT_NOT_LISTENING',
  );
});

test('caller abort during grace -> CancelledError health_check, no fetch call', async () => {
  const controller = new AbortController();
  let fetchCalls = 0;
  const abortingSleep = async () => { controller.abort(); };
  await assert.rejects(
    () => probeHealth(baseOptions({
      startupGraceSeconds: 5,
      signal: controller.signal,
      sleep: abortingSleep,
      fetchImpl: async () => { fetchCalls += 1; return fakeResponse(200); },
    })),
    (error) => error.code === 'CANCELLED' && error.step === 'health_check',
  );
  assert.equal(fetchCalls, 0);
});

test('caller abort mid-attempt -> CancelledError, not a health failure code', async () => {
  const controller = new AbortController();
  const fetchImpl = (url, init) => {
    queueMicrotask(() => controller.abort());
    return new Promise((resolve, reject) => {
      init.signal.addEventListener('abort', () => reject(new Error('aborted')), { once: true });
    });
  };
  await assert.rejects(
    () => probeHealth(baseOptions({ signal: controller.signal, timeoutSeconds: 30, fetchImpl })),
    (error) => error.code === 'CANCELLED' && error.step === 'health_check',
  );
});

test('redirect 301 is not followed and counts as an HTTP response failure', async () => {
  const inits = [];
  await assert.rejects(
    () => probeHealth(baseOptions({
      retries: 0,
      successStatuses: [200],
      fetchImpl: async (url, init) => { inits.push(init); return { status: 301, body: { cancel: async () => {} } }; },
    })),
    (error) => error.code === 'HEALTH_CHECK_FAILED',
  );
  assert.equal(inits[0].redirect, 'manual');
});

test('redirect 301 succeeds when 301 is an expected success status', async () => {
  const result = await probeHealth(baseOptions({
    retries: 0,
    successStatuses: [301],
    fetchImpl: async () => fakeResponse(301),
  }));
  assert.deepEqual(result, { attempts: 1, status: 301 });
});

test('response bodies are cancelled best-effort, never read', async () => {
  let cancelled = 0;
  const response = {
    status: 200,
    body: { cancel: async () => { cancelled += 1; }, getReader: () => { throw new Error('must not read'); } },
  };
  const result = await probeHealth(baseOptions({ fetchImpl: async () => response }));
  assert.equal(result.status, 200);
  assert.equal(cancelled, 1);
});

test('validateFetchedEnv tolerates a [] empty-env encoding as empty object', () => {
  assert.deepEqual(validateFetchedEnv([]), {});
  assert.deepEqual(validateFetchedEnv({ APP_ENV: 'staging' }), { APP_ENV: 'staging' });
});

// ---------- SEC-16 path + health-block validation (validatePayloadStrictness) ----------

const VALID_HEALTH = {
  path: '/healthz',
  port: 8080,
  interval_seconds: 1,
  timeout_seconds: 1,
  retries: 2,
  startup_grace_seconds: 0,
  success_statuses: [200],
};

function strictnessJob(healthOverrides = {}) {
  return {
    runtime: { resources: { cpu: 0.5, memory_mb: 512, pids: 128 } },
    health: { ...VALID_HEALTH, ...healthOverrides },
    environment: { id: '0192f0c4-1111-4222-8333-444455556666', public_host: 'api.example.com' },
    strategy: { type: 'blue_green', previous_release: null },
  };
}

function assertInvalid(job, configData) {
  assert.throws(
    () => validatePayloadStrictness({ job, configData }),
    (error) => error instanceof DeployError && error.code === 'INTERNAL_ERROR' && error.step === 'pull',
  );
}

test('path validation rejects injection shapes (SEC-16)', () => {
  const badPaths = [
    '/../etc/passwd',
    '/a/../b',
    '//evil.example/x',
    'http://evil/x',
    '/a b',
    '/a?x=1',
    '/a#frag',
    '\\windows',
    'relative/path',
    '',
    '/tab\there',
  ];
  for (const path of badPaths) {
    assert.equal(HEALTH_PATH_RE.test(path), false, `path ${JSON.stringify(path)} must be rejected`);
    assertInvalid(strictnessJob({ path }), { health: { ...VALID_HEALTH } });
  }
});

test('path validation accepts normal health paths (incl. .. substring in a segment)', () => {
  for (const path of ['/healthz', '/', '/ready-check/v1', '/a..b/status', '/health_check']) {
    assert.equal(HEALTH_PATH_RE.test(path), true, `path ${path} must be accepted`);
    assert.doesNotThrow(() => validatePayloadStrictness({
      job: strictnessJob({ path }),
      configData: { health: { ...VALID_HEALTH, path } },
    }));
  }
});

test('success_statuses invalid shapes -> INTERNAL_ERROR', () => {
  for (const success_statuses of [[], [99], [600], ['200'], [200.5], '200', null]) {
    assertInvalid(strictnessJob({ success_statuses }), { health: { ...VALID_HEALTH } });
  }
  assert.doesNotThrow(() => validatePayloadStrictness({
    job: strictnessJob({ success_statuses: [200, 204, 301] }),
    configData: { health: { ...VALID_HEALTH } },
  }));
});

test('port invalid shapes -> INTERNAL_ERROR', () => {
  for (const port of [0, 65536, -1, 80.5, '8080', undefined]) {
    assertInvalid(strictnessJob({ port }), { health: { ...VALID_HEALTH } });
  }
});

test('missing health block entirely -> INTERNAL_ERROR', () => {
  assertInvalid({ runtime: { resources: { cpu: 1, memory_mb: 512, pids: 128 } } }, {});
  assertInvalid(
    { runtime: { resources: { cpu: 1, memory_mb: 512, pids: 128 } } },
    { health: undefined, env: {} },
  );
});
