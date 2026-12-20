import test from 'node:test';
import assert from 'node:assert/strict';
import {
  REDACTED,
  createLogger,
  redactString,
  sanitizeFailureMessage,
  sanitizeValue,
  stripHostPaths,
} from '../src/logger.js';

test('redactString removes GitHub tokens, worker secrets, auth headers, basic blobs, and PEM keys', () => {
  const samples = [
    ['token ghs_0123456789abcdef0123456789abcdef0123 end', 'ghs_0123456789abcdef0123456789abcdef0123'],
    ['token ghu_abcdef0123456789 end', 'ghu_abcdef0123456789'],
    ['token ghp_abcdef0123456789 end', 'ghp_abcdef0123456789'],
    ['token github_pat_11ABCDEFG_abcdefghij end', 'github_pat_11ABCDEFG_abcdefghij'],
    ['worker dfw_0123456789abcdef end', 'dfw_0123456789abcdef'],
    ['Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.abc.def', 'eyJhbGciOiJIUzI1NiJ9.abc.def'],
    ['AUTHORIZATION: basic eC1hY2Nlc3MtdG9rZW46Z2hzX2FiYw==', 'eC1hY2Nlc3MtdG9rZW46Z2hzX2FiYw=='],
    ['AuthoriZation: basic eC1hY2Nlc3MtdG9rZW46Z2hzX2FiYw==', 'eC1hY2Nlc3MtdG9rZW46Z2hzX2FiYw=='],
    ['authorization: basic dXNlcjpwYXNz', 'dXNlcjpwYXNz'],
    ['https://x-access-token:ghs_abcdef123456@github.com/acme/api.git', 'ghs_abcdef123456'],
    ['header Bearer abc.def-ghi_jkl', 'abc.def-ghi_jkl'],
  ];

  for (const [input, secret] of samples) {
    const output = redactString(input);
    assert.ok(!output.includes(secret), `expected ${secret} removed from ${output}`);
    assert.ok(output.includes(REDACTED), output);
  }

  const pem = '-----BEGIN RSA PRIVATE KEY-----\nMIIEowIBAAKCAQEA...\n-----END RSA PRIVATE KEY-----';
  assert.equal(redactString(`key: ${pem} end`), `key: ${REDACTED} end`);

  const custom = redactString('value is custom-secret-123 and dfw_known_worker_secret', ['custom-secret-123', 'dfw_known_worker_secret']);
  assert.equal(custom, `value is ${REDACTED} and ${REDACTED}`);
});

test('sanitizeValue redacts sensitive object keys and errors without stack traces', () => {
  const error = new Error('boom ghs_0123456789abcdef0123456789abcdef0123');
  error.name = 'CustomError';
  error.code = 'SOME_CODE';

  const sanitized = sanitizeValue({
    token: 'anything',
    workerSecret: 'anything',
    password: 'p',
    authorization: 'Bearer x',
    signature: 'abc',
    private_key: 'pem',
    credential: 'x',
    nested: { message: error, list: [1, 'str ghs_aaaaaaaaaaaaaaaaaaaa'], fn: () => {} },
    undef: undefined,
  });

  assert.equal(sanitized.token, REDACTED);
  assert.equal(sanitized.workerSecret, REDACTED);
  assert.equal(sanitized.password, REDACTED);
  assert.equal(sanitized.authorization, REDACTED);
  assert.equal(sanitized.signature, REDACTED);
  assert.equal(sanitized.private_key, REDACTED);
  assert.equal(sanitized.credential, REDACTED);
  assert.equal('undef' in sanitized, false);
  assert.equal('fn' in sanitized.nested, false);
  assert.deepEqual(sanitized.nested.message, {
    name: 'CustomError',
    message: `boom ${REDACTED}`,
    code: 'SOME_CODE',
  });
  assert.equal('stack' in sanitized.nested.message, false);
  assert.equal(sanitized.nested.list[1], `str ${REDACTED}`);
});

test('createLogger writes JSON lines, redacts secrets and errors, and respects level', () => {
  const chunks = [];
  const stream = { write: (chunk) => chunks.push(chunk) };
  const logger = createLogger({
    stream,
    level: 'info',
    base: { service: 'build-worker', workerSecret: 'never' },
    secrets: ['dfw_worker_secret_123', 'custom-live-token'],
  });

  logger.debug('hidden', {});
  logger.info('hello', {
    token: 'ghs_0123456789abcdef0123456789abcdef0123',
    message: 'used custom-live-token and dfw_worker_secret_123',
    error: new Error('failed with ghs_0123456789abcdef0123456789abcdef0123'),
    authorization: 'Bearer abc.def',
  });
  logger.error('oops', new Error('bad dfw_worker_secret_123'));

  assert.equal(chunks.length, 2);
  for (const chunk of chunks) {
    assert.ok(chunk.endsWith('\n'));
    const parsed = JSON.parse(chunk);
    assert.equal(parsed.service, 'build-worker');
    assert.equal(parsed.workerSecret, REDACTED);
    const serialized = JSON.stringify(parsed);
    assert.ok(!serialized.includes('dfw_worker_secret_123'));
    assert.ok(!serialized.includes('custom-live-token'));
    assert.ok(!serialized.includes('ghs_0123456789'));
    assert.ok(!serialized.includes('Bearer abc.def'));
    assert.ok(!serialized.includes('stack'));
  }
  const info = JSON.parse(chunks[0]);
  assert.equal(info.level, 'info');
  assert.equal(info.msg, 'hello');
  assert.equal(info.token, REDACTED);
  assert.equal(info.authorization, REDACTED);
  assert.equal(info.error.name, 'Error');
  assert.ok(!info.error.message.includes('ghs_'));

  const childChunks = [];
  const child = logger.child({ job_id: 'job-1' });
  assert.equal(typeof child.info, 'function');
  assert.equal(childChunks.length, 0);
});

test('stripHostPaths relativizes workspace paths and collapses other absolute paths', () => {
  const workspace = '/var/lib/deployflow/workspaces/job-abc';
  assert.equal(stripHostPaths(`File not found: ${workspace}/docker/Dockerfile`, workspace), 'File not found: docker/Dockerfile');
  assert.equal(stripHostPaths(`failed at /etc/passwd`, workspace), 'failed at [path]');
  assert.equal(stripHostPaths('windows C:\\Users\\bob\\secret.txt here', workspace), 'windows [path] here');
});

test('sanitizeFailureMessage produces one safe line within 200 chars', () => {
  const message = sanitizeFailureMessage(
    `line one\nline two with ghs_0123456789abcdef0123456789abcdef0123 and /root/.ssh/id_rsa ${'y'.repeat(300)}`,
    { workspace: '/tmp/ws', secrets: ['dfw_secret'], maxLength: 200, fallback: 'Fallback.' },
  );
  assert.equal(message.length, 200);
  assert.ok(!message.includes('\n'));
  assert.ok(!message.includes('ghs_'));
  assert.ok(!message.includes('/root/.ssh'));
  assert.equal(sanitizeFailureMessage('', { fallback: 'Fallback.' }), 'Fallback.');
  assert.equal(sanitizeFailureMessage('   ', { fallback: 'Fallback.' }), 'Fallback.');
  assert.equal(sanitizeFailureMessage(undefined, { fallback: 'Fallback.' }), 'Fallback.');
});
