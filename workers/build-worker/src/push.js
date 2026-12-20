/**
 * Registry push + digest read-back + build completion (DF-019).
 *
 * - Re-runs rootless `buildctl` with exactly the same frontend/locals/opts
 *   as the OCI-tar build (src/build.js), but `--output
 *   type=image,name=<host>/<repo>:<tag>,push=true`.
 * - Registry credentials are supplied ONLY through a per-job docker config
 *   created with `fs.mkdtemp` OUTSIDE the job workspace (os.tmpdir()
 *   prefix `deployflow-docker-config-`), lstat-verified as a real
 *   directory, with `config.json` written `wx`/0600 and the whole
 *   directory removed in a `finally` on every path. It is never inside
 *   the build context, so `COPY . .` can never bake credentials into the
 *   image. The child `DOCKER_CONFIG` env var points at it. Credentials
 *   never appear in argv, logs, or error messages; buildctl output is
 *   redacted before classification.
 * - After a successful push the digest is read back from the registry
 *   (`GET /v2/<repo>/manifests/<tag>`; on a 401 Bearer challenge such as
 *   GHCR's, a token is fetched from the realm and the manifest retried
 *   once with `Authorization: Bearer …`), under a per-request timeout and
 *   a 1 MiB body cap, compared with the local OCI tar manifest digest
 *   when one can be read, and only then reported via
 *   `POST /internal/jobs/{job}/complete` (client.completeJob).
 * - Retriable failures (registry unavailable / push failed / timeout) are
 *   retried with abort-aware backoff; auth failures and digest mismatches
 *   are never retried.
 */

import { createHash } from 'node:crypto';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { PushError, CancelledError } from './errors.js';
import { validateBuildkitHost, validateRegistryHost, resolveRegistryScheme } from './config.js';
import { redactString } from './logger.js';
import { minimalEnv, runCommand, sleep as defaultSleep } from './process.js';

const DEFAULT_BUILDKIT_HOST = 'unix:///run/buildkit/buildkitd.sock';
const DEFAULT_PUSH_TIMEOUT_MS = 600_000;
const DEFAULT_PUSH_RETRIES = 3;
export const DEFAULT_PUSH_BACKOFF_MS = Object.freeze([5000, 15_000, 45_000]);
export const READBACK_TIMEOUT_MS = 30_000;
export const MAX_MANIFEST_BYTES = 1024 * 1024;
export const MAX_INDEX_ENTRY_BYTES = 1024 * 1024;
const DIGEST_RE = /^sha256:[0-9a-f]{64}$/;
const TAG_RE = /^[A-Za-z0-9_][A-Za-z0-9._-]{0,127}$/;
const REPOSITORY_SEGMENT_RE = /^[a-z0-9]+(?:[._-]+[a-z0-9]+)*$/;
const AUTH_FAILURE_RE = /\b401\b|\b403\b|unauthorized|authentication (required|failed)|invalid credentials|access denied|permission denied/i;
const UNAVAILABLE_RE = /\b429\b|\b500\b|\b502\b|\b503\b|\b504\b|too many requests|econnrefused|enotfound|no such host|network is unreachable|server misbehaving|i\/o timeout|request timed out/i;
const ACCEPT_HEADER = [
  'application/vnd.oci.image.manifest.v1+json',
  'application/vnd.docker.distribution.manifest.v2+json',
  'application/vnd.docker.distribution.manifest.list.v2+json',
  'application/vnd.oci.image.index.v1+json',
].join(', ');

/** @param {string} message */
function registryUnavailable(message = 'Registry is unavailable.') {
  return new PushError('REGISTRY_UNAVAILABLE', message, { retriable: true });
}

/** @param {string} message */
function registryAuthFailed(message = 'Registry authentication failed.') {
  return new PushError('REGISTRY_AUTH_FAILED', message, { retriable: false });
}

/** @param {string} message */
function pushFailure(message) {
  return new PushError('PUSH_FAILED', message, { retriable: false });
}

/** @param {AbortSignal | undefined} signal */
function cancelledPush(signal) {
  return new CancelledError('Job was cancelled.', { step: 'push' });
}

/**
 * Validate a registry repository path: lowercase segments separated by `/`,
 * no leading/trailing separators, no uppercase/`@`/`:`/whitespace.
 *
 * @param {unknown} repository
 * @returns {string}
 */
export function validateRegistryRepository(repository) {
  if (typeof repository !== 'string' || repository.length === 0 || repository.length > 255) {
    throw pushFailure('Image repository is invalid.');
  }
  if (/[\s\x00-\x1f\x7f:@\\]/.test(repository) || repository !== repository.toLowerCase()) {
    throw pushFailure('Image repository is invalid.');
  }
  const segments = repository.split('/');
  if (segments.some((segment) => !REPOSITORY_SEGMENT_RE.test(segment))) {
    throw pushFailure('Image repository is invalid.');
  }
  return repository;
}

/**
 * Resolve and validate the image reference for a build job against the
 * worker's configured registry. Fails closed (non-retriable PUSH_FAILED)
 * when the payload registry does not match REGISTRY_HOST.
 *
 * @param {{ image: any, config: any }} input
 * @returns {{ host: string, repository: string, tag: string, taggedReference: string }}
 */
