import test from 'node:test';
import assert from 'node:assert/strict';
import { createLogger } from '../src/logger.js';

function memoryStream() {
  return {
    chunks: [],
    write(chunk) { this.chunks.push(String(chunk)); },
    text() { return this.chunks.join(''); },
  };
}

test('L3: secretsFn values fetched after logger creation are redacted from later lines', () => {
  const stream = memoryStream();
  /** @type {Record<string, string>} */
  const fetched = {};
  const log = createLogger({
    stream,
    level: 'debug',
    secrets: ['static-secret'],
    secretsFn: () => [...Object.values(fetched)],
  });

  log.info('before fetch', { note: 'static-secret' });
  assert.ok(!stream.text().includes('static-secret'), 'static secret redacted from the start');

  // Simulate the config fetch landing AFTER the logger was created.
  fetched.DATABASE_URL = 'postgres://user:dyn4m1c-secret@db/app';

  stream.chunks.length = 0;
  log.info('after fetch', {
    note: 'connecting with postgres://user:dyn4m1c-secret@db/app done',
    error: 'failed for postgres://user:dyn4m1c-secret@db/app',
  });
  const line = stream.text();
  assert.ok(!line.includes('dyn4m1c-secret'), `dynamic secret must be redacted, got: ${line}`);
  assert.ok(line.includes('[REDACTED]'));
});

test('L3: child loggers inherit secretsFn', () => {
  const stream = memoryStream();
  const fetched = { TOKEN_LIKE: 'child-dyn-secret-value' };
  const log = createLogger({ stream, secretsFn: () => Object.values(fetched) });
  log.child({ job_id: 'j1' }).warn('child line', { detail: 'child-dyn-secret-value' });
  assert.ok(!stream.text().includes('child-dyn-secret-value'));
  assert.ok(stream.text().includes('j1'));
});

test('L3: a throwing secretsFn never breaks logging', () => {
  const stream = memoryStream();
  const log = createLogger({
    stream,
    secretsFn: () => { throw new Error('boom'); },
  });
  log.info('still works', {});
  assert.ok(stream.text().includes('still works'));
});
