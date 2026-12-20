import test from 'node:test';
import assert from 'node:assert/strict';
import { LogStreamer, LogUploader, SEQUENCE_STRIDE, sliceByBytes, keepLastBytes } from '../src/log-stream.js';
import { HttpError, LeaseLostError } from '../src/http-client.js';

const JOB = { job_id: 'job-1', lease_token: 'lease-1' };

function networkError() {
  return new HttpError('Control plane request failed.', { status: 0, code: 'NETWORK_ERROR' });
}

function makeStreamer(overrides = {}) {
  const attempts = [];
  const uploads = [];
  const delays = [];
  const logEntries = [];
  let behavior = overrides.behavior ?? null;

  const client = {
    async uploadLog(jobId, payload) {
      attempts.push({ jobId, payload });
      if (behavior) {
        const error = behavior(attempts.length, payload);
        if (error) throw error;
      }
      uploads.push({ jobId, payload });
      return null;
    },
  };

  const streamer = new LogStreamer({
    client,
    job: JOB,
    secretsFn: overrides.secretsFn ?? (() => []),
    sleep: overrides.sleep ?? (async (ms) => { delays.push(ms); }),
    log: {
      warn: (msg, fields) => logEntries.push({ msg, fields }),
      info: (msg, fields) => logEntries.push({ msg, fields }),
    },
    maxBytes: overrides.maxBytes,
    bufferCapBytes: overrides.bufferCapBytes,
    uploadRetries: overrides.uploadRetries,
    backoffMs: overrides.backoffMs,
    attempt: overrides.attempt,
    flushTimeoutMs: overrides.flushTimeoutMs,
  });

  return {
    streamer,
    client,
    attempts,
    uploads,
    delays,
    logEntries,
    setBehavior(fn) { behavior = fn; },
  };
}

test('sliceByBytes never splits a multibyte codepoint', () => {
  assert.deepEqual(sliceByBytes('ééé', 3), { head: 'é', rest: 'éé' });
  assert.deepEqual(sliceByBytes('abc', 10), { head: 'abc', rest: '' });
  const sliced = sliceByBytes('a🚀b', 2);
  assert.equal(sliced.head, 'a');
  const emoji = sliceByBytes('🚀🚀', 5);
  assert.equal(emoji.head, '🚀');
  assert.equal(emoji.rest, '🚀');
});

test('keepLastBytes drops from the front on a codepoint boundary', () => {
  const kept = keepLastBytes('éééé', 5);
  assert.equal(kept.text, 'éé');
  assert.equal(kept.droppedBytes, 4);
});

test('constructor rejects maxBytes below 16', () => {
  assert.throws(
    () => new LogStreamer({ client: { uploadLog: async () => null }, job: JOB, maxBytes: 8 }),
    TypeError,
  );
});

test('chunker splits at 65536 bytes without splitting multibyte chars', async () => {
  const { streamer, uploads } = makeStreamer();
  const original = 'é'.repeat(40000);
  streamer.write('build', 'stdout', original);
  await streamer.flush('build');

  assert.ok(uploads.length >= 2);
  for (const { payload } of uploads) {
    assert.ok(Buffer.byteLength(payload.content, 'utf8') <= 65536, 'segment within byte cap');
    assert.equal(Buffer.from(payload.content, 'utf8').toString('utf8'), payload.content, 'valid UTF-8 round-trip');
    assert.ok(!payload.content.includes('�'), 'no replacement chars from split codepoints');
  }
  assert.equal(uploads.map(({ payload }) => payload.content).join(''), original, 'concatenation is lossless');
  assert.deepEqual(uploads.map(({ payload }) => payload.sequence), uploads.map((_, i) => i));
});

