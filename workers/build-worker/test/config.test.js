import test from 'node:test';
import assert from 'node:assert/strict';
import path from 'node:path';
import {
  DEFAULT_BUILDKIT_HOST,
  DEFAULT_WORKSPACE_ROOT,
  WORKER_VERSION,
  defaultRegistryScheme,
  loadConfig,
  validateBuildkitHost,
  validateRegistryHost,
} from '../src/config.js';
import { ConfigError } from '../src/errors.js';

const BASE_ENV = {
  CONTROL_PLANE_URL: 'https://deployflow.internal/',
  WORKER_ID: '0192f0c4-0000-4000-8000-000000000001',
  WORKER_SECRET: 'dfw_super_secret_value',
  GITHUB_APP_ID: '123456',
  GITHUB_APP_PRIVATE_KEY_PATH: '/run/secrets/github-app.pem',
  BUILDKIT_HOST: 'unix:///run/buildkit/buildkitd.sock',
  REGISTRY_HOST: 'registry.local:5000',
};

test('DF-034: GIT_PUBLIC_CLONE=true permits missing GitHub App credentials; default stays fail-closed', () => {
  const { GITHUB_APP_ID, GITHUB_APP_PRIVATE_KEY_PATH, ...withoutApp } = BASE_ENV;

  assert.throws(() => loadConfig(withoutApp), (error) => error instanceof ConfigError
    && error.message.includes('GITHUB_APP_ID is required.'));

  const config = loadConfig({ ...withoutApp, GIT_PUBLIC_CLONE: 'true' });
  assert.equal(config.gitPublicClone, true);
  assert.equal(config.githubAppId, '');

  assert.equal(loadConfig(BASE_ENV).gitPublicClone, false);
});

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
    gitPublicClone: false,
    buildkitHost: 'unix:///run/buildkit/buildkitd.sock',
    registryHost: 'registry.local:5000',
    registryPushHost: null,
    registryScheme: 'http',
    registryUsername: null,
    registryPassword: null,
    registryRepositoryPrefix: null,
    registryPushTimeoutMs: 600000,
    registryPushRetries: 3,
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
        'REGISTRY_HOST',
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

test('loadConfig parses registry credentials, scheme, prefix, timeout and retries', () => {
  const config = loadConfig({
    ...BASE_ENV,
    REGISTRY_HOST: 'ghcr.io',
    REGISTRY_USERNAME: 'deployflow-worker',
    REGISTRY_PASSWORD: 'registry-pw-value',
    REGISTRY_REPOSITORY_PREFIX: 'acme',
    REGISTRY_PUSH_TIMEOUT_MS: '123456',
    REGISTRY_PUSH_RETRIES: '5',
  });
  assert.equal(config.registryHost, 'ghcr.io');
  assert.equal(config.registryScheme, 'https');
  assert.equal(config.registryUsername, 'deployflow-worker');
  assert.equal(config.registryPassword, 'registry-pw-value');
  assert.equal(config.registryRepositoryPrefix, 'acme');
  assert.equal(config.registryPushTimeoutMs, 123456);
  assert.equal(config.registryPushRetries, 5);
});

test('registry scheme defaults: http for localhost/*.local/*.test/*.internal/private IPs (port never implies http), https otherwise; explicit wins', () => {
  assert.equal(defaultRegistryScheme('localhost:5000'), 'http');
  assert.equal(defaultRegistryScheme('localhost'), 'http');
  assert.equal(defaultRegistryScheme('registry.local:5000'), 'http');
  assert.equal(defaultRegistryScheme('myhost.local'), 'http');
  assert.equal(defaultRegistryScheme('svc.internal:5000'), 'http');
  assert.equal(defaultRegistryScheme('app.test'), 'http');
  assert.equal(defaultRegistryScheme('192.168.1.20:5000'), 'http');
  assert.equal(defaultRegistryScheme('registry.example.com:5000'), 'https');
  assert.equal(defaultRegistryScheme('ghcr.io'), 'https');
  assert.equal(defaultRegistryScheme('registry.example.com'), 'https');

  assert.equal(loadConfig({ ...BASE_ENV, REGISTRY_HOST: 'registry.local:5000', REGISTRY_SCHEME: 'https' }).registryScheme, 'https');
  assert.equal(loadConfig({ ...BASE_ENV, REGISTRY_HOST: 'ghcr.io', REGISTRY_SCHEME: 'http' }).registryScheme, 'http');
  assert.throws(
    () => loadConfig({ ...BASE_ENV, REGISTRY_SCHEME: 'ftp' }),
    (error) => error instanceof ConfigError && error.message.includes('REGISTRY_SCHEME'),
  );
});

