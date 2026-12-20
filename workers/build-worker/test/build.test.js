import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { buildImage, validateBuildSpec, validateLimits } from '../src/build.js';
import { BuildError, CancelledError } from '../src/errors.js';

const LIMITS = { cpu: 2, memory_mb: 2048, disk_mb: 10240, timeout_seconds: 1200 };

function buildSpec(overrides = {}) {
  return {
    dockerfile_path: 'Dockerfile',
    context: '.',
    target: null,
    platforms: ['linux/amd64'],
    build_args: {},
    cache: null,
    ...overrides,
  };
}

async function withWorkspace(files, fn) {
  const root = await fs.mkdtemp(path.join(os.tmpdir(), 'df-build-test-'));
  try {
    for (const [rel, content] of Object.entries(files)) {
      const abs = path.join(root, rel);
      await fs.mkdir(path.dirname(abs), { recursive: true });
      if (content === null) {
        await fs.mkdir(abs, { recursive: true });
      } else {
        await fs.writeFile(abs, content);
      }
    }
    return await fn(root);
  } finally {
    await fs.rm(root, { recursive: true, force: true });
  }
}

function okRun(calls, overrides = {}) {
  const run = async (options) => {
    calls.push(options);
    return {
      exitCode: 0,
      signal: null,
      stdout: '',
      stderr: '',
      timedOut: false,
      aborted: false,
      ...overrides,
    };
  };
  return run;
}

function expectBuildError(code, messagePattern) {
  return (error) => {
    assert.ok(error instanceof BuildError, `expected BuildError, got ${error?.name}`);
    assert.equal(error.code, code);
    assert.equal(error.step, 'build');
    if (messagePattern) assert.match(error.message, messagePattern);
    return true;
  };
}

test('validateBuildSpec accepts the valid fixture and path edge case v1..2', () => {
  const spec = validateBuildSpec({
    build: buildSpec({
      dockerfile_path: 'docker/v1..2/Dockerfile',
      context: 'src/v1..2',
      build_args: { NODE_ENV: 'production' },
      cache: { enabled: true, scope: 'app-1' },
    }),
    limits: LIMITS,
  });
  assert.equal(spec.dockerfilePath, 'docker/v1..2/Dockerfile');
  assert.equal(spec.context, 'src/v1..2');
  assert.equal(spec.platform, 'linux/amd64');
  assert.deepEqual(spec.buildArgs, { NODE_ENV: 'production' });
  assert.deepEqual(spec.limits, { cpu: 2, memoryMb: 2048, diskMb: 10240, timeoutSeconds: 1200 });
});

test('validateBuildSpec rejects traversal, absolute, backslash, NUL/control, drive and tilde paths', () => {
  const badPaths = [
    '../Dockerfile',
    'docker/../../Dockerfile',
    '/etc/passwd',
    '..\\Dockerfile',
    'docker\\Dockerfile',
    'C:/Dockerfile',
    'C:\\Dockerfile',
    '~/Dockerfile',
    'Docker\u0000file',
    'Docker\nfile',
    'docker//Dockerfile',
    '',
  ];
  for (const bad of badPaths) {
    assert.throws(
      () => validateBuildSpec({ build: buildSpec({ dockerfile_path: bad }), limits: LIMITS }),
      expectBuildError('BUILD_FAILED'),
      `dockerfile_path=${JSON.stringify(bad)}`,
    );
    assert.throws(
      () => validateBuildSpec({ build: buildSpec({ context: bad }), limits: LIMITS }),
      expectBuildError('BUILD_FAILED'),
      `context=${JSON.stringify(bad)}`,
    );
  }

  // `.` context is allowed, `.` dockerfile is not.
  assert.equal(validateBuildSpec({ build: buildSpec({ context: '.' }), limits: LIMITS }).context, '.');
  assert.throws(
    () => validateBuildSpec({ build: buildSpec({ dockerfile_path: '.' }), limits: LIMITS }),
    expectBuildError('BUILD_FAILED'),
  );
});

