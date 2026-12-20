import test from 'node:test';
import assert from 'node:assert/strict';
import os from 'node:os';
import {
  loadConfig,
  validateDockerHost,
  validateRegistryHost,
  validateRegistryPullHost,
} from '../src/config.js';

const UUID = '0192f0c4-0000-4000-8000-000000000001';

function baseEnv(overrides = {}) {
  return {
    CONTROL_PLANE_URL: 'http://app:8000',
    WORKER_ID: UUID,
    WORKER_SECRET: 'dfw_test_secret_value',
    WORKER_TYPE: 'deploy',
    REGISTRY_HOST: 'registry:5000',
    ...overrides,
  };
}

test('valid minimal env loads with documented defaults', () => {
  const config = loadConfig(baseEnv());
  assert.equal(config.workerType, 'deploy');
  assert.equal(config.workerId, UUID);
  assert.equal(config.controlPlaneUrl, 'http://app:8000');
  assert.equal(config.dockerHost, 'unix:///run/docker.sock');
  assert.equal(config.deployEnvDir, os.tmpdir());
  assert.equal(config.registryHost, 'registry:5000');
  // No scheme is derived anymore (the daemon pulls); pull host defaults off.
  assert.equal(config.registryPullHost, null);
  assert.equal('registryScheme' in config, false);
  assert.equal(config.registryUsername, null);
  assert.equal(config.registryPassword, null);
  assert.equal(config.maxConcurrency, 1);
  assert.equal(config.heartbeatIntervalMs, 30_000);
  assert.equal(config.requestTimeoutMs, 15_000);
});

test('missing required values fail closed', () => {
  for (const key of ['CONTROL_PLANE_URL', 'WORKER_ID', 'WORKER_SECRET', 'REGISTRY_HOST']) {
    const env = baseEnv();
    delete env[key];
    assert.throws(() => loadConfig(env), new RegExp(key), `${key} must be required`);
  }
});

test('WORKER_TYPE defaults to deploy and rejects build', () => {
  const env = baseEnv();
  delete env.WORKER_TYPE;
  assert.equal(loadConfig(env).workerType, 'deploy');
  assert.throws(() => loadConfig(baseEnv({ WORKER_TYPE: 'build' })), /WORKER_TYPE/);
});

test('CONTROL_PLANE_URL with path, credentials, or query is rejected', () => {
  assert.throws(() => loadConfig(baseEnv({ CONTROL_PLANE_URL: 'http://app:8000/internal' })), /CONTROL_PLANE_URL/);
  assert.throws(() => loadConfig(baseEnv({ CONTROL_PLANE_URL: 'http://user:pass@app:8000' })), /CONTROL_PLANE_URL/);
  assert.throws(() => loadConfig(baseEnv({ CONTROL_PLANE_URL: 'http://app:8000?x=1' })), /CONTROL_PLANE_URL/);
  assert.throws(() => loadConfig(baseEnv({ CONTROL_PLANE_URL: 'ftp://app:8000' })), /CONTROL_PLANE_URL/);
});

test('WORKER_ID must be a UUID and secret errors never echo the secret', () => {
  assert.throws(() => loadConfig(baseEnv({ WORKER_ID: 'not-a-uuid' })), /WORKER_ID/);
  try {
    loadConfig(baseEnv({ WORKER_ID: 'nope' }));
    assert.fail('should throw');
  } catch (error) {
    assert.ok(!error.message.includes('dfw_test_secret_value'));
  }
});

