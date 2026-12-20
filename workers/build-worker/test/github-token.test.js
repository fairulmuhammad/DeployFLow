import test from 'node:test';
import assert from 'node:assert/strict';
import { createVerify, generateKeyPairSync } from 'node:crypto';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { createGitHubAppJwt, createGitHubTokenProvider, GitHubTokenError } from '../src/github-token.js';

const { privateKey, publicKey } = generateKeyPairSync('rsa', {
  modulusLength: 2048,
  publicKeyEncoding: { type: 'spki', format: 'pem' },
  privateKeyEncoding: { type: 'pkcs8', format: 'pem' },
});

function base64UrlDecode(part) {
  const padded = part.replace(/-/g, '+').replace(/_/g, '/') + '='.repeat((4 - (part.length % 4)) % 4);
  return Buffer.from(padded, 'base64');
}

test('createGitHubAppJwt builds a verifiable RS256 JWT with iat/exp/iss', () => {
  const nowMs = Date.parse('2026-01-01T00:00:00Z');
  const jwt = createGitHubAppJwt({ appId: '123456', privateKey, now: () => nowMs });
  const [headerPart, payloadPart, signaturePart] = jwt.split('.');
  assert.equal(jwt.split('.').length, 3);

  const header = JSON.parse(base64UrlDecode(headerPart).toString('utf8'));
  assert.deepEqual(header, { alg: 'RS256', typ: 'JWT' });

  const payload = JSON.parse(base64UrlDecode(payloadPart).toString('utf8'));
  assert.equal(payload.iss, '123456');
  assert.equal(payload.iat, Math.floor(nowMs / 1000) - 60);
  assert.equal(payload.exp, Math.floor(nowMs / 1000) + 540);
  assert.ok(payload.exp - payload.iat <= 600);

  const verifier = createVerify('RSA-SHA256');
  verifier.update(`${headerPart}.${payloadPart}`, 'utf8');
  const signature = base64UrlDecode(signaturePart);
  assert.equal(verifier.verify(publicKey, signature), true);
});

test('createGitHubAppJwt rejects invalid keys and app ids without echoing key material', () => {
  const keyMaterial = '-----BEGIN PRIVATE KEY-----\nnot-real-key-material\n-----END PRIVATE KEY-----';
  assert.throws(
    () => createGitHubAppJwt({ appId: '1', privateKey: keyMaterial }),
    (error) => error instanceof GitHubTokenError && error.code === 'GITHUB_TOKEN_CONFIG'
      && !error.message.includes('not-real-key-material'),
  );
  assert.throws(
    () => createGitHubAppJwt({ appId: '', privateKey }),
    (error) => error instanceof GitHubTokenError && error.code === 'GITHUB_TOKEN_CONFIG',
  );
});

