import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import {
  DockerCliRuntime,
  FakeDockerRuntime,
  buildCreateArgs,
  environmentShortId,
  validateImageReference,
} from '../src/docker.js';
import { DeployError, CancelledError } from '../src/errors.js';

const HEX = 'a'.repeat(64);
const DIGEST = `sha256:${HEX}`;
const IMAGE = `registry:5000/acme/api@${DIGEST}`;

function createSpec(overrides = {}) {
  return {
    name: 'df-0192f0c4-blue',
    imageUri: IMAGE,
    network: 'df-env-0192f0c4',
    envFile: '/run/deployflow-env/df-env-x/env',
    labels: {
      'deployflow.managed': 'true',
      'deployflow.organization': 'org-1',
      'deployflow.environment': 'env-1',
      'deployflow.release': 'dep-1',
      'deployflow.slot': 'blue',
    },
    memoryMb: 512,
    cpus: 0.5,
    pids: 128,
    readOnlyRootfs: true,
    user: '1000:1000',
    restartPolicy: 'unless-stopped',
    ...overrides,
  };
}

// ---------- validateImageReference ----------

test('validateImageReference parses a digest-pinned ref', () => {
  const ref = validateImageReference(IMAGE, { digest: DIGEST, registryHost: 'registry:5000' });
  assert.equal(ref.host, 'registry:5000');
  assert.equal(ref.repository, 'acme/api');
  assert.equal(ref.digest, DIGEST);
  assert.equal(ref.imageUri, IMAGE);
});

test('validateImageReference rejects tag-only refs', () => {
  assert.throws(
    () => validateImageReference('registry:5000/acme/api:v1.2.3'),
    (error) => error instanceof DeployError && error.code === 'IMAGE_NOT_ALLOWED' && error.step === 'pull',
  );
  assert.throws(() => validateImageReference('registry:5000/acme/api'), /IMAGE_NOT_ALLOWED|pinned/);
});

test('validateImageReference rejects digest mismatch vs payload digest', () => {
  assert.throws(
    () => validateImageReference(IMAGE, { digest: `sha256:${'b'.repeat(64)}` }),
    (error) => error.code === 'IMAGE_NOT_ALLOWED',
  );
});

test('validateImageReference rejects host mismatch vs REGISTRY_HOST (case-insensitive ok)', () => {
  assert.throws(
    () => validateImageReference('evil.example.com/acme/api@' + DIGEST, { registryHost: 'registry:5000' }),
    (error) => error.code === 'IMAGE_NOT_ALLOWED',
  );
  const ref = validateImageReference(`REGISTRY:5000/acme/api@${DIGEST}`, { registryHost: 'Registry:5000' });
  assert.equal(ref.host, 'registry:5000');
});

test('validateImageReference rejects uppercase repository and bad digests', () => {
  assert.throws(() => validateImageReference(`registry:5000/Acme/API@${DIGEST}`), (e) => e.code === 'IMAGE_NOT_ALLOWED');
  assert.throws(() => validateImageReference('registry:5000/acme/api@sha256:xyz'), (e) => e.code === 'IMAGE_NOT_ALLOWED');
  assert.throws(() => validateImageReference('registry:5000/acme/api@sha256:' + 'A'.repeat(64)), (e) => e.code === 'IMAGE_NOT_ALLOWED');
  assert.throws(() => validateImageReference(''), (e) => e.code === 'IMAGE_NOT_ALLOWED');
  assert.throws(() => validateImageReference(undefined), (e) => e.code === 'IMAGE_NOT_ALLOWED');
});

// ---------- buildCreateArgs ----------