export function resolveImageReference({ image, config } = {}) {
  if (!image || typeof image !== 'object' || Array.isArray(image)) {
    throw pushFailure('Image reference is required.');
  }
  const registry = typeof image.registry === 'string' ? image.registry : '';
  const repository = validateRegistryRepository(image.repository);
  const tag = typeof image.tag === 'string' ? image.tag : '';
  if (!TAG_RE.test(tag)) {
    throw pushFailure('Image tag is invalid.');
  }

  let host;
  try {
    host = validateRegistryHost(typeof config?.registryHost === 'string' ? config.registryHost : '');
  } catch {
    throw pushFailure('Registry host configuration is invalid.');
  }

  // Exact (case-insensitive) match against the configured registry: never
  // push to a host the operator did not configure.
  if (registry.toLowerCase() !== host) {
    throw pushFailure('Image registry does not match the configured registry host.');
  }

  // Push-target alias (REGISTRY_PUSH_HOST): BuildKit pushes to this host
  // (e.g. localhost for plain-HTTP loopback registries) while the
  // reported image_uri and the read-back use the canonical host.
  let pushHost = host;
  if (typeof config?.registryPushHost === 'string' && config.registryPushHost !== '') {
    try {
      pushHost = validateRegistryHost(config.registryPushHost);
    } catch {
      throw pushFailure('Registry push host configuration is invalid.');
    }
  }

  return { host, pushHost, repository, tag, taggedReference: `${pushHost}/${repository}:${tag}` };
}

/**
 * Parse one 512-byte ustar header.
 *
 * @param {Buffer} header Exactly 512 bytes.
 * @returns {{ name: string, size: number, empty: boolean } | null}
 */
