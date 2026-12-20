import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash, createHmac } from 'node:crypto';
import {
  AuthError,
  HttpError,
  LeaseLostError,
  StateConflictError,
  WORKER_HEADERS,
  WorkerClient,
  canonicalString,
  normalizeCanonicalPath,
  sha256Hex,
  signRequest,
} from '../src/http-client.js';

const WORKER_ID = '0192f0c4-0000-4000-8000-000000000001';
const WORKER_SECRET = 'dfw_test_secret_value';

function fakeFetch(handler) {
  const calls = [];
  const fetchImpl = async (url, init) => {
    calls.push({ url, init });
    return handler(url, init);
  };
  fetchImpl.calls = calls;
  return fetchImpl;
}

test('canonical string matches the PHP WorkerRequestVerifier format', () => {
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
  assert.ok(!canonical.endsWith('\n'));
});

test('HMAC-SHA256 signing vector matches the PHP test vector', () => {
  // Value computed independently with PHP hash_hmac('sha256', $canonical, 'dfw_test_secret_value').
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

  assert.equal(signed.canonical, [
    'POST',
    'internal/workers/heartbeat',
    '1762345678',
    '4b1c2f7e-1111-4222-8333-444455556666',
    '44136fa355b3678a1146ad16f7e8649e94fb4fc21fe77e8310c060f61caaff8a',
  ].join('\n'));
  assert.equal(signed.signature, expectedSignature);
  assert.deepEqual(signed.headers, {
    [WORKER_HEADERS.id]: WORKER_ID,
    [WORKER_HEADERS.timestamp]: '1762345678',
    [WORKER_HEADERS.nonce]: '4b1c2f7e-1111-4222-8333-444455556666',
    [WORKER_HEADERS.signature]: expectedSignature,
  });
});