test('buildCreateArgs produces the §13 hardened create argv', () => {
  const args = buildCreateArgs(createSpec());
  assert.equal(args[0], 'create');
  const joined = args.join(' ');
  assert.ok(args.includes('--name'));
  assert.equal(args[args.indexOf('--name') + 1], 'df-0192f0c4-blue');
  assert.equal(args[args.indexOf('--network') + 1], 'df-env-0192f0c4');
  assert.equal(args[args.indexOf('--env-file') + 1], '/run/deployflow-env/df-env-x/env');
  assert.equal(args[args.indexOf('--memory') + 1], '512m');
  assert.equal(args[args.indexOf('--cpus') + 1], '0.5');
  assert.equal(args[args.indexOf('--pids-limit') + 1], '128');
  assert.equal(args[args.indexOf('--restart') + 1], 'unless-stopped');
  assert.equal(args[args.indexOf('--user') + 1], '1000:1000');
  assert.ok(args.includes('--read-only'));
  assert.ok(joined.includes('--cap-drop ALL'));
  assert.ok(joined.includes('--security-opt no-new-privileges'));
  assert.equal(args.at(-1), IMAGE, 'digest-pinned image ref is the last argv');
});

test('buildCreateArgs emits sorted managed labels and never publishes ports', () => {
  const args = buildCreateArgs(createSpec());
  const labelIdx = args.map((a, i) => (a === '--label' ? args[i + 1] : null)).filter(Boolean);
  assert.deepEqual(labelIdx, [
    'deployflow.environment=env-1',
    'deployflow.managed=true',
    'deployflow.organization=org-1',
    'deployflow.release=dep-1',
    'deployflow.slot=blue',
  ]);
  assert.ok(!args.includes('-p') && !args.includes('--publish'));
});

test('buildCreateArgs omits optional flags when unset and defaults restart policy', () => {
  const args = buildCreateArgs(createSpec({ readOnlyRootfs: false, user: undefined, restartPolicy: undefined }));
  assert.ok(!args.includes('--read-only'));
  assert.ok(!args.includes('--user'));
  assert.equal(args[args.indexOf('--restart') + 1], 'unless-stopped');
});

test('buildCreateArgs rejects tag-only image and missing env file', () => {
  assert.throws(
    () => buildCreateArgs(createSpec({ imageUri: 'registry:5000/acme/api:latest' })),
    (e) => e instanceof DeployError,
  );
  assert.throws(() => buildCreateArgs(createSpec({ envFile: '' })), (e) => e.code === 'CONTAINER_START_FAILED');
  assert.throws(() => buildCreateArgs(createSpec({ name: 'bad name with spaces' })), (e) => e.code === 'CONTAINER_START_FAILED');
});

// ---------- DockerCliRuntime with injected run ----------

function recordingRun(handler) {
  const calls = [];
  const run = async (options) => {
    calls.push(options);
    return handler(options, calls.length);
  };
  run.calls = calls;
  return run;
}

function okResult(stdout = '') {
  return { exitCode: 0, signal: null, stdout, stderr: '', timedOut: false, aborted: false };
}

test('DockerCliRuntime.pull runs docker pull by digest with DOCKER_HOST in child env only', async () => {
  const run = recordingRun(async () => okResult('Status: Downloaded'));
  const runtime = new DockerCliRuntime({ run, dockerHost: 'unix:///run/docker.sock', registryHost: 'registry:5000' });
  const result = await runtime.pull(IMAGE, { digest: DIGEST });
  assert.equal(result.imageUri, IMAGE);
  assert.equal(run.calls.length, 1);
  assert.equal(run.calls[0].file, 'docker');
  assert.deepEqual(run.calls[0].args, ['pull', IMAGE]);
  assert.equal(run.calls[0].env.DOCKER_HOST, 'unix:///run/docker.sock');
  assert.equal(run.calls[0].env.DOCKER_CONFIG, undefined);
  assert.equal(run.calls[0].timeoutMs, 600_000);
});

