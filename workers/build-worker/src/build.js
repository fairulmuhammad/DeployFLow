/**
 * Rootless BuildKit image build runner (DF-018b/018c).
 *
 * - Validates build paths, platform, build args, and limits.
 * - Checks the Dockerfile and context exist inside the workspace before
 *   invoking buildctl (missing Dockerfile => DOCKERFILE_MISSING, no build).
 * - Uses rootless `buildctl --addr <BUILDKIT_HOST>` only; never Docker.
 * - Produces an OCI image tar at `<workspace>/image.oci.tar`; registry push
 *   and digest capture are DF-019.
 * - `.dockerignore`: buildctl's dockerfile.v0 frontend reads `.dockerignore`
 *   (and `<dockerfile>.dockerignore`) from the local context itself. The
 *   worker passes the context directory directly via `--local context=<abs>`
 *   without copying/filtering it, so `.dockerignore` is always preserved and
 *   honored by BuildKit. The worker never writes into the context before the
 *   build (the OCI tar is written after the context is loaded).
 * - No secrets in the buildctl environment: minimal allowlisted env only.
 */

import fs from 'node:fs/promises';
import path from 'node:path';
import { BuildError, CancelledError } from './errors.js';
import { validateBuildkitHost } from './config.js';
import { redactString } from './logger.js';
import { minimalEnv, runCommand } from './process.js';

const SUPPORTED_PLATFORM = 'linux/amd64';
const DEFAULT_BUILDKIT_HOST = 'unix:///run/buildkit/buildkitd.sock';

const RESERVED_BUILD_ARG_PREFIXES = ['DF_', 'DEPLOYFLOW_', 'GITHUB_', 'AWS_', 'SECRET', 'TOKEN', 'PASSWORD'];
const SENSITIVE_BUILD_ARG_SEGMENT = /(^|_)(SECRET|TOKEN|PASSWORD|PRIVATE_KEY|API_KEY)(_|$)/;

const LIMIT_MAXIMA = Object.freeze({
  cpu: 64,
  memoryMb: 262_144,
  diskMb: 1_048_576,
  timeoutSeconds: 3600,
});

const OOM_PATTERN = /out of memory|cannot allocate memory|oom[-_ ]?kill|memory cgroup out of memory|killed process|exit status 137|signal: killed|runtime: out of memory/i;

/**
 * @param {string} message
 * @returns {BuildError}
 */
function specError(message) {
  return new BuildError('BUILD_FAILED', message, { retriable: false });
}

/**
 * @param {unknown} value
 * @param {{ allowDot: boolean, field: string }} options
 * @returns {string}
 */
function validateRelativePath(value, { allowDot, field }) {
  if (typeof value !== 'string' || value.length === 0 || value.trim() === '') {
    throw specError(`${field} must be a non-empty repository-relative path.`);
  }
  if (value.length > 1024) {
    throw specError(`${field} is too long.`);
  }
  if (/[\x00-\x1f\x7f]/.test(value)) {
    throw specError(`${field} contains invalid control characters.`);
  }
  if (value === '.') {
    if (allowDot) return '.';
    throw specError(`${field} must name a file inside the repository.`);
  }
  if (value.includes('\\')) {
    throw specError(`${field} must not contain backslashes.`);
  }
  if (value.startsWith('/') || value.startsWith('~') || /^[A-Za-z]:/.test(value)) {
    throw specError(`${field} must be a repository-relative path.`);
  }

  const segments = value.split('/');
  if (segments.some((segment) => segment === '..')) {
    throw specError(`${field} must not contain parent traversal.`);
  }
  if (segments.some((segment) => segment === '')) {
    throw specError(`${field} must not contain empty path segments.`);
  }

  return value;
}

/**
 * Validate and normalize the contract limits object.
 *
 * @param {any} limits
 * @returns {{ cpu: number, memoryMb: number, diskMb: number, timeoutSeconds: number }}
 */
