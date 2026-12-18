import test from 'node:test';
import assert from 'node:assert/strict';
import {
  FAILURE_CODES_BY_STEP,
  buildStepPayload,
  isAllowedFailureCode,
  mapStepFailure,
  retryableForCode,
  sanitizeMetadata,
} from '../src/steps.js';
import { BuildError, CancelledError, CloneError, StepError } from '../src/errors.js';

test('failure code tables match docs/ERROR-CODES.md per-step mapping', () => {
  assert.deepEqual([...FAILURE_CODES_BY_STEP.clone], [
    'GIT_CLONE_FAILED',
    'GIT_AUTH_FAILED',
    'COMMIT_NOT_FOUND',
    'BRANCH_NOT_FOUND',
    'REPOSITORY_ARCHIVED',
  ]);
  assert.deepEqual([...FAILURE_CODES_BY_STEP.build], [
    'DOCKERFILE_MISSING',
    'BUILD_FAILED',
    'BUILD_TIMEOUT',
    'BUILD_OOM',
    'BUILD_CONTEXT_TOO_LARGE',
  ]);
  assert.equal(isAllowedFailureCode('clone', 'GIT_CLONE_FAILED'), true);
  assert.equal(isAllowedFailureCode('clone', 'BUILD_FAILED'), false);
  assert.equal(isAllowedFailureCode('clone', 'CANCELLED'), true);
  assert.equal(isAllowedFailureCode('clone', 'INTERNAL_ERROR'), true);
  assert.equal(retryableForCode('GIT_CLONE_FAILED'), true);
  assert.equal(retryableForCode('GIT_AUTH_FAILED'), false);
  assert.equal(retryableForCode('COMMIT_NOT_FOUND'), false);
  assert.equal(retryableForCode('DOCKERFILE_MISSING'), false);
  assert.equal(retryableForCode('BUILD_TIMEOUT'), true);
  assert.equal(retryableForCode('BUILD_OOM'), true);
  assert.equal(retryableForCode('CANCELLED'), false);
});

test('mapStepFailure keeps a valid step code and falls back for invalid ones', () => {
  const clone = mapStepFailure({
    step: 'clone',
    error: new CloneError('GIT_AUTH_FAILED', 'Git authentication failed.'),
    secrets: [],
  });
  assert.deepEqual(clone, {
    code: 'GIT_AUTH_FAILED',
    message: 'Git authentication failed.',
    step: 'clone',
    retriable: false,
  });

  const buildMismatch = mapStepFailure({
    step: 'build',
    error: new StepError('GIT_AUTH_FAILED', 'wrong step code'),
  });
  assert.equal(buildMismatch.code, 'BUILD_FAILED');
  assert.equal(buildMismatch.step, 'build');

  const unknown = mapStepFailure({ step: 'clone', error: new Error('something odd') });
  assert.equal(unknown.code, 'GIT_CLONE_FAILED');
  assert.equal(unknown.message, 'something odd');

  const buildTimeout = mapStepFailure({
    step: 'build',
    error: new BuildError('BUILD_TIMEOUT', 'The build timed out.', { retriable: true }),
  });
  assert.equal(buildTimeout.code, 'BUILD_TIMEOUT');
  assert.equal(buildTimeout.retriable, true);
});

test('mapStepFailure maps cancellation to CANCELLED non-retriable on the active step', () => {
  const failure = mapStepFailure({
    step: 'build',
    error: new CancelledError('Job was cancelled.'),
    cancelled: true,
  });
  assert.deepEqual(failure, {
    code: 'CANCELLED',
    message: 'Job was cancelled.',
    step: 'build',
    retriable: false,
  });
});