test('DockerCliRuntime.pull supplies credentials only via a temp DOCKER_CONFIG, removed afterwards', async () => {
  let capturedDir = null;
  let capturedConfig = null;
  const run = recordingRun(async (options) => {
    capturedDir = options.env.DOCKER_CONFIG;
    capturedConfig = await fs.readFile(`${capturedDir}/config.json`, 'utf8');
    return okResult('');
  });
  const runtime = new DockerCliRuntime({
    run,
    registryHost: 'registry:5000',
    registryUsername: 'bot',
    registryPassword: 's3cr3t-pw',
  });
  await runtime.pull(IMAGE, { digest: DIGEST });
  const args = run.calls[0].args;
  assert.ok(!args.join(' ').includes('s3cr3t-pw'), 'password must never be in argv');
  assert.ok(!args.join(' ').includes(Buffer.from('bot:s3cr3t-pw').toString('base64')));
  assert.ok(capturedDir, 'DOCKER_CONFIG dir captured');
  const parsed = JSON.parse(capturedConfig);
  assert.equal(parsed.auths['registry:5000'].auth, Buffer.from('bot:s3cr3t-pw').toString('base64'));
  await assert.rejects(() => fs.stat(capturedDir), /ENOENT/, 'docker config dir must be deleted in finally');
});

test('DockerCliRuntime.pull rejects tag refs before invoking docker', async () => {
  const run = recordingRun(async () => okResult('never'));
  const runtime = new DockerCliRuntime({ run, registryHost: 'registry:5000' });
  await assert.rejects(
    () => runtime.pull('registry:5000/acme/api:v1', { digest: DIGEST }),
    (e) => e.code === 'IMAGE_NOT_ALLOWED',
  );
  assert.equal(run.calls.length, 0);
});

test('DockerCliRuntime.pull maps non-zero exit (incl. auth-ish output) to IMAGE_PULL_FAILED retriable', async () => {
  const run = recordingRun(async () => ({
    exitCode: 1, signal: null, stdout: '', stderr: 'unauthorized: authentication required', timedOut: false, aborted: false,
  }));
  const runtime = new DockerCliRuntime({ run });
  await assert.rejects(() => runtime.pull(IMAGE, { digest: DIGEST }), (error) => {
    assert.ok(error instanceof DeployError);
    assert.equal(error.code, 'IMAGE_PULL_FAILED');
    assert.equal(error.step, 'pull');
    assert.equal(error.retriable, true);
    assert.ok(!error.message.includes('unauthorized'), 'raw output must not leak into the failure message');
    return true;
  });
});

test('DockerCliRuntime.pull maps timeout to IMAGE_PULL_FAILED', async () => {
  const run = recordingRun(async () => ({
    exitCode: null, signal: 'SIGTERM', stdout: '', stderr: '', timedOut: true, aborted: false,
  }));
  const runtime = new DockerCliRuntime({ run });
  await assert.rejects(
    () => runtime.pull(IMAGE, { digest: DIGEST }),
    (e) => e.code === 'IMAGE_PULL_FAILED' && e.step === 'pull' && e.retriable === true,
  );
});

test('DockerCliRuntime.pull honours a pre-aborted signal without invoking docker', async () => {
  const run = recordingRun(async () => okResult('never'));
  const runtime = new DockerCliRuntime({ run });
  const controller = new AbortController();
  controller.abort();
  await assert.rejects(
    () => runtime.pull(IMAGE, { signal: controller.signal, digest: DIGEST }),
    (e) => e instanceof CancelledError && e.code === 'CANCELLED',
  );
  assert.equal(run.calls.length, 0);
});

test('DockerCliRuntime.createContainer returns the id from stdout and uses §13 argv', async () => {
  const run = recordingRun(async () => okResult('abc123containerid\n'));
  const runtime = new DockerCliRuntime({ run });
  const id = await runtime.createContainer(createSpec());
  assert.equal(id, 'abc123containerid');
  assert.deepEqual(run.calls[0].args, buildCreateArgs(createSpec()));
  assert.equal(run.calls[0].file, 'docker');
});

test('DockerCliRuntime.createContainer rewrites the image ref to the pull host when aliased', async () => {
  const run = recordingRun(async () => okResult('abc123containerid\n'));
  const runtime = new DockerCliRuntime({ run, registryHost: 'registry:5000', pullHost: 'localhost:5000' });
  const spec = createSpec();
  await runtime.createContainer(spec);
  const args = run.calls[0].args;
  assert.equal(args[args.length - 1], `localhost:5000/acme/api@${DIGEST}`);
  // buildCreateArgs stays canonical (pure function, no alias knowledge).
  assert.equal(buildCreateArgs(spec).at(-1), IMAGE);
});