test('empty raw body hashes as SHA256("")', () => {
  assert.equal(sha256Hex(''), 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855');
  assert.equal(sha256Hex(Buffer.alloc(0)), 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855');
  assert.equal(sha256Hex(undefined), 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855');
});

test('path normalization rejects query, fragment, traversal, empty segments, backslash', () => {
  assert.equal(normalizeCanonicalPath('/internal/jobs/claim'), 'internal/jobs/claim');
  assert.equal(normalizeCanonicalPath('internal/jobs/claim'), 'internal/jobs/claim');
  for (const bad of ['', '/', 'internal/jobs?x=1', 'internal/jobs#x', 'internal/../x', 'internal//x', 'internal\\x', 'internal/jobs x']) {
    assert.throws(() => normalizeCanonicalPath(bad), TypeError, bad);
  }
});

test('WorkerClient signs the exact JSON bytes and sends required headers', async () => {
  const fixedNow = () => 1762345678000;
  const fetchImpl = fakeFetch(async () => new Response(JSON.stringify({
    data: { lease_expires_at: '2026-11-05T12:01:30Z', cancel_requested: false, cancel_deadline: null },
    meta: { request_id: 'req-1' },
  }), { status: 200, headers: { 'content-type': 'application/json' } }));

  const client = new WorkerClient({
    baseUrl: 'https://deployflow.internal',
    workerId: WORKER_ID,
    workerSecret: WORKER_SECRET,
    fetchImpl,
    now: fixedNow,
    nonceFn: () => '4b1c2f7e-1111-4222-8333-444455556666',
    timeoutMs: 1000,
  });

  const data = await client.heartbeatJob('job-1', 'lease-1', { step: 'build', percent: 30 });

  assert.deepEqual(data, {
    lease_expires_at: '2026-11-05T12:01:30Z',
    cancel_requested: false,
    cancel_deadline: null,
  });
  assert.equal(fetchImpl.calls.length, 1);
  const { url, init } = fetchImpl.calls[0];
  assert.equal(url, 'https://deployflow.internal/internal/jobs/job-1/heartbeat');
  assert.equal(init.method, 'POST');
  assert.equal(init.redirect, 'manual');
  const body = JSON.parse(init.body);
  assert.deepEqual(body, {
    lease_token: 'lease-1',
    progress: { step: 'build', percent: 30 },
  });

  const headers = init.headers;
  assert.equal(headers['Content-Type'], 'application/json');
  assert.equal(headers[WORKER_HEADERS.id], WORKER_ID);
  assert.equal(headers[WORKER_HEADERS.timestamp], '1762345678');
  assert.equal(headers[WORKER_HEADERS.nonce], '4b1c2f7e-1111-4222-8333-444455556666');

  const expectedCanonical = [
    'POST',
    'internal/jobs/job-1/heartbeat',
    '1762345678',
    '4b1c2f7e-1111-4222-8333-444455556666',
    createHash('sha256').update(init.body, 'utf8').digest('hex'),
  ].join('\n');
  const expectedSig = createHmac('sha256', WORKER_SECRET).update(expectedCanonical, 'utf8').digest('hex');
  assert.equal(headers[WORKER_HEADERS.signature], expectedSig);
  assert.ok(!init.body.includes(WORKER_SECRET));
});

test('WorkerClient returns null for 204 claim and unwraps data for 200', async () => {
  let response = new Response(null, { status: 204 });
  const fetchImpl = fakeFetch(async () => response);
  const client = new WorkerClient({
    baseUrl: 'https://deployflow.internal',
    workerId: WORKER_ID,
    workerSecret: WORKER_SECRET,
    fetchImpl,
    now: () => 1762345678000,
  });

  assert.equal(await client.claimJob(['build'], 1), null);
  assert.equal(fetchImpl.calls[0].url, 'https://deployflow.internal/internal/jobs/claim');
  assert.deepEqual(JSON.parse(fetchImpl.calls[0].init.body), { types: ['build'], capacity: 1 });

  response = new Response(JSON.stringify({ data: { job_id: 'j1', job_type: 'build' }, meta: { request_id: 'r' } }), { status: 200 });
  assert.deepEqual(await client.claimJob(['build'], 1), { job_id: 'j1', job_type: 'build' });
});

test('WorkerClient maps 409 LEASE_LOST, 409 STATE_CONFLICT, 401 and other errors', async () => {
  const makeClient = (status, body) => new WorkerClient({
    baseUrl: 'https://deployflow.internal',
    workerId: WORKER_ID,
    workerSecret: WORKER_SECRET,
    now: () => 1762345678000,
    fetchImpl: fakeFetch(async () => new Response(body === '' ? null : JSON.stringify(body), { status })),
  });

  await assert.rejects(
    () => makeClient(409, { error: { code: 'LEASE_LOST', message: 'Lease lost.' }, meta: { request_id: 'r1' } }).startJob('j1', 'l1'),
    (error) => error instanceof LeaseLostError && error.status === 409 && error.code === 'LEASE_LOST' && error.requestId === 'r1',
  );

  await assert.rejects(
    () => makeClient(409, { error: { code: 'STATE_CONFLICT', message: 'Out of order.' }, meta: { request_id: 'r2' } }).reportStep('j1', {}),
    (error) => error instanceof StateConflictError && error.code === 'STATE_CONFLICT' && error.requestId === 'r2',
  );

  await assert.rejects(
    () => makeClient(401, { error: { code: 'WORKER_UNAUTHORIZED', message: 'Unauthorized.' }, meta: { request_id: 'r3' } }).workerHeartbeat({}),
    (error) => error instanceof AuthError && error.status === 401 && error.code === 'WORKER_UNAUTHORIZED',
  );

  await assert.rejects(
    () => makeClient(422, { error: { code: 'VALIDATION_ERROR', message: 'Bad payload.' }, meta: { request_id: 'r4' } }).failJob('j1', {}),
    (error) => error instanceof HttpError && !(error instanceof LeaseLostError) && error.status === 422
      && error.code === 'VALIDATION_ERROR' && error.requestId === 'r4',
  );

  await assert.rejects(
    () => makeClient(500, { error: { code: 'INTERNAL_ERROR', message: `boom ${WORKER_SECRET}` } }).failJob('j1', {}),
    (error) => error instanceof HttpError && !error.message.includes(WORKER_SECRET) && error.message.includes('[REDACTED]'),
  );

  // Non-JSON error body is never echoed.
  await assert.rejects(
    () => makeClient(502, '').claimJob(['build'], 1),
    (error) => error instanceof HttpError && error.code === 'HTTP_502' && error.message === 'Control plane request failed.',
  );
});

test('WorkerClient encodes job ids and sends start/step/fail payload shapes', async () => {
  const fetchImpl = fakeFetch(async () => new Response(JSON.stringify({ data: { ok: true }, meta: {} }), { status: 200 }));
  const client = new WorkerClient({
    baseUrl: 'https://deployflow.internal/',
    workerId: WORKER_ID,
    workerSecret: WORKER_SECRET,
    fetchImpl,
    now: () => 1762345678000,
  });

  await client.startJob('0192f100-0001-4001-8001-000000000001', 'lease-token');
  assert.equal(fetchImpl.calls[0].url, 'https://deployflow.internal/internal/jobs/0192f100-0001-4001-8001-000000000001/start');
  assert.deepEqual(JSON.parse(fetchImpl.calls[0].init.body), { lease_token: 'lease-token' });

  await client.reportStep('job-1', {
    lease_token: 'l', step: 'clone', status: 'running', attempt: 1, error_code: null, metadata: {},
  });
  assert.equal(fetchImpl.calls[1].url, 'https://deployflow.internal/internal/jobs/job-1/step');

  await client.failJob('job-1', {
    lease_token: 'l', code: 'INTERNAL_ERROR', message: 'Failed.', step: 'build', retriable: false,
  });
  assert.equal(fetchImpl.calls[2].url, 'https://deployflow.internal/internal/jobs/job-1/fail');

  const completePayload = {
    lease_token: 'l',
    image_uri: 'registry.local:5000/acme/api@sha256:' + 'a'.repeat(64),
    image_digest: 'sha256:' + 'a'.repeat(64),
    manifest_sha256: 'sha256:' + 'b'.repeat(64),
    steps: [
      { name: 'clone', status: 'succeeded' },
      { name: 'build', status: 'succeeded' },
      { name: 'push', status: 'succeeded' },
    ],
  };
  await client.completeJob('job-1', completePayload);
  assert.equal(fetchImpl.calls[3].url, 'https://deployflow.internal/internal/jobs/job-1/complete');
  assert.equal(fetchImpl.calls[3].init.method, 'POST');
  assert.deepEqual(JSON.parse(fetchImpl.calls[3].init.body), completePayload);
});

test('WorkerClient uploadLog posts the log chunk shape and maps 409 conflicts generically', async () => {
  const payload = {
    lease_token: 'lease-1',
    sequence: 3,
    step: 'build',
    stream: 'stderr',
    content: 'some logs\n',
    truncated: false,
  };
  const fetchImpl = fakeFetch(async () => new Response(JSON.stringify({ data: null, meta: {} }), { status: 200 }));
  const client = new WorkerClient({
    baseUrl: 'https://deployflow.internal',
    workerId: WORKER_ID,
    workerSecret: WORKER_SECRET,
    fetchImpl,
    now: () => 1762345678000,
  });

  await client.uploadLog('job-1', payload);
  assert.equal(fetchImpl.calls.length, 1);
  assert.equal(fetchImpl.calls[0].url, 'https://deployflow.internal/internal/jobs/job-1/logs');
  assert.equal(fetchImpl.calls[0].init.method, 'POST');
  assert.deepEqual(JSON.parse(fetchImpl.calls[0].init.body), payload);

  const conflictClient = new WorkerClient({
    baseUrl: 'https://deployflow.internal',
    workerId: WORKER_ID,
    workerSecret: WORKER_SECRET,
    fetchImpl: fakeFetch(async () => new Response(
      JSON.stringify({ error: { code: 'LOG_SEQUENCE_CONFLICT', message: 'Sequence conflict.' }, meta: {} }),
      { status: 409 },
    )),
  });
  await assert.rejects(
    () => conflictClient.uploadLog('job-1', payload),
    (error) => error instanceof HttpError && !(error instanceof LeaseLostError)
      && error.status === 409 && error.code === 'LOG_SEQUENCE_CONFLICT',
  );

  const leaseClient = new WorkerClient({
    baseUrl: 'https://deployflow.internal',
    workerId: WORKER_ID,
    workerSecret: WORKER_SECRET,
    fetchImpl: fakeFetch(async () => new Response(
      JSON.stringify({ error: { code: 'LEASE_LOST', message: 'Lease lost.' }, meta: {} }),
      { status: 409 },
    )),
  });
  await assert.rejects(
    () => leaseClient.uploadLog('job-1', payload),
    (error) => error instanceof LeaseLostError && error.code === 'LEASE_LOST',
  );
});

test('WorkerClient parses Retry-After (delta-seconds and HTTP-date) into retryAfterMs', async () => {
  const makeClient = (headers, now = () => 1762345678000) => new WorkerClient({
    baseUrl: 'https://deployflow.internal',
    workerId: WORKER_ID,
    workerSecret: WORKER_SECRET,
    now,
    fetchImpl: fakeFetch(async () => new Response(
      JSON.stringify({ error: { code: 'HTTP_429', message: 'Too many requests.' }, meta: {} }),
      { status: 429, headers },
    )),
  });

  await assert.rejects(
    () => makeClient({ 'Retry-After': '2' }).claimJob(['build'], 1),
    (error) => error instanceof HttpError && error.status === 429 && error.retryAfterMs === 2000,
  );

  const dateClient = makeClient({ 'Retry-After': new Date(1762345678000 + 3000).toUTCString() });
  await assert.rejects(
    () => dateClient.claimJob(['build'], 1),
    (error) => error instanceof HttpError && error.retryAfterMs === 3000,
  );

  await assert.rejects(
    () => makeClient({ 'Retry-After': 'not-a-date' }).claimJob(['build'], 1),
    (error) => error instanceof HttpError && error.retryAfterMs === null,
  );

  await assert.rejects(
    () => makeClient({}).claimJob(['build'], 1),
    (error) => error instanceof HttpError && error.retryAfterMs === null,
  );
});

test('WorkerClient request timeout and redirect refusal are sanitized', async () => {
  const hangingFetch = fetchImplNoop();
  function fetchImplNoop() {
    return async (_url, init) => new Promise((_resolve, reject) => {
      init.signal.addEventListener('abort', () => reject(new Error('aborted')), { once: true });
    });
  }
  const client = new WorkerClient({
    baseUrl: 'https://deployflow.internal',
    workerId: WORKER_ID,
    workerSecret: WORKER_SECRET,
    fetchImpl: hangingFetch,
    timeoutMs: 10,
    now: () => 1762345678000,
  });

  await assert.rejects(
    () => client.claimJob(['build'], 1),
    (error) => error instanceof HttpError && error.code === 'REQUEST_TIMEOUT',
  );

  const redirectFetch = fakeFetch(async () => new Response('', { status: 302, headers: { location: 'https://evil.example' } }));
  const redirectClient = new WorkerClient({
    baseUrl: 'https://deployflow.internal',
    workerId: WORKER_ID,
    workerSecret: WORKER_SECRET,
    fetchImpl: redirectFetch,
    now: () => 1762345678000,
  });
  await assert.rejects(
    () => redirectClient.claimJob(['build'], 1),
    (error) => error instanceof HttpError && error.status === 302,
  );
  assert.equal(redirectFetch.calls[0].init.redirect, 'manual');
});