function parseUstarHeader(header) {
  if (header.every((byte) => byte === 0)) {
    return { name: '', size: 0, empty: true };
  }
  const rawName = header.toString('utf8', 0, 100).split('\0')[0];
  const rawPrefix = header.toString('utf8', 345, 500).split('\0')[0];
  const name = (rawPrefix ? `${rawPrefix}/${rawName}` : rawName).replace(/^\.\//, '');
  const sizeRaw = header.toString('utf8', 124, 136).split('\0')[0].trim();
  const size = sizeRaw === '' ? 0 : Number.parseInt(sizeRaw, 8);
  if (!Number.isSafeInteger(size) || size < 0) return null;
  return { name, size, empty: false };
}

/**
 * @param {unknown} value
 * @returns {string | null}
 */
function digestFromIndexJson(value) {
  try {
    const parsed = typeof value === 'string' ? JSON.parse(value) : value;
    const digest = parsed?.manifests?.[0]?.digest;
    return typeof digest === 'string' && DIGEST_RE.test(digest) ? digest : null;
  } catch {
    return null;
  }
}

/**
 * Extract `config.digest` from a manifest JSON document. The config digest
 * is the cross-serialization identity of an image: the same config+layers
 * serialize to different manifest digests under OCI vs Docker media types
 * (verified live against registry:2 + BuildKit, DF-019 E2E), so config
 * digests — not manifest digests — are what local and registry manifests
 * can be compared by.
 *
 * @param {unknown} value
 * @returns {string | null}
 */
export function configDigestFromManifestJson(value) {
  try {
    const parsed = typeof value === 'string' ? JSON.parse(value) : value;
    const digest = parsed?.config?.digest;
    return typeof digest === 'string' && DIGEST_RE.test(digest) ? digest : null;
  } catch {
    return null;
  }
}

/**
 * Minimal ustar reader (pure buffer): extract `manifests[0].digest` from
 * the `index.json` entry of an OCI image tar. Returns null when the
 * tar/index is unreadable or the index entry exceeds the 1 MiB cap (a
 * missing local digest is not an error; manifest_sha256 is omitted).
 *
 * @param {Buffer} buffer
 * @returns {string | null}
 */
export function parseOciTarIndexDigest(buffer) {
  try {
    if (!Buffer.isBuffer(buffer) || buffer.length < 512) return null;
    let offset = 0;
    while (offset + 512 <= buffer.length) {
      const parsed = parseUstarHeader(buffer.subarray(offset, offset + 512));
      if (parsed === null) return null;
      if (parsed.empty) break;
      const dataStart = offset + 512;
      if (parsed.name === 'index.json') {
        if (parsed.size > MAX_INDEX_ENTRY_BYTES || dataStart + parsed.size > buffer.length) return null;
        return digestFromIndexJson(buffer.toString('utf8', dataStart, dataStart + parsed.size));
      }
      offset = dataStart + Math.ceil(parsed.size / 512) * 512;
    }
    return null;
  } catch {
    return null;
  }
}

/**
 * Pure-buffer variant: resolve `index.json` → manifest blob
 * (`blobs/sha256/<hex>`, capped at 1 MiB) → `config.digest`. Null when any
 * step is unreadable. This is the identity the pushed registry manifest
 * is compared by (see configDigestFromManifestJson).
 *
 * @param {Buffer} buffer
 * @returns {string | null}
 */
export function parseOciTarConfigDigest(buffer) {
  try {
    if (!Buffer.isBuffer(buffer) || buffer.length < 512) return null;
    const manifestDigest = parseOciTarIndexDigest(buffer);
    if (manifestDigest === null) return null;
    const blobName = `blobs/sha256/${manifestDigest.slice('sha256:'.length)}`;
    let offset = 0;
    while (offset + 512 <= buffer.length) {
      const parsed = parseUstarHeader(buffer.subarray(offset, offset + 512));
      if (parsed === null) return null;
      if (parsed.empty) break;
      const dataStart = offset + 512;
      if (parsed.name === blobName) {
        if (parsed.size > MAX_INDEX_ENTRY_BYTES || dataStart + parsed.size > buffer.length) return null;
        return configDigestFromManifestJson(buffer.toString('utf8', dataStart, dataStart + parsed.size));
      }
      offset = dataStart + Math.ceil(parsed.size / 512) * 512;
    }
    return null;
  } catch {
    return null;
  }
}

/**
 * Read the local manifest digest from an OCI tar file WITHOUT loading the
 * whole tar into memory: 512-byte headers are read sequentially at
 * offsets via an fd, file data is skipped by seeking, and only the
 * `index.json` entry (capped at 1 MiB) is read. Null when unreadable,
 * truncated, or the index entry exceeds the cap.
 *
 * @param {string} tarPath
 * @returns {Promise<string | null>}
 */
export async function readLocalManifestDigest(tarPath) {
  let handle = null;
  try {
    handle = await fs.open(tarPath, 'r');
    const headerBuffer = Buffer.alloc(512);
    let offset = 0;
    for (;;) {
      const { bytesRead } = await handle.read(headerBuffer, 0, 512, offset);
      if (bytesRead < 512) return null;
      const parsed = parseUstarHeader(headerBuffer);
      if (parsed === null) return null;
      if (parsed.empty) return null;
      const dataStart = offset + 512;
      if (parsed.name === 'index.json') {
        if (parsed.size > MAX_INDEX_ENTRY_BYTES) return null;
        const entry = Buffer.alloc(parsed.size);
        let readSoFar = 0;
        while (readSoFar < parsed.size) {
          const chunk = await handle.read(entry, readSoFar, parsed.size - readSoFar, dataStart + readSoFar);
          if (chunk.bytesRead === 0) return null;
          readSoFar += chunk.bytesRead;
        }
        return digestFromIndexJson(entry.toString('utf8'));
      }
      offset = dataStart + Math.ceil(parsed.size / 512) * 512;
    }
  } catch {
    return null;
  } finally {
    if (handle) {
      try {
        await handle.close();
      } catch {
        // Ignore close errors; the digest outcome is already decided.
      }
    }
  }
}

/**
 * Streaming variant of parseOciTarConfigDigest: fd header reads with
 * seeks past file data; only `index.json` and blobs up to the 1 MiB cap
 * are read (layer blobs are skipped by size, and any small blob whose
 * content does not parse as a manifest with a config digest is ignored).
 * The manifest blob may precede or follow `index.json`; both orders are
 * handled. Null when the config digest cannot be established.
 *
 * @param {string} tarPath
 * @returns {Promise<string | null>}
 */
export async function readLocalConfigDigest(tarPath) {
  let handle = null;
  try {
    handle = await fs.open(tarPath, 'r');
    const headerBuffer = Buffer.alloc(512);
    const readEntry = async (dataStart, size) => {
      const entry = Buffer.alloc(size);
      let readSoFar = 0;
      while (readSoFar < size) {
        const chunk = await handle.read(entry, readSoFar, size - readSoFar, dataStart + readSoFar);
        if (chunk.bytesRead === 0) return null;
        readSoFar += chunk.bytesRead;
      }
      return entry.toString('utf8');
    };
    let manifestHex = null;
    /** @type {{ hex: string, configDigest: string } | null} */
    let pending = null;
    let offset = 0;
    for (;;) {
      const { bytesRead } = await handle.read(headerBuffer, 0, 512, offset);
      if (bytesRead < 512) return null;
      const parsed = parseUstarHeader(headerBuffer);
      if (parsed === null || parsed.empty) return null;
      const dataStart = offset + 512;
      if (parsed.name === 'index.json') {
        if (parsed.size > MAX_INDEX_ENTRY_BYTES) return null;
        const text = await readEntry(dataStart, parsed.size);
        if (text === null) return null;
        const digest = digestFromIndexJson(text);
        if (digest === null) return null;
        manifestHex = digest.slice('sha256:'.length);
        if (pending !== null && pending.hex === manifestHex) return pending.configDigest;
      } else if (parsed.name.startsWith('blobs/sha256/') && parsed.size <= MAX_INDEX_ENTRY_BYTES) {
        const text = await readEntry(dataStart, parsed.size);
        if (text !== null) {
          const configDigest = configDigestFromManifestJson(text);
          if (configDigest !== null) {
            const hex = parsed.name.slice('blobs/sha256/'.length);
            if (manifestHex !== null && hex === manifestHex) return configDigest;
            pending = { hex, configDigest };
          }
        }
      }
      offset = dataStart + Math.ceil(parsed.size / 512) * 512;
    }
  } catch {
    return null;
  } finally {
    if (handle) {
      try {
        await handle.close();
      } catch {
        // Ignore close errors; the outcome is already decided.
      }
    }
  }
}

/**
 * @param {any} spec Normalized build spec (dockerfilePath/context/platform/target/buildArgs)
 * @param {string} workspace
 * @param {string} buildkitHost
 * @param {string} taggedReference
 * @returns {string[]}
 */
function buildPushArgs(spec, workspace, buildkitHost, taggedReference) {
  const root = path.resolve(workspace);
  const dockerfileAbs = path.resolve(root, spec.dockerfilePath);
  const contextAbs = path.resolve(root, spec.context);
  const dockerfileDir = path.dirname(dockerfileAbs);
  const dockerfileName = path.basename(dockerfileAbs);

  const args = [
    '--addr', buildkitHost,
    'build',
    '--frontend', 'dockerfile.v0',
    '--local', `context=${contextAbs}`,
    '--local', `dockerfile=${dockerfileDir}`,
    '--opt', `filename=${dockerfileName}`,
    '--opt', `platform=${spec.platform ?? 'linux/amd64'}`,
  ];
  if (spec.target) {
    args.push('--opt', `target=${spec.target}`);
  }
  const sortedArgs = Object.entries(spec.buildArgs ?? {}).sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0));
  for (const [key, value] of sortedArgs) {
    args.push('--opt', `build-arg:${key}=${value}`);
  }
  args.push('--output', `type=image,name=${taggedReference},push=true`);
  return args;
}

