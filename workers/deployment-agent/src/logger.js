/**
 * Structured JSON logger with secret redaction.
 *
 * Security rules (WORKER-CONTRACTS §9, docs/SECURITY.md):
 * - Never log header values, signatures, credentials, tokens, or env values.
 * - Redact known GitHub token prefixes, Authorization headers, basic auth
 *   blobs, private keys, DeployFlow worker secrets, and injectable secrets.
 * - Emit one JSON object per line to stdout (or an injected stream).
 */

import path from 'node:path';

export const REDACTED = '[REDACTED]';

const SENSITIVE_KEY = /(authorization|signature|secret|password|token|private[_-]?key|credential)/i;

/** @param {string} value */
function escapeRegExp(value) {
  return value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

/**
 * Redact secret-looking text from a string.
 *
 * @param {unknown} value
 * @param {string[]} [secrets] Additional exact secret values to remove.
 * @returns {string}
 */
export function redactString(value, secrets = []) {
  let text = String(value ?? '');

  for (const secret of [...secrets].filter((item) => typeof item === 'string' && item.length > 0)) {
    // Longest first so a secret containing another secret is removed whole.
    text = text.split(secret).join(REDACTED);
  }

  // PEM private keys (including escaped newlines).
  text = text.replace(
    /-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----(?:\\n|\s|[\s\S])*?-----END [A-Z0-9 ]*PRIVATE KEY-----/g,
    REDACTED,
  );

  // GitHub tokens: ghs_ (installation), ghu_ (user), ghp_, gho_, ghr_, fine-grained PATs.
  text = text.replace(/\b(?:ghs|ghu|ghp|gho|ghr)_[A-Za-z0-9._-]+/g, REDACTED);
  text = text.replace(/\bgithub_pat_[A-Za-z0-9_]+/g, REDACTED);

  // DeployFlow worker credentials.
  text = text.replace(/\bdfw_[A-Za-z0-9._-]+/g, REDACTED);

  // Authorization headers, including git http.extraHeader values such as
  // `AUTHORIZATION: basic <base64>` (any casing).
  text = text.replace(/\b(authorization)\s*:\s*[^\r\n]+/gi, (_match, name) => {
    return `${name}: ${REDACTED}`;
  });

  // Bearer tokens (not already covered by an Authorization header).
  text = text.replace(/\b(Bearer)\s+[A-Za-z0-9._~+/=-]+/gi, (_match, scheme) => `${scheme} ${REDACTED}`);

  // Basic auth blobs, e.g. git's "AUTHORIZATION: basic <base64>".
  text = text.replace(/\b(Basic)\s+[A-Za-z0-9+/=]{8,}/gi, (_match, scheme) => `${scheme} ${REDACTED}`);

  // Credentials embedded in URLs: https://user:pass@host/...
  text = text.replace(/(\bhttps?:\/\/)([^/\s:@]+)(?::([^/\s@]*))?@/gi, (_match, scheme, user) => {
    return `${scheme}${user}:${REDACTED}@`;
  });

  // Generic x-access-token credential fragments.
  text = text.replace(/\bx-access-token\s*:\s*[^\s'",;]+/gi, `x-access-token:${REDACTED}`);

  return text;
}

/**
 * Remove workspace paths from a string, converting them to relative form.
 * Other absolute host paths are collapsed to [path].
 *
 * @param {string} text
 * @param {string | undefined} workspace
 * @returns {string}
 */
export function stripHostPaths(text, workspace) {
  let result = String(text ?? '');
  const marker = '\u0000DFWS\u0000';

  if (workspace) {
    const variants = new Set();
    const resolved = path.resolve(workspace);
    variants.add(workspace);
    variants.add(resolved);
    variants.add(resolved.replace(/\\/g, '/'));

    // Longest first avoids replacing a shorter form before a longer one.
    for (const variant of [...variants].sort((a, b) => b.length - a.length)) {
      if (!variant) continue;
      result = result.split(variant).join(marker);
    }

    // Drop separators immediately after a workspace path so the remaining
    // workspace-relative path is not mistaken for an absolute host path.
    result = result.split(`${marker}/`).join(marker).split(`${marker}\\`).join(marker);
  }

  // Remaining absolute POSIX / Windows / UNC paths become [path].
  result = result.replace(
    /(^|[\s'"(=])(?:\/(?:[^\s'")/,;=]+\/)*[^\s'")/,;=]+|[A-Za-z]:[\\/][^\s'")/,;=]+|\\\\[^\s'")/,;=]+)/g,
    '$1[path]',
  );

  if (workspace) {
    result = result.split(marker).join('');
  }

  return result;
}

/**
 * Produce a safe failure message for /fail and step metadata (<= 200 chars,
 * one line, no secrets, no host paths).
 *
 * @param {unknown} message
 * @param {{ secrets?: string[], workspace?: string, maxLength?: number, fallback?: string }} [options]
 * @returns {string}
 */
export function sanitizeFailureMessage(message, options = {}) {
  const { secrets = [], workspace, maxLength = 200, fallback = 'The operation failed.' } = options;

  let text = redactString(message, secrets);
  text = stripHostPaths(text, workspace);
  text = text.replace(/[\r\n\t]+/g, ' ').replace(/\s{2,}/g, ' ').trim();

  if (text.length === 0) {
    text = fallback;
  }

  if (text.length > maxLength) {
    text = text.slice(0, maxLength);
  }

  return text;
}

/**
 * Recursively sanitize a value for JSON logging.
 *
 * @param {unknown} value
 * @param {{ secrets?: string[], seen?: WeakSet<object>, depth?: number }} [context]
 * @returns {unknown}
 */
export function sanitizeValue(value, context = {}) {
  const { secrets = [], seen = new WeakSet(), depth = 0 } = context;

  if (value === null || value === undefined) return value;
  if (typeof value === 'string') return redactString(value, secrets);
  if (typeof value === 'number') return Number.isFinite(value) ? value : String(value);
  if (typeof value === 'boolean') return value;
  if (typeof value === 'bigint') return value.toString();
  if (typeof value === 'function' || typeof value === 'symbol') return undefined;

  if (value instanceof Error) {
    return {
      name: value.name,
      message: redactString(value.message, secrets),
      ...(typeof value.code === 'string' ? { code: value.code } : {}),
    };
  }

  if (value instanceof Date) return value.toISOString();

  if (typeof value === 'object') {
    if (seen.has(value)) return '[Circular]';
    if (depth >= 8) return '[Truncated]';
    seen.add(value);

    if (Array.isArray(value)) {
      return value.map((item) => sanitizeValue(item, { secrets, seen, depth: depth + 1 }));
    }

    /** @type {Record<string, unknown>} */
    const out = {};
    for (const [key, item] of Object.entries(value)) {
      if (SENSITIVE_KEY.test(key)) {
        out[key] = REDACTED;
        continue;
      }
      const sanitized = sanitizeValue(item, { secrets, seen, depth: depth + 1 });
      if (sanitized !== undefined) {
        out[key] = sanitized;
      }
    }
    return out;
  }

  return String(value);
}

const LEVELS = { debug: 10, info: 20, warn: 30, error: 40 };

/**
 * Small structured JSON logger. Writes one JSON line per call to `stream`.
 *
 * `secretsFn` (optional getter) is re-evaluated on every write and merged
 * with the static `secrets` list — the runner uses it so env values fetched
 * AFTER logger creation are redacted from every later line.
 *
 * @param {{
 *   stream?: { write: (chunk: string) => unknown },
 *   level?: 'debug' | 'info' | 'warn' | 'error',
 *   base?: Record<string, unknown>,
 *   secrets?: string[],
 *   secretsFn?: () => string[],
 * }} [options]
 */
export function createLogger(options = {}) {
  const {
    stream = process.stdout,
    level = 'info',
    base = {},
    secrets = [],
    secretsFn,
  } = options;

  const threshold = LEVELS[level] ?? LEVELS.info;
  const secretList = [...secrets].filter((item) => typeof item === 'string' && item.length > 0);
  const dynamicSecrets = typeof secretsFn === 'function' ? secretsFn : null;
  /** @returns {string[]} static + dynamically-provided secrets */
  const allSecrets = () => {
    let extra = [];
    if (dynamicSecrets) {
      try {
        const produced = dynamicSecrets();
        if (Array.isArray(produced)) extra = produced;
      } catch {
        extra = [];
      }
    }
    return [...secretList, ...extra].filter((item) => typeof item === 'string' && item.length > 0);
  };

  /**
   * @param {'debug' | 'info' | 'warn' | 'error'} lvl
   * @param {string} message
   * @param {Record<string, unknown> | Error} [fields]
   */
  function write(lvl, message, fields = {}) {
    if ((LEVELS[lvl] ?? LEVELS.info) < threshold) return;

    const secretsNow = allSecrets();
    const fieldObject = fields instanceof Error ? { error: fields } : fields ?? {};
    const safeBase = sanitizeValue(base, { secrets: secretsNow });
    const safeFields = sanitizeValue(fieldObject, { secrets: secretsNow });

    const record = {
      ...(safeBase && typeof safeBase === 'object' ? safeBase : {}),
      ...(safeFields && typeof safeFields === 'object' ? safeFields : {}),
      ts: new Date().toISOString(),
      level: lvl,
      msg: redactString(message, secretsNow),
    };

    let line;
    try {
      line = JSON.stringify(record);
    } catch {
      line = JSON.stringify({
        ts: record.ts,
        level: lvl,
        msg: redactString(message, secretsNow),
        log_error: 'unserializable_fields',
      });
    }

    try {
      stream.write(`${line}\n`);
    } catch {
      // Logging must never crash the worker.
    }
  }

  return {
    level,
    secrets: secretList,
    debug: (message, fields) => write('debug', message, fields),
    info: (message, fields) => write('info', message, fields),
    warn: (message, fields) => write('warn', message, fields),
    error: (message, fields) => write('error', message, fields),
    /**
     * @param {string} message
     * @param {Record<string, unknown> | Error} [fields]
     */
    log: (message, fields) => write('info', message, fields),
    /** @param {Record<string, unknown>} bindings */
    child: (bindings) => createLogger({
      stream,
      level,
      base: { ...base, ...bindings },
      secrets: secretList,
      ...(dynamicSecrets ? { secretsFn: dynamicSecrets } : {}),
    }),
  };
}

// Keep the helper referenced for callers importing only the logger helpers.
export { escapeRegExp };