test('validateBuildSpec rejects disallowed build args and values', () => {
  for (const args of [
    { 'BAD-NAME': 'x' },
    { '1BAD': 'x' },
    { DF_INTERNAL: 'x' },
    { DEPLOYFLOW_SECRET: 'x' },
    { GITHUB_TOKEN: 'x' },
    { AWS_ACCESS_KEY_ID: 'x' },
    { SECRET_KEY: 'x' },
    { API_TOKEN: 'x' },
    { DB_PASSWORD: 'x' },
    { MY_PRIVATE_KEY: 'x' },
    { NODE_ENV: 123 },
    { NODE_ENV: 'a\nb' },
    { NODE_ENV: 'a\u0000b' },
    { NODE_ENV: 'x'.repeat(1025) },
  ]) {
    assert.throws(
      () => validateBuildSpec({ build: buildSpec({ build_args: args }), limits: LIMITS }),
      expectBuildError('BUILD_FAILED'),
      JSON.stringify(args),
    );
  }
});

test('validateBuildSpec only allows linux/amd64 and validates limits', () => {
  for (const platforms of [['linux/arm64'], ['linux/amd64', 'linux/arm64'], [], 'linux/amd64']) {
    assert.throws(
      () => validateBuildSpec({ build: buildSpec({ platforms }), limits: LIMITS }),
      expectBuildError('BUILD_FAILED'),
      JSON.stringify(platforms),
    );
  }
  assert.throws(() => validateBuildSpec({ build: buildSpec({ target: 'a\nb' }), limits: LIMITS }), expectBuildError('BUILD_FAILED'));
  assert.throws(() => validateLimits({ ...LIMITS, cpu: 0 }), expectBuildError('BUILD_FAILED'));
  assert.throws(() => validateLimits({ ...LIMITS, cpu: 65 }), expectBuildError('BUILD_FAILED'));
  assert.throws(() => validateLimits({ ...LIMITS, memory_mb: 0 }), expectBuildError('BUILD_FAILED'));
  assert.throws(() => validateLimits({ ...LIMITS, disk_mb: -1 }), expectBuildError('BUILD_FAILED'));
  assert.throws(() => validateLimits({ ...LIMITS, timeout_seconds: 3601 }), expectBuildError('BUILD_FAILED'));
  assert.throws(() => validateLimits({ ...LIMITS, timeout_seconds: 0 }), expectBuildError('BUILD_FAILED'));
});

test('buildImage rejects missing Dockerfile with DOCKERFILE_MISSING without invoking buildctl', async () => {
  await withWorkspace({ 'README.md': 'hello' }, async (workspace) => {
    const calls = [];
    await assert.rejects(
      () => buildImage({
        workspace,
        spec: buildSpec(),
        limits: LIMITS,
        buildkitHost: 'unix:///run/buildkit/buildkitd.sock',
        run: okRun(calls),
      }),
      expectBuildError('DOCKERFILE_MISSING'),
    );
    assert.equal(calls.length, 0);
  });
});

test('buildImage rejects a Dockerfile that resolves outside the workspace via symlink', async (t) => {
  const root = await fs.mkdtemp(path.join(os.tmpdir(), 'df-build-symlink-'));
  const outside = await fs.mkdtemp(path.join(os.tmpdir(), 'df-build-outside-'));
  try {
    await fs.writeFile(path.join(outside, 'Dockerfile'), 'FROM scratch\n');
    const workspace = path.join(root, 'ws');
    await fs.mkdir(workspace);
    try {
      await fs.symlink(path.join(outside, 'Dockerfile'), path.join(workspace, 'Dockerfile'));
    } catch (error) {
      if (error.code === 'EPERM' || error.code === 'EACCES') {
        t.skip('symlinks require elevated privileges on this host');
        return;
      }
      throw error;
    }
    const calls = [];
    await assert.rejects(
      () => buildImage({
        workspace,
        spec: buildSpec(),
        limits: LIMITS,
        buildkitHost: 'unix:///run/buildkit/buildkitd.sock',
        run: okRun(calls),
      }),
      expectBuildError('BUILD_FAILED', /escapes/),
    );
    assert.equal(calls.length, 0);
  } finally {
    await fs.rm(root, { recursive: true, force: true });
    await fs.rm(outside, { recursive: true, force: true });
  }
});

