/**
 * Docker runtime adapter (DF-023, WORKER-CONTRACTS §13).
 *
 * This is the ONLY DeployFlow service allowed to talk to a Docker daemon
 * (docs/DEPLOYMENT.md §6): it spawns the `docker` CLI with an argument array
 * (never a shell) and passes DOCKER_HOST to the child environment only.
 *
 * - `DockerCliRuntime` is the production adapter. Registry pull credentials
 *   (when configured) are supplied through a per-pull docker config file in
 *   a mkdtemp directory OUTSIDE any workspace (0700/0600, `wx`, removed in
 *   a finally) — the same pattern as the build worker's push. Credentials
 *   never appear in argv, logs, or error messages.
 * - `FakeDockerRuntime` is the in-memory test double with failure injection
 *   and call recording.
 *
 * Container creation follows the §13 reference exactly: hardened caps,
 * no-new-privileges, resource limits, `--env-file` (path only — values never
 * in argv), managed labels, NO published ports, digest-pinned image ref.
 * Networks are created with managed labels and never removed in DF-023
 * (cleanup scope is containers + env files only).
 */

import { createHash } from 'node:crypto';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { CancelledError, DeployError } from './errors.js';
import { validateDockerHost, validateRegistryHost } from './config.js';
import { redactString } from './logger.js';
import { minimalEnv, runCommand } from './process.js';

export const PULL_TIMEOUT_MS = 600_000;
export const CREATE_TIMEOUT_MS = 120_000;
export const DEFAULT_TIMEOUT_MS = 60_000;

export const DIGEST_RE = /^sha256:[0-9a-f]{64}$/;
const REPOSITORY_SEGMENT_RE = /^[a-z0-9]+(?:[._-]+[a-z0-9]+)*$/;
const NAME_RE = /^[a-zA-Z0-9][a-zA-Z0-9_.-]+$/;
const HOST_LABEL_RE = /^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/i;
const USER_RE = /^[0-9]+:[0-9]+$/;
const RESTART_POLICY_RE = /^(no|always|on-failure(:\d+)?|unless-stopped)$/;
const IMAGE_FALLBACK = `registry.invalid/seed@sha256:${'0'.repeat(64)}`;

/**
 * Derive the short environment token used in network/container names
 * (`df-env-<short>`, `df-<short>-<slot>`).
 *
 * NEVER use a UUID prefix for this: environment ids are UUIDv7, whose first
 * segments are a timestamp — two environments created in the same
 * millisecond share that prefix, which would collide network/container
 * names across tenants. SHA-256 of the full id (first 16 hex chars) spreads
 * the entropy. DF-025 control-plane activation MUST use the identical
 * derivation in PHP: `substr(hash('sha256', $environmentId), 0, 16)`.
 *
 * @param {string} environmentId
 * @returns {string}
 */
export function environmentShortId(environmentId) {
  return createHash('sha256').update(String(environmentId), 'utf8').digest('hex').slice(0, 16);
}

/**
 * Validate a registry host grammar: bare `host[:port]`, DNS labels without
 * leading/trailing dashes or empty labels, numeric port in range.
 *
 * @param {string} host Lowercased `host[:port]`.
 * @returns {boolean}
 */
function isValidRegistryHostGrammar(host) {
  if (typeof host !== 'string' || host.length === 0 || host.length > 253) return false;
  const parts = host.split(':');
  if (parts.length > 2) return false;
  let hostname = host;
  if (parts.length === 2) {
    if (!/^\d+$/.test(parts[1])) return false;
    const port = Number.parseInt(parts[1], 10);
    if (!Number.isSafeInteger(port) || port < 1 || port > 65_535) return false;
    hostname = parts[0];
  }
  if (hostname.length === 0) return false;
  return hostname.split('.').every((label) => label.length > 0 && label.length <= 63 && HOST_LABEL_RE.test(label));
}

/**
 * @param {string} message
 * @param {{ step?: string, retriable?: boolean }} [options]
 */
function notAllowed(message, options = {}) {
  return new DeployError('IMAGE_NOT_ALLOWED', message, { step: 'pull', retriable: false, ...options });
}

/**
 * @param {string} message
 * @param {{ step?: string }} [options]
 */
function startFailed(message, options = {}) {
  return new DeployError('CONTAINER_START_FAILED', message, { step: 'deploy', retriable: false, ...options });
}

/**
 * Parse and validate a digest-pinned image reference
 * `<host[:port]>/<repository>@sha256:<64hex>`.
 *
 * Tag-only references, malformed repositories, and (when `registryHost` is
 * given) host mismatches are rejected with IMAGE_NOT_ALLOWED before any
 * docker invocation — the agent never pulls an unpinned or off-allowlist
 * image (I-5).
 *
 * @param {unknown} imageUri
 * @param {{ digest?: unknown, registryHost?: string }} [options]
 * @returns {{ host: string, repository: string, digest: string, imageUri: string }}
 */
