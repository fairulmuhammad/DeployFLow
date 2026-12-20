import test from 'node:test';
import assert from 'node:assert/strict';
import {
  FAILURE_CODES_BY_STEP,
  STEP_ORDER,
  buildStepPayload,
  isAllowedFailureCode,
  mapStepFailure,
  retryableForCode,
} from '../src/steps.js';
import { DeployError } from '../src/errors.js';

const job = { job_id: 'job-1', lease_token: 'token-1', attempt: 2 };

test('deploy step order is pull -> deploy -> health_check -> activate', () => {
  assert.deepEqual([...STEP_ORDER], ['pull', 'deploy', 'health_check', 'activate']);
});

test('failure codes by step match the DF-023 deploy subset', () => {
  assert.deepEqual([...FAILURE_CODES_BY_STEP.pull], ['IMAGE_PULL_FAILED', 'IMAGE_NOT_ALLOWED']);
  assert.deepEqual([...FAILURE_CODES_BY_STEP.deploy], ['CONTAINER_START_FAILED']);
  assert.deepEqual([...FAILURE_CODES_BY_STEP.health_check], ['PORT_NOT_LISTENING', 'HEALTH_CHECK_FAILED', 'HEALTH_CHECK_TIMEOUT']);
  assert.deepEqual([...FAILURE_CODES_BY_STEP.activate], ['TRAFFIC_SWITCH_FAILED', 'ROUTE_VERIFY_FAILED', 'ACTIVATION_CONFLICT']);
  assert.equal(FAILURE_CODES_BY_STEP.clone, undefined);
  assert.equal(FAILURE_CODES_BY_STEP.build, undefined);
});

test('isAllowedFailureCode accepts step codes and ANY codes', () => {
  assert.equal(isAllowedFailureCode('pull', 'IMAGE_PULL_FAILED'), true);
  assert.equal(isAllowedFailureCode('pull', 'IMAGE_NOT_ALLOWED'), true);
  assert.equal(isAllowedFailureCode('pull', 'INTERNAL_ERROR'), true);
  assert.equal(isAllowedFailureCode('pull', 'CONTAINER_START_FAILED'), false);
  assert.equal(isAllowedFailureCode('activate', 'TRAFFIC_SWITCH_FAILED'), true);
  assert.equal(isAllowedFailureCode('activate', 'IMAGE_PULL_FAILED'), false);
});

test('mapStepFailure preserves step-pinned DeployError codes and retriable flags', () => {
  const failure = mapStepFailure({
    step: 'pull',
    error: new DeployError('IMAGE_NOT_ALLOWED', 'Image reference is not allowed.', { step: 'pull' }),
  });
  assert.equal(failure.code, 'IMAGE_NOT_ALLOWED');
  assert.equal(failure.step, 'pull');
  assert.equal(failure.retriable, false);
});

test('mapStepFailure preserves INTERNAL_ERROR at pull (config validation pin)', () => {
  const failure = mapStepFailure({
    step: 'pull',
    error: new DeployError('INTERNAL_ERROR', 'Runtime configuration is invalid.', { step: 'pull' }),
  });
  assert.equal(failure.code, 'INTERNAL_ERROR');
  assert.equal(failure.step, 'pull');
});

test('mapStepFailure falls back to the deploy default for unknown codes', () => {
  const failure = mapStepFailure({ step: 'deploy', error: new Error('boom') });
  assert.equal(failure.code, 'CONTAINER_START_FAILED');
  assert.equal(failure.step, 'deploy');
  assert.equal(failure.retriable, false);
});

test('mapStepFailure maps cancellation to CANCELLED at the active step', () => {
  const failure = mapStepFailure({ step: 'health_check', cancelled: true });
  assert.deepEqual(failure, {
    code: 'CANCELLED',
    message: 'Job was cancelled.',
    step: 'health_check',
    retriable: false,
  });
});

test('L4: mapStepFailure trusts an explicit error.retriable boolean over the code table', () => {
  const notRetriable = mapStepFailure({
    step: 'pull',
    error: new DeployError('IMAGE_PULL_FAILED', 'Pulling the image failed.', { retriable: false }),
  });
  assert.equal(notRetriable.code, 'IMAGE_PULL_FAILED');
  assert.equal(notRetriable.retriable, false, 'explicit false wins over table true');

  const retriable = mapStepFailure({
    step: 'deploy',
    error: new DeployError('CONTAINER_START_FAILED', 'Starting the container failed.', { retriable: true }),
  });
  assert.equal(retriable.retriable, true, 'explicit true wins over table false');
});

test('retryableForCode matches ERROR-CODES deploy semantics', () => {
  assert.equal(retryableForCode('IMAGE_PULL_FAILED'), true);
  assert.equal(retryableForCode('IMAGE_NOT_ALLOWED'), false);
  assert.equal(retryableForCode('CONTAINER_START_FAILED'), false);
  assert.equal(retryableForCode('PORT_NOT_LISTENING'), false);
  assert.equal(retryableForCode('TRAFFIC_SWITCH_FAILED'), true);
  assert.equal(retryableForCode('CANCELLED'), false);
});

test('buildStepPayload carries lease token, attempt, status, error_code, sanitized metadata', () => {
  const payload = buildStepPayload({
    job,
    step: 'activate',
    status: 'failed',
    errorCode: 'TRAFFIC_SWITCH_FAILED',
    metadata: { slot: 'blue', worker_secret: 'must-be-dropped' },
    secrets: [],
  });
  assert.equal(payload.lease_token, 'token-1');
  assert.equal(payload.attempt, 2);
  assert.equal(payload.error_code, 'TRAFFIC_SWITCH_FAILED');
  assert.deepEqual(payload.metadata, { slot: 'blue' }, 'sensitive metadata keys are dropped');
});

test('buildStepPayload rejects error codes that are invalid for the step', () => {
  assert.throws(() =>
    buildStepPayload({ job, step: 'pull', status: 'failed', errorCode: 'CONTAINER_START_FAILED' }),
  );
  assert.throws(() => buildStepPayload({ job, step: 'nope', status: 'running' }));
});
