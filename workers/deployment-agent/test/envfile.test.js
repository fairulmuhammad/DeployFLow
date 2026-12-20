import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { validateEnvValues, writeEnvFile } from '../src/envfile.js';

test('writeEnvFile writes sorted KEY=value lines with trailing newline', async () => {
  const handle = await writeEnvFile({ ZEBRA: 'z', APP_ENV: 'staging', DATABASE_URL: 'postgres://x' });
  try {
    const content = await fs.readFile(handle.path, 'utf8');
    assert.equal(content, 'APP_ENV=staging\nDATABASE_URL=postgres://x\nZEBRA=z\n');
    assert.ok(handle.path.endsWith(path.join('env')), 'file is named env inside the mkdtemp dir');
    assert.ok(handle.dir.includes('df-env-'), 'mkdtemp prefix df-env-');
  } finally {
    await handle.cleanup();
  }
  await assert.rejects(() => fs.stat(handle.path), /ENOENT/);
});

test('writeEnvFile file mode is 0600 (POSIX)', async () => {
  if (process.platform === 'win32') return; // Windows has no POSIX mode bits.
  const handle = await writeEnvFile({ APP_ENV: 'staging' });
  try {
    const stat = await fs.stat(handle.path);
    assert.equal(stat.mode & 0o777, 0o600);
  } finally {
    await handle.cleanup();
  }
});

test('writeEnvFile writes into the provided parent dir and handles empty env', async () => {
  const parent = await fs.mkdtemp(path.join(os.tmpdir(), 'df-env-parent-'));
  try {
    const handle = await writeEnvFile({}, { dir: parent });
    try {
      assert.ok(handle.dir.startsWith(parent));
      assert.equal(await fs.readFile(handle.path, 'utf8'), '');
    } finally {
      await handle.cleanup();
    }
  } finally {
    await fs.rm(parent, { recursive: true, force: true });
  }
});

test('M1: cleanup resets its memo on rejection so a retry re-attempts removal', async () => {
  let rmCalls = 0;
  const flakyRm = async (p, o) => {
    rmCalls += 1;
    if (rmCalls === 1) throw new Error('rm boom');
    return fs.rm(p, o);
  };
  const handle = await writeEnvFile({ APP_ENV: 'staging' }, { rm: flakyRm });
  await assert.rejects(() => handle.cleanup(), /rm boom/);
  // Second call must actually retry (not replay the rejected promise).
  await handle.cleanup();
  assert.equal(rmCalls, 2);
  await assert.rejects(() => fs.stat(handle.path), /ENOENT/);
  // And success stays memoized/idempotent afterwards.
  await handle.cleanup();
  assert.equal(rmCalls, 2);
});

test('cleanup is idempotent', async () => {
  const handle = await writeEnvFile({ APP_ENV: 'staging' });
  await handle.cleanup();
  await handle.cleanup();
  await assert.rejects(() => fs.stat(handle.dir), /ENOENT/);
});

test('invalid keys are rejected: lowercase, leading digit, dash, empty', async () => {
  for (const key of ['app_env', '1APP', 'APP-ENV', '', 'APP ENV']) {
    await assert.rejects(
      () => writeEnvFile({ [key]: 'x' }),
      (error) => error.code === 'CONTAINER_START_FAILED',
      `key ${JSON.stringify(key)} must be rejected`,
    );
  }
  assert.doesNotThrow(() => validateEnvValues({ _PRIVATE: 'x', A1: 'y' }));
});

test('values with newline or carriage return are rejected (injection guard)', async () => {
  await assert.rejects(() => writeEnvFile({ APP_ENV: 'a\nINJECTED=1' }), /newlines/);
  await assert.rejects(() => writeEnvFile({ APP_ENV: 'a\rb' }), /newlines/);
  // Values never appear in the rejection message.
  try {
    await writeEnvFile({ APP_ENV: 'super-secret\nvalue' });
    assert.fail('should throw');
  } catch (error) {
    assert.ok(!error.message.includes('super-secret'));
  }
});

test('non-string values are rejected', async () => {
  await assert.rejects(() => writeEnvFile({ PORT: 8080 }), /strings/);
  await assert.rejects(() => writeEnvFile(null), /invalid/);
});

test('values with = and spaces round-trip byte-for-byte', async () => {
  const handle = await writeEnvFile({ DATABASE_URL: 'postgres://u:p@h/db?x=1&y=2', GREETING: 'hello world' });
  try {
    const content = await fs.readFile(handle.path, 'utf8');
    assert.ok(content.includes('DATABASE_URL=postgres://u:p@h/db?x=1&y=2\n'));
    assert.ok(content.includes('GREETING=hello world\n'));
  } finally {
    await handle.cleanup();
  }
});