test('buildImage builds the exact buildctl argv with sorted build args and OCI output', async () => {
  await withWorkspace({ 'Dockerfile': 'FROM scratch\n', 'src/index.js': 'x', '.dockerignore': 'node_modules\n' }, async (workspace) => {
    const calls = [];
    const result = await buildImage({
      workspace,
      spec: buildSpec({
        target: 'runtime',
        build_args: { ZED: 'last', ALPHA: 'first', NODE_ENV: 'production' },
      }),
      limits: { ...LIMITS, timeout_seconds: 12 },
      buildkitHost: 'unix:///run/buildkit/buildkitd.sock',
      run: okRun(calls),
      now: (() => {
        let t = 1000;
        return () => (t += 25);
      })(),
    });

    assert.equal(calls.length, 1);
    const call = calls[0];
    assert.equal(call.file, 'buildctl');
    assert.equal(call.cwd, path.resolve(workspace));
    assert.equal(call.timeoutMs, 12000);
    assert.equal(call.signal, undefined);

    const args = call.args;
    assert.deepEqual(args.slice(0, 3), ['--addr', 'unix:///run/buildkit/buildkitd.sock', 'build']);
    assert.ok(args.includes('--frontend'));
    assert.equal(args[args.indexOf('--frontend') + 1], 'dockerfile.v0');
    assert.equal(args[args.indexOf('--local') + 1], `context=${path.resolve(workspace)}`);
    const dockerfileLocalIdx = args.indexOf('--local', args.indexOf('--local') + 1);
    assert.equal(args[dockerfileLocalIdx + 1], `dockerfile=${path.resolve(workspace)}`);
    const filenameIndex = args.indexOf('filename=Dockerfile');
    assert.ok(filenameIndex > 0);
    assert.equal(args[filenameIndex - 1], '--opt');
    assert.ok(args.includes('platform=linux/amd64'));
    assert.ok(args.includes('target=runtime'));

    const buildArgOpts = args.filter((arg) => arg.startsWith('build-arg:'));
    assert.deepEqual(buildArgOpts, ['build-arg:ALPHA=first', 'build-arg:NODE_ENV=production', 'build-arg:ZED=last']);

    const outputIndex = args.indexOf('--output');
    assert.equal(outputIndex > 0, true);
    assert.equal(args[outputIndex + 1], `type=oci,dest=${path.join(path.resolve(workspace), 'image.oci.tar')}`);

    assert.equal(result.outputPath, path.join(path.resolve(workspace), 'image.oci.tar'));
    assert.equal(result.durationMs, 25);
    // DF-019: normalized spec returned (additive) for the push phase.
    assert.equal(result.spec.dockerfilePath, 'Dockerfile');
    assert.equal(result.spec.context, '.');
    assert.equal(result.spec.platform, 'linux/amd64');
    assert.equal(result.spec.target, 'runtime');
    assert.deepEqual(result.spec.buildArgs, { ZED: 'last', ALPHA: 'first', NODE_ENV: 'production' });

    // Minimal env: no worker/host credential variables.
    assert.equal(call.env.BUILDKIT_PROGRESS, 'plain');
    assert.equal(call.env.WORKER_SECRET, undefined);
    assert.equal(call.env.GITHUB_APP_PRIVATE_KEY, undefined);
    assert.equal(call.env.AWS_SECRET_ACCESS_KEY, undefined);
  });
});

test('buildImage passes subdirectory Dockerfile filename and context paths', async () => {
  await withWorkspace({ 'docker/Dockerfile.prod': 'FROM scratch\n', 'app/package.json': '{}' }, async (workspace) => {
    const calls = [];
    await buildImage({
      workspace,
      spec: buildSpec({ dockerfile_path: 'docker/Dockerfile.prod', context: 'app' }),
      limits: LIMITS,
      buildkitHost: 'tcp://127.0.0.1:1234',
      run: okRun(calls),
    });
    const args = calls[0].args;
    assert.equal(args[1], 'tcp://127.0.0.1:1234');
    assert.equal(args[args.indexOf('--local') + 1], `context=${path.join(path.resolve(workspace), 'app')}`);
    const secondLocal = args.indexOf('--local', args.indexOf('--local') + 1);
    assert.equal(args[secondLocal + 1], `dockerfile=${path.join(path.resolve(workspace), 'docker')}`);
    assert.ok(args.includes('filename=Dockerfile.prod'));
  });
});

