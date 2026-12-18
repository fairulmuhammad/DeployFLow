/**
 * Step reporting and failure-code mapping for build jobs (DF-018e).
 *
 * Allowed worker steps for a build job are clone -> build -> push
 * (WORKER-CONTRACTS §8). Push is wired by DF-019; DF-018 reports clone/build
 * and maps any error to a WorkerFailureCode valid for the failing step
 * (docs/ERROR-CODES.md §2 step mapping).
 */

import path from 'node:path';
import { CancelledError } from './errors.js';
import { redactString, sanitizeFailureMessage, stripHostPaths } from './logger.js';

export const STEP_ORDER = Object.freeze(['clone', 'build', 'push']);

export const ALL_STEPS = Object.freeze([
  'clone',
  'build',
  'push',
  'pull',
  'deploy',
  'health_check',
  'activate',
]);

export const FAILURE_CODES_BY_STEP = Object.freeze({
  clone: Object.freeze([
    'GIT_CLONE_FAILED',
    'GIT_AUTH_FAILED',
    'COMMIT_NOT_FOUND',
    'BRANCH_NOT_FOUND',
    'REPOSITORY_ARCHIVED',
  ]),
  build: Object.freeze([
    'DOCKERFILE_MISSING',
    'BUILD_FAILED',
    'BUILD_TIMEOUT',
    'BUILD_OOM',
    'BUILD_CONTEXT_TOO_LARGE',
  ]),
  push: Object.freeze([
    'REGISTRY_AUTH_FAILED',
    'REGISTRY_UNAVAILABLE',
    'PUSH_FAILED',
    'DIGEST_MISMATCH',
  ]),
  pull: Object.freeze(['IMAGE_PULL_FAILED', 'IMAGE_NOT_ALLOWED']),
  deploy: Object.freeze(['CONTAINER_START_FAILED']),
  health_check: Object.freeze(['PORT_NOT_LISTENING', 'HEALTH_CHECK_FAILED', 'HEALTH_CHECK_TIMEOUT']),
  activate: Object.freeze(['TRAFFIC_SWITCH_FAILED', 'ROUTE_VERIFY_FAILED', 'ACTIVATION_CONFLICT']),
});

export const ANY_FAILURE_CODES = Object.freeze([
  'WORKER_LOST',
  'LEASE_EXPIRED',
  'CANCELLED',
  'STUCK_DEPLOYMENT',
  'INTERNAL_ERROR',
]);

export const RETRYABLE_BY_CODE = Object.freeze({
  GIT_CLONE_FAILED: true,
  GIT_AUTH_FAILED: false,
  COMMIT_NOT_FOUND: false,
  BRANCH_NOT_FOUND: false,
  REPOSITORY_ARCHIVED: false,
  DOCKERFILE_MISSING: false,
  BUILD_FAILED: false,
  BUILD_TIMEOUT: true,
  BUILD_OOM: true,
  BUILD_CONTEXT_TOO_LARGE: false,
  REGISTRY_AUTH_FAILED: false,
  REGISTRY_UNAVAILABLE: true,
  PUSH_FAILED: true,
  DIGEST_MISMATCH: false,
  IMAGE_PULL_FAILED: true,
  IMAGE_NOT_ALLOWED: false,
  CONTAINER_START_FAILED: false,
  PORT_NOT_LISTENING: false,
  HEALTH_CHECK_FAILED: false,
  HEALTH_CHECK_TIMEOUT: false,
  TRAFFIC_SWITCH_FAILED: true,
  ROUTE_VERIFY_FAILED: true,
  ACTIVATION_CONFLICT: false,
  ROLLBACK_FAILED: true,
  ROLLBACK_TARGET_INVALID: false,
  WORKER_LOST: true,
  LEASE_EXPIRED: true,
  CANCELLED: false,
  STUCK_DEPLOYMENT: false,
  INTERNAL_ERROR: true,
});