test('chunker with a small cap stays lossless across mixed-width text', async () => {
  const { streamer, uploads } = makeStreamer({ maxBytes: 64, bufferCapBytes: 4096 });
  const original = 'aé🚀b'.repeat(200);
  streamer.write('build', 'stderr', original);
  await streamer.flush();

  for (const { payload } of uploads) {
    assert.ok(Buffer.byteLength(payload.content, 'utf8') <= 64);
  }
  assert.equal(uploads.map(({ payload }) => payload.content).join(''), original);
});

test('sequence is monotonic across steps and streams', async () => {
  const { streamer, uploads } = makeStreamer();
  streamer.write('clone', 'stdout', 'clone-out');
  streamer.write('clone', 'stderr', 'clone-err');
  streamer.write('build', 'stdout', 'build-out');
  streamer.write('push', 'stderr', 'push-err');
  await streamer.flush();

  assert.deepEqual(
    uploads.map(({ payload }) => [payload.sequence, payload.step, payload.stream]),
    [
      [0, 'clone', 'stdout'],
      [1, 'clone', 'stderr'],
      [2, 'build', 'stdout'],
      [3, 'push', 'stderr'],
    ],
  );
  for (const { jobId, payload } of uploads) {
    assert.equal(jobId, 'job-1');
    assert.equal(payload.lease_token, 'lease-1');
    assert.equal(payload.truncated, false);
  }
});

test('flush emits a sub-maxBytes remainder; empty flush is a no-op; writes continue the sequence', async () => {
  const { streamer, uploads } = makeStreamer({ maxBytes: 1024, bufferCapBytes: 4096 });

  await streamer.flush();
  assert.equal(uploads.length, 0, 'empty flush uploads nothing');

  streamer.write('clone', 'stdout', 'first');
  await streamer.flush('clone');
  assert.equal(uploads.length, 1);
  assert.equal(uploads[0].payload.content, 'first');
  assert.equal(uploads[0].payload.sequence, 0);

  await streamer.flush('clone');
  assert.equal(uploads.length, 1, 're-flush with empty buffer is a no-op');

  streamer.write('build', 'stdout', 'second');
  await streamer.flush();
  assert.equal(uploads.length, 2);
  assert.equal(uploads[1].payload.sequence, 1, 'sequence continues after flush');
  assert.equal(uploads[1].payload.content, 'second');
});

test('flush(step) only emits that step', async () => {
  const { streamer, uploads } = makeStreamer();
  streamer.write('clone', 'stdout', 'clone-text');
  streamer.write('build', 'stdout', 'build-text');

  await streamer.flush('clone');
  assert.deepEqual(uploads.map(({ payload }) => payload.step), ['clone']);

  await streamer.flush();
  assert.deepEqual(uploads.map(({ payload }) => payload.step), ['clone', 'build']);
});

test('full segments are emitted on write before any flush', async () => {
  const { streamer, uploads } = makeStreamer({ maxBytes: 16, bufferCapBytes: 1024 });
  streamer.write('build', 'stdout', 'x'.repeat(40));
  await streamer.drain();
  // 40 bytes: two full 16-byte segments emitted eagerly, 8 bytes remain.
  assert.equal(uploads.length, 2);
  await streamer.flush('build');
  assert.equal(uploads.length, 3);
  assert.equal(uploads.map(({ payload }) => payload.content).join(''), 'x'.repeat(40));
});

test('transient failures retry with backoff and deliver the same sequence once', async () => {
  const { streamer, attempts, uploads, delays } = makeStreamer({
    behavior: (attempt) => (attempt <= 2 ? networkError() : null),
  });
  streamer.write('build', 'stdout', 'hello logs');
  await streamer.flush();

  assert.equal(attempts.length, 3, 'two failures then success');
  assert.equal(uploads.length, 1);
  assert.equal(uploads[0].payload.sequence, 0);
  assert.deepEqual(delays, [1000, 2000]);
  assert.deepEqual(streamer.stats, { uploaded: 1, dropped: 0, droppedChunks: 0, droppedBytes: 0, pendingBytes: 0 });
});

