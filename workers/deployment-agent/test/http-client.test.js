import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash, createHmac } from 'node:crypto';
import {
  LeaseLostError,
  WorkerClient,
  canonicalString,
  sha256Hex,
  signRequest,
} from '../src/http-client.js';

const WORKER_ID = '0192f0c4-0000-4000-8000-000000000001';
const WORKER_SECRET = 'dfw_test_secret_value';
const EMPTY_SHA256 = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

function fakeFetch(handler) {
  const calls = [];
  const fetchImpl = async (url, init) => {
    calls.push({ url, init });
    return handler(url, init);
  };
  fetchImpl.calls = calls;
  return fetchImpl;
}

function jsonResponse(status, body) {
  return {
    status,
    ok: status >= 200 && status < 300,
    headers: { get: () => null },
    text: async () => JSON.stringify(body),
    body: { cancel: async () => {} },
  };
}

test('canonical string matches the PHP WorkerRequestVerifier format (pinned vector)', () => {
  const pinned = [
    'POST',
    'internal/workers/heartbeat',
    '1762345678',
    '4b1c2f7e-1111-4222-8333-444455556666',
    '44136fa355b3678a1146ad16f7e8649e94fb4fc21fe77e8310c060f61caaff8a',
  ].join('\n');

  const canonical = canonicalString({
    method: 'post',
    path: '/internal/workers/heartbeat',
    timestamp: 1762345678,
    nonce: '4b1c2f7e-1111-4222-8333-444455556666',
    body: '{}',
  });

  assert.equal(canonical, pinned);
  assert.equal(sha256Hex('{}'), '44136fa355b3678a1146ad16f7e8649e94fb4fc21fe77e8310c060f61caaff8a');
  assert.equal(canonical.split('\n').length, 5, 'no trailing newline');
});

test('HMAC-SHA256 signing vector matches the PHP test vector', () => {
  const expectedSignature = createHmac('sha256', WORKER_SECRET)
    .update([
      'POST',
      'internal/workers/heartbeat',
      '1762345678',
      '4b1c2f7e-1111-4222-8333-444455556666',
      '44136fa355b3678a1146ad16f7e8649e94fb4fc21fe77e8310c060f61caaff8a',
    ].join('\n'), 'utf8')
    .digest('hex');
  assert.equal(expectedSignature, '8e26795916392d8b075baa256f1eb2448d5549b0c98bc8f480d63ad061e0075b');

  const signed = signRequest({
    method: 'POST',
    path: 'internal/workers/heartbeat',
    body: '{}',
    workerId: WORKER_ID,
    workerSecret: WORKER_SECRET,
    timestamp: '1762345678',
    nonce: '4b1c2f7e-1111-4222-8333-444455556666',
  });
  assert.equal(signed.signature, expectedSignature);
  assert.equal(signed.headers['X-Worker-Id'], WORKER_ID);
});

test('GET canonical string signs sha256 of the empty body', () => {
  assert.equal(sha256Hex(''), EMPTY_SHA256);
  const canonical = canonicalString({
    method: 'GET',
    path: 'internal/jobs/job-1/config',
    timestamp: '1762345678',
    nonce: 'nonce-1',
    body: '',
  });
  assert.equal(canonical.split('\n').at(-1), EMPTY_SHA256);
  const expected = createHmac('sha256', WORKER_SECRET).update(canonical, 'utf8').digest('hex');
  const signed = signRequest({
    method: 'GET',
    path: 'internal/jobs/job-1/config',
    body: '',
    workerId: WORKER_ID,
    workerSecret: WORKER_SECRET,
    timestamp: '1762345678',
    nonce: 'nonce-1',
  });
  assert.equal(signed.signature, expected);
});

test('getJobConfig sends a signed GET with no body and unwraps data', async () => {
  const configData = { env: { APP_ENV: 'staging' }, health: { port: 8080 }, container_port: 8080 };
  const fetchImpl = fakeFetch(async () => jsonResponse(200, { data: configData, meta: { request_id: 'r1' } }));
  const client = new WorkerClient({
    baseUrl: 'http://control-plane:8000',
    workerId: WORKER_ID,
    workerSecret: WORKER_SECRET,
    fetchImpl,
    now: () => 1_762_345_678_000,
    nonceFn: () => 'nonce-42',
  });

  const data = await client.getJobConfig('job-123');
  assert.deepEqual(data, configData);

  assert.equal(fetchImpl.calls.length, 1);
  const { url, init } = fetchImpl.calls[0];
  assert.equal(url, 'http://control-plane:8000/internal/jobs/job-123/config');
  assert.equal(init.method, 'GET');
  assert.equal(init.body, undefined, 'GET must not send a body');
  assert.equal(init.headers['Content-Type'], undefined);
  assert.equal(init.headers['X-Worker-Id'], WORKER_ID);
  assert.equal(init.headers['X-Worker-Timestamp'], '1762345678');
  assert.equal(init.headers['X-Worker-Nonce'], 'nonce-42');
  const expectedCanonical = [
    'GET',
    'internal/jobs/job-123/config',
    '1762345678',
    'nonce-42',
    EMPTY_SHA256,
  ].join('\n');
  const expectedSignature = createHmac('sha256', WORKER_SECRET).update(expectedCanonical, 'utf8').digest('hex');
  assert.equal(init.headers['X-Worker-Signature'], expectedSignature);
});

test('getJobConfig maps 409 LEASE_LOST to LeaseLostError', async () => {
  const fetchImpl = fakeFetch(async () => jsonResponse(409, {
    error: { code: 'LEASE_LOST', message: 'Lease lost.' },
    meta: { request_id: 'r2' },
  }));
  const client = new WorkerClient({
    baseUrl: 'http://control-plane:8000',
    workerId: WORKER_ID,
    workerSecret: WORKER_SECRET,
    fetchImpl,
  });
  await assert.rejects(() => client.getJobConfig('job-9'), (error) => {
    assert.ok(error instanceof LeaseLostError);
    assert.equal(error.code, 'LEASE_LOST');
    return true;
  });
});

test('claimJob posts deploy/rollback types with capacity', async () => {
  const fetchImpl = fakeFetch(async () => jsonResponse(200, { data: null, meta: { request_id: 'r3' } }));
  const client = new WorkerClient({
    baseUrl: 'http://control-plane:8000',
    workerId: WORKER_ID,
    workerSecret: WORKER_SECRET,
    fetchImpl,
  });
  await client.claimJob(['deploy', 'rollback'], 1);
  const { url, init } = fetchImpl.calls[0];
  assert.equal(url, 'http://control-plane:8000/internal/jobs/claim');
  assert.equal(init.method, 'POST');
  assert.deepEqual(JSON.parse(init.body), { types: ['deploy', 'rollback'], capacity: 1 });
  assert.equal(
    init.headers['X-Worker-Signature'],
    createHmac('sha256', WORKER_SECRET)
      .update(canonicalString({
        method: 'POST',
        path: 'internal/jobs/claim',
        timestamp: init.headers['X-Worker-Timestamp'],
        nonce: init.headers['X-Worker-Nonce'],
        body: init.body,
      }), 'utf8')
      .digest('hex'),
  );
});

test('empty-body hash constant matches node crypto', () => {
  assert.equal(createHash('sha256').update('', 'utf8').digest('hex'), EMPTY_SHA256);
});