const DEFAULT_FAILURE_MESSAGE = Object.freeze({
  GIT_CLONE_FAILED: 'Cloning repository failed.',
  GIT_AUTH_FAILED: 'Git authentication failed.',
  COMMIT_NOT_FOUND: 'Requested commit was not found in the repository.',
  BRANCH_NOT_FOUND: 'Environment branch was not found in the repository.',
  REPOSITORY_ARCHIVED: 'Repository is archived.',
  DOCKERFILE_MISSING: 'Dockerfile was not found in the repository.',
  BUILD_FAILED: 'The build command failed.',
  BUILD_TIMEOUT: 'The build timed out.',
  BUILD_OOM: 'The build ran out of memory.',
  BUILD_CONTEXT_TOO_LARGE: 'Build context is too large.',
  REGISTRY_AUTH_FAILED: 'Registry authentication failed.',
  REGISTRY_UNAVAILABLE: 'Registry is unavailable.',
  PUSH_FAILED: 'Pushing the image failed.',
  DIGEST_MISMATCH: 'Image digest verification failed.',
  CANCELLED: 'Job was cancelled.',
  INTERNAL_ERROR: 'The operation failed.',
});

/** @param {string} step */
export function defaultFailureCode(step) {
  switch (step) {
    case 'clone':
      return 'GIT_CLONE_FAILED';
    case 'build':
      return 'BUILD_FAILED';
    case 'push':
      return 'PUSH_FAILED';
    case 'pull':
      return 'IMAGE_PULL_FAILED';
    case 'deploy':
      return 'CONTAINER_START_FAILED';
    case 'health_check':
      return 'HEALTH_CHECK_FAILED';
    case 'activate':
      return 'TRAFFIC_SWITCH_FAILED';
    default:
      return 'INTERNAL_ERROR';
  }
}

/**
 * @param {string} step
 * @param {string} code
 */
export function isAllowedFailureCode(step, code) {
  const stepCodes = FAILURE_CODES_BY_STEP[step] ?? [];
  return stepCodes.includes(code) || ANY_FAILURE_CODES.includes(code);
}

/** @param {string} code */
export function retryableForCode(code) {
  return Boolean(RETRYABLE_BY_CODE[code]);
}

/**
 * Map any thrown error to the fail payload fields valid for the step.
 *
 * @param {{
 *   step: string,
 *   error?: unknown,
 *   cancelled?: boolean,
 *   secrets?: string[],
 *   workspace?: string,
 * }} input
 * @returns {{ code: string, message: string, step: string, retriable: boolean }}
 */
export function mapStepFailure({ step, error, cancelled = false, secrets = [], workspace }) {
  const failStep = ALL_STEPS.includes(step) ? step : 'build';
  const isCancel = cancelled || error instanceof CancelledError
    || (error && typeof error === 'object' && error.code === 'CANCELLED');

  const fallback = isCancel ? DEFAULT_FAILURE_MESSAGE.CANCELLED : (DEFAULT_FAILURE_MESSAGE[defaultFailureCode(failStep)] ?? 'The operation failed.');

  if (isCancel) {
    return {
      code: 'CANCELLED',
      message: 'Job was cancelled.',
      step: failStep,
      retriable: false,
    };
  }

  let code = error && typeof error === 'object' && typeof error.code === 'string' ? error.code : '';
  const stepCodes = FAILURE_CODES_BY_STEP[failStep] ?? [];
  if (!stepCodes.includes(code)) {
    code = defaultFailureCode(failStep);
  }

  const rawMessage = error && typeof error === 'object' && typeof error.message === 'string'
    ? error.message
    : '';
  const codeFallback = DEFAULT_FAILURE_MESSAGE[code] ?? fallback;
  const message = sanitizeFailureMessage(rawMessage || codeFallback, {
    secrets,
    workspace,
    maxLength: 200,
    fallback: codeFallback,
  });

  return {
    code,
    message,
    step: failStep,
    retriable: retryableForCode(code),
  };
}

const SENSITIVE_METADATA_KEY = /(authorization|signature|secret|password|token|private[_-]?key|credential)/i;

/**
 * @param {string} text
 * @param {string | undefined} workspace
 */
function relativizeWorkspace(text, workspace) {
  if (!workspace) return text;

  const marker = '\u0000DFWS\u0000';
  const variants = new Set();
  const resolved = path.resolve(workspace);
  variants.add(workspace);
  variants.add(resolved);
  variants.add(resolved.replace(/\\/g, '/'));
  variants.add(resolved.replace(/\\/g, '/') + '/');

  let output = text;
  let matched = false;
  for (const variant of [...variants].sort((a, b) => b.length - a.length)) {
    if (!variant) continue;
    if (output.includes(variant)) {
      output = output.split(variant).join(marker);
      matched = true;
    }
  }

  if (!matched) return text;

  // Workspace absolute paths become workspace-relative paths.
  output = output.split(`${marker}/`).join('').split(`${marker}\\`).join('');
  output = output.split(marker).join('');
  output = output.replace(/\\/g, '/');
  if (output === '') output = '.';
  return output;
}