test('buildImage maps timeout to BUILD_TIMEOUT and non-zero to BUILD_FAILED', async () => {
  await withWorkspace({ 'Dockerfile': 'FROM scratch\n' }, async (workspace) => {
    const timeoutRun = async () => ({
      exitCode: null, signal: 'SIGTERM', stdout: '', stderr: '', timedOut: true, aborted: false,
    });
    await assert.rejects(
      () => buildImage({
        workspace, spec: buildSpec(), limits: { ...LIMITS, timeout_seconds: 1 }, buildkitHost: 'unix:///run/buildkit/buildkitd.sock', run: timeoutRun,
      }),
      (error) => error instanceof BuildError && error.code === 'BUILD_TIMEOUT' && error.retriable === true,
    );

    const failedRun = async () => ({
      exitCode: 1, signal: null, stdout: '', stderr: 'error: failed to solve: process "/bin/sh -c false" did not complete successfully: exit code: 1', timedOut: false, aborted: false,
    });
    await assert.rejects(
      () => buildImage({
        workspace, spec: buildSpec(), limits: LIMITS, buildkitHost: 'unix:///run/buildkit/buildkitd.sock', run: failedRun,
      }),
      (error) => error instanceof BuildError && error.code === 'BUILD_FAILED' && error.retriable === false,
    );
  });
});

test('buildImage maps OOM signatures to BUILD_OOM and abort to CANCELLED', async () => {
  await withWorkspace({ 'Dockerfile': 'FROM scratch\n' }, async (workspace) => {
    const oomRun = async () => ({
      exitCode: 1, signal: null, stdout: '', stderr: 'runtime: out of memory', timedOut: false, aborted: false,
    });
    await assert.rejects(
      () => buildImage({
        workspace, spec: buildSpec(), limits: LIMITS, buildkitHost: 'unix:///run/buildkit/buildkitd.sock', run: oomRun,
      }),
      (error) => error instanceof BuildError && error.code === 'BUILD_OOM' && error.retriable === true,
    );

    const killedRun = async () => ({
      exitCode: null, signal: 'SIGKILL', stdout: '', stderr: '', timedOut: false, aborted: false,
    });
    await assert.rejects(
      () => buildImage({
        workspace, spec: buildSpec(), limits: LIMITS, buildkitHost: 'unix:///run/buildkit/buildkitd.sock', run: killedRun,
      }),
      (error) => error instanceof BuildError && error.code === 'BUILD_OOM',
    );

    const abortController = new AbortController();
    const abortRun = async (options) => {
      abortController.abort();
      return { exitCode: null, signal: null, stdout: '', stderr: '', timedOut: false, aborted: true };
    };
    await assert.rejects(
      () => buildImage({
        workspace, spec: buildSpec(), limits: LIMITS, buildkitHost: 'unix:///run/buildkit/buildkitd.sock', run: abortRun, signal: abortController.signal,
      }),
      (error) => error instanceof CancelledError && error.code === 'CANCELLED',
    );
  });
});

test('buildImage rejects Docker socket buildkit hosts before spawning', async () => {
  await withWorkspace({ 'Dockerfile': 'FROM scratch\n' }, async (workspace) => {
    for (const host of ['docker://', 'unix:///var/run/docker.sock', 'unix:///run/docker.sock', '']) {
      const calls = [];
      await assert.rejects(
        () => buildImage({
          workspace, spec: buildSpec(), limits: LIMITS, buildkitHost: host, run: okRun(calls),
        }),
        expectBuildError('BUILD_FAILED'),
        host,
      );
      assert.equal(calls.length, 0);
    }
  });
});