test('retry exhaustion drops the chunk without throwing', async () => {
  const { streamer, attempts, uploads, logEntries } = makeStreamer({
    behavior: () => networkError(),
  });
  streamer.write('build', 'stdout', 'lost logs');
  await streamer.flush(); // must resolve

  assert.equal(attempts.length, 3, '1 + uploadRetries(2) attempts');
  assert.equal(uploads.length, 0);
  assert.equal(streamer.stats.dropped, 1);
  assert.equal(streamer.stats.uploaded, 0);
  const droppedLog = logEntries.find((entry) => entry.msg === 'log_upload_dropped');
  assert.ok(droppedLog);
  assert.equal(droppedLog.fields.sequence, 0);
  assert.equal(droppedLog.fields.step, 'build');
  assert.equal(droppedLog.fields.code, 'NETWORK_ERROR');
  assert.ok(!('content' in droppedLog.fields), 'drop log never carries content');
});

test('5xx responses are transient and retried', async () => {
  let calls = 0;
  const { streamer, uploads } = makeStreamer({
    behavior: () => {
      calls += 1;
      return calls === 1 ? new HttpError('Control plane request failed.', { status: 503, code: 'HTTP_503' }) : null;
    },
  });
  streamer.write('push', 'stdout', 'pushing');
  await streamer.flush();
  assert.equal(calls, 2);
  assert.equal(uploads.length, 1);
});

test('422 drops without retry', async () => {
  const { streamer, attempts } = makeStreamer({
    behavior: () => new HttpError('Control plane rejected the request.', { status: 422, code: 'VALIDATION_ERROR' }),
  });
  streamer.write('build', 'stdout', 'bad chunk');
  await streamer.flush();
  assert.equal(attempts.length, 1);
  assert.equal(streamer.stats.dropped, 1);
});

test('409 LOG_SEQUENCE_CONFLICT drops without retry', async () => {
  const { streamer, attempts } = makeStreamer({
    behavior: () => new HttpError('Control plane reported a conflict.', { status: 409, code: 'LOG_SEQUENCE_CONFLICT' }),
  });
  streamer.write('build', 'stdout', 'conflicting chunk');
  await streamer.flush();
  assert.equal(attempts.length, 1);
  assert.equal(streamer.stats.dropped, 1);
});

test('lease loss drops the chunk and skips subsequent uploads fast', async () => {
  const { streamer, attempts, uploads } = makeStreamer({
    behavior: () => new LeaseLostError('Lease lost.'),
  });
  streamer.write('clone', 'stdout', 'first');
  await streamer.flush();
  assert.equal(attempts.length, 1);
  assert.equal(streamer.stats.dropped, 1);

  streamer.write('build', 'stdout', 'second');
  streamer.write('push', 'stderr', 'third');
  await streamer.flush();

  assert.equal(attempts.length, 1, 'no further upload attempts after lease loss');
  assert.equal(uploads.length, 0);
  assert.equal(streamer.leaseLost, true);
});

test('queued segments after a lease-lost upload are dropped without new attempts', async () => {
  const { streamer, attempts } = makeStreamer({
    maxBytes: 16,
    bufferCapBytes: 1024,
    behavior: () => new LeaseLostError('Lease lost.'),
  });
  streamer.write('build', 'stdout', 'x'.repeat(48)); // three full segments queued
  await streamer.flush();
  assert.equal(attempts.length, 1, 'only the first queued segment is attempted');
  assert.equal(streamer.stats.dropped, 3);
});

test('secrets and token patterns are absent from every uploaded payload', async () => {
  const secret = 'super-secret-value-123';
  const { streamer, uploads } = makeStreamer({ secretsFn: () => [secret] });
  streamer.write(
    'build',
    'stderr',
    `deploying with ${secret} token ghs_0123456789abcdef0123456789abcdef0123 dfw_worker_secret and github_pat_abc123XYZ\n`,
  );
  await streamer.flush();

  assert.equal(uploads.length, 1);
  const content = uploads[0].payload.content;
  assert.ok(!content.includes(secret));
  assert.ok(!content.includes('ghs_0123456789abcdef0123456789abcdef0123'));
  assert.ok(!content.includes('dfw_worker_secret'));
  assert.ok(content.includes('[REDACTED]'));
});