test('loadConfig rejects registry username/password mismatch, bad prefix and bad numeric bounds', () => {
  const bad = [
    [{ REGISTRY_USERNAME: 'only-user' }, 'REGISTRY_USERNAME'],
    [{ REGISTRY_PASSWORD: 'only-password' }, 'REGISTRY_PASSWORD'],
    [{ REGISTRY_USERNAME: 'user name', REGISTRY_PASSWORD: 'pw' }, 'REGISTRY_USERNAME'],
    [{ REGISTRY_USERNAME: 'user', REGISTRY_PASSWORD: 'bad\npw' }, 'REGISTRY_PASSWORD'],
    [{ REGISTRY_REPOSITORY_PREFIX: 'ACME' }, 'REGISTRY_REPOSITORY_PREFIX'],
    [{ REGISTRY_REPOSITORY_PREFIX: '/acme' }, 'REGISTRY_REPOSITORY_PREFIX'],
    [{ REGISTRY_REPOSITORY_PREFIX: 'acme/' }, 'REGISTRY_REPOSITORY_PREFIX'],
    [{ REGISTRY_PUSH_TIMEOUT_MS: '0' }, 'REGISTRY_PUSH_TIMEOUT_MS'],
    [{ REGISTRY_PUSH_TIMEOUT_MS: '99999999' }, 'REGISTRY_PUSH_TIMEOUT_MS'],
    [{ REGISTRY_PUSH_TIMEOUT_MS: 'abc' }, 'REGISTRY_PUSH_TIMEOUT_MS'],
    [{ REGISTRY_PUSH_RETRIES: '-1' }, 'REGISTRY_PUSH_RETRIES'],
    [{ REGISTRY_PUSH_RETRIES: '99' }, 'REGISTRY_PUSH_RETRIES'],
  ];
  const secret = 'registry-pw-never-echo';
  for (const [override, field] of bad) {
    assert.throws(
      () => loadConfig({ ...BASE_ENV, ...override }),
      (error) => error instanceof ConfigError && error.message.includes(field) && !error.message.includes(secret),
      JSON.stringify({ override, field }),
    );
  }
  // A failing config that includes the registry password never echoes it.
  assert.throws(
    () => loadConfig({ ...BASE_ENV, REGISTRY_USERNAME: 'u', REGISTRY_PASSWORD: secret, REGISTRY_PUSH_RETRIES: '-1' }),
    (error) => error instanceof ConfigError && !error.message.includes(secret),
  );
});

test('validateRegistryHost accepts bare host[:port] and rejects scheme/path/credentials', () => {
  assert.equal(validateRegistryHost('registry.local:5000'), 'registry.local:5000');
  assert.equal(validateRegistryHost('ghcr.io'), 'ghcr.io');
  assert.equal(validateRegistryHost('LOCALHOST:5000'), 'localhost:5000');
  for (const host of [
    '',
    'https://registry.local:5000',
    'http://ghcr.io',
    'registry.local:5000/acme',
    'user:pass@registry.local:5000',
    'registry.local:5000?x=1',
    'registry local:5000',
    'registry.local:abc',
    'registry.local:0',
    'registry.local:70000',
    '-bad.example.com',
    'bad..example.com',
    'registry.local:',
    ':5000',
  ]) {
    assert.throws(() => validateRegistryHost(host), ConfigError, host);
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