export function validateImageReference(imageUri, options = {}) {
  if (typeof imageUri !== 'string' || imageUri.length === 0 || imageUri.length > 1024
    || /[\s\x00-\x1f\x7f\\]/.test(imageUri)) {
    throw notAllowed('Image reference is invalid.');
  }
  const at = imageUri.lastIndexOf('@');
  if (at <= 0) {
    throw notAllowed('Image reference must be pinned by digest.');
  }
  const namePart = imageUri.slice(0, at);
  const digestPart = imageUri.slice(at + 1);
  if (!DIGEST_RE.test(digestPart)) {
    throw notAllowed('Image reference must be pinned by digest.');
  }
  const slash = namePart.indexOf('/');
  if (slash <= 0 || slash === namePart.length - 1) {
    throw notAllowed('Image reference is invalid.');
  }
  const host = namePart.slice(0, slash).toLowerCase();
  if (!isValidRegistryHostGrammar(host)) {
    throw notAllowed('Image registry host is invalid.');
  }
  const repository = namePart.slice(slash + 1);
  if (repository.length === 0 || repository.length > 255
    || repository !== repository.toLowerCase()
    || repository.split('/').some((segment) => !REPOSITORY_SEGMENT_RE.test(segment))) {
    throw notAllowed('Image repository is invalid.');
  }
  if (options.registryHost && host !== String(options.registryHost).toLowerCase()) {
    throw notAllowed('Image registry does not match the configured registry host.');
  }
  // A caller-supplied expected digest is authoritative: absence-equivalent
  // values (null/undefined handled by callers that REQUIRE it, e.g. pull)
  // and any mismatch are rejected; only an omitted key skips this check.
  if (Object.prototype.hasOwnProperty.call(options, 'digest')
    && options.digest !== undefined && options.digest !== digestPart) {
    throw notAllowed('Image digest does not match the deployment digest.');
  }
  return { host, repository, digest: digestPart, imageUri: `${host}/${repository}@${digestPart}` };
}

/**
 * Build the `docker create` argument array (pure, exported for tests).
 * Env values never appear here — only the `--env-file` path. No ports are
 * ever published (Traefik reaches containers over the environment network).
 *
 * @param {{
 *   name: string,
 *   imageUri: string,
 *   network?: string,
 *   envFile?: string,
 *   labels?: Record<string, string>,
 *   memoryMb?: number,
 *   cpus?: number,
 *   pids?: number,
 *   readOnlyRootfs?: boolean,
 *   user?: string,
 *   restartPolicy?: string,
 * }} spec
 * @returns {string[]}
 */
export function buildCreateArgs(spec) {
  if (!spec || typeof spec.name !== 'string' || !NAME_RE.test(spec.name)) {
    throw startFailed('Container name is invalid.');
  }
  // Digest-pinned only; a tag-only ref here is a hard error, never a pull.
  const image = validateImageReference(spec.imageUri);
  if (typeof spec.envFile !== 'string' || spec.envFile.length === 0) {
    throw startFailed('Environment file path is required.');
  }
  if (/[\x00-\x1f\x7f]/.test(spec.envFile) || /[\n\r]/.test(spec.envFile)) {
    throw startFailed('Environment file path is invalid.');
  }

  if (spec.network !== undefined && spec.network !== null && spec.network !== ''
    && (typeof spec.network !== 'string' || !NAME_RE.test(spec.network))) {
    throw startFailed('Network name is invalid.');
  }
  if (spec.user !== undefined && spec.user !== null && spec.user !== ''
    && (typeof spec.user !== 'string' || !USER_RE.test(spec.user))) {
    throw startFailed('Container user is invalid.');
  }
  const restartPolicy = typeof spec.restartPolicy === 'string' && spec.restartPolicy !== ''
    ? spec.restartPolicy
    : 'unless-stopped';
  if (!RESTART_POLICY_RE.test(restartPolicy)) {
    throw startFailed('Restart policy is invalid.');
  }

  const args = ['create', '--name', spec.name];
  if (typeof spec.network === 'string' && spec.network !== '') {
    args.push('--network', spec.network);
  }
  args.push('--env-file', spec.envFile);
  if (Number.isFinite(spec.memoryMb) && spec.memoryMb > 0) {
    args.push('--memory', `${Math.floor(spec.memoryMb)}m`);
  }
  if (Number.isFinite(spec.cpus) && spec.cpus > 0) {
    args.push('--cpus', String(spec.cpus));
  }
  if (Number.isFinite(spec.pids) && spec.pids > 0) {
    args.push('--pids-limit', String(Math.floor(spec.pids)));
  }
  args.push('--cap-drop', 'ALL', '--security-opt', 'no-new-privileges');
  args.push('--restart', restartPolicy);
  if (spec.readOnlyRootfs === true) {
    args.push('--read-only');
  }
  if (typeof spec.user === 'string' && spec.user !== '') {
    args.push('--user', spec.user);
  }
  args.push(...labelArgs(spec.labels && typeof spec.labels === 'object' ? spec.labels : {}));
  args.push(image.imageUri);
  return args;
}

/**
 * Render `--label k=v` argv pairs with deterministic (sorted) order.
 * Keys with whitespace/`=`/emptiness are dropped (same filter for container
 * and network labels — a malformed key must never reach the CLI).
 *
 * @param {Record<string, string>} labels
 * @returns {string[]}
 */
export function labelArgs(labels) {
  const args = [];
  for (const key of Object.keys(labels ?? {}).sort()) {
    if (typeof key !== 'string' || key.length === 0 || /[\s=\x00-\x1f\x7f]/.test(key)) continue;
    args.push('--label', `${key}=${String(labels[key] ?? '')}`);
  }
  return args;
}

