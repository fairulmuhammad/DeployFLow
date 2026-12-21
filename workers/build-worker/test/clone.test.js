import test from 'node:test';
import assert from 'node:assert/strict';
import { cloneAtCommit, classifyGitFailure, validateSource } from '../src/clone.js';
import { CancelledError, CloneError } from '../src/errors.js';

const TOKEN = 'ghs_0123456789abcdef0123456789abcdef0123';
const SOURCE = {
  provider: 'github',
  installation_id: 12345678,
  repository: 'acme/api',
  commit_sha: '0123456789abcdef0123456789abcdef01234567',
  ref: 'refs/heads/main',
};

function result(overrides = {}) {
  return {
    exitCode: 0,
    signal: null,
    stdout: '',
    stderr: '',
    timedOut: false,
    aborted: false,
    ...overrides,
  };
}

function fakeRun(handlers = {}) {
  const calls = [];
  const run = async (options) => {
    calls.push(options);
    const name = options.args[0];
    const handler = handlers[name];
    if (handler) return handler(options, calls.length - 1);
    if (name === 'init' || name === 'remote' || name === 'checkout') return result();
    if (name === 'fetch') return result();
    if (name === 'rev-parse') return result({ stdout: `${SOURCE.commit_sha}\n` });
    return result({ exitCode: 1, stderr: 'unexpected' });
  };
  run.calls = calls;
  return run;
}

test('validateSource accepts the contract source and ignores ref for checkout', () => {
  const good = validateSource({ ...SOURCE, ref: 'refs/heads/attacker-branch' });
  assert.equal(good.repository, 'acme/api');
  assert.equal(good.commitSha, SOURCE.commit_sha);
  assert.equal(good.installationId, 12345678);
  assert.throws(() => validateSource({ ...SOURCE, commit_sha: 'ABCDEF0123456789abcdef0123456789abcdef01' }), CloneError);
});

test('validateSource rejects bad provider, repository traversal, invalid sha, installation id', () => {
  const cases = [
    null,
    { ...SOURCE, provider: 'gitlab' },
    { ...SOURCE, repository: '../etc' },
    { ...SOURCE, repository: 'acme/../x' },
    { ...SOURCE, repository: 'acme' },
    { ...SOURCE, repository: 'acme/api/extra' },
    { ...SOURCE, repository: 'acme/api?x=1' },
    { ...SOURCE, repository: ' acme/api' },
    { ...SOURCE, commit_sha: 'HEAD' },
    { ...SOURCE, commit_sha: 'abc123' },
    { ...SOURCE, commit_sha: 'z'.repeat(40) },
    { ...SOURCE, installation_id: 0 },
    { ...SOURCE, installation_id: '123' },
  ];
  for (const source of cases) {
    assert.throws(() => validateSource(source), (error) => error instanceof CloneError && error.step === 'clone', JSON.stringify(source));
  }
});

test('classifyGitFailure separates not-found, auth, and transient failures', () => {
  assert.equal(classifyGitFailure('fatal: remote error: upload-pack: not our ref 0123'), 'not_found');
  assert.equal(classifyGitFailure("fatal: couldn't find remote ref abc"), 'not_found');
  assert.equal(classifyGitFailure('fatal: remote: Repository not found.'), 'auth');
  assert.equal(classifyGitFailure('fatal: Authentication failed for https://github.com/acme/api.git'), 'auth');
  assert.equal(classifyGitFailure('error: The requested URL returned error: 403'), 'auth');
  assert.equal(classifyGitFailure('fatal: unable to access: Could not resolve host: github.com'), 'transient');
  assert.equal(classifyGitFailure('Operation timed out'), 'transient');
});