test('DockerCliRuntime.createContainer maps failure to CONTAINER_START_FAILED', async () => {
  const run = recordingRun(async () => ({
    exitCode: 1, signal: null, stdout: '', stderr: 'name conflict', timedOut: false, aborted: false,
  }));
  const runtime = new DockerCliRuntime({ run });
  await assert.rejects(
    () => runtime.createContainer(createSpec()),
    (e) => e.code === 'CONTAINER_START_FAILED' && e.step === 'deploy',
  );
});

test('DockerCliRuntime.inspectContainer parses IP from the container network and state', async () => {
  const payload = JSON.stringify([{
    NetworkSettings: { Networks: { 'df-env-0192f0c4': { IPAddress: '172.28.0.7' } } },
    State: { Status: 'running', Running: true },
  }]);
  const run = recordingRun(async () => okResult(payload));
  const runtime = new DockerCliRuntime({ run });
  const inspected = await runtime.inspectContainer('cid-1');
  assert.equal(inspected.ipAddress, '172.28.0.7');
  assert.equal(inspected.state, 'running');
  assert.equal(inspected.running, true);
  assert.deepEqual(run.calls[0].args, ['inspect', 'cid-1']);
});

test('DockerCliRuntime stop/remove argv', async () => {
  const run = recordingRun(async () => okResult('cid-1'));
  const runtime = new DockerCliRuntime({ run });
  await runtime.stopContainer('cid-1', 10);
  await runtime.removeContainer('cid-1', true);
  await runtime.removeContainer('cid-2', false);
  assert.deepEqual(run.calls[0].args, ['stop', '-t', '10', 'cid-1']);
  assert.deepEqual(run.calls[1].args, ['rm', '-f', 'cid-1']);
  assert.deepEqual(run.calls[2].args, ['rm', 'cid-2']);
});

test('DockerCliRuntime.ensureNetwork is idempotent and creates with labels when missing', async () => {
  // Existing network: inspect succeeds with matching labels -> no create.
  const runExisting = recordingRun(async () => okResult(JSON.stringify([{
    Labels: { 'deployflow.managed': 'true' },
  }])));
  const runtimeExisting = new DockerCliRuntime({ run: runExisting });
  const existing = await runtimeExisting.ensureNetwork('df-env-x', { 'deployflow.managed': 'true' });
  assert.deepEqual(existing, { name: 'df-env-x', created: false });
  assert.equal(runExisting.calls.length, 1);
  assert.deepEqual(runExisting.calls[0].args, ['network', 'inspect', 'df-env-x']);

  // Missing network: inspect fails -> create with labels.
  const runMissing = recordingRun(async (options, n) => (n === 1
    ? { exitCode: 1, signal: null, stdout: '', stderr: 'not found', timedOut: false, aborted: false }
    : okResult('netid')));
  const runtimeMissing = new DockerCliRuntime({ run: runMissing });
  const created = await runtimeMissing.ensureNetwork('df-env-x', {
    'deployflow.managed': 'true',
    'deployflow.environment': 'env-1',
  });
  assert.deepEqual(created, { name: 'df-env-x', created: true });
  assert.equal(runMissing.calls.length, 2);
  assert.deepEqual(runMissing.calls[1].args, [
    'network', 'create',
    '--label', 'deployflow.environment=env-1',
    '--label', 'deployflow.managed=true',
    'df-env-x',
  ]);
});

test('DockerCliRuntime constructor validates DOCKER_HOST and credential pairing', () => {
  assert.throws(() => new DockerCliRuntime({ dockerHost: 'ssh://host' }), /DOCKER_HOST/);
  assert.throws(() => new DockerCliRuntime({ registryUsername: 'bot' }), /together/);
});

// ---------- FakeDockerRuntime ----------