/**
 * Push the built image and read its digest back from the registry.
 *
 * @param {{
 *   workspace: string,
 *   spec: any,
 *   imageRef?: { host: string, repository: string, tag: string, taggedReference: string },
 *   image?: any,
 *   outputPath?: string,
 *   config?: any,
 *   run?: typeof runCommand,
 *   fetchImpl?: typeof fetch,
 *   sleep?: (ms: number, signal?: AbortSignal) => Promise<void>,
 *   signal?: AbortSignal,
 *   log?: any,
 *   timeoutMs?: number,
 *   retries?: number,
 *   backoffMs?: number[],
 *   readbackTimeoutMs?: number,
 *   onOutput?: (stream: 'stdout' | 'stderr', chunk: string) => void,
 *   secrets?: string[],
 *   now?: () => number,
 * }} options
 * @returns {Promise<{ imageUri: string, imageDigest: string, manifestSha256?: string, durationMs: number }>}
 */
export async function pushImage(options = {}) {
  const {
    workspace,
    spec,
    outputPath,
    config = {},
    run = runCommand,
    fetchImpl = globalThis.fetch,
    sleep = defaultSleep,
    signal,
    log,
    onOutput,
    now = () => Date.now(),
  } = options;

  if (typeof workspace !== 'string' || workspace.trim() === '') {
    throw pushFailure('Workspace path is required.');
  }
  if (!spec || typeof spec !== 'object' || typeof spec.dockerfilePath !== 'string'
    || typeof spec.context !== 'string') {
    throw pushFailure('Build specification is required for push.');
  }

  const imageRef = options.imageRef ?? resolveImageReference({ image: options.image, config });
  const { host, pushHost = host, repository, tag, taggedReference } = imageRef;

  let buildkitHost;
  try {
    buildkitHost = validateBuildkitHost(
      typeof config?.buildkitHost === 'string' && config.buildkitHost.length > 0
        ? config.buildkitHost
        : DEFAULT_BUILDKIT_HOST,
    );
  } catch {
    throw pushFailure('BuildKit host configuration is invalid.');
  }

  const username = typeof config?.registryUsername === 'string' && config.registryUsername !== ''
    ? config.registryUsername
    : null;
  const password = typeof config?.registryPassword === 'string' && config.registryPassword !== ''
    ? config.registryPassword
    : null;
  if ((username === null) !== (password === null)) {
    throw pushFailure('Registry credentials configuration is invalid.');
  }
  const basicAuth = username && password
    ? Buffer.from(`${username}:${password}`, 'utf8').toString('base64')
    : '';
  const secrets = [
    ...(Array.isArray(options.secrets) ? options.secrets : []),
    password ?? '',
    basicAuth,
  ].filter((value) => typeof value === 'string' && value.length > 0);

  const timeoutMs = Number.isFinite(options.timeoutMs) && options.timeoutMs > 0
    ? Math.floor(options.timeoutMs)
    : Number.isFinite(config?.registryPushTimeoutMs) && config.registryPushTimeoutMs > 0
      ? Math.floor(config.registryPushTimeoutMs)
      : DEFAULT_PUSH_TIMEOUT_MS;
  const retries = Number.isInteger(options.retries) && options.retries >= 0
    ? options.retries
    : Number.isInteger(config?.registryPushRetries) && config.registryPushRetries >= 0
      ? config.registryPushRetries
      : DEFAULT_PUSH_RETRIES;
  const backoff = (Array.isArray(options.backoffMs) && options.backoffMs.length > 0
    ? options.backoffMs
    : [...DEFAULT_PUSH_BACKOFF_MS]).slice(0, retries);
  const scheme = resolveRegistryScheme(host, config?.registryScheme);
  const readbackTimeoutMs = Number.isFinite(options.readbackTimeoutMs) && options.readbackTimeoutMs > 0
    ? Math.floor(options.readbackTimeoutMs)
    : Number.isFinite(config?.registryReadbackTimeoutMs) && config.registryReadbackTimeoutMs > 0
      ? Math.floor(config.registryReadbackTimeoutMs)
      : READBACK_TIMEOUT_MS;
  const tarPath = typeof outputPath === 'string' && outputPath !== ''
    ? outputPath
    : path.join(path.resolve(workspace), 'image.oci.tar');

  const runFn = typeof run === 'function' ? run : runCommand;
  const fetchFn = typeof fetchImpl === 'function' ? fetchImpl : globalThis.fetch;
  const sleepFn = typeof sleep === 'function' ? sleep : defaultSleep;
  if (typeof fetchFn !== 'function') {
    throw new PushError('REGISTRY_UNAVAILABLE', 'Registry is unavailable.', { retriable: true });
  }

  const safeOnOutput = typeof onOutput === 'function'
    ? (stream, chunk) => {
      try {
        onOutput(stream, redactString(chunk, secrets));
      } catch {
        // Output callbacks must never break the push.
      }
    }
    : undefined;

  const args = buildPushArgs(spec, workspace, buildkitHost, taggedReference);
  const startedAt = now();

  // Registry credentials live only in this per-job docker config, created
  // OUTSIDE the workspace via mkdtemp (never inside the build context) and
  // removed in the finally below on every path (success, failure, cancel,
  // and partial setup failure after mkdtemp).
  /** @type {string | null} */
  let dockerConfigDir = null;
  let dockerConfigWritten = false;

  /**
   * Per-request signal combining the caller signal with the read-back
   * timeout. Caller abort wins as CANCELLED; timeout abort surfaces as
   * REGISTRY_UNAVAILABLE via the catch mapping in fetchReadback.
   */
  const readbackSignal = () => {
    // Manual controller + REF'D timer on every path: AbortSignal.timeout's
    // internal timer is unref'd, so a fetch whose only pending handle is
    // that timer lets the event loop drain (Node 22 CI: the test process
    // exits and remaining tests are cancelledByParent). The timer is
    // cleared in cleanup() as soon as the request settles.
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), readbackTimeoutMs);
    const onAbort = () => controller.abort();
    if (signal) {
      if (signal.aborted) {
        controller.abort();
      } else {
        signal.addEventListener('abort', onAbort, { once: true });
      }
    }
    return {
      fetchSignal: controller.signal,
      cleanup: () => {
        clearTimeout(timer);
        signal?.removeEventListener('abort', onAbort);
      },
    };
  };

  /** @param {any} error */
  const mapReadbackError = (error) => {
    if (error instanceof PushError) return error;
    if (error instanceof CancelledError) return error.step === 'push' ? error : cancelledPush(signal);
    if (signal?.aborted) return cancelledPush(signal);
    return registryUnavailable();
  };

  /**
   * One registry GET under the read-back timeout. Caller abort ->
   * CancelledError(push); timeout/network -> REGISTRY_UNAVAILABLE.
   *
   * @param {string} url
   * @param {Record<string, string>} headers
   */
  const fetchReadback = async (url, headers) => {
    const { fetchSignal, cleanup } = readbackSignal();
    try {
      return await fetchFn(url, { method: 'GET', headers, signal: fetchSignal, redirect: 'manual' });
    } catch (error) {
      throw mapReadbackError(error);
    } finally {
      cleanup();
    }
  };

  /**
   * Read a response body capped at MAX_MANIFEST_BYTES. Streams via
   * getReader() when available; falls back to arrayBuffer/text with a
   * length check (for fakes lacking getReader). Exceeding the cap is a
   * retriable REGISTRY_UNAVAILABLE, never an unbounded buffer.
   *
   * @param {any} response
   * @returns {Promise<Buffer>}
   */
  const readBodyCapped = async (response) => {
    try {
      if (response?.body && typeof response.body.getReader === 'function') {
        const reader = response.body.getReader();
        /** @type {Buffer[]} */
        const chunks = [];
        let total = 0;
        try {
          for (;;) {
            const { done, value } = await reader.read();
            if (done) break;
            if (value) {
              total += value.byteLength;
              if (total > MAX_MANIFEST_BYTES) {
                try {
                  await reader.cancel();
                } catch {
                  // Best-effort cancel on overflow.
                }
                throw registryUnavailable();
              }
              chunks.push(Buffer.from(value));
            }
          }
        } catch (error) {
          if (error instanceof PushError) throw error;
          throw mapReadbackError(error);
        }
        return Buffer.concat(chunks);
      }
      const bytes = typeof response?.arrayBuffer === 'function'
        ? Buffer.from(await response.arrayBuffer())
        : Buffer.from(await response.text(), 'utf8');
      if (bytes.length > MAX_MANIFEST_BYTES) throw registryUnavailable();
      return bytes;
    } catch (error) {
      if (error instanceof PushError || error instanceof CancelledError) throw error;
      throw mapReadbackError(error);
    }
  };

  /**
   * @param {any} response
   * @returns {Promise<any>}
   */
  const readJsonCapped = async (response) => {
    const bytes = await readBodyCapped(response);
    try {
      return JSON.parse(bytes.toString('utf8'));
    } catch {
      throw registryUnavailable();
    }
  };

  /**
   * Parse a `WWW-Authenticate: Bearer realm="…",service="…",scope="…"`
   * challenge. Realm is required; service/scope are optional.
   *
   * @param {unknown} value
   * @returns {{ realm: string, service?: string, scope?: string } | null}
   */
  const parseBearerChallenge = (value) => {
    if (typeof value !== 'string') return null;
    const match = /^\s*Bearer\s+(.+)$/i.exec(value);
    if (!match) return null;
    /** @type {Record<string, string>} */
    const attrs = {};
    const attrRe = /([A-Za-z]+)\s*=\s*"([^"]*)"/g;
    let attrMatch;
    while ((attrMatch = attrRe.exec(match[1])) !== null) {
      attrs[attrMatch[1].toLowerCase()] = attrMatch[2];
    }
    if (!attrs.realm) return null;
    return {
      realm: attrs.realm,
      ...(attrs.service ? { service: attrs.service } : {}),
      ...(attrs.scope ? { scope: attrs.scope } : {}),
    };
  };

  /**
   * Exchange the configured Basic credentials for a Bearer token at the
   * challenge realm (GHCR-style flow). 401/403 from the token endpoint is
   * a terminal auth failure; any other token failure is retriable
   * REGISTRY_UNAVAILABLE. The token is never logged.
   *
   * @param {{ realm: string, service?: string, scope?: string }} challenge
   * @returns {Promise<string>}
   */
  const fetchBearerToken = async (challenge) => {
    let tokenUrl;
    try {
      tokenUrl = new URL(challenge.realm);
    } catch {
      throw registryAuthFailed();
    }
    // Never send registry credentials to a cleartext or downgraded realm:
    // https always, http only when the registry itself is http.
    if (tokenUrl.protocol !== 'https:' && !(scheme === 'http' && tokenUrl.protocol === 'http:')) {
      throw registryAuthFailed();
    }
    if (challenge.service) tokenUrl.searchParams.set('service', challenge.service);
    if (challenge.scope) tokenUrl.searchParams.set('scope', challenge.scope);

    /** @type {Record<string, string>} */
    const headers = { Accept: 'application/json' };
    if (basicAuth) headers.Authorization = `Basic ${basicAuth}`;
    const response = await fetchReadback(tokenUrl.toString(), headers);

    const status = typeof response?.status === 'number' ? response.status : 0;
    if (status === 401 || status === 403) throw registryAuthFailed();
    const ok = typeof response?.ok === 'boolean' ? response.ok : status >= 200 && status < 300;
    if (!ok) throw registryUnavailable();

    const parsed = await readJsonCapped(response);
    const token = parsed?.token ?? parsed?.access_token;
    if (typeof token !== 'string' || token.length === 0) throw registryUnavailable();
    return token;
  };

  const readBackDigest = async () => {
    const url = `${scheme}://${host}/v2/${repository}/manifests/${encodeURIComponent(tag)}`;
    const manifestHeaders = (/** @type {string | undefined} */ authorization) => {
      /** @type {Record<string, string>} */
      const headers = { Accept: ACCEPT_HEADER };
      if (authorization) headers.Authorization = authorization;
      return headers;
    };

    let response = await fetchReadback(
      url,
      manifestHeaders(basicAuth ? `Basic ${basicAuth}` : undefined),
    );
    if (signal?.aborted) throw cancelledPush(signal);

    let status = typeof response?.status === 'number' ? response.status : 0;
    if (status === 401) {
      let challengeHeader = '';
      try {
        challengeHeader = response.headers?.get?.('WWW-Authenticate') ?? '';
      } catch {
        challengeHeader = '';
      }
      const challenge = parseBearerChallenge(challengeHeader);
      if (!challenge) throw registryAuthFailed();
      const token = await fetchBearerToken(challenge);
      // Retry the manifest once with Bearer — Basic is NOT sent here.
      response = await fetchReadback(url, manifestHeaders(`Bearer ${token}`));
      if (signal?.aborted) throw cancelledPush(signal);
      status = typeof response?.status === 'number' ? response.status : 0;
    }

    if (status === 401 || status === 403) {
      throw registryAuthFailed();
    }
    if (status === 404) {
      throw new PushError('DIGEST_MISMATCH', 'Pushed image digest could not be read back from the registry.', { retriable: false });
    }
    if (status >= 500 || status === 429) {
      throw registryUnavailable();
    }
    const ok = typeof response?.ok === 'boolean' ? response.ok : status >= 200 && status < 300;
    if (!ok) {
      throw registryUnavailable();
    }

    let headerDigest = '';
    try {
      headerDigest = response.headers?.get?.('Docker-Content-Digest') ?? '';
    } catch {
      headerDigest = '';
    }
    const headerValid = typeof headerDigest === 'string' && DIGEST_RE.test(headerDigest);

    // The body is read (capped) even when the digest header is present:
    // the manifest's config digest is the identity compared against the
    // local tar (manifest digests differ across OCI/Docker media types
    // for the same image). Fakes/responses without a readable body fall
    // back to the header alone, with configDigest unknown.
    const hasReadableBody = typeof response?.arrayBuffer === 'function'
      || typeof response?.text === 'function'
      || typeof response?.body?.getReader === 'function';
    /** @type {Buffer | null} */
    let bytes = null;
    if (hasReadableBody) {
      bytes = await readBodyCapped(response);
    }
    /** @type {string | null} */
    const configDigest = bytes !== null ? configDigestFromManifestJson(bytes.toString('utf8')) : null;

    if (headerValid) {
      try {
        await response.body?.cancel?.();
      } catch {
        // Best-effort socket cleanup only; the body was already consumed.
      }
      return { digest: headerDigest, configDigest };
    }
    if (bytes !== null) {
      return { digest: `sha256:${createHash('sha256').update(bytes).digest('hex')}`, configDigest };
    }
    throw registryUnavailable();
  };

  const attempt = async () => {
    if (signal?.aborted) throw cancelledPush(signal);

    const envOverrides = { BUILDKIT_PROGRESS: 'plain' };
    if (dockerConfigWritten) envOverrides.DOCKER_CONFIG = dockerConfigDir;
    const env = minimalEnv(envOverrides);

    let result;
    try {
      result = await runFn({
        file: 'buildctl',
        args,
        cwd: path.resolve(workspace),
        env,
        timeoutMs,
        signal,
        onOutput: safeOnOutput,
      });
    } catch (error) {
      if (error instanceof CancelledError) {
        // Re-pin the cancelled error to the push step.
        throw error.step === 'push' ? error : cancelledPush(signal);
      }
      if (signal?.aborted) throw cancelledPush(signal);
      // Spawn failure (e.g. ENOENT for buildctl): retriable, never echo raw.
      throw new PushError('PUSH_FAILED', 'Pushing the image failed.', { retriable: true });
    }

    if (result?.aborted || signal?.aborted) throw cancelledPush(signal);
    if (result?.timedOut) {
      throw new PushError('PUSH_FAILED', 'Pushing the image timed out.', { retriable: true });
    }
    if (!result || result.exitCode !== 0) {
      const output = redactString(`${result?.stdout ?? ''}\n${result?.stderr ?? ''}`, secrets);
      if (AUTH_FAILURE_RE.test(output)) {
        throw new PushError('REGISTRY_AUTH_FAILED', 'Registry authentication failed.', { retriable: false });
      }
      if (UNAVAILABLE_RE.test(output)) {
        throw new PushError('REGISTRY_UNAVAILABLE', 'Registry is unavailable.', { retriable: true });
      }
      throw new PushError('PUSH_FAILED', 'Pushing the image failed.', { retriable: true });
    }

    const { digest: registryDigest, configDigest: registryConfigDigest } = await readBackDigest();
    // Compare CONFIG digests, not manifest digests: the OCI tar manifest
    // and the pushed registry manifest serialize the same config+layers
    // with different media types, so their manifest digests legitimately
    // differ (proven live, DF-019 E2E). manifest_sha256 reported to the
    // control plane is the REGISTRY manifest digest, which is what the
    // control plane verifies against its own registry resolution.
    const localConfigDigest = await readLocalConfigDigest(tarPath);
    if (localConfigDigest !== null && registryConfigDigest !== null && localConfigDigest !== registryConfigDigest) {
      throw new PushError('DIGEST_MISMATCH', 'Image digest verification failed.', { retriable: false });
    }

    return {
      imageUri: `${host}/${repository}@${registryDigest}`,
      imageDigest: registryDigest,
      manifestSha256: registryDigest,
      durationMs: Math.max(0, now() - startedAt),
    };
  };

  try {
    if (username && password) {
      try {
        // mkdtemp OUTSIDE the job workspace: the build context may be the
        // workspace root (`.`), so credentials must never live there —
        // `COPY . .` would bake them into the pushed image. mkdtemp
        // creates a fresh 0700 directory under os.tmpdir().
        dockerConfigDir = await fs.mkdtemp(path.join(os.tmpdir(), 'deployflow-docker-config-'));
        const dirStat = await fs.lstat(dockerConfigDir);
        if (!dirStat.isDirectory() || dirStat.isSymbolicLink()) {
          throw new Error('docker config path is not a real directory');
        }
        // Defensive: never point DOCKER_CONFIG inside the workspace.
        const relToWorkspace = path.relative(path.resolve(workspace), path.resolve(dockerConfigDir));
        if (relToWorkspace === '' || (!relToWorkspace.startsWith(`..${path.sep}`) && relToWorkspace !== '..' && !path.isAbsolute(relToWorkspace))) {
          throw new Error('docker config directory is inside the workspace');
        }
        const configJson = JSON.stringify({ auths: { [pushHost]: { auth: basicAuth } } });
        // 'wx': fail rather than write through a pre-planted file/symlink.
        await fs.writeFile(path.join(dockerConfigDir, 'config.json'), configJson, { flag: 'wx', mode: 0o600 });
        dockerConfigWritten = true;
      } catch (error) {
        if (error instanceof CancelledError) throw error;
        if (signal?.aborted) throw cancelledPush(signal);
        throw new PushError('PUSH_FAILED', 'Pushing the image failed.', { retriable: true });
      }
    }

    let lastError = null;
    for (let attemptIndex = 0; attemptIndex <= retries; attemptIndex += 1) {
      if (signal?.aborted) throw cancelledPush(signal);
      try {
        return await attempt();
      } catch (error) {
        if (error instanceof CancelledError) {
          throw error.step === 'push' ? error : cancelledPush(signal);
        }
        if (signal?.aborted) throw cancelledPush(signal);
        const pushError = error instanceof PushError
          ? error
          : new PushError('PUSH_FAILED', 'Pushing the image failed.', { retriable: true });
        lastError = pushError;
        const retriable = pushError.retriable === true;
        if (!retriable || attemptIndex >= retries) {
          throw pushError;
        }
        if (log && typeof log.warn === 'function') {
          try {
            log.warn('registry_push_retry', {
              code: pushError.code,
              attempt: attemptIndex + 1,
              delay_ms: backoff[Math.min(attemptIndex, backoff.length - 1)] ?? 0,
            });
          } catch {
            // Logging must never break the push.
          }
        }
        const delay = backoff.length > 0
          ? backoff[Math.min(attemptIndex, backoff.length - 1)]
          : 0;
        await sleepFn(delay, signal);
        if (signal?.aborted) throw cancelledPush(signal);
      }
    }
    // Unreachable: the loop either returns or throws.
    throw lastError ?? new PushError('PUSH_FAILED', 'Pushing the image failed.', { retriable: true });
  } finally {
    // Removed on every path once mkdtemp created it — including setup
    // failure after mkdtemp (lstat/write) and all retry outcomes.
    if (dockerConfigDir) {
      try {
        await fs.rm(dockerConfigDir, { recursive: true, force: true });
      } catch {
        // Best-effort: never mask the push outcome with a cleanup error.
      }
    }
  }
}