test('secretsFn is consulted per emitted segment (rotating tokens)', async () => {
  let current = ['first-secret'];
  const { streamer, uploads } = makeStreamer({ secretsFn: () => current });

  streamer.write('build', 'stdout', 'leaked first-secret here');
  await streamer.flush('build');

  current = ['second-secret'];
  streamer.write('build', 'stdout', 'leaked second-secret here');
  await streamer.flush('build');

  assert.ok(!uploads[0].payload.content.includes('first-secret'));
  assert.ok(!uploads[1].payload.content.includes('second-secret'));
});

test('overflow keeps the newest bytes, counts dropped bytes and flags truncated', async () => {
  const { streamer, uploads } = makeStreamer({ maxBytes: 64, bufferCapBytes: 128 });
  streamer.write('build', 'stdout', 'a'.repeat(500));
  await streamer.flush('build');

  assert.ok(streamer.stats.droppedBytes > 0);
  assert.equal(streamer.stats.droppedBytes, 372);
  const totalBytes = uploads.reduce((sum, { payload }) => sum + Buffer.byteLength(payload.content, 'utf8'), 0);
  assert.ok(totalBytes <= 128, 'buffered/uploaded volume stays bounded by the cap');
  assert.equal(uploads[0].payload.truncated, true, 'first chunk after overflow is truncated');
  assert.equal(uploads[0].payload.content, 'a'.repeat(64));
  for (const { payload } of uploads.slice(1)) {
    assert.equal(payload.truncated, false);
  }
});

test('overflow after a flush still flags the next chunk truncated', async () => {
  const { streamer, uploads } = makeStreamer({ maxBytes: 64, bufferCapBytes: 128 });
  streamer.write('build', 'stdout', 'b'.repeat(200));
  await streamer.flush('build');
  const firstCount = uploads.length;
  assert.equal(uploads[0].payload.truncated, true);

  streamer.write('build', 'stdout', 'short');
  await streamer.flush('build');
  assert.equal(uploads[firstCount].payload.content, 'short');
  assert.equal(uploads[firstCount].payload.truncated, false, 'flag was consumed by the first chunk');
});

test('write never throws on invalid input and flush never rejects', async () => {
  const { streamer, uploads } = makeStreamer({
    behavior: () => { throw new Error('unexpected kaboom'); },
    sleep: async () => { throw new Error('sleep exploded'); },
  });
  assert.doesNotThrow(() => streamer.write('nope', 'stdout', 'x'));
  assert.doesNotThrow(() => streamer.write('build', 'sideways', 'x'));
  assert.doesNotThrow(() => streamer.write('build', 'stdout', null));
  assert.doesNotThrow(() => streamer.write('build', 'stdout', undefined));

  streamer.write('build', 'stdout', 'some logs');
  await streamer.flush(); // resolves despite upload + sleep failures
  assert.equal(uploads.length, 0);
  assert.ok(streamer.stats.dropped >= 1);
});

test('LogUploader alias is the same class', () => {
  assert.equal(LogUploader, LogStreamer);
});

// --- DF-020 review fixes ----------------------------------------------------

test('H1: attempt stride offsets the first sequence per deployment attempt', async () => {
  const { streamer, uploads } = makeStreamer({ attempt: 2 });
  streamer.write('clone', 'stdout', 'second attempt');
  streamer.write('build', 'stderr', 'more');
  await streamer.flush();
  assert.equal(uploads[0].payload.sequence, SEQUENCE_STRIDE);
  assert.equal(uploads[0].payload.sequence, 1_000_000);
  assert.equal(uploads[1].payload.sequence, 1_000_001);

  const invalid = makeStreamer({ attempt: 0 });
  invalid.streamer.write('clone', 'stdout', 'first attempt');
  await invalid.streamer.flush();
  assert.equal(invalid.uploads[0].payload.sequence, 0, 'invalid attempt defaults to 1');
});