export function validateLimits(limits) {
  if (!limits || typeof limits !== 'object' || Array.isArray(limits)) {
    throw specError('Build limits are required.');
  }

  const cpu = limits.cpu;
  if (typeof cpu !== 'number' || !Number.isFinite(cpu) || cpu <= 0 || cpu > LIMIT_MAXIMA.cpu) {
    throw specError(`Build cpu limit must be a positive number up to ${LIMIT_MAXIMA.cpu}.`);
  }

  const memoryMb = limits.memory_mb ?? limits.memoryMb;
  if (!Number.isInteger(memoryMb) || memoryMb < 1 || memoryMb > LIMIT_MAXIMA.memoryMb) {
    throw specError(`Build memory_mb limit must be an integer between 1 and ${LIMIT_MAXIMA.memoryMb}.`);
  }

  const diskMb = limits.disk_mb ?? limits.diskMb;
  if (!Number.isInteger(diskMb) || diskMb < 1 || diskMb > LIMIT_MAXIMA.diskMb) {
    throw specError(`Build disk_mb limit must be an integer between 1 and ${LIMIT_MAXIMA.diskMb}.`);
  }

  const timeoutSeconds = limits.timeout_seconds ?? limits.timeoutSeconds;
  if (!Number.isInteger(timeoutSeconds) || timeoutSeconds < 1 || timeoutSeconds > LIMIT_MAXIMA.timeoutSeconds) {
    throw specError(`Build timeout_seconds must be an integer between 1 and ${LIMIT_MAXIMA.timeoutSeconds}.`);
  }

  return { cpu, memoryMb, diskMb, timeoutSeconds };
}

/**
 * Validate the build job's build configuration + limits.
 *
 * @param {{ build: any, limits: any }} input
 * @returns {{
 *   dockerfilePath: string,
 *   context: string,
 *   target: string | null,
 *   platform: 'linux/amd64',
 *   platforms: string[],
 *   buildArgs: Record<string, string>,
 *   cache: { enabled: boolean, scope: string } | null,
 *   limits: { cpu: number, memoryMb: number, diskMb: number, timeoutSeconds: number },
 * }}
 */
export function validateBuildSpec({ build, limits } = {}) {
  if (!build || typeof build !== 'object' || Array.isArray(build)) {
    throw specError('Build specification is required.');
  }

  const dockerfilePath = validateRelativePath(build.dockerfile_path, {
    allowDot: false,
    field: 'build dockerfile_path',
  });
  const context = validateRelativePath(build.context, {
    allowDot: true,
    field: 'build context',
  });

  // Platform allowlist: linux/amd64 only for v1.
  let platforms;
  if (build.platforms === undefined || build.platforms === null) {
    platforms = [SUPPORTED_PLATFORM];
  } else if (!Array.isArray(build.platforms) || build.platforms.length !== 1) {
    throw specError('Only a single linux/amd64 platform is supported.');
  } else {
    platforms = build.platforms.map((platform) => {
      if (platform !== SUPPORTED_PLATFORM) {
        throw specError('Only the linux/amd64 platform is supported.');
      }
      return platform;
    });
  }
  const platform = platforms[0];
  if (platform !== SUPPORTED_PLATFORM) {
    throw specError('Only the linux/amd64 platform is supported.');
  }

  // Target stage (optional).
  let target = null;
  if (build.target !== undefined && build.target !== null) {
    if (typeof build.target !== 'string' || build.target.trim() === '' || build.target.length > 256
      || /[\x00-\x1f\x7f]/.test(build.target)) {
      throw specError('Build target is invalid.');
    }
    target = build.target;
  }

  // Build args allowlist.
  const rawBuildArgs = build.build_args ?? {};
  if (!rawBuildArgs || typeof rawBuildArgs !== 'object' || Array.isArray(rawBuildArgs)) {
    throw specError('Build args must be an object of string values.');
  }

  /** @type {Array<[string, string]>} */
  const argEntries = [];
  for (const [key, value] of Object.entries(rawBuildArgs)) {
    if (typeof key !== 'string' || key.length === 0 || key.length > 255
      || !/^[A-Za-z_][A-Za-z0-9_]*$/.test(key)) {
      throw specError('Build argument name is invalid.');
    }
    const upper = key.toUpperCase();
    if (RESERVED_BUILD_ARG_PREFIXES.some((prefix) => upper.startsWith(prefix))
      || SENSITIVE_BUILD_ARG_SEGMENT.test(upper)) {
      throw specError('Build argument name is reserved.');
    }
    if (typeof value !== 'string') {
      throw specError('Build argument values must be strings.');
    }
    if (value.length > 1024) {
      throw specError('Build argument value is too long.');
    }
    if (/[\x00-\x1f\x7f]/.test(value)) {
      throw specError('Build argument value contains invalid control characters.');
    }
    argEntries.push([key, value]);
  }
  const buildArgs = Object.fromEntries(argEntries);

  let cache = null;
  if (build.cache !== undefined && build.cache !== null) {
    if (typeof build.cache !== 'object' || Array.isArray(build.cache)
      || typeof build.cache.enabled !== 'boolean'
      || typeof build.cache.scope !== 'string' || build.cache.scope.length === 0) {
      throw specError('Build cache configuration is invalid.');
    }
    cache = { enabled: build.cache.enabled, scope: build.cache.scope };
  }

  return {
    dockerfilePath,
    context,
    target,
    platform,
    platforms,
    buildArgs,
    cache,
    limits: validateLimits(limits),
  };
}