/**
 * Report push running/succeeded around pushImage and then complete the job.
 * LeaseLostError from reportStep/completeJob propagates untouched (the
 * runner discards results silently); CancelledError propagates at push.
 *
 * @param {{
 *   job: any,
 *   client: any,
 *   workspace: string,
 *   buildResult?: any,
 *   spec?: any,
 *   config?: any,
 *   run?: typeof runCommand,
 *   fetchImpl?: typeof fetch,
 *   sleep?: (ms: number, signal?: AbortSignal) => Promise<void>,
 *   signal?: AbortSignal,
 *   log?: any,
 *   reportStep?: (step: string, status: string, options?: any) => Promise<any>,
 *   onOutput?: (stream: 'stdout' | 'stderr', chunk: string) => void,
 *   flushLogs?: () => Promise<void>,
 *   flushLog?: () => Promise<void>,
 *   secrets?: string[],
 *   timeoutMs?: number,
 *   retries?: number,
 *   backoffMs?: number[],
 *   readbackTimeoutMs?: number,
 *   now?: () => number,
 * }} context
 * @returns {Promise<{ status: 'completed', image_digest: string, image_uri: string, manifest_sha256?: string }>}
 */
export async function pushAndComplete(context) {
  const {
    job,
    client,
    workspace,
    config = {},
    run,
    fetchImpl,
    sleep,
    signal,
    log,
    onOutput,
    secrets,
    timeoutMs,
    retries,
    backoffMs,
    readbackTimeoutMs,
    now,
  } = context ?? {};

  if (!job || typeof job.job_id !== 'string' || typeof job.lease_token !== 'string') {
    throw new TypeError('pushAndComplete requires a claimed job payload.');
  }
  if (!client || typeof client.completeJob !== 'function') {
    throw new TypeError('pushAndComplete requires a worker client with completeJob.');
  }

  const report = typeof context?.reportStep === 'function'
    ? context.reportStep
    : null;
  if (!report) {
    throw new TypeError('pushAndComplete requires a reportStep function.');
  }

  const spec = context.spec ?? context.buildResult?.spec;
  const outputPath = context.buildResult?.outputPath;

  await report('push', 'running', { metadata: {} });

  const imageRef = resolveImageReference({ image: job.image, config });
  // DF-020: flush buffered push logs before the push success is reported
  // (and best-effort on push failure). Log flush errors never mask the
  // push outcome.
  const flushLogs = typeof context.flushLogs === 'function'
    ? context.flushLogs
    : typeof context.flushLog === 'function'
      ? context.flushLog
      : null;
  const flushLogsBestEffort = async () => {
    if (!flushLogs) return;
    try {
      await flushLogs();
    } catch {
      // Log upload must never fail the job.
    }
  };

  let result;
  try {
    result = await pushImage({
      workspace,
      spec,
      imageRef,
      ...(typeof outputPath === 'string' && outputPath !== '' ? { outputPath } : {}),
      config,
      run,
      fetchImpl,
      sleep,
      signal,
      log,
      onOutput,
      secrets,
      timeoutMs,
      retries,
      backoffMs,
      readbackTimeoutMs,
      now,
    });
  } catch (error) {
    await flushLogsBestEffort();
    throw error;
  }

  await flushLogsBestEffort();

  await report('push', 'succeeded', {
    metadata: {
      duration_ms: Math.round(result.durationMs),
      image_digest: result.imageDigest,
    },
  });

  await client.completeJob(job.job_id, {
    lease_token: job.lease_token,
    image_uri: result.imageUri,
    image_digest: result.imageDigest,
    ...(result.manifestSha256 ? { manifest_sha256: result.manifestSha256 } : {}),
    steps: [
      { name: 'clone', status: 'succeeded' },
      { name: 'build', status: 'succeeded' },
      { name: 'push', status: 'succeeded' },
    ],
  });

  return {
    status: 'completed',
    image_digest: result.imageDigest,
    image_uri: result.imageUri,
    ...(result.manifestSha256 ? { manifest_sha256: result.manifestSha256 } : {}),
  };
}