/**
 * Normalize one `docker inspect` entry. When `network` is given, only that
 * network's IP is reported (null when absent); without it, the first
 * non-empty network IP wins.
 *
 * @param {unknown} parsed Parsed inspect JSON (array or single entry).
 * @param {{ network?: string, fallbackId?: string }} [options]
 * @returns {{ id: string | null, name: string | null, image: string | null, labels: Record<string, string>, ipAddress: string | null, state: string | null, running: boolean, networks: Record<string, string>, createdAt: string | null, exposedPorts: number[] }}
 */
export function parseInspectEntry(parsed, options = {}) {
  const entry = Array.isArray(parsed) ? parsed[0] : parsed;
  const networksMap = entry?.NetworkSettings?.Networks;
  /** @type {Record<string, string>} */
  const networks = {};
  if (networksMap && typeof networksMap === 'object') {
    for (const [name, net] of Object.entries(networksMap)) {
      if (net && typeof net.IPAddress === 'string' && net.IPAddress !== '') {
        networks[name] = net.IPAddress;
      }
    }
  }
  let ipAddress = null;
  if (typeof options.network === 'string' && options.network !== '') {
    ipAddress = networks[options.network] ?? null;
  } else {
    ipAddress = Object.values(networks)[0] ?? null;
  }
  const rawLabels = entry?.Config?.Labels;
  /** @type {Record<string, string>} */
  const labels = {};
  if (rawLabels && typeof rawLabels === 'object') {
    for (const [key, value] of Object.entries(rawLabels)) {
      labels[key] = String(value ?? '');
    }
  }
  const rawName = typeof entry?.Name === 'string' ? entry.Name.replace(/^\//, '') : null;
  /** @type {number[]} TCP ports from Config.ExposedPorts keys ("8080/tcp"). */
  const exposedPorts = [];
  const rawExposed = entry?.Config?.ExposedPorts;
  if (rawExposed && typeof rawExposed === 'object') {
    for (const key of Object.keys(rawExposed)) {
      const match = /^(\d+)\/(tcp|sctp)$/i.exec(key) ?? /^(\d+)$/.exec(key);
      if (match) {
        const port = Number.parseInt(match[1], 10);
        if (Number.isSafeInteger(port) && port >= 1 && port <= 65_535) exposedPorts.push(port);
      }
    }
    exposedPorts.sort((a, b) => a - b);
  }
  return {
    id: typeof entry?.Id === 'string' ? entry.Id : (options.fallbackId ?? null),
    name: rawName,
    image: typeof entry?.Config?.Image === 'string' ? entry.Config.Image : null,
    labels,
    ipAddress,
    state: typeof entry?.State?.Status === 'string' ? entry.State.Status : null,
    running: entry?.State?.Running === true,
    networks,
    createdAt: typeof entry?.Created === 'string' ? entry.Created : null,
    exposedPorts,
  };
}

/**
 * Docker CLI runtime. All operations resolve with plain values and throw
 * DeployError/CancelledError with sanitized messages on failure.
 */
export class DockerCliRuntime {
  /**
   * @param {{
   *   run?: typeof runCommand,
   *   dockerHost?: string,
   *   registryHost?: string,
   *   pullHost?: string | null,
   *   envDir?: string | null,
   *   registryUsername?: string | null,
   *   registryPassword?: string | null,
   * }} [options]
   */
  constructor(options = {}) {
    this.run = typeof options.run === 'function' ? options.run : runCommand;
    this.dockerHost = 'unix:///run/docker.sock';
    if (options.dockerHost !== undefined) {
      this.dockerHost = validateDockerHost(options.dockerHost);
    }
    this.registryHost = typeof options.registryHost === 'string' && options.registryHost !== ''
      ? options.registryHost.toLowerCase()
      : null;
    // Optional pull-target alias (REGISTRY_PULL_HOST): the daemon pulls via
    // this host (e.g. localhost:5000 for a local plain-http registry) while
    // validation/canonical refs keep using REGISTRY_HOST. Mirrors the build
    // worker's PUSH_HOST rationale; loopback was BuildKit-specific, here it
    // is about how the *daemon* resolves the registry name.
    this.pullHost = typeof options.pullHost === 'string' && options.pullHost !== ''
      ? validateRegistryHost(options.pullHost)
      : null;
    this.envDir = typeof options.envDir === 'string' && options.envDir !== ''
      ? options.envDir
      : null;
    this.registryUsername = typeof options.registryUsername === 'string' && options.registryUsername !== ''
      ? options.registryUsername
      : null;
    this.registryPassword = typeof options.registryPassword === 'string' && options.registryPassword !== ''
      ? options.registryPassword
      : null;
    if ((this.registryUsername === null) !== (this.registryPassword === null)) {
      throw new Error('Registry username and password must be configured together.');
    }
  }

  /**
   * @param {string[]} args
   * @param {{ signal?: AbortSignal, timeoutMs?: number, envOverrides?: Record<string, string>, secrets?: string[] }} [options]
   * @returns {Promise<{ exitCode: number | null, stdout: string, stderr: string, timedOut: boolean, aborted: boolean }>}
   */
  async _runDocker(args, options = {}) {
    const env = minimalEnv({ DOCKER_HOST: this.dockerHost, ...(options.envOverrides ?? {}) });
    const result = await this.run({
      file: 'docker',
      args,
      env,
      timeoutMs: options.timeoutMs ?? DEFAULT_TIMEOUT_MS,
      signal: options.signal,
    });
    return result;
  }

  /**
   * Pull a digest-pinned image. Every non-zero exit maps to
   * IMAGE_PULL_FAILED (retriable); allowlist/tag problems are rejected
   * before the CLI runs with IMAGE_NOT_ALLOWED.
   *
   * @param {string} imageUri Canonical digest-pinned ref (REGISTRY_HOST).
   * @param {{ signal?: AbortSignal, timeoutMs?: number, digest?: string, auth?: { username: string, password: string } | null }} [options]
   *   `digest` is REQUIRED and must match the ref's digest segment.
   */
  async pull(imageUri, options = {}) {
    const { signal } = options;
    if (typeof options.digest !== 'string' || !DIGEST_RE.test(options.digest)) {
      throw notAllowed('Pull requires the expected image digest.');
    }
    const ref = validateImageReference(imageUri, {
      digest: options.digest,
      ...(this.registryHost ? { registryHost: this.registryHost } : {}),
    });
    // Pull-target alias only changes where the daemon fetches from; the
    // canonical ref (validation + return value) is untouched.
    const pullRef = this.pullHost
      ? `${this.pullHost}/${ref.repository}@${ref.digest}`
      : ref.imageUri;
    const authHost = this.pullHost ?? ref.host;
    if (signal?.aborted) {
      throw new CancelledError('Job was cancelled.', { step: 'pull' });
    }

    const auth = options.auth && typeof options.auth === 'object'
      ? options.auth
      : (this.registryUsername && this.registryPassword
        ? { username: this.registryUsername, password: this.registryPassword }
        : null);
    const secrets = auth
      ? [auth.password, Buffer.from(`${auth.username}:${auth.password}`, 'utf8').toString('base64')]
      : [];

    /** @type {string | null} */
    let dockerConfigDir = null;
    let dockerConfigWritten = false;
    try {
      if (auth) {
        try {
          dockerConfigDir = await fs.mkdtemp(path.join(this.envDir ?? os.tmpdir(), 'deployflow-docker-config-'));
          const dirStat = await fs.lstat(dockerConfigDir);
          if (!dirStat.isDirectory() || dirStat.isSymbolicLink()) {
            throw new Error('docker config path is not a real directory');
          }
          const basicAuth = Buffer.from(`${auth.username}:${auth.password}`, 'utf8').toString('base64');
          const configJson = JSON.stringify({ auths: { [authHost]: { auth: basicAuth } } });
          await fs.writeFile(path.join(dockerConfigDir, 'config.json'), configJson, { flag: 'wx', mode: 0o600 });
          dockerConfigWritten = true;
        } catch (error) {
          if (signal?.aborted) throw new CancelledError('Job was cancelled.', { step: 'pull' });
          throw new DeployError('IMAGE_PULL_FAILED', 'Pulling the image failed.', { step: 'pull', retriable: true, cause: error });
        }
      }

      let result;
      try {
        result = await this._runDocker(['pull', pullRef], {
          signal,
          timeoutMs: options.timeoutMs ?? PULL_TIMEOUT_MS,
          envOverrides: dockerConfigWritten && dockerConfigDir ? { DOCKER_CONFIG: dockerConfigDir } : {},
        });
      } catch (error) {
        if (error instanceof CancelledError) throw error;
        if (signal?.aborted) throw new CancelledError('Job was cancelled.', { step: 'pull' });
        throw new DeployError('IMAGE_PULL_FAILED', 'Pulling the image failed.', { step: 'pull', retriable: true, cause: error });
      }

      if (result?.aborted || signal?.aborted) {
        throw new CancelledError('Job was cancelled.', { step: 'pull' });
      }
      if (result?.timedOut) {
        throw new DeployError('IMAGE_PULL_FAILED', 'Pulling the image timed out.', { step: 'pull', retriable: true });
      }
      if (!result || result.exitCode !== 0) {
        // Output is deliberately not echoed: it may contain registry
        // details, and every pull failure maps to the same code.
        redactString(`${result?.stdout ?? ''}\n${result?.stderr ?? ''}`, secrets);
        throw new DeployError('IMAGE_PULL_FAILED', 'Pulling the image failed.', { step: 'pull', retriable: true });
      }
      return { imageUri: ref.imageUri, digest: ref.digest };
    } finally {
      if (dockerConfigDir) {
        try {
          await fs.rm(dockerConfigDir, { recursive: true, force: true });
        } catch {
          // Best-effort: never mask the pull outcome with a cleanup error.
        }
      }
    }
  }

  /**
   * @param {Parameters<typeof buildCreateArgs>[0]} spec
   * @param {{ signal?: AbortSignal, timeoutMs?: number }} [options]
   * @returns {Promise<string>} container id
   */
  async createContainer(spec, options = {}) {
    const { signal } = options;
    const args = buildCreateArgs(spec);
    // The daemon only knows the image under the pull-alias name it was
    // pulled with; creating from the canonical ref would make the daemon
    // try to pull the canonical host (unresolvable/unreachable). Rewrite
    // the final image argument to the pull host, like pull() does.
    if (this.pullHost) {
      const ref = validateImageReference(args[args.length - 1]);
      args[args.length - 1] = `${this.pullHost}/${ref.repository}@${ref.digest}`;
    }
    if (signal?.aborted) throw new CancelledError('Job was cancelled.', { step: 'deploy' });

    let result;
    try {
      result = await this._runDocker(args, {
        signal,
        timeoutMs: options.timeoutMs ?? CREATE_TIMEOUT_MS,
      });
    } catch (error) {
      if (error instanceof CancelledError) throw error;
      if (signal?.aborted) throw new CancelledError('Job was cancelled.', { step: 'deploy' });
      throw startFailed('Creating the container failed.', { cause: error });
    }
    if (result?.aborted || signal?.aborted) throw new CancelledError('Job was cancelled.', { step: 'deploy' });
    if (result?.timedOut) throw startFailed('Creating the container timed out.');
    if (!result || result.exitCode !== 0) throw startFailed('Creating the container failed.');

    const id = String(result.stdout ?? '').trim().split(/\s+/)[0] ?? '';
    if (id === '') throw startFailed('Creating the container failed.');
    return id;
  }

  /** @param {string} id @param {{ signal?: AbortSignal, timeoutMs?: number }} [options] */
  async startContainer(id, options = {}) {
    return this._simple(['start', String(id)], options, 'Starting the container failed.');
  }

  /**
   * @param {string} id
   * @param {{ signal?: AbortSignal, timeoutMs?: number, network?: string }} [options]
   * @returns {Promise<{ id: string, name: string | null, image: string | null, labels: Record<string, string>, ipAddress: string | null, state: string | null, running: boolean, networks: Record<string, string> }>}
   */
  async inspectContainer(id, options = {}) {
    const parsed = await this._inspectRaw(String(id), options);
    const info = parseInspectEntry(parsed, { network: options.network, fallbackId: String(id) });
    return { ...info, id: info.id ?? String(id) };
  }

  /**
   * Inspect a container by name (orphan reconciliation, DF-023 H2).
   * Returns normalized info, or null when no such container exists.
   *
   * @param {string} name
   * @param {{ signal?: AbortSignal, timeoutMs?: number, network?: string }} [options]
   */
  async inspectByName(name, options = {}) {
    const { signal } = options;
    if (signal?.aborted) throw new CancelledError('Job was cancelled.', { step: 'deploy' });
    let result;
    try {
      result = await this._runDocker(['inspect', String(name)], {
        signal,
        timeoutMs: options.timeoutMs ?? DEFAULT_TIMEOUT_MS,
      });
    } catch (error) {
      if (error instanceof CancelledError) throw error;
      if (signal?.aborted) throw new CancelledError('Job was cancelled.', { step: 'deploy' });
      throw startFailed('Inspecting the container failed.', { cause: error });
    }
    if (result?.aborted || signal?.aborted) throw new CancelledError('Job was cancelled.', { step: 'deploy' });
    if (!result || result.exitCode !== 0) return null;

    let parsed;
    try {
      parsed = JSON.parse(String(result.stdout ?? ''));
    } catch {
      throw startFailed('Inspecting the container failed.');
    }
    const info = parseInspectEntry(parsed, { network: options.network });
    if (info.id === null && info.name === null && info.image === null) return null;
    return info;
  }

  /**
   * Raw `docker inspect <target>` with deploy-step error mapping.
   *
   * @param {string} target
   * @param {{ signal?: AbortSignal, timeoutMs?: number }} options
   */
  async _inspectRaw(target, options = {}) {
    const { signal } = options;
    if (signal?.aborted) throw new CancelledError('Job was cancelled.', { step: 'deploy' });
    let result;
    try {
      result = await this._runDocker(['inspect', target], {
        signal,
        timeoutMs: options.timeoutMs ?? DEFAULT_TIMEOUT_MS,
      });
    } catch (error) {
      if (error instanceof CancelledError) throw error;
      if (signal?.aborted) throw new CancelledError('Job was cancelled.', { step: 'deploy' });
      throw startFailed('Inspecting the container failed.', { cause: error });
    }
    if (result?.aborted || signal?.aborted) throw new CancelledError('Job was cancelled.', { step: 'deploy' });
    if (!result || result.exitCode !== 0) throw startFailed('Inspecting the container failed.');
    try {
      return JSON.parse(String(result.stdout ?? ''));
    } catch {
      throw startFailed('Inspecting the container failed.');
    }
  }

  /** @param {string} id @param {number} [timeoutSec] @param {{ signal?: AbortSignal }} [options] */
  async stopContainer(id, timeoutSec = 10, options = {}) {
    const seconds = Number.isFinite(timeoutSec) && timeoutSec >= 0 ? Math.floor(timeoutSec) : 10;
    return this._simple(['stop', '-t', String(seconds), String(id)], options, 'Stopping the container failed.');
  }

  /** @param {string} id @param {boolean} [force] @param {{ signal?: AbortSignal }} [options] */
  async removeContainer(id, force = false, options = {}) {
    const args = ['rm', ...(force ? ['-f'] : []), String(id)];
    return this._simple(args, options, 'Removing the container failed.');
  }

  /**
   * Create the environment network when missing (idempotent).
   *
   * @param {string} name
   * @param {Record<string, string>} [labels]
   * @param {{ signal?: AbortSignal }} [options]
   * @returns {Promise<{ name: string, created: boolean }>}
   */
  async ensureNetwork(name, labels = {}, options = {}) {
    const { signal } = options;
    if (typeof name !== 'string' || !NAME_RE.test(name)) {
      throw startFailed('Network name is invalid.');
    }
    let inspect;
    try {
      inspect = await this._runDocker(['network', 'inspect', name], {
        signal,
        timeoutMs: DEFAULT_TIMEOUT_MS,
      });
    } catch (error) {
      if (error instanceof CancelledError) throw error;
      if (signal?.aborted) throw new CancelledError('Job was cancelled.', { step: 'deploy' });
      inspect = null;
    }
    if (signal?.aborted) throw new CancelledError('Job was cancelled.', { step: 'deploy' });
    if (inspect && inspect.exitCode === 0) {
      // Existing network: VERIFY ownership labels before ever joining it.
      // A name collision with a foreign (or stale, other-tenant) network is
      // a hard failure — the agent must never attach to it.
      let actualLabels = null;
      try {
        const parsed = JSON.parse(String(inspect.stdout ?? ''));
        const entry = Array.isArray(parsed) ? parsed[0] : parsed;
        if (entry && typeof entry === 'object' && entry.Labels && typeof entry.Labels === 'object') {
          actualLabels = entry.Labels;
        }
      } catch {
        actualLabels = null;
      }
      const expected = labels && typeof labels === 'object' ? labels : {};
      for (const [key, value] of Object.entries(expected)) {
        if (!actualLabels || String(actualLabels[key] ?? '') !== String(value ?? '')) {
          throw startFailed('Existing network labels do not match this deployment.');
        }
      }
      return { name, created: false };
    }

    let created;
    try {
      created = await this._runDocker(['network', 'create', ...labelArgs(labels), name], {
        signal,
        timeoutMs: DEFAULT_TIMEOUT_MS,
      });
    } catch (error) {
      if (error instanceof CancelledError) throw error;
      if (signal?.aborted) throw new CancelledError('Job was cancelled.', { step: 'deploy' });
      throw startFailed('Creating the network failed.', { cause: error });
    }
    if (created?.aborted || signal?.aborted) throw new CancelledError('Job was cancelled.', { step: 'deploy' });
    if (!created || created.exitCode !== 0) throw startFailed('Creating the network failed.');
    return { name, created: true };
  }

  /**
   * Attach THIS agent container to the environment network so the
   * health probe can reach container IPs on it (DF-034 rehearsal:
   * cross-subnet probes time out on Docker Desktop/Windows when the
   * agent only sits on the compose network). Idempotent: an
   * already-attached agent is a no-op. Best-effort for the caller —
   * probe failure stays the authoritative outcome.
   *
   * @param {string} network
   * @param {{ signal?: AbortSignal }} [options]
   * @returns {Promise<boolean>} true when attached (or already was)
   */
  async attachToNetwork(network, options = {}) {
    const { signal } = options;
    if (typeof network !== 'string' || !NAME_RE.test(network)) {
      throw startFailed('Network name is invalid.');
    }
    try {
      // No "self" pseudo-target in the CLI: use our own hostname
      // (the container id inside the agent container).
      const selfId = typeof process !== 'undefined' ? (process.env.HOSTNAME ?? '') : '';
      const target = selfId !== '' ? selfId : 'self';
      const result = await this._runDocker(['network', 'connect', network, target], {
        signal,
        timeoutMs: DEFAULT_TIMEOUT_MS,
      });
      if (result?.aborted || signal?.aborted) throw new CancelledError('Job was cancelled.', { step: 'deploy' });
      if (result && result.exitCode === 0) return true;
      const stderr = String(result?.stderr ?? '');
      if (/already exists|already attached|endpoint.*exists/i.test(stderr)) return true;
      return false;
    } catch (error) {
      if (error instanceof CancelledError) throw error;
      if (signal?.aborted) throw new CancelledError('Job was cancelled.', { step: 'deploy' });
      return false;
    }
  }

  /**
   * Attach the Traefik container to an environment network so routed
   * traffic can reach app containers on it (DF-034 rehearsal: on
   * Docker Desktop, cross-network routing from the compose subnet
   * times out; on Linux bridges route natively and this is a no-op
   * confirm). Idempotent, best-effort for the caller.
   *
   * @param {string} network
   * @param {string} traefikContainer
   * @param {{ signal?: AbortSignal }} [options]
   * @returns {Promise<boolean>}
   */
  async attachTraefikToNetwork(network, traefikContainer, options = {}) {
    const { signal } = options;
    if (typeof network !== 'string' || !NAME_RE.test(network)) {
      throw startFailed('Network name is invalid.');
    }
    if (typeof traefikContainer !== 'string' || !NAME_RE.test(traefikContainer)) {
      return false;
    }
    try {
      // The configured name is a DNS/service alias (`traefik`), but
      // `docker network connect` needs a container id/name — compose
      // names it `<project>-traefik-1`. Try as given, then the
      // conventional `<project>-<name>-1` form (DF-034 rehearsal).
      const targets = [traefikContainer];
      if (!/-\d+$/.test(traefikContainer)) {
        targets.push(`deployflow-${traefikContainer}-1`, `${traefikContainer}-1`);
      }
      for (const target of targets) {
        const result = await this._runDocker(['network', 'connect', network, target], {
          signal,
          timeoutMs: DEFAULT_TIMEOUT_MS,
        });
        if (result?.aborted || signal?.aborted) throw new CancelledError('Job was cancelled.', { step: 'activate' });
        if (result && result.exitCode === 0) return true;
        const stderr = String(result?.stderr ?? '');
        if (/already exists|already attached|endpoint.*exists/i.test(stderr)) return true;
      }
      return false;
    } catch (error) {
      if (error instanceof CancelledError) throw error;
      if (signal?.aborted) throw new CancelledError('Job was cancelled.', { step: 'activate' });
      return false;
    }
  }

  /**
   * Shared start/stop/rm runner with deploy-step error mapping.
   *
   * @param {string[]} args
   * @param {{ signal?: AbortSignal, timeoutMs?: number }} options
   * @param {string} failureMessage
   */
  async _simple(args, options, failureMessage) {
    const { signal } = options;
    if (signal?.aborted) throw new CancelledError('Job was cancelled.', { step: 'deploy' });
    let result;
    try {
      result = await this._runDocker(args, {
        signal,
        timeoutMs: options.timeoutMs ?? DEFAULT_TIMEOUT_MS,
      });
    } catch (error) {
      if (error instanceof CancelledError) throw error;
      if (signal?.aborted) throw new CancelledError('Job was cancelled.', { step: 'deploy' });
      throw startFailed(failureMessage, { cause: error });
    }
    if (result?.aborted || signal?.aborted) throw new CancelledError('Job was cancelled.', { step: 'deploy' });
    if (result?.timedOut) throw startFailed(failureMessage);
    if (!result || result.exitCode !== 0) throw startFailed(failureMessage);
    return { stdout: String(result.stdout ?? '').trim() };
  }
}

/**
 * In-memory Docker runtime for tests. Records every call and supports
 * per-operation failure injection plus async hooks (e.g. abort-aware pull).
 *
 * Failure injection: pass `failures: { pull: err, create: 'message', ... }`
 * (Error instances are thrown as-is; strings become plain Errors) or assign
 * `runtime.failures.pull = ...` later. Hooks: `hooks.pull = async (ctx) => {}`.
 */
export class FakeDockerRuntime {
  /**
   * @param {{
   *   failures?: Record<string, unknown>,
   *   ipAddress?: string | null,
   *   networkIps?: Record<string, string | null>,
   *   registryHost?: string,
   *   running?: boolean,
   *   state?: string,
   *   hooks?: Record<string, ((ctx: any) => Promise<void>) | undefined>,
   * }} [options]
   */
  constructor(options = {}) {
    this.failures = { ...(options.failures ?? {}) };
    this.hooks = { ...(options.hooks ?? {}) };
    this.ipAddress = 'ipAddress' in options ? options.ipAddress : '172.28.0.2';
    this.networkIps = options.networkIps && typeof options.networkIps === 'object'
      ? { ...options.networkIps }
      : null;
    this.registryHost = typeof options.registryHost === 'string' && options.registryHost !== ''
      ? options.registryHost.toLowerCase()
      : null;
    this.inspectRunning = typeof options.running === 'boolean' ? options.running : true;
    this.inspectState = typeof options.state === 'string' ? options.state : 'running';
    this.pullCalls = [];
    this.createCalls = [];
    this.startCalls = [];
    this.inspectCalls = [];
    this.inspectByNameCalls = [];
    this.stopCalls = [];
    this.removeCalls = [];
    this.networkCalls = [];
    this.attachCalls = [];
    this.traefikAttachCalls = [];
    /** @type {Map<string, any>} */
    this.containers = new Map();
    /** @type {Map<string, Record<string, string>>} network name -> labels */
    this.networks = new Map();
    this._counter = 0;
  }

  /**
   * Pre-seed an existing network with labels (collision/mismatch tests).
   *
   * @param {string} name
   * @param {Record<string, string>} labels
   */
  seedNetwork(name, labels = {}) {
    this.networks.set(name, { ...labels });
  }

  /**
   * Pre-seed an existing container (orphan reconciliation tests, H2).
   *
   * @param {{ id: string, name: string, labels?: Record<string, string>, imageUri?: string, network?: string, running?: boolean, ipAddress?: string | null, createdAt?: string | null, exposedPorts?: number[] }} seed
   * @returns {string} the seeded container id
   */
  seedContainer(seed) {
    const id = String(seed.id);
    this.containers.set(id, {
      id,
      spec: {
        name: seed.name,
        imageUri: seed.imageUri ?? IMAGE_FALLBACK,
        network: seed.network,
        labels: { ...(seed.labels ?? {}) },
      },
      running: seed.running === true,
      ipAddress: 'ipAddress' in seed ? seed.ipAddress : undefined,
      createdAt: 'createdAt' in seed ? seed.createdAt : null,
      exposedPorts: Array.isArray(seed.exposedPorts) ? [...seed.exposedPorts] : [],
    });
    return id;
  }

  /** @param {string} op */
  async _maybeFail(op, ctx) {
    const hook = this.hooks[op];
    if (typeof hook === 'function') {
      await hook(ctx);
    }
    const failure = this.failures[op];
    if (failure === undefined || failure === null) return;
    if (failure instanceof Error) throw failure;
    if (typeof failure === 'function') {
      const produced = failure(ctx);
      if (produced instanceof Error) throw produced;
      if (typeof produced === 'string') throw new Error(produced);
      return;
    }
    throw new Error(String(failure));
  }

  /** @param {string} imageUri @param {{ signal?: AbortSignal, digest?: string, auth?: unknown }} [options] */
  async pull(imageUri, options = {}) {
    this.pullCalls.push({ imageUri, options });
    // Same gates as the CLI runtime: digest required + must match, host
    // allowlist when the fake was configured with a registry host.
    if (typeof options.digest !== 'string' || !DIGEST_RE.test(options.digest)) {
      throw notAllowed('Pull requires the expected image digest.');
    }
    const ref = validateImageReference(imageUri, {
      digest: options.digest,
      ...(this.registryHost ? { registryHost: this.registryHost } : {}),
    });
    await this._maybeFail('pull', { imageUri, options, ref });
    if (options.signal?.aborted) throw new CancelledError('Job was cancelled.', { step: 'pull' });
    return { imageUri: ref.imageUri, digest: ref.digest };
  }

  /** @param {Parameters<typeof buildCreateArgs>[0]} spec @param {{ signal?: AbortSignal }} [options] */
  async createContainer(spec, options = {}) {
    // Validate through the same pure builder so argv-shaping bugs surface.
    buildCreateArgs(spec);
    this.createCalls.push({ spec, options });
    // Docker enforces container-name uniqueness — mirror it so orphaned
    // same-name containers wedge create exactly like the real daemon (H2).
    for (const existing of this.containers.values()) {
      if (existing.spec?.name === spec.name) {
        throw startFailed('Creating the container failed.');
      }
    }
    await this._maybeFail('create', { spec, options });
    if (options.signal?.aborted) throw new CancelledError('Job was cancelled.', { step: 'deploy' });
    this._counter += 1;
    const id = `fake-${this._counter}-${spec.name}`;
    this.containers.set(id, { id, spec, running: false, createdAt: new Date().toISOString() });
    return id;
  }

  /** @param {string} id @param {{ signal?: AbortSignal }} [options] */
  async startContainer(id, options = {}) {
    this.startCalls.push({ id, options });
    await this._maybeFail('start', { id, options });
    const container = this.containers.get(String(id));
    if (container) container.running = true;
    return { id: String(id) };
  }

  /**
   * @param {string} id
   * @param {{ signal?: AbortSignal, network?: string }} [options]
   */
  async inspectContainer(id, options = {}) {
    this.inspectCalls.push({ id, options });
    await this._maybeFail('inspect', { id, options });
    const container = this.containers.get(String(id));
    let ipAddress;
    if (this.networkIps && typeof options.network === 'string' && options.network !== '') {
      ipAddress = this.networkIps[options.network] ?? null;
    } else if (typeof options.network === 'string' && options.network !== ''
      && container?.spec?.network && container.spec.network !== options.network) {
      ipAddress = null;
    } else {
      ipAddress = this.ipAddress ?? null;
    }
    return {
      id: String(id),
      name: container?.spec?.name ?? null,
      image: container?.spec?.imageUri ?? null,
      labels: { ...(container?.spec?.labels ?? {}) },
      ipAddress,
      state: this.inspectState,
      running: this.inspectRunning,
      networks: {},
      createdAt: container?.createdAt ?? null,
      exposedPorts: [...(container?.exposedPorts ?? [])],
    };
  }

  /**
   * @param {string} name
   * @param {{ signal?: AbortSignal, network?: string }} [options]
   * @returns {Promise<any | null>} normalized info or null when absent
   */
  async inspectByName(name, options = {}) {
    this.inspectByNameCalls.push({ name, options });
    await this._maybeFail('inspectByName', { name, options });
    for (const container of this.containers.values()) {
      if (container.spec?.name === name) {
        return {
          id: container.id,
          name: container.spec.name,
          image: container.spec.imageUri ?? null,
          labels: { ...(container.spec.labels ?? {}) },
          ipAddress: container.ipAddress !== undefined ? container.ipAddress : (this.ipAddress ?? null),
          state: container.running ? 'running' : 'created',
          running: container.running === true,
          networks: {},
          createdAt: container.createdAt ?? null,
          exposedPorts: [...(container.exposedPorts ?? [])],
        };
      }
    }
    return null;
  }

  /** @param {string} id @param {number} [timeoutSec] @param {{ signal?: AbortSignal }} [options] */
  async stopContainer(id, timeoutSec = 10, options = {}) {
    this.stopCalls.push({ id: String(id), timeoutSec, options });
    await this._maybeFail('stop', { id, timeoutSec, options });
    const container = this.containers.get(String(id));
    if (container) container.running = false;
    return { id: String(id) };
  }

  /** @param {string} id @param {boolean} [force] @param {{ signal?: AbortSignal }} [options] */
  async removeContainer(id, force = false, options = {}) {
    this.removeCalls.push({ id: String(id), force, options });
    await this._maybeFail('remove', { id, force, options });
    this.containers.delete(String(id));
    return { id: String(id) };
  }

  /** @param {string} name @param {Record<string, string>} [labels] @param {{ signal?: AbortSignal }} [options] */
  async ensureNetwork(name, labels = {}, options = {}) {
    this.networkCalls.push({ name, labels, options });
    await this._maybeFail('ensureNetwork', { name, labels, options });
    const existing = this.networks.get(name);
    if (existing) {
      // Mirror the CLI runtime: verify ownership labels before joining.
      for (const [key, value] of Object.entries(labels ?? {})) {
        if (String(existing[key] ?? '') !== String(value ?? '')) {
          throw startFailed('Existing network labels do not match this deployment.');
        }
      }
      return { name, created: false };
    }
    this.networks.set(name, { ...(labels ?? {}) });
    return { name, created: true };
  }

  /** @param {string} network @param {{ signal?: AbortSignal }} [options] */
  async attachToNetwork(network, options = {}) {
    this.attachCalls.push({ network, options });
    await this._maybeFail('attachToNetwork', { network, options });
    return true;
  }

  /**
   * @param {string} network
   * @param {string} traefikContainer
   * @param {{ signal?: AbortSignal }} [options]
   */
  async attachTraefikToNetwork(network, traefikContainer, options = {}) {
    this.traefikAttachCalls.push({ network, traefikContainer, options });
    await this._maybeFail('attachTraefikToNetwork', { network, traefikContainer, options });
    return true;
  }
}