/**
 * @param {any} spec
 * @param {any} limits
 */
function normalizeSpec(spec, limits) {
  if (spec && typeof spec === 'object' && typeof spec.dockerfilePath === 'string'
    && typeof spec.context === 'string' && spec.buildArgs && typeof spec.buildArgs === 'object') {
    const normalized = {
      dockerfilePath: spec.dockerfilePath,
      context: spec.context,
      target: spec.target ?? null,
      platform: spec.platform ?? SUPPORTED_PLATFORM,
      platforms: Array.isArray(spec.platforms) ? spec.platforms : [spec.platform ?? SUPPORTED_PLATFORM],
      buildArgs: spec.buildArgs,
      cache: spec.cache ?? null,
      limits: limits !== undefined ? validateLimits(limits) : validateLimits(spec.limits),
    };

    if (normalized.platform !== SUPPORTED_PLATFORM) {
      throw specError('Only the linux/amd64 platform is supported.');
    }
    // Re-check paths defensively if a caller built the spec by hand.
    validateRelativePath(normalized.dockerfilePath, { allowDot: false, field: 'build dockerfile_path' });
    validateRelativePath(normalized.context, { allowDot: true, field: 'build context' });
    return normalized;
  }

  return validateBuildSpec({ build: spec, limits });
}

/**
 * @param {string} root
 * @param {string} relative
 * @param {boolean} allowRoot
 */
function resolveInside(root, relative, allowRoot) {
  const resolved = path.resolve(root, relative);
  const rel = path.relative(root, resolved);
  if (rel === '') {
    if (allowRoot) return resolved;
    throw specError('Build path must stay inside the workspace.');
  }
  if (rel === '..' || rel.startsWith(`..${path.sep}`) || path.isAbsolute(rel)) {
    throw specError('Build path must stay inside the workspace.');
  }
  return resolved;
}

/**
 * @param {string} root
 * @param {string} candidate
 * @param {boolean} allowRoot
 */
function isInsideRealPath(root, candidate, allowRoot) {
  const rel = path.relative(root, candidate);
  if (rel === '') return allowRoot;
  return rel !== '..' && !rel.startsWith(`..${path.sep}`) && !path.isAbsolute(rel);
}