test('FakeDockerRuntime records calls and tracks containers', async () => {
  const fake = new FakeDockerRuntime({ ipAddress: '172.28.0.9' });
  await fake.pull(IMAGE, { digest: DIGEST });
  const id = await fake.createContainer(createSpec());
  await fake.startContainer(id);
  const inspected = await fake.inspectContainer(id);
  assert.equal(inspected.ipAddress, '172.28.0.9');
  assert.equal(inspected.running, true);
  await fake.stopContainer(id, 10);
  await fake.removeContainer(id, true);
  await fake.ensureNetwork('df-env-0192f0c4', { 'deployflow.managed': 'true' });

  assert.equal(fake.pullCalls.length, 1);
  assert.equal(fake.pullCalls[0].imageUri, IMAGE);
  assert.equal(fake.createCalls.length, 1);
  assert.equal(fake.createCalls[0].spec.name, 'df-0192f0c4-blue');
  assert.equal(fake.startCalls[0].id, id);
  assert.equal(fake.stopCalls[0].id, id);
  assert.equal(fake.stopCalls[0].timeoutSec, 10);
  assert.equal(fake.removeCalls[0].force, true);
  assert.equal(fake.networkCalls[0].name, 'df-env-0192f0c4');
  assert.equal(fake.containers.has(id), false, 'container removed from the fake store');
});

test('FakeDockerRuntime failure injection throws configured errors per op', async () => {
  const fake = new FakeDockerRuntime({ failures: { create: new DeployError('CONTAINER_START_FAILED', 'boom', { step: 'deploy' }) } });
  await assert.rejects(() => fake.createContainer(createSpec()), /boom/);
  const fake2 = new FakeDockerRuntime({ failures: { pull: 'unauthorized' } });
  await assert.rejects(() => fake2.pull(IMAGE, { digest: DIGEST }), /unauthorized/);
});

test('FakeDockerRuntime.pull still rejects tag-only refs like the CLI runtime', async () => {
  const fake = new FakeDockerRuntime();
  await assert.rejects(() => fake.pull('registry:5000/acme/api:v1'), (e) => e.code === 'IMAGE_NOT_ALLOWED');
});

// ---------- Reviewer hardening (DF-023 REQUEST CHANGES) ----------

test('H1: environmentShortId is sha256-derived; UUIDv7-prefix twins diverge', () => {
  const a = '0192f0c4-1111-4222-8333-444455556666';
  const b = '0192f0c4-9999-4888-8777-666655554444'; // same first 8 hex (timestamp)
  assert.equal(a.slice(0, 8), b.slice(0, 8));
  const expectedA = createHash('sha256').update(a, 'utf8').digest('hex').slice(0, 16);
  assert.equal(environmentShortId(a), expectedA);
  assert.match(environmentShortId(a), /^[0-9a-f]{16}$/);
  assert.notEqual(environmentShortId(a), environmentShortId(b));
});

test('M3: validateImageReference rejects leading-dash / malformed hosts', () => {
  assert.throws(
    () => validateImageReference(`-registry:5000/acme/api@${DIGEST}`),
    (e) => e.code === 'IMAGE_NOT_ALLOWED',
  );
  assert.throws(
    () => validateImageReference(`registry..example.com/acme/api@${DIGEST}`),
    (e) => e.code === 'IMAGE_NOT_ALLOWED',
  );
  assert.throws(
    () => validateImageReference(`registry:99999/acme/api@${DIGEST}`),
    (e) => e.code === 'IMAGE_NOT_ALLOWED',
  );
});

test('M3: buildCreateArgs rejects bad network, non-numeric user, unsafe restart policy', () => {
  assert.throws(() => buildCreateArgs(createSpec({ network: '-evil' })), (e) => e.code === 'CONTAINER_START_FAILED');
  assert.throws(() => buildCreateArgs(createSpec({ network: 'evil;rm' })), (e) => e.code === 'CONTAINER_START_FAILED');
  assert.throws(() => buildCreateArgs(createSpec({ user: 'root' })), (e) => e.code === 'CONTAINER_START_FAILED');
  assert.throws(() => buildCreateArgs(createSpec({ restartPolicy: 'always;rm' })), (e) => e.code === 'CONTAINER_START_FAILED');
  assert.doesNotThrow(() => buildCreateArgs(createSpec({ restartPolicy: 'on-failure:3' })));
});

