import test from 'node:test';
import assert from 'node:assert/strict';
import { generateKeyPairSync } from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { createRuntime, main, parseArgs } from '../src/cli.js';

const VALID_ENV = {
  CONTROL_PLANE_URL: 'https://deployflow.internal',
  WORKER_ID: '0192f0c4-0000-4000-8000-000000000001',
  WORKER_SECRET: 'dfw_cli_secret_value',
  GITHUB_APP_ID: '123456',
  GITHUB_APP_PRIVATE_KEY_PATH: '/run/secrets/github-app.pem',
  BUILDKIT_HOST: 'unix:///run/buildkit/buildkitd.sock',
  REGISTRY_HOST: 'registry.local:5000',
};

function createFakeLogger() {
  const entries = [];
  return {
    entries,
    debug: (msg, fields) => entries.push({ level: 'debug', msg, fields }),
    info: (msg, fields) => entries.push({ level: 'info', msg, fields }),
    warn: (msg, fields) => entries.push({ level: 'warn', msg, fields }),
    error: (msg, fields) => entries.push({ level: 'error', msg, fields }),
    child() { return this; },
  };
}

test('parseArgs supports --once, --help, --version and rejects unknown args', () => {
  assert.deepEqual(parseArgs([]), { once: false, help: false, version: false });
  assert.deepEqual(parseArgs(['--once']), { once: true, help: false, version: false });
  assert.equal(parseArgs(['-h']).help, true);
  assert.equal(parseArgs(['--version']).version, true);
  assert.throws(() => parseArgs(['--bogus']));
});

test('main handles --help and --version without config', async () => {
  const out = [];
  const stream = { write: (chunk) => out.push(chunk) };
  const err = { write: () => {} };

  assert.equal(await main({ argv: ['--help'], env: {}, stream, errorStream: err }), 0);
  assert.ok(out.join('').includes('Usage: node src/cli.js'));

  out.length = 0;
  assert.equal(await main({ argv: ['--version'], env: {}, stream, errorStream: err }), 0);
  assert.equal(out.join('').trim(), '0.1.0');
});

test('main fails closed on invalid config without printing secrets', async () => {
  const err = [];
  const secret = 'dfw_cli_super_secret';
  const code = await main({
    argv: [],
    env: { WORKER_SECRET: secret, CONTROL_PLANE_URL: 'not-a-url' },
    stream: { write: () => {} },
    errorStream: { write: (chunk) => err.push(chunk) },
  });
  assert.equal(code, 2);
  assert.ok(err.join('').includes('config_invalid'));
  assert.ok(!err.join('').includes(secret));
});

test('main --once sends a worker heartbeat, runs once with injected deps, and cleans up', async () => {
  const log = createFakeLogger();
  const heartbeatCalls = [];
  const client = {
    async workerHeartbeat(payload) {
      heartbeatCalls.push(payload);
      return { worker_id: VALID_ENV.WORKER_ID, status: 'online', last_heartbeat_at: '2026-01-01T00:00:00Z' };
    },
    async claimJob() {
      return null;
    },
    async startJob() {},
    async reportStep() {},
    async heartbeatJob() {},
    async failJob() {},
  };
  const tokenProvider = {
    async getInstallationToken() {
      throw new Error('not used');
    },
  };
  const out = [];
  const code = await main({
    argv: ['--once'],
    env: { ...VALID_ENV, WORKER_MAX_CONCURRENCY: '2' },
    deps: { log, client, tokenProvider },
    stream: { write: (chunk) => out.push(chunk) },
    errorStream: { write: () => {} },
  });

  assert.equal(code, 0);
  assert.equal(heartbeatCalls.length, 1);
  assert.deepEqual(heartbeatCalls[0], {
    version: '0.1.0',
    capabilities: { buildkit: 'rootless', platforms: ['linux/amd64'] },
    max_concurrency: 2,
  });
  assert.ok(log.entries.some((entry) => entry.msg === 'worker_started'));
  assert.ok(log.entries.some((entry) => entry.msg === 'worker_once_finished' && entry.fields.status === 'idle'));
  assert.ok(log.entries.some((entry) => entry.msg === 'worker_stopped'));
  assert.ok(!JSON.stringify(log.entries).includes(VALID_ENV.WORKER_SECRET));
});

test('DF-032: createRuntime logger binds worker_id and worker_type on every line', () => {
  const chunks = [];
  // createRuntime eagerly builds the GitHub token provider, which
  // reads the private key file; supply a throwaway RSA key.
  const { privateKey } = generateKeyPairSync('rsa', { modulusLength: 2048 });
  const keyPath = path.join(os.tmpdir(), `df032-test-key-${process.pid}.pem`);
  fs.writeFileSync(keyPath, privateKey.export({ type: 'pkcs8', format: 'pem' }));

  try {
    const { log } = createRuntime({
      workerId: VALID_ENV.WORKER_ID,
      workerSecret: VALID_ENV.WORKER_SECRET,
      controlPlaneUrl: VALID_ENV.CONTROL_PLANE_URL,
      githubAppId: VALID_ENV.GITHUB_APP_ID,
      githubAppPrivateKeyPath: keyPath,
    }, { stream: { write: (chunk) => chunks.push(String(chunk)) } });

    log.info('df032-probe');

    const line = JSON.parse(chunks.join(''));
    assert.equal(line.worker_id, VALID_ENV.WORKER_ID);
    assert.equal(line.worker_type, 'build');
  } finally {
    fs.rmSync(keyPath, { force: true });
  }
});