test('DOCKER_HOST defaults and accepts unix/tcp only', () => {
  assert.equal(validateDockerHost('unix:///run/docker.sock'), 'unix:///run/docker.sock');
  assert.equal(validateDockerHost('unix:///var/run/custom.sock'), 'unix:///var/run/custom.sock');
  assert.equal(validateDockerHost('tcp://docker-host:2375'), 'tcp://docker-host:2375');
  assert.throws(() => validateDockerHost('unix://relative.sock'), /absolute/);
  assert.throws(() => validateDockerHost('ssh://host'), /unix:\/\//);
  assert.throws(() => validateDockerHost('tcp://host'), /host and port/);
  assert.throws(() => validateDockerHost('tcp://host:notaport'), /port/);
  assert.throws(() => validateDockerHost('tcp://host:99999'), /port/);
  assert.throws(() => validateDockerHost(''), /required/);
});

test('DOCKER_HOST invalid value fails loadConfig', () => {
  assert.throws(() => loadConfig(baseEnv({ DOCKER_HOST: 'npipe:////./pipe/docker' })), /DOCKER_HOST/);
});

test('DEPLOY_ENV_DIR defaults to tmpdir and rejects filesystem root', () => {
  const resolved = loadConfig(baseEnv({ DEPLOY_ENV_DIR: '/run/deployflow-env' })).deployEnvDir;
  if (process.platform === 'win32') {
    assert.ok(resolved.endsWith('run\\deployflow-env'), `got ${resolved}`);
  } else {
    assert.equal(resolved, '/run/deployflow-env');
  }
  assert.throws(() => loadConfig(baseEnv({ DEPLOY_ENV_DIR: '/' })), /DEPLOY_ENV_DIR|filesystem root/);
});

test('REGISTRY_PULL_HOST is optional, bare-host validated, and off by default', () => {
  assert.equal(loadConfig(baseEnv()).registryPullHost, null);
  assert.equal(loadConfig(baseEnv({ REGISTRY_PULL_HOST: 'localhost:5000' })).registryPullHost, 'localhost:5000');
  assert.equal(validateRegistryPullHost('LOCALHOST:5000'), 'localhost:5000');
  assert.throws(() => validateRegistryPullHost('http://localhost:5000'), /REGISTRY_PULL_HOST/);
  assert.throws(() => validateRegistryPullHost('localhost:5000/path'), /REGISTRY_PULL_HOST/);
  assert.throws(() => loadConfig(baseEnv({ REGISTRY_PULL_HOST: 'https://x' })), /REGISTRY_PULL_HOST/);
});

test('REGISTRY_HOST validation: bare host[:port] only', () => {
  assert.equal(validateRegistryHost('GHCR.IO'), 'ghcr.io');
  assert.equal(validateRegistryHost('registry:5000'), 'registry:5000');
  assert.throws(() => validateRegistryHost('https://ghcr.io'), /bare host/);
  assert.throws(() => validateRegistryHost('ghcr.io/path'), /bare host/);
  assert.throws(() => validateRegistryHost('user:pass@ghcr.io'), /bare host/);
  assert.throws(() => validateRegistryHost('ghcr.io:notaport'), /port/);
  assert.throws(() => validateRegistryHost(''), /required/);
});

test('registry credentials are both-or-neither and validated', () => {
  assert.throws(() => loadConfig(baseEnv({ REGISTRY_USERNAME: 'bot' })), /together/);
  assert.throws(() => loadConfig(baseEnv({ REGISTRY_PASSWORD: 'pw' })), /together/);
  const config = loadConfig(baseEnv({ REGISTRY_USERNAME: 'bot', REGISTRY_PASSWORD: 'pw' }));
  assert.equal(config.registryUsername, 'bot');
  assert.equal(config.registryPassword, 'pw');
});

test('numeric overrides are range-checked', () => {
  const config = loadConfig(baseEnv({
    WORKER_MAX_CONCURRENCY: '2',
    HEARTBEAT_INTERVAL_MS: '5000',
    REQUEST_TIMEOUT_MS: '3000',
  }));
  assert.equal(config.maxConcurrency, 2);
  assert.equal(config.heartbeatIntervalMs, 5000);
  assert.equal(config.requestTimeoutMs, 3000);
  assert.throws(() => loadConfig(baseEnv({ WORKER_MAX_CONCURRENCY: '0' })), /WORKER_MAX_CONCURRENCY/);
  assert.throws(() => loadConfig(baseEnv({ HEARTBEAT_INTERVAL_MS: 'abc' })), /HEARTBEAT_INTERVAL_MS/);
});

test('DF-025 traefik + retention defaults and overrides', () => {
  const config = loadConfig(baseEnv());
  assert.equal(config.traefikHost, 'traefik');
  assert.equal(config.traefikPort, 80);
  assert.equal(config.slotRetentionSeconds, 900);
  assert.ok(config.traefikDynamicDir.endsWith('traefik/dynamic') || config.traefikDynamicDir.endsWith('traefik\\dynamic'));

  const custom = loadConfig(baseEnv({
    TRAEFIK_HOST: 'edge-proxy',
    TRAEFIK_PORT: '8080',
    SLOT_RETENTION_SECONDS: '60',
    TRAEFIK_DYNAMIC_DIR: '/run/traefik-dynamic',
  }));
  assert.equal(custom.traefikHost, 'edge-proxy');
  assert.equal(custom.traefikPort, 8080);
  assert.equal(custom.slotRetentionSeconds, 60);
  assert.ok(custom.traefikDynamicDir.endsWith('traefik-dynamic'));

  assert.throws(() => loadConfig(baseEnv({ TRAEFIK_HOST: 'http://evil/x' })), /TRAEFIK_HOST/);
  assert.throws(() => loadConfig(baseEnv({ TRAEFIK_PORT: '0' })), /TRAEFIK_PORT/);
  assert.throws(() => loadConfig(baseEnv({ TRAEFIK_PORT: '99999' })), /TRAEFIK_PORT/);
  assert.throws(() => loadConfig(baseEnv({ SLOT_RETENTION_SECONDS: '-1' })), /SLOT_RETENTION_SECONDS/);
  assert.throws(() => loadConfig(baseEnv({ SLOT_RETENTION_SECONDS: '9999999' })), /SLOT_RETENTION_SECONDS/);
});