test('M3: DockerCliRuntime.pull REQUIRES a matching digest option', async () => {
  const run = recordingRun(async () => okResult('never'));
  const runtime = new DockerCliRuntime({ run, registryHost: 'registry:5000' });
  await assert.rejects(() => runtime.pull(IMAGE), (e) => e.code === 'IMAGE_NOT_ALLOWED');
  await assert.rejects(
    () => runtime.pull(IMAGE, { digest: `sha256:${'b'.repeat(64)}` }),
    (e) => e.code === 'IMAGE_NOT_ALLOWED',
  );
  assert.equal(run.calls.length, 0);
});

test('M3: FakeDockerRuntime.pull enforces digest + registry allowlist like the CLI runtime', async () => {
  const fake = new FakeDockerRuntime({ registryHost: 'registry:5000' });
  await assert.rejects(() => fake.pull('registry:5000/acme/api:v1', { digest: DIGEST }), (e) => e.code === 'IMAGE_NOT_ALLOWED');
  await assert.rejects(() => fake.pull(`evil.example.com/acme/api@${DIGEST}`, { digest: DIGEST }), (e) => e.code === 'IMAGE_NOT_ALLOWED');
  await assert.rejects(() => fake.pull(IMAGE), (e) => e.code === 'IMAGE_NOT_ALLOWED');
  await assert.doesNotReject(() => fake.pull(IMAGE, { digest: DIGEST }));
});

test('L1: pull-host alias changes the pull ref + auth key only; canonical validation still enforced', async () => {
  let capturedConfig = null;
  const run = recordingRun(async (options) => {
    if (options.env.DOCKER_CONFIG) {
      capturedConfig = await fs.readFile(`${options.env.DOCKER_CONFIG}/config.json`, 'utf8');
    }
    return okResult('');
  });
  const runtime = new DockerCliRuntime({
    run,
    registryHost: 'registry:5000',
    pullHost: 'localhost:5000',
    registryUsername: 'bot',
    registryPassword: 's3cr3t-pw',
  });
  const result = await runtime.pull(IMAGE, { digest: DIGEST });
  assert.deepEqual(run.calls[0].args, ['pull', `localhost:5000/acme/api@${DIGEST}`]);
  assert.equal(result.imageUri, IMAGE, 'canonical ref returned unchanged');
  const parsed = JSON.parse(capturedConfig);
  assert.ok(parsed.auths['localhost:5000'], 'auth keyed by pull host');
  assert.equal(parsed.auths['registry:5000'], undefined);

  // Canonical allowlist still applies before any alias substitution.
  const callsBefore = run.calls.length;
  await assert.rejects(
    () => runtime.pull(`evil.example.com/acme/api@${DIGEST}`, { digest: DIGEST }),
    (e) => e.code === 'IMAGE_NOT_ALLOWED',
  );
  assert.equal(run.calls.length, callsBefore);
});

test('L2: pull docker-config dir is created under the configured envDir', async () => {
  const envDir = path.join(os.tmpdir(), `df-pull-envdir-${process.pid}`);
  await fs.mkdir(envDir, { recursive: true });
  let capturedDir = null;
  const run = recordingRun(async (options) => {
    capturedDir = options.env.DOCKER_CONFIG;
    return okResult('');
  });
  try {
    const runtime = new DockerCliRuntime({
      run,
      registryHost: 'registry:5000',
      envDir,
      registryUsername: 'bot',
      registryPassword: 'pw',
    });
    await runtime.pull(IMAGE, { digest: DIGEST });
    assert.ok(capturedDir.startsWith(envDir), `config dir ${capturedDir} under envDir ${envDir}`);
    await assert.rejects(() => fs.stat(capturedDir), /ENOENT/);
  } finally {
    await fs.rm(envDir, { recursive: true, force: true });
  }
});

