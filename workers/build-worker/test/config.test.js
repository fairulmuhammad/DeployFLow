import test from 'node:test';
import assert from 'node:assert/strict';
import path from 'node:path';
import {
  DEFAULT_BUILDKIT_HOST,
  DEFAULT_WORKSPACE_ROOT,
  WORKER_VERSION,
  loadConfig,
  validateBuildkitHost,
} from '../src/config.js';
import { ConfigError } from '../src/errors.js';

const BASE_ENV = {
  CONTROL_PLANE_URL: 'https://deployflow.internal/',
  WORKER_ID: '0192f0c4-0000-4000-8000-000000000001',
  WORKER_SECRET: 'dfw_super_secret_value',
  GITHUB_APP_ID: '123456',
  GITHUB_APP_PRIVATE_KEY_PATH: '/run/secrets/github-app.pem',
  BUILDKIT_HOST: 'unix:///run/buildkit/buildkitd.sock',
};

test('loadConfig accepts a valid environment and applies defaults', () => {
  const config = loadConfig(BASE_ENV);
  assert.deepEqual(config, {
    controlPlaneUrl: 'https://deployflow.internal',
    workerId: BASE_ENV.WORKER_ID,
    workerSecret: BASE_ENV.WORKER_SECRET,
    workerType: 'build',
    workspaceRoot: path.resolve(DEFAULT_WORKSPACE_ROOT),
    githubAppId: '123456',
    githubAppPrivateKeyPath: path.resolve('/run/secrets/github-app.pem'),
    buildkitHost: 'unix:///run/buildkit/buildkitd.sock',
    maxConcurrency: 1,
    heartbeatIntervalMs: 30000,
    leaseSeconds: 90,
    requestTimeoutMs: 15000,
  });
  assert.equal(WORKER_VERSION, '0.1.0');
  assert.equal(DEFAULT_BUILDKIT_HOST, 'unix:///run/buildkit/buildkitd.sock');
});

test('loadConfig parses explicit numeric overrides and tcp buildkit host', () => {
  const config = loadConfig({
    ...BASE_ENV,
    WORKER_TYPE: 'build',
    WORKSPACE_ROOT: '/var/lib/deployflow/workspaces',
    BUILDKIT_HOST: 'tcp://127.0.0.1:1234',
    WORKER_MAX_CONCURRENCY: '4',
    HEARTBEAT_INTERVAL_MS: '5000',
    LEASE_SECONDS: '120',
    REQUEST_TIMEOUT_MS: '2500',
  });
  assert.equal(config.workspaceRoot, path.resolve('/var/lib/deployflow/workspaces'));
  assert.equal(config.buildkitHost, 'tcp://127.0.0.1:1234');
  assert.equal(config.maxConcurrency, 4);
  assert.equal(config.heartbeatIntervalMs, 5000);
  assert.equal(config.leaseSeconds, 120);
  assert.equal(config.requestTimeoutMs, 2500);
});

test('loadConfig reports missing required fields and never echoes WORKER_SECRET', () => {
  const secret = 'dfw_never_echo_this_secret';
  assert.throws(
    () => loadConfig({ WORKER_SECRET: secret }),
    (error) => {
      assert.ok(error instanceof ConfigError);
      for (const name of [
        'CONTROL_PLANE_URL',
        'WORKER_ID',
        'GITHUB_APP_ID',
        'GITHUB_APP_PRIVATE_KEY_PATH',
        'BUILDKIT_HOST',
      ]) {
        assert.ok(error.message.includes(name), name);
      }
      assert.ok(!error.message.includes(secret));
      return true;
    },
  );
});

test('loadConfig rejects invalid URLs, ids, types, secrets, paths', () => {
  const bad = [
    [{ CONTROL_PLANE_URL: 'ftp://deployflow.internal' }, 'CONTROL_PLANE_URL'],
    [{ CONTROL_PLANE_URL: 'https://user:pass@deployflow.internal' }, 'CONTROL_PLANE_URL'],
    [{ CONTROL_PLANE_URL: 'https://deployflow.internal/api' }, 'CONTROL_PLANE_URL'],
    [{ CONTROL_PLANE_URL: 'https://deployflow.internal?x=1' }, 'CONTROL_PLANE_URL'],
    [{ CONTROL_PLANE_URL: 'not a url' }, 'CONTROL_PLANE_URL'],
    [{ WORKER_ID: 'not-a-uuid' }, 'WORKER_ID'],
    [{ WORKER_SECRET: '' }, 'WORKER_SECRET'],
    [{ WORKER_SECRET: ' padded ' }, 'WORKER_SECRET'],
    [{ WORKER_SECRET: 'bad\nsecret' }, 'WORKER_SECRET'],
    [{ WORKER_TYPE: 'deploy' }, 'WORKER_TYPE'],
    [{ WORKSPACE_ROOT: '/' }, 'WORKSPACE_ROOT'],
    [{ WORKSPACE_ROOT: '/tmp/bad\u0000' }, 'WORKSPACE_ROOT'],
    [{ GITHUB_APP_ID: 'abc' }, 'GITHUB_APP_ID'],
    [{ GITHUB_APP_ID: '0' }, 'GITHUB_APP_ID'],
    [{ GITHUB_APP_PRIVATE_KEY_PATH: '' }, 'GITHUB_APP_PRIVATE_KEY_PATH'],
    [{ WORKER_MAX_CONCURRENCY: '0' }, 'WORKER_MAX_CONCURRENCY'],
    [{ WORKER_MAX_CONCURRENCY: 'abc' }, 'WORKER_MAX_CONCURRENCY'],
    [{ HEARTBEAT_INTERVAL_MS: '-1' }, 'HEARTBEAT_INTERVAL_MS'],
    [{ LEASE_SECONDS: '0' }, 'LEASE_SECONDS'],
    [{ REQUEST_TIMEOUT_MS: '999999' }, 'REQUEST_TIMEOUT_MS'],
  ];

  for (const [override, field] of bad) {
    assert.throws(
      () => loadConfig({ ...BASE_ENV, ...override }),
      (error) => error instanceof ConfigError && error.message.includes(field),
      JSON.stringify({ override, field }),
    );
  }
});

test('validateBuildkitHost accepts rootless transports and rejects Docker socket forms', () => {
  assert.equal(validateBuildkitHost('unix:///run/buildkit/buildkitd.sock'), 'unix:///run/buildkit/buildkitd.sock');
  assert.equal(validateBuildkitHost('tcp://127.0.0.1:1234'), 'tcp://127.0.0.1:1234');
  for (const host of [
    '',
    'docker://',
    'unix:///var/run/docker.sock',
    'unix:///run/docker.sock',
    'tcp://docker.sock',
    'unix://relative.sock',
    'tcp://',
    'npipe:////./pipe/docker_engine',
    '/run/buildkit/buildkitd.sock',
    'unix:///run/buildkit/buildkitd.sock --debug',
  ]) {
    assert.throws(() => validateBuildkitHost(host), ConfigError, host);
  }
});
