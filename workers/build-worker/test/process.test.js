import test from 'node:test';
import assert from 'node:assert/strict';
import { minimalEnv, runCommand, sleep } from '../src/process.js';

test('runCommand passes arguments literally without a shell', async () => {
  const marker = '; touch pwned && echo "injected"';
  const result = await runCommand({
    file: process.execPath,
    args: ['-e', 'process.stdout.write(process.argv[1])', marker],
    timeoutMs: 5000,
  });
  assert.equal(result.exitCode, 0);
  assert.equal(result.stdout, marker);
  assert.equal(result.timedOut, false);
  assert.equal(result.aborted, false);
});

test('runCommand captures exit code, stderr, and bounded buffers', async () => {
  const failed = await runCommand({
    file: process.execPath,
    args: ['-e', 'process.stderr.write("err-out"); process.exit(7)'],
    timeoutMs: 5000,
  });
  assert.equal(failed.exitCode, 7);
  assert.equal(failed.stderr, 'err-out');
  assert.equal(failed.stdout, '');

  const bounded = await runCommand({
    file: process.execPath,
    args: ['-e', 'process.stdout.write("x".repeat(10000))'],
    timeoutMs: 5000,
    maxBufferBytes: 100,
  });
  assert.equal(bounded.exitCode, 0);
  assert.equal(bounded.stdout.length, 100);
  assert.equal(bounded.stdoutTruncated, true);
});

test('runCommand kills the process on timeout and on abort', async () => {
  const timedOut = await runCommand({
    file: process.execPath,
    args: ['-e', 'setInterval(() => {}, 1000)'],
    timeoutMs: 150,
    killGraceMs: 100,
  });
  assert.equal(timedOut.timedOut, true);
  assert.notEqual(timedOut.exitCode, 0);
  if (process.platform === 'win32') {
    // taskkill /F reports exit code 1 on Windows instead of a signal.
    assert.ok(timedOut.exitCode === 1 || timedOut.signal !== null);
  } else {
    assert.equal(timedOut.exitCode, null);
    assert.notEqual(timedOut.signal, null);
  }

  const controller = new AbortController();
  setTimeout(() => controller.abort(), 100);
  const aborted = await runCommand({
    file: process.execPath,
    args: ['-e', 'setInterval(() => {}, 1000)'],
    timeoutMs: 5000,
    signal: controller.signal,
    killGraceMs: 100,
  });
  assert.equal(aborted.aborted, true);
  assert.equal(aborted.timedOut, false);
  assert.notEqual(aborted.exitCode, 0);

  const alreadyAborted = await runCommand({
    file: process.execPath,
    args: ['-e', 'process.exit(0)'],
    signal: controller.signal,
  });
  assert.equal(alreadyAborted.aborted, true);
});

test('runCommand passes only the explicit env override to the child', async () => {
  process.env.DF_HOST_SECRET = 'host-secret-should-not-leak';
  try {
    const result = await runCommand({
      file: process.execPath,
      args: [
        '-e',
        'process.stdout.write(JSON.stringify({ value: process.env.DF_TEST_VALUE ?? null, leaked: process.env.DF_HOST_SECRET ?? null }))',
      ],
      env: { ...minimalEnv(), DF_TEST_VALUE: 'explicit-value' },
      timeoutMs: 5000,
    });
    assert.equal(result.exitCode, 0);
    assert.deepEqual(JSON.parse(result.stdout), { value: 'explicit-value', leaked: null });
  } finally {
    delete process.env.DF_HOST_SECRET;
  }
});

test('runCommand rejects invalid arguments', async () => {
  await assert.rejects(() => runCommand({ file: '' }), TypeError);
  await assert.rejects(() => runCommand({ file: process.execPath, args: [1] }), TypeError);
});

test('sleep resolves early when aborted', async () => {
  const started = Date.now();
  const controller = new AbortController();
  setTimeout(() => controller.abort(), 20);
  await sleep(5000, controller.signal);
  assert.ok(Date.now() - started < 1000);
  await sleep(0);
});
