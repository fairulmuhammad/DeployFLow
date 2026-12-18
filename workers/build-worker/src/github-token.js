/**
 * GitHub App installation token provider for the build worker.
 *
 * The build worker holds its own GitHub App credentials (AGENTS.md repo map;
 * ADR-006): it signs a short-lived RS256 JWT with node:crypto and exchanges
 * it for a per-installation token, cached in memory until shortly before
 * expiry. Tokens never appear in logs or error messages.
 */

import { createSign } from 'node:crypto';
import fs from 'node:fs';

export class GitHubTokenError extends Error {
  /**
   * @param {string} message Sanitized message
   * @param {{ code?: string, status?: number | null }} [details]
   */
  constructor(message, details = {}) {
    super(message);
    this.name = 'GitHubTokenError';
    this.code = details.code ?? 'GITHUB_TOKEN_FAILED';
    this.status = details.status ?? null;
  }
}

/**
 * @param {string | Buffer} value
 * @returns {string}
 */
function base64Url(value) {
  return Buffer.from(value)
    .toString('base64')
    .replace(/=/g, '')
    .replace(/\+/g, '-')
    .replace(/\//g, '_');
}

/**
 * Create a GitHub App JWT (RS256) valid for ~10 minutes.
 *
 * @param {{ appId: string | number, privateKey: string, now?: () => number }} options
 * @returns {string}
 */
export function createGitHubAppJwt({ appId, privateKey, now = () => Date.now() }) {
  if ((typeof appId !== 'string' && typeof appId !== 'number') || String(appId).length === 0) {
    throw new GitHubTokenError('GitHub App id is required.', { code: 'GITHUB_TOKEN_CONFIG' });
  }
  if (typeof privateKey !== 'string' || !privateKey.includes('BEGIN')) {
    throw new GitHubTokenError('GitHub App private key is invalid.', { code: 'GITHUB_TOKEN_CONFIG' });
  }

  const nowSeconds = Math.floor(now() / 1000);
  const header = { alg: 'RS256', typ: 'JWT' };
  const payload = {
    iat: nowSeconds - 60,
    exp: nowSeconds + 540,
    iss: String(appId),
  };

  const signingInput = `${base64Url(JSON.stringify(header))}.${base64Url(JSON.stringify(payload))}`;

  let signature;
  try {
    const signer = createSign('RSA-SHA256');
    signer.update(signingInput, 'utf8');
    signature = signer.sign(privateKey);
  } catch {
    throw new GitHubTokenError('GitHub App private key could not sign the JWT.', { code: 'GITHUB_TOKEN_CONFIG' });
  }

  return `${signingInput}.${base64Url(signature)}`;
}

/**
 * Create an installation-token provider.
 *
 * @param {{
 *   appId: string | number,
 *   privateKey?: string,
 *   privateKeyPath?: string,
 *   apiBaseUrl?: string,
 *   fetchImpl?: typeof fetch,
 *   now?: () => number,
 *   requestTimeoutMs?: number,
 *   expirySkewMs?: number,
 *   userAgent?: string,
 * }} options
 * @returns {{ getInstallationToken: (installationId: number) => Promise<string>, clearCache: () => void }}
 */
export function createGitHubTokenProvider(options) {
  const {
    appId,
    privateKey,
    privateKeyPath,
    apiBaseUrl = 'https://api.github.com',
    fetchImpl = globalThis.fetch,
    now = () => Date.now(),
    requestTimeoutMs = 15_000,
    expirySkewMs = 60_000,
    userAgent = 'deployflow-build-worker/0.1.0',
  } = options ?? {};

  /** @type {string} */
  let signingKey = '';
  if (typeof privateKey === 'string' && privateKey.length > 0) {
    signingKey = privateKey;
  } else if (typeof privateKeyPath === 'string' && privateKeyPath.length > 0) {
    try {
      signingKey = fs.readFileSync(privateKeyPath, 'utf8');
    } catch {
      throw new GitHubTokenError('GitHub App private key could not be read.', { code: 'GITHUB_TOKEN_CONFIG' });
    }
  }

  if (signingKey.trim() === '' || !signingKey.includes('BEGIN')) {
    throw new GitHubTokenError('GitHub App private key is invalid.', { code: 'GITHUB_TOKEN_CONFIG' });
  }

  if (typeof fetchImpl !== 'function') {
    throw new GitHubTokenError('fetch implementation is required.', { code: 'GITHUB_TOKEN_CONFIG' });
  }

  const baseUrl = String(apiBaseUrl).replace(/\/+$/, '');
  /** @type {Map<number, { token: string, expiresAtMs: number }>} */
  const cache = new Map();
  /** @type {Map<number, Promise<string>>} */
  const inFlight = new Map();

  /**
   * @param {number} installationId
   * @returns {Promise<string>}
   */
  async function fetchToken(installationId) {
    const jwt = createGitHubAppJwt({ appId, privateKey: signingKey, now });

    const controller = new AbortController();
    let timedOut = false;
    const timer = requestTimeoutMs > 0
      ? setTimeout(() => {
        timedOut = true;
        controller.abort();
      }, requestTimeoutMs)
      : undefined;
    // Kept ref'd so a pending token request cannot let the event loop drain
    // before the timeout fires.

    let response;
    try {
      response = await fetchImpl(
        `${baseUrl}/app/installations/${encodeURIComponent(String(installationId))}/access_tokens`,
        {
          method: 'POST',
          headers: {
            Authorization: `Bearer ${jwt}`,
            Accept: 'application/vnd.github+json',
            'X-GitHub-Api-Version': '2022-11-28',
            'User-Agent': userAgent,
          },
          redirect: 'manual',
          signal: controller.signal,
        },
      );
    } catch {
      if (timedOut) {
        throw new GitHubTokenError('GitHub installation token request timed out.', { code: 'GITHUB_UNAVAILABLE' });
      }
      throw new GitHubTokenError('GitHub installation token request failed.', { code: 'GITHUB_UNAVAILABLE' });
    } finally {
      if (timer) clearTimeout(timer);
    }

    if (!response || response.status < 200 || response.status >= 300) {
      const status = typeof response?.status === 'number' ? response.status : null;
      try {
        await response?.body?.cancel?.();
      } catch {
        // Ignore.
      }

      if (status === 401 || status === 403 || status === 404 || status === 422) {
        throw new GitHubTokenError(`GitHub installation token request was rejected (HTTP ${status}).`, {
          code: 'GITHUB_AUTH_FAILED',
          status,
        });
      }
      throw new GitHubTokenError('GitHub installation token request failed.', {
        code: 'GITHUB_UNAVAILABLE',
        status,
      });
    }

    let body;
    try {
      body = await response.json();
    } catch {
      throw new GitHubTokenError('GitHub returned an invalid installation token response.', {
        code: 'GITHUB_UNAVAILABLE',
      });
    }

    const token = body && typeof body.token === 'string' ? body.token : '';
    const expiresAtMs = body && typeof body.expires_at === 'string' ? Date.parse(body.expires_at) : Number.NaN;

    if (token.length === 0 || !Number.isFinite(expiresAtMs)) {
      throw new GitHubTokenError('GitHub returned an invalid installation token response.', {
        code: 'GITHUB_UNAVAILABLE',
      });
    }

    cache.set(installationId, { token, expiresAtMs });
    return token;
  }

  /**
   * @param {number} installationId
   * @returns {Promise<string>}
   */
  async function getInstallationToken(installationId) {
    if (!Number.isInteger(installationId) || installationId < 1) {
      throw new GitHubTokenError('Invalid GitHub installation id.', { code: 'GITHUB_TOKEN_CONFIG' });
    }

    const nowMs = now();
    const cached = cache.get(installationId);
    if (cached && cached.expiresAtMs - expirySkewMs > nowMs) {
      return cached.token;
    }

    const existing = inFlight.get(installationId);
    if (existing) {
      return existing;
    }

    const promise = fetchToken(installationId).finally(() => {
      inFlight.delete(installationId);
    });
    inFlight.set(installationId, promise);
    return promise;
  }

  return {
    getInstallationToken,
    clearCache() {
      cache.clear();
    },
  };
}
