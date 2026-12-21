import test from 'node:test';
import assert from 'node:assert/strict';
import { createLogger } from '../src/logger.js';
import { createRuntime, main, parseArgs } from '../src/cli.js';
import { FakeDockerRuntime } from '../src/docker.js';
import { ConfigError } from '../src/errors.js';

const UUID = '0192f0c4-0000-4000-8000-000000000001';

function validEnv(overrides = {}) {
  return {
    CONTROL_PLANE_URL: 'http://app:8000',
    WORKER_ID: UUID,
    WORKER_SECRET: 'dfw_test_secret_value',
    WORKER_TYPE: 'deploy',
    REGISTRY_HOST: 'registry:5000',
    HEARTBEAT_INTERVAL_MS: '60000',
    ...overrides,
  };
}

function memoryStream() {
  return {
    chunks: [],
    write(chunk) { this.chunks.push(String(chunk)); },
    text() { return this.chunks.join(''); },
  };
}

class FakeClient {
  constructor() {
    this.heartbeats = [];
    this.claims = [];
  }

  async workerHeartbeat(payload) {
    this.heartbeats.push(payload);
    return { worker_id: UUID, status: 'online', last_heartbeat_at: null };
  }

  async claimJob(types, capacity) {
    this.claims.push({ types, capacity });
    return null;
  }
}

test('parseArgs accepts --once/--help/--version and rejects unknown flags', () => {
  assert.deepEqual(parseArgs([]), { once: false, help: false, version: false });
  assert.deepEqual(parseArgs(['--once']), { once: true, help: false, version: false });
  assert.deepEqual(parseArgs(['-h']), { once: false, help: true, version: false });
  assert.deepEqual(parseArgs(['--version']), { once: false, help: false, version: true });
  assert.throws(() => parseArgs(['--bogus']), ConfigError);
});

test('main --help prints env vars and returns 0 without config', async () => {
  const stream = memoryStream();
  const code = await main({ argv: ['--help'], env: {}, stream, errorStream: memoryStream() });
  assert.equal(code, 0);
  assert.ok(stream.text().includes('DEPLOY_ENV_DIR'));
  assert.ok(stream.text().includes('WORKER_TYPE=deploy'));
  assert.ok(stream.text().includes('DOCKER_HOST'));
});

test('main --version prints 0.1.0', async () => {
  const stream = memoryStream();
  const code = await main({ argv: ['--version'], env: {}, stream, errorStream: memoryStream() });
  assert.equal(code, 0);
  assert.equal(stream.text().trim(), '0.1.0');
});

test('main with invalid config fails closed with exit code 2 and no secret in output', async () => {
  const errorStream = memoryStream();
  const code = await main({
    argv: [],
    env: { WORKER_SECRET: 'dfw_super_secret_value' },
    stream: memoryStream(),
    errorStream,
  });
  assert.equal(code, 2);
  assert.ok(errorStream.text().includes('config_invalid'));
  assert.ok(!errorStream.text().includes('dfw_super_secret_value'));
});

test('main --once with injected fakes heartbeats docker capabilities and claims once', async () => {
  const stream = memoryStream();
  const log = createLogger({ stream, level: 'debug' });
  const client = new FakeClient();
  const docker = new FakeDockerRuntime();

  const code = await main({
    argv: ['--once'],
    env: validEnv(),
    deps: { log, client, docker },
    stream,
    errorStream: memoryStream(),
  });

  assert.equal(code, 0);
  assert.equal(client.heartbeats.length, 1);
  assert.deepEqual(client.heartbeats[0], {
    version: '0.1.0',
    capabilities: { docker: 'cli', platforms: ['linux/amd64'] },
    max_concurrency: 1,
  });
  assert.deepEqual(client.claims, [{ types: ['deploy', 'rollback'], capacity: 1 }]);
  assert.ok(!stream.text().includes('dfw_test_secret_value'));
});

test('DF-032: createRuntime logger binds worker_id and worker_type on every line', () => {
  const stream = memoryStream();
  const { log } = createRuntime({
    workerId: UUID,
    workerSecret: 'dfw_test_secret_value',
    controlPlaneUrl: 'http://app:8000',
  }, { stream });

  log.info('df032-probe');

  const line = JSON.parse(stream.text());
  assert.equal(line.worker_id, UUID);
  assert.equal(line.worker_type, 'deploy');
});
