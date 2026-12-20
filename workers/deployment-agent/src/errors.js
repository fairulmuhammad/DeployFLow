/**
 * Shared error types for deployment-agent steps (DF-023).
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

export class DeployError extends StepError {
  /**
   * @param {string} code
   * @param {string} message
   * @param {{ step?: string, retriable?: boolean, cause?: unknown }} [options]
   */
  constructor(code, message, options = {}) {
    super(code, message, { ...options });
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