test('clone keeps the token out of argv/remote URL and passes it only via GIT_CONFIG_* env to fetch', async () => {
  const run = fakeRun();
  const sleeps = [];
  const outcome = await cloneAtCommit({
    workspace: '/tmp/ws',
    source: SOURCE,
    token: TOKEN,
    run,
    sleep: async (ms) => { sleeps.push(ms); },
  });

  assert.deepEqual(outcome, { commitSha: SOURCE.commit_sha, repository: 'acme/api', workspace: '/tmp/ws' });
  assert.deepEqual(run.calls.map((call) => call.file), ['git', 'git', 'git', 'git', 'git']);

  const [init, remoteAdd, fetch, checkout, revParse] = run.calls;
  assert.deepEqual(init.args, ['init', '--quiet']);
  assert.deepEqual(remoteAdd.args, ['remote', 'add', 'origin', 'https://github.com/acme/api.git']);

  const expectedB64 = Buffer.from(`x-access-token:${TOKEN}`, 'utf8').toString('base64');
  assert.deepEqual(fetch.args, ['fetch', '--depth=1', '--no-tags', 'origin', SOURCE.commit_sha]);
  assert.equal(fetch.env.GIT_CONFIG_COUNT, '1');
  assert.equal(fetch.env.GIT_CONFIG_KEY_0, 'http.https://github.com/.extraHeader');
  assert.equal(fetch.env.GIT_CONFIG_VALUE_0, `AUTHORIZATION: basic ${expectedB64}`);

  // Local commands never receive the credential config.
  for (const call of [init, remoteAdd, checkout, revParse]) {
    assert.equal(call.env.GIT_CONFIG_COUNT, undefined);
    assert.equal(call.env.GIT_CONFIG_KEY_0, undefined);
    assert.equal(call.env.GIT_CONFIG_VALUE_0, undefined);
  }

  assert.deepEqual(checkout.args, ['checkout', '--detach', 'FETCH_HEAD']);
  assert.deepEqual(revParse.args, ['rev-parse', 'HEAD']);

  for (const call of run.calls) {
    assert.equal(call.cwd, '/tmp/ws');
    assert.equal(call.env.GIT_TERMINAL_PROMPT, '0');
    assert.equal(call.env.GIT_CONFIG_NOSYSTEM, '1');
    assert.equal(call.env.WORKER_SECRET, undefined);
    assert.equal(call.env.GITHUB_TOKEN, undefined);

    // Credentials never appear in any argv (visible in ps/proc cmdline).
    const argv = call.args.join('\u0000');
    assert.ok(!argv.includes(TOKEN), `raw token leaked into argv: ${call.args[0]}`);
    assert.ok(!argv.includes(expectedB64), `base64 credential leaked into argv: ${call.args[0]}`);
    assert.ok(!argv.toLowerCase().includes('extraheader'), `extraHeader leaked into argv: ${call.args[0]}`);

    // The raw token is never in any child env; only fetch carries the base64.
    assert.ok(!JSON.stringify(call.env).includes(TOKEN), `raw token leaked into env: ${call.args[0]}`);
    if (call !== fetch) {
      assert.ok(!JSON.stringify(call.env).includes(expectedB64), `base64 leaked into env: ${call.args[0]}`);
    }
  }
  assert.deepEqual(sleeps, []);
});

test('clone retries transient fetch failures with 5s then 15s backoff', async () => {
  let fetchAttempts = 0;
  const run = fakeRun({
    fetch: () => {
      fetchAttempts += 1;
      if (fetchAttempts < 3) {
        return result({ exitCode: 128, stderr: 'fatal: unable to access: Could not resolve host: github.com' });
      }
      return result();
    },
  });
  const sleeps = [];
  const outcome = await cloneAtCommit({
    workspace: '/tmp/ws',
    source: SOURCE,
    token: TOKEN,
    run,
    sleep: async (ms) => { sleeps.push(ms); },
  });

  assert.equal(outcome.commitSha, SOURCE.commit_sha);
  assert.equal(fetchAttempts, 3);
  assert.deepEqual(sleeps, [5000, 15000]);
});

test('clone maps non-zero retries exhausted to retriable GIT_CLONE_FAILED without leaking the token', async () => {
  let fetchAttempts = 0;
  const run = fakeRun({
    fetch: () => {
      fetchAttempts += 1;
      return result({ exitCode: 128, stderr: `fatal: network down ${TOKEN} ${Buffer.from(`x-access-token:${TOKEN}`).toString('base64')}` });
    },
  });
  const sleeps = [];
  await assert.rejects(
    () => cloneAtCommit({ workspace: '/tmp/ws', source: SOURCE, token: TOKEN, run, sleep: async (ms) => { sleeps.push(ms); } }),
    (error) => {
      assert.ok(error instanceof CloneError);
      assert.equal(error.code, 'GIT_CLONE_FAILED');
      assert.equal(error.retriable, true);
      assert.equal(error.step, 'clone');
      assert.ok(!error.message.includes(TOKEN));
      assert.ok(!error.message.includes(Buffer.from(`x-access-token:${TOKEN}`).toString('base64')));
      return true;
    },
  );
  assert.equal(fetchAttempts, 3);
  assert.deepEqual(sleeps, [5000, 15000]);
});

