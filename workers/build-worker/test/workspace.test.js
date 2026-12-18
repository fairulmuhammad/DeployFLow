import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { createWorkspace, validateWorkspaceRoot } from '../src/workspace.js';

async function withTempRoot(fn) {
  const root = await fs.mkdtemp(path.join(os.tmpdir(), 'df-ws-test-'));
  try {
    return await fn(root);
  } finally {
    await fs.rm(root, { recursive: true, force: true });
  }
}

test('validateWorkspaceRoot rejects empty, control chars, and filesystem roots', () => {
  assert.throws(() => validateWorkspaceRoot(''));
  assert.throws(() => validateWorkspaceRoot('   '));
  assert.throws(() => validateWorkspaceRoot('/tmp/bad\u0000'));
  assert.throws(() => validateWorkspaceRoot(path.parse(path.resolve('.')).root));
});

test('createWorkspace creates a private temp dir and cleanup removes it', async () => {
  await withTempRoot(async (root) => {
    const workspace = await createWorkspace(root);
    assert.ok(workspace.path.startsWith(path.resolve(root)));
    const stat = await fs.stat(workspace.path);
    assert.equal(stat.isDirectory(), true);

    await fs.writeFile(path.join(workspace.path, 'Dockerfile'), 'FROM scratch\n');
    await fs.mkdir(path.join(workspace.path, 'nested'));
    await fs.writeFile(path.join(workspace.path, 'nested', 'file.txt'), 'x');

    await workspace.cleanup();
    await assert.rejects(() => fs.stat(workspace.path), (error) => error.code === 'ENOENT');

    // Cleanup is idempotent.
    await workspace.cleanup();
  });
});

test('createWorkspace cleanup is idempotent and resolves when directory is already gone', async () => {
  await withTempRoot(async (root) => {
    const workspace = await createWorkspace(root);
    await fs.rm(workspace.path, { recursive: true, force: true });
    await assert.doesNotReject(() => workspace.cleanup());
  });
});