test('L1: buffer overflow burns a sequence, leaving a visible gap', async () => {
  const { streamer, uploads } = makeStreamer({ maxBytes: 64, bufferCapBytes: 128 });
  streamer.write('clone', 'stdout', 'before');
  await streamer.flush('clone');
  assert.equal(uploads[0].payload.sequence, 0);

  streamer.write('build', 'stdout', 'a'.repeat(500)); // overflow: burns seq 1
  await streamer.flush('build');
  const buildSeqs = uploads.slice(1).map(({ payload }) => payload.sequence);
  assert.deepEqual(buildSeqs, [2, 3], 'sequence 1 was burned at overflow time');
  assert.equal(uploads[1].payload.truncated, true);
});

test('H2: stalled uploads bound pendingBytes, drop excess, and flush times out false', async () => {
  let release;
  const gate = new Promise((resolve) => { release = resolve; });
  const uploaded = [];
  const client = {
    async uploadLog(jobId, payload) {
      await gate;
      uploaded.push(payload);
      return null;
    },
  };
  const streamer = new LogStreamer({
    client,
    job: JOB,
    secretsFn: () => [],
    sleep: async () => {},
    log: { warn: () => {} },
    maxBytes: 64,
    bufferCapBytes: 128,
    flushTimeoutMs: 50,
  });

  streamer.write('build', 'stdout', 'x'.repeat(500));
  // Buffer cap keeps newest 128 bytes -> two 64-byte segments queued.
  assert.equal(streamer.stats.pendingBytes, 128);
  assert.ok(streamer.stats.pendingBytes <= 128);

  streamer.write('build', 'stdout', 'y'.repeat(64));
  assert.ok(streamer.stats.pendingBytes <= 128, 'queue bound holds while stalled');
  assert.ok(streamer.stats.droppedChunks > 0, 'excess segment dropped at the queue cap');

  const started = Date.now();
  const flushed = await streamer.flush();
  assert.equal(flushed, false, 'flush reports timeout instead of hanging');
  assert.ok(Date.now() - started < 1000, 'flush returns quickly despite stalled uploads');

  release();
  await streamer.drain();
  assert.equal(streamer.stats.pendingBytes, 0, 'pendingBytes settles after release');
  assert.equal(uploaded.length, 2);
  assert.equal(await streamer.flush(), true, 'a later flush drains cleanly');
});

test('H2: normal flush drains and returns true', async () => {
  const { streamer, uploads } = makeStreamer();
  streamer.write('build', 'stdout', 'quick logs');
  assert.equal(await streamer.flush(), true);
  assert.equal(uploads.length, 1);
  assert.equal(streamer.stats.pendingBytes, 0);
});

test('M2: 429 retry delay honors Retry-After above the backoff', async () => {
  let calls = 0;
  const { streamer, uploads, delays } = makeStreamer({
    backoffMs: [10, 20],
    behavior: () => {
      calls += 1;
      return calls === 1
        ? new HttpError('Control plane rate limit exceeded.', { status: 429, code: 'HTTP_429', retryAfterMs: 1000 })
        : null;
    },
  });
  streamer.write('build', 'stdout', 'rate limited');
  await streamer.flush();
  assert.equal(uploads.length, 1);
  assert.ok(delays[0] >= 1000);
  assert.equal(delays[0], 1000);
});

test('stats start at zero and track uploads', async () => {
  const { streamer } = makeStreamer();
  assert.deepEqual(streamer.stats, { uploaded: 0, dropped: 0, droppedChunks: 0, droppedBytes: 0, pendingBytes: 0 });
  streamer.write('clone', 'stdout', 'hi');
  await streamer.flush();
  assert.equal(streamer.stats.uploaded, 1);
});