test('clone maps auth/permission failures to GIT_AUTH_FAILED without retrying', async () => {
  let fetchAttempts = 0;
  for (const stderr of [
    'fatal: Authentication failed for https://github.com/acme/api.git',
    'fatal: remote: Repository not found.',
    'error: The requested URL returned error: 403',
    'fatal: could not read Username for https://github.com: terminal prompts disabled',
  ]) {
    fetchAttempts = 0;
    const run = fakeRun({
      fetch: () => {
        fetchAttempts += 1;
        return result({ exitCode: 128, stderr });
      },
    });
    await assert.rejects(
      () => cloneAtCommit({ workspace: '/tmp/ws', source: SOURCE, token: TOKEN, run, backoffMs: [1] }),
      (error) => error instanceof CloneError && error.code === 'GIT_AUTH_FAILED' && error.retriable === false,
      stderr,
    );
    assert.equal(fetchAttempts, 1, stderr);
  }
});

test('clone maps unknown commit ("not our ref") to COMMIT_NOT_FOUND without retrying', async () => {
  let fetchAttempts = 0;
  const run = fakeRun({
    fetch: () => {
      fetchAttempts += 1;
      return result({ exitCode: 128, stderr: 'fatal: remote error: upload-pack: not our ref 0123456789abcdef0123456789abcdef01234567' });
    },
  });
  await assert.rejects(
    () => cloneAtCommit({ workspace: '/tmp/ws', source: SOURCE, token: TOKEN, run }),
    (error) => error instanceof CloneError && error.code === 'COMMIT_NOT_FOUND' && error.retriable === false,
  );
  assert.equal(fetchAttempts, 1);
});

test('clone rejects a HEAD that does not match the requested commit SHA', async () => {
  const run = fakeRun({
    'rev-parse': () => result({ stdout: 'ffffffffffffffffffffffffffffffffffffffff\n' }),
  });
  await assert.rejects(
    () => cloneAtCommit({ workspace: '/tmp/ws', source: SOURCE, token: TOKEN, run }),
    (error) => error instanceof CloneError && error.code === 'GIT_CLONE_FAILED' && error.retriable === false
      && /match/i.test(error.message),
  );
});

test('clone maps timeout to GIT_CLONE_FAILED after retries', async () => {
  let fetchAttempts = 0;
  const run = fakeRun({
    fetch: () => {
      fetchAttempts += 1;
      return result({ exitCode: null, timedOut: true });
    },
  });
  const sleeps = [];
  await assert.rejects(
    () => cloneAtCommit({ workspace: '/tmp/ws', source: SOURCE, token: TOKEN, run, sleep: async (ms) => { sleeps.push(ms); } }),
    (error) => error instanceof CloneError && error.code === 'GIT_CLONE_FAILED' && error.retriable === true && /timed out/i.test(error.message),
  );
  assert.equal(fetchAttempts, 3);
  assert.deepEqual(sleeps, [5000, 15000]);
});

test('clone aborts to CANCELLED when the signal aborts or command reports aborted', async () => {
  const controller = new AbortController();
  controller.abort();
  let called = false;
  const run = async () => {
    called = true;
    return result();
  };
  await assert.rejects(
    () => cloneAtCommit({ workspace: '/tmp/ws', source: SOURCE, token: TOKEN, run, signal: controller.signal }),
    (error) => error instanceof CancelledError && error.code === 'CANCELLED',
  );
  assert.equal(called, false);

  const controller2 = new AbortController();
  const abortingRun = async () => {
    controller2.abort();
    return result({ exitCode: null, aborted: true });
  };
  await assert.rejects(
    () => cloneAtCommit({ workspace: '/tmp/ws', source: SOURCE, token: TOKEN, run: abortingRun, signal: controller2.signal }),
    (error) => error instanceof CancelledError,
  );
});

test('DF-034: anonymous clone (token null) sends no credential header', async () => {
  const run = fakeRun();
  const resultClone = await cloneAtCommit({ workspace: '/tmp/ws', source: SOURCE, token: null, run });

  assert.equal(resultClone.commitSha, SOURCE.commit_sha);
  const fetchCall = run.calls.find((c) => c.args[0] === 'fetch');
  assert.ok(fetchCall);
  assert.equal(fetchCall.env.GIT_CONFIG_COUNT ?? null, null);
  assert.equal(JSON.stringify(fetchCall.env).includes('AUTHORIZATION'), false);
});

test('clone rejects a missing token before invoking git', async () => {
  let called = false;
  const run = async () => {
    called = true;
    return result();
  };
  await assert.rejects(
    () => cloneAtCommit({ workspace: '/tmp/ws', source: SOURCE, token: '', run }),
    (error) => error instanceof CloneError && error.code === 'GIT_AUTH_FAILED',
  );
  assert.equal(called, false);
});