test('H1: CLI ensureNetwork hard-fails when existing network labels mismatch', async () => {
  const run = recordingRun(async () => okResult(JSON.stringify([{
    Labels: { 'deployflow.managed': 'true', 'deployflow.organization': 'other-org' },
  }])));
  const runtime = new DockerCliRuntime({ run });
  await assert.rejects(
    () => runtime.ensureNetwork('df-env-x', {
      'deployflow.managed': 'true',
      'deployflow.organization': 'my-org',
      'deployflow.environment': 'env-1',
    }),
    (e) => e.code === 'CONTAINER_START_FAILED' && e.step === 'deploy',
  );
  assert.equal(run.calls.length, 1, 'no network create attempted after mismatch');
});

test('H1: FakeDockerRuntime stores network labels and verifies on re-ensure', async () => {
  const fake = new FakeDockerRuntime();
  const first = await fake.ensureNetwork('df-env-x', { 'deployflow.managed': 'true', 'deployflow.organization': 'org-1' });
  assert.equal(first.created, true);
  const again = await fake.ensureNetwork('df-env-x', { 'deployflow.managed': 'true', 'deployflow.organization': 'org-1' });
  assert.equal(again.created, false);
  await assert.rejects(
    () => fake.ensureNetwork('df-env-x', { 'deployflow.managed': 'true', 'deployflow.organization': 'org-2' }),
    (e) => e.code === 'CONTAINER_START_FAILED',
  );
  fake.seedNetwork('df-env-foreign', { 'deployflow.managed': 'true', 'deployflow.organization': 'foreign' });
  await assert.rejects(
    () => fake.ensureNetwork('df-env-foreign', { 'deployflow.managed': 'true', 'deployflow.organization': 'org-1' }),
    (e) => e.code === 'CONTAINER_START_FAILED',
  );
});

test('M2: CLI inspectContainer selects the requested network IP only', async () => {
  const payload = JSON.stringify([{
    NetworkSettings: {
      Networks: {
        'df-env-x': { IPAddress: '172.28.0.11' },
        other: { IPAddress: '172.28.0.22' },
      },
    },
    State: { Status: 'running', Running: true },
  }]);
  const run = recordingRun(async () => okResult(payload));
  const runtime = new DockerCliRuntime({ run });
  assert.equal((await runtime.inspectContainer('cid', { network: 'df-env-x' })).ipAddress, '172.28.0.11');
  assert.equal((await runtime.inspectContainer('cid', { network: 'missing' })).ipAddress, null);
  assert.equal((await runtime.inspectContainer('cid')).ipAddress, '172.28.0.11', 'no network param -> first non-empty');
});

test('H2: CLI inspectByName normalizes labels/image and returns null when absent', async () => {
  const payload = JSON.stringify([{
    Id: 'cid-9',
    Name: '/df-0192f0c4-blue',
    Config: { Image: IMAGE, Labels: { 'deployflow.managed': 'true', 'deployflow.slot': 'blue' } },
    NetworkSettings: { Networks: {} },
    State: { Status: 'created', Running: false },
  }]);
  const run = recordingRun(async () => okResult(payload));
  const runtime = new DockerCliRuntime({ run });
  const info = await runtime.inspectByName('df-0192f0c4-blue');
  assert.equal(info.id, 'cid-9');
  assert.equal(info.name, 'df-0192f0c4-blue');
  assert.equal(info.image, IMAGE);
  assert.equal(info.labels['deployflow.slot'], 'blue');
  assert.equal(info.running, false);

  const runMissing = recordingRun(async () => ({
    exitCode: 1, signal: null, stdout: '', stderr: 'No such container', timedOut: false, aborted: false,
  }));
  assert.equal(await new DockerCliRuntime({ run: runMissing }).inspectByName('nope'), null);
});

test('H2: FakeDockerRuntime enforces container-name uniqueness on create', async () => {
  const fake = new FakeDockerRuntime();
  await fake.createContainer(createSpec());
  await assert.rejects(
    () => fake.createContainer(createSpec()),
    (e) => e.code === 'CONTAINER_START_FAILED',
  );
  const byName = await fake.inspectByName('df-0192f0c4-blue');
  assert.ok(byName && byName.id.startsWith('fake-'));
  assert.equal(await fake.inspectByName('df-other'), null);
});