/**
 * @param {any} result
 * @param {string} output
 */
function isOutOfMemory(result, output) {
  if (OOM_PATTERN.test(output)) return true;
  if (result?.exitCode === 137 && !result?.timedOut) return true;
  if (result?.signal === 'SIGKILL' && !result?.timedOut) return true;
  return false;
}

/**
 * Build the OCI image tar with rootless BuildKit.
 *
 * @param {{
 *   workspace: string,
 *   spec: any,
 *   image?: any,
 *   limits?: any,
 *   buildkitHost?: string,
 *   run?: typeof runCommand,
 *   timeoutMs?: number,
 *   signal?: AbortSignal,
 *   onOutput?: (stream: 'stdout' | 'stderr', chunk: string) => void,
 *   cacheDir?: string,
 *   now?: () => number,
 * }} options
 * @returns {Promise<{ outputPath: string, durationMs: number, spec: ReturnType<typeof normalizeSpec> }>}
 */
export async function buildImage(options) {
  const {
    workspace,
    spec: rawSpec,
    // `image` and `cacheDir` are part of the DF-018 signature for DF-019
    // (push/digest, local cache export); the build itself only produces the
    // OCI tar and uses the rootless BuildKit daemon's cache.
    image: _image,
    limits,
    buildkitHost = DEFAULT_BUILDKIT_HOST,
    run = runCommand,
    timeoutMs,
    signal,
    onOutput,
    cacheDir: _cacheDir,
    now = () => Date.now(),
  } = options ?? {};

  if (typeof workspace !== 'string' || workspace.trim() === '') {
    throw new BuildError('BUILD_FAILED', 'Workspace path is required.', { retriable: false });
  }

  const spec = normalizeSpec(rawSpec, limits);

  let host;
  try {
    host = validateBuildkitHost(buildkitHost);
  } catch {
    throw new BuildError('BUILD_FAILED', 'BuildKit host configuration is invalid.', { retriable: false });
  }

  const root = path.resolve(workspace);
  const dockerfileAbs = resolveInside(root, spec.dockerfilePath, false);
  const contextAbs = resolveInside(root, spec.context, true);

  // Resolve the workspace itself; it must exist (created by createWorkspace).
  let realRoot;
  try {
    realRoot = await fs.realpath(root);
  } catch {
    throw new BuildError('BUILD_FAILED', 'Workspace is unavailable.', { retriable: false });
  }

  // Dockerfile must exist as a regular file inside the workspace before any
  // buildctl invocation (FT-03: DOCKERFILE_MISSING, no build attempt).
  let dockerfileStat;
  try {
    dockerfileStat = await fs.stat(dockerfileAbs);
  } catch (error) {
    if (error && typeof error === 'object' && (error.code === 'ENOENT' || error.code === 'ENOTDIR')) {
      throw new BuildError('DOCKERFILE_MISSING', 'Dockerfile was not found in the repository.', { retriable: false });
    }
    throw new BuildError('BUILD_FAILED', 'Unable to inspect the Dockerfile.', { retriable: false });
  }
  if (!dockerfileStat.isFile()) {
    throw new BuildError('DOCKERFILE_MISSING', 'Dockerfile was not found in the repository.', { retriable: false });
  }

  let realDockerfile;
  try {
    realDockerfile = await fs.realpath(dockerfileAbs);
  } catch (error) {
    if (error && typeof error === 'object' && (error.code === 'ENOENT' || error.code === 'ENOTDIR')) {
      throw new BuildError('DOCKERFILE_MISSING', 'Dockerfile was not found in the repository.', { retriable: false });
    }
    throw new BuildError('BUILD_FAILED', 'Unable to inspect the Dockerfile.', { retriable: false });
  }
  if (!isInsideRealPath(realRoot, realDockerfile, false)) {
    throw new BuildError('BUILD_FAILED', 'Dockerfile escapes the workspace.', { retriable: false });
  }

  // Context must be a directory inside the workspace. `.dockerignore` lives in
  // this directory and is read by BuildKit directly from the local context.
  let contextStat;
  try {
    contextStat = await fs.stat(contextAbs);
  } catch {
    throw new BuildError('BUILD_FAILED', 'Build context was not found.', { retriable: false });
  }
  if (!contextStat.isDirectory()) {
    throw new BuildError('BUILD_FAILED', 'Build context must be a directory.', { retriable: false });
  }

  let realContext;
  try {
    realContext = await fs.realpath(contextAbs);
  } catch {
    throw new BuildError('BUILD_FAILED', 'Build context was not found.', { retriable: false });
  }
  if (!isInsideRealPath(realRoot, realContext, true)) {
    throw new BuildError('BUILD_FAILED', 'Build context escapes the workspace.', { retriable: false });
  }

  const dockerfileDir = path.dirname(dockerfileAbs);
  const dockerfileName = path.basename(dockerfileAbs);
  const outputPath = path.join(root, 'image.oci.tar');

  try {
    await fs.rm(outputPath, { force: true });
  } catch {
    throw new BuildError('BUILD_FAILED', 'Unable to prepare the build output path.', { retriable: false });
  }

  const args = [
    '--addr', host,
    'build',
    '--frontend', 'dockerfile.v0',
    '--local', `context=${contextAbs}`,
    '--local', `dockerfile=${dockerfileDir}`,
    '--opt', `filename=${dockerfileName}`,
    '--opt', `platform=${spec.platform}`,
  ];

  if (spec.target) {
    args.push('--opt', `target=${spec.target}`);
  }

  const sortedArgs = Object.entries(spec.buildArgs).sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0));
  for (const [key, value] of sortedArgs) {
    args.push('--opt', `build-arg:${key}=${value}`);
  }

  args.push('--output', `type=oci,dest=${outputPath}`);

  const env = minimalEnv({ BUILDKIT_PROGRESS: 'plain' });
  const effectiveTimeoutMs = typeof timeoutMs === 'number' && Number.isFinite(timeoutMs) && timeoutMs > 0
    ? timeoutMs
    : spec.limits.timeoutSeconds * 1000;

  const safeOnOutput = typeof onOutput === 'function'
    ? (stream, chunk) => {
      try {
        onOutput(stream, redactString(chunk));
      } catch {
        // Output callbacks must never break the build.
      }
    }
    : undefined;

  const runFn = typeof run === 'function' ? run : runCommand;
  const startedAt = now();

  let result;
  try {
    result = await runFn({
      file: 'buildctl',
      args,
      cwd: root,
      env,
      timeoutMs: effectiveTimeoutMs,
      signal,
      onOutput: safeOnOutput,
    });
  } catch (error) {
    if (error instanceof CancelledError) throw error;
    if (signal?.aborted) {
      throw new CancelledError('Job was cancelled.');
    }
    throw new BuildError('BUILD_FAILED', 'The build command could not be started.', { retriable: false });
  }

  const durationMs = Math.max(0, now() - startedAt);

  if (result?.aborted || signal?.aborted) {
    throw new CancelledError('Job was cancelled.');
  }
  if (result?.timedOut) {
    throw new BuildError('BUILD_TIMEOUT', 'The build timed out.', { retriable: true });
  }

  if (!result || result.exitCode !== 0) {
    const output = `${result?.stdout ?? ''}\n${result?.stderr ?? ''}`;
    if (isOutOfMemory(result, output)) {
      throw new BuildError('BUILD_OOM', 'The build ran out of memory.', { retriable: true });
    }
    throw new BuildError('BUILD_FAILED', 'The build command failed.', { retriable: false });
  }

  // `spec` is additive (DF-019): the normalized build inputs so the push
  // phase can re-run buildctl with exactly the same frontend/locals/opts.
  return { outputPath, durationMs, spec };
}