test('mapStepFailure sanitizes secrets, workspace paths, host paths, newlines, and length', () => {
  const workspace = '/var/lib/deployflow/workspaces/job-abc123';
  const token = 'ghs_0123456789abcdef0123456789abcdef0123';
  const failure = mapStepFailure({
    step: 'clone',
    error: new CloneError(
      'GIT_CLONE_FAILED',
      `Failure at ${workspace}/src and /etc/secret/config with ${token} and dfw_other_secret\nsecond line ${'x'.repeat(300)}`,
    ),
    secrets: ['dfw_other_secret'],
    workspace,
  });
  assert.equal(failure.code, 'GIT_CLONE_FAILED');
  assert.equal(failure.retriable, true);
  assert.ok(failure.message.length <= 200);
  assert.ok(!failure.message.includes(token));
  assert.ok(!failure.message.includes('dfw_other_secret'));
  assert.ok(!failure.message.includes(workspace));
  assert.ok(!failure.message.includes('/etc/secret/config'));
  assert.ok(!failure.message.includes('\n'));
});

test('sanitizeMetadata removes secrets, sensitive keys, workspace paths, and absolute paths', () => {
  const workspace = '/var/lib/deployflow/workspaces/job-xyz';
  const metadata = sanitizeMetadata({
    duration_ms: 1234,
    commit_sha: '0123456789abcdef0123456789abcdef01234567',
    workspace_path: workspace,
    relative_output: workspace.replace(/^.*\/job-xyz\//, ''),
    file: `${workspace}/docker/Dockerfile`,
    host_path: '/etc/passwd',
    win_path: 'C:\\Users\\someone\\secret.txt',
    token: 'ghs_0123456789abcdef0123456789abcdef0123',
    nested: {
      authorization: 'Bearer abc.def.ghi',
      secret_value: 'top-secret',
      error: 'boom with dfw_injected_secret and ghs_abcdef0123456789',
      message: `failed reading ${workspace}/file.txt`,
    },
    list: [`${workspace}/a`, '/root/.ssh/id_rsa', 'safe'],
    blank: undefined,
  }, { workspace, secrets: ['dfw_injected_secret'] });

  assert.equal(metadata.duration_ms, 1234);
  assert.equal(metadata.workspace_path, '.');
  assert.equal(metadata.file, 'docker/Dockerfile');
  assert.equal(metadata.host_path, '[path]');
  assert.ok(!metadata.win_path.includes('Users'));
  assert.equal('token' in metadata, false);
  assert.equal('authorization' in metadata.nested, false);
  assert.equal('secret_value' in metadata.nested, false);
  assert.ok(!metadata.nested.error.includes('dfw_injected_secret'));
  assert.ok(!metadata.nested.error.includes('ghs_'));
  assert.ok(!metadata.nested.message.includes(workspace));
  assert.ok(metadata.nested.message.includes('file.txt'));
  assert.deepEqual(metadata.list, ['a', '[path]', 'safe']);
  assert.equal('blank' in metadata, false);
  assert.ok(!JSON.stringify(metadata).includes('ghs_'));
});

test('buildStepPayload emits exactly the schema fields', () => {
  const job = {
    job_id: 'job-1',
    lease_token: 'lease-1',
    attempt: 2,
  };
  const payload = buildStepPayload({
    job,
    step: 'clone',
    status: 'running',
    metadata: { duration_ms: 10 },
  });
  assert.deepEqual(payload, {
    lease_token: 'lease-1',
    step: 'clone',
    status: 'running',
    attempt: 2,
    error_code: null,
    metadata: { duration_ms: 10 },
  });
  assert.deepEqual(Object.keys(payload).sort(), [
    'attempt', 'error_code', 'lease_token', 'metadata', 'status', 'step',
  ]);

  const failed = buildStepPayload({
    job,
    step: 'build',
    status: 'failed',
    errorCode: 'BUILD_TIMEOUT',
  });
  assert.equal(failed.error_code, 'BUILD_TIMEOUT');

  assert.throws(() => buildStepPayload({ job, step: 'build', status: 'failed', errorCode: 'GIT_AUTH_FAILED' }), TypeError);
  assert.throws(() => buildStepPayload({ job, step: 'unknown', status: 'running' }), TypeError);
  assert.throws(() => buildStepPayload({ job, step: 'clone', status: 'weird' }), TypeError);
  assert.throws(() => buildStepPayload({ job: { ...job, attempt: 0 }, step: 'clone', status: 'running' }), TypeError);
});
