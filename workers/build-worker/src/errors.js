/**
 * Shared error types for build worker steps.
 *
 * Every step failure carries a WorkerFailureCode (docs/ERROR-CODES.md §2)
 * so the runner can report a valid code for the step without parsing error
 * messages. Messages stored on these errors are already safe to send to the
 * control plane: no secrets, no host paths.
 */

export class StepError extends Error {
  /**
   * @param {string} code WorkerFailureCode (or CANCELLED for aborts)
   * @param {string} message Sanitized human sentence (<= 200 chars)
   * @param {{ step?: string, retriable?: boolean, cause?: unknown }} [options]
   */
  constructor(code, message, options = {}) {
    super(message);
    this.name = this.constructor.name;
    /** @type {string} */
    this.code = code;
    /** @type {string | undefined} */
    this.step = options.step;
    /** @type {boolean | undefined} */
    this.retriable = options.retriable;
    if (options.cause !== undefined) {
      this.cause = options.cause;
    }
  }
}

export class CloneError extends StepError {
  constructor(code, message, options = {}) {
    super(code, message, { step: 'clone', ...options });
  }
}

export class BuildError extends StepError {
  constructor(code, message, options = {}) {
    super(code, message, { step: 'build', ...options });
  }
}

export class PushError extends StepError {
  constructor(code, message, options = {}) {
    super(code, message, { step: 'push', ...options });
  }
}

export class CancelledError extends StepError {
  constructor(message = 'Job was cancelled.', options = {}) {
    super('CANCELLED', message, { retriable: false, ...options });
  }
}

export class ConfigError extends Error {
  /** @param {string} message */
  constructor(message) {
    super(message);
    this.name = 'ConfigError';
  }
}