test('token provider requests installation tokens, caches until near expiry, and uses the API contract', async () => {
  let nowMs = Date.parse('2026-01-01T00:00:00Z');
  const calls = [];
  const fetchImpl = async (url, init) => {
    calls.push({ url, init });
    return new Response(JSON.stringify({
      token: `ghs_token_${calls.length}_0123456789abcdef`,
      expires_at: new Date(nowMs + 60 * 60 * 1000).toISOString(),
    }), { status: 201 });
  };

  const provider = createGitHubTokenProvider({
    appId: '123456',
    privateKey,
    fetchImpl,
    now: () => nowMs,
    expirySkewMs: 60_000,
  });

  const first = await provider.getInstallationToken(12345678);
  assert.equal(first, 'ghs_token_1_0123456789abcdef');
  assert.equal(calls.length, 1);
  assert.equal(calls[0].url, 'https://api.github.com/app/installations/12345678/access_tokens');
  assert.equal(calls[0].init.method, 'POST');
  assert.match(calls[0].init.headers.Authorization, /^Bearer [A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/);
  assert.equal(calls[0].init.headers['X-GitHub-Api-Version'], '2022-11-28');
  assert.equal(calls[0].init.redirect, 'manual');

  // Cached while well before expiry.
  const second = await provider.getInstallationToken(12345678);
  assert.equal(second, first);
  assert.equal(calls.length, 1);

  // Different installation id -> separate cache entry.
  const other = await provider.getInstallationToken(87654321);
  assert.equal(calls.length, 2);
  assert.ok(other !== first);

  // Inside expiry skew -> refresh.
  nowMs += 59 * 60 * 1000 + 30 * 1000;
  await provider.getInstallationToken(12345678);
  assert.equal(calls.length, 3);

  provider.clearCache();
  await provider.getInstallationToken(12345678);
  assert.equal(calls.length, 4);
});

test('token provider deduplicates concurrent requests for the same installation', async () => {
  let fetchCalls = 0;
  let release;
  const gate = new Promise((resolve) => { release = resolve; });
  const fetchImpl = async () => {
    fetchCalls += 1;
    await gate;
    return new Response(JSON.stringify({
      token: 'ghs_concurrent_0123456789abcdef',
      expires_at: new Date(Date.now() + 3600_000).toISOString(),
    }), { status: 201 });
  };
  const provider = createGitHubTokenProvider({ appId: '1', privateKey, fetchImpl });
  const p1 = provider.getInstallationToken(123);
  const p2 = provider.getInstallationToken(123);
  release();
  const [t1, t2] = await Promise.all([p1, p2]);
  assert.equal(t1, 'ghs_concurrent_0123456789abcdef');
  assert.equal(t2, t1);
  assert.equal(fetchCalls, 1);
});

test('token provider maps GitHub auth failures and outages with sanitized errors', async () => {
  const authProvider = createGitHubTokenProvider({
    appId: '1',
    privateKey,
    fetchImpl: async () => new Response(JSON.stringify({ message: 'Bad credentials' }), { status: 401 }),
  });
  await assert.rejects(
    () => authProvider.getInstallationToken(123),
    (error) => error instanceof GitHubTokenError && error.code === 'GITHUB_AUTH_FAILED' && error.status === 401
      && !error.message.includes(privateKey),
  );

  const outageProvider = createGitHubTokenProvider({
    appId: '1',
    privateKey,
    fetchImpl: async () => { throw new Error('ECONNREFUSED https://api.github.com'); },
  });
  await assert.rejects(
    () => outageProvider.getInstallationToken(123),
    (error) => error instanceof GitHubTokenError && error.code === 'GITHUB_UNAVAILABLE'
      && !error.message.includes('ECONNREFUSED'),
  );

  const badBodyProvider = createGitHubTokenProvider({
    appId: '1',
    privateKey,
    fetchImpl: async () => new Response(JSON.stringify({ token: '' }), { status: 201 }),
  });
  await assert.rejects(
    () => badBodyProvider.getInstallationToken(123),
    (error) => error instanceof GitHubTokenError && error.code === 'GITHUB_UNAVAILABLE',
  );

  await assert.rejects(
    () => authProvider.getInstallationToken(0),
    (error) => error instanceof GitHubTokenError && error.code === 'GITHUB_TOKEN_CONFIG',
  );
});

test('token provider reads the private key from a file and fails closed without exposing the path', async () => {
  const dir = await fs.mkdtemp(path.join(os.tmpdir(), 'df-token-key-'));
  try {
    const keyPath = path.join(dir, 'github-app.pem');
    await fs.writeFile(keyPath, privateKey);
    const fetchImpl = async () => new Response(JSON.stringify({
      token: 'ghs_file_key_0123456789abcdef',
      expires_at: new Date(Date.now() + 3600_000).toISOString(),
    }), { status: 201 });
    const provider = createGitHubTokenProvider({ appId: '1', privateKeyPath: keyPath, fetchImpl });
    assert.equal(await provider.getInstallationToken(5), 'ghs_file_key_0123456789abcdef');

    const missingPath = path.join(dir, 'missing.pem');
    assert.throws(
      () => createGitHubTokenProvider({ appId: '1', privateKeyPath: missingPath }),
      (error) => error instanceof GitHubTokenError && error.code === 'GITHUB_TOKEN_CONFIG'
        && !error.message.includes(dir),
    );
  } finally {
    await fs.rm(dir, { recursive: true, force: true });
  }
});