/**
 * Recursively sanitize step metadata: no secrets, no absolute host paths.
 * Workspace paths become relative; other absolute paths become [path].
 *
 * @param {unknown} metadata
 * @param {{ workspace?: string, secrets?: string[] }} [options]
 * @returns {Record<string, unknown>}
 */
export function sanitizeMetadata(metadata, options = {}) {
  const { workspace, secrets = [] } = options;

  const visit = (value, depth) => {
    if (value === null || value === undefined) return value === null ? null : undefined;
    if (typeof value === 'boolean') return value;
    if (typeof value === 'number') return Number.isFinite(value) ? value : undefined;
    if (typeof value === 'bigint') return value.toString();
    if (typeof value === 'string') {
      let text = redactString(value, secrets);
      text = relativizeWorkspace(text, workspace);
      text = stripHostPaths(text);
      text = text.replace(/[\r\n\t]+/g, ' ').trim();
      if (text.length > 1000) text = text.slice(0, 1000);
      return text;
    }
    if (depth >= 4) return undefined;
    if (Array.isArray(value)) {
      return value
        .map((item) => visit(item, depth + 1))
        .filter((item) => item !== undefined)
        .slice(0, 100);
    }
    if (typeof value === 'object') {
      /** @type {Record<string, unknown>} */
      const out = {};
      for (const [key, item] of Object.entries(value)) {
        if (SENSITIVE_METADATA_KEY.test(key)) continue;
        const sanitized = visit(item, depth + 1);
        if (sanitized !== undefined) {
          out[key] = sanitized;
        }
      }
      return out;
    }
    return undefined;
  };

  const sanitized = visit(metadata, 0);
  return sanitized && typeof sanitized === 'object' && !Array.isArray(sanitized) ? sanitized : {};
}

/**
 * Build the exact step-report payload (always includes lease_token, step,
 * status, attempt, error_code, metadata).
 *
 * @param {{
 *   job: { job_id: string, lease_token: string, attempt: number },
 *   step: string,
 *   status: 'running' | 'succeeded' | 'failed',
 *   errorCode?: string | null,
 *   metadata?: Record<string, unknown>,
 *   workspace?: string,
 *   secrets?: string[],
 * }} input
 */
export function buildStepPayload({
  job,
  step,
  status,
  errorCode = null,
  metadata = {},
  workspace,
  secrets = [],
}) {
  if (!ALL_STEPS.includes(step)) {
    throw new TypeError('Unknown worker step.');
  }
  if (!['running', 'succeeded', 'failed'].includes(status)) {
    throw new TypeError('Unknown step status.');
  }
  if (!job || typeof job !== 'object' || typeof job.job_id !== 'string' || typeof job.lease_token !== 'string') {
    throw new TypeError('Job identity is required for step reporting.');
  }
  if (!Number.isInteger(job.attempt) || job.attempt < 1) {
    throw new TypeError('Job attempt must be a positive integer.');
  }
  if (errorCode !== null && (typeof errorCode !== 'string' || !isAllowedFailureCode(step, errorCode))) {
    throw new TypeError('Failure code is not valid for the step.');
  }

  return {
    lease_token: job.lease_token,
    step,
    status,
    attempt: job.attempt,
    error_code: errorCode ?? null,
    metadata: sanitizeMetadata(metadata, { workspace, secrets }),
  };
}

/**
 * Report a step transition through the signed worker client.
 */
export async function reportStep({
  client,
  job,
  step,
  status,
  errorCode = null,
  metadata = {},
  workspace,
  secrets = [],
}) {
  const payload = buildStepPayload({ job, step, status, errorCode, metadata, workspace, secrets });
  return client.reportStep(job.job_id, payload);
}

/**
 * Bind client/job/workspace/secrets for convenient runner calls.
 */
export function createStepReporter({ client, job, workspace, secrets = [] }) {
  return {
    /**
     * @param {string} step
     * @param {'running' | 'succeeded' | 'failed'} status
     * @param {{ errorCode?: string | null, metadata?: Record<string, unknown> }} [options]
     */
    step(step, status, options = {}) {
      return reportStep({
        client,
        job,
        step,
        status,
        errorCode: options.errorCode ?? null,
        metadata: options.metadata ?? {},
        workspace,
        secrets,
      });
    },
  };
}
