import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import {
  PUBLIC_HOST_RE,
  buildTraefikConfig,
  removeTraefikConfig,
  verifyRoute,
  writeTraefikConfig,
} from '../src/traefik.js';

const ENV_ID = '0192f0c4-1111-4222-8333-444455556666';

async function tempDir(t) {
  const dir = await fs.mkdtemp(path.join(os.tmpdir(), 'df-traefik-test-'));
  t.after(async () => { await fs.rm(dir, { recursive: true, force: true }); });
  return dir;
}

test('buildTraefikConfig renders the exact §13 dynamic config shape', () => {
  const yaml = buildTraefikConfig({
    routerName: 'df-b476e7f83bd35a84',
    publicHost: 'api.staging.deployflow.test',
    serviceUrl: 'http://172.28.0.2:8080',
  });
  assert.equal(yaml, [
    'http:',
    '  routers:',
    '    df-b476e7f83bd35a84:',
    '      rule: Host(`api.staging.deployflow.test`)',
    '      entryPoints:',
    '        - web',
    '      service: df-b476e7f83bd35a84',
    '  services:',
    '    df-b476e7f83bd35a84:',
    '      loadBalancer:',
    '        servers:',
    '          - url: http://172.28.0.2:8080',
    '',
  ].join('\n'));
});

test('buildTraefikConfig rejects invalid public hosts and router names', () => {
  for (const publicHost of ['evil host!', 'http://evil/x', 'a/b', '', 'under_score']) {
    assert.throws(
      () => buildTraefikConfig({ routerName: 'df-abc123', publicHost, serviceUrl: 'http://1.2.3.4:80' }),
      (e) => e.code === 'TRAFFIC_SWITCH_FAILED' && e.step === 'activate',
      `publicHost ${JSON.stringify(publicHost)} must be rejected`,
    );
  }
  assert.throws(
    () => buildTraefikConfig({ routerName: 'nope', publicHost: 'ok.example.com', serviceUrl: 'http://1.2.3.4:80' }),
    (e) => e.code === 'TRAFFIC_SWITCH_FAILED',
  );
  assert.equal(PUBLIC_HOST_RE.test('api.staging.deployflow.test'), true);
});

test('writeTraefikConfig writes atomically: final content correct, no temp leftovers', async (t) => {
  const dir = await tempDir(t);
  const content = buildTraefikConfig({
    routerName: 'df-abc123',
    publicHost: 'api.example.com',
    serviceUrl: 'http://172.28.0.2:8080',
  });
  const finalPath = await writeTraefikConfig(dir, ENV_ID, content);
  assert.equal(finalPath, path.join(dir, `${ENV_ID}.yml`));
  assert.equal(await fs.readFile(finalPath, 'utf8'), content);
  assert.deepEqual(await fs.readdir(dir), [`${ENV_ID}.yml`], 'temp file renamed away, nothing left behind');

  // Overwrite (switch to the other slot) replaces content atomically.
  const next = buildTraefikConfig({
    routerName: 'df-abc123',
    publicHost: 'api.example.com',
    serviceUrl: 'http://172.28.0.3:8080',
  });
  await writeTraefikConfig(dir, ENV_ID, next);
  assert.equal(await fs.readFile(finalPath, 'utf8'), next);
  assert.deepEqual(await fs.readdir(dir), [`${ENV_ID}.yml`]);
});

test('writeTraefikConfig rename failure leaves the previous file intact and cleans temp', async (t) => {
  const dir = await tempDir(t);
  const finalPath = path.join(dir, `${ENV_ID}.yml`);
  await fs.writeFile(finalPath, 'PREVIOUS\n');

  const failingRename = async () => { throw new Error('rename boom'); };
  await assert.rejects(
    () => writeTraefikConfig(dir, ENV_ID, 'NEW\n', { renameFn: failingRename }),
    (e) => e.code === 'TRAFFIC_SWITCH_FAILED' && e.step === 'activate' && e.retriable === false,
  );
  assert.equal(await fs.readFile(finalPath, 'utf8'), 'PREVIOUS\n', 'previous config untouched');
  assert.deepEqual(await fs.readdir(dir), [`${ENV_ID}.yml`], 'temp file removed best-effort');
});

test('removeTraefikConfig removes the env file and is idempotent', async (t) => {
  const dir = await tempDir(t);
  await writeTraefikConfig(dir, ENV_ID, 'X\n');
  await removeTraefikConfig(dir, ENV_ID);
  assert.deepEqual(await fs.readdir(dir), []);
  await removeTraefikConfig(dir, ENV_ID); // no throw on missing file
});

test('verifyRoute succeeds with Host header, manual redirect, and echoes attempts/status', async () => {
  const calls = [];
  const sleeps = [];
  const statuses = [503, 200];
  const result = await verifyRoute({
    traefikHost: 'traefik',
    traefikPort: 80,
    publicHost: 'api.example.com',
    path: '/healthz',
    successStatuses: [200],
    retries: 2,
    intervalSeconds: 2,
    timeoutSeconds: 1,
    fetchImpl: async (url, init) => {
      calls.push({ url, init });
      return { status: statuses.shift(), body: { cancel: async () => {} } };
    },
    sleep: async (ms) => { sleeps.push(ms); },
  });
  assert.deepEqual(result, { attempts: 2, status: 200 });
  assert.equal(calls[0].url, 'http://traefik:80/healthz');
  assert.equal(calls[0].init.method, 'GET');
  assert.equal(calls[0].init.redirect, 'manual');
  assert.equal(calls[0].init.headers.Host, 'api.example.com');
  assert.deepEqual(sleeps, [2000], 'interval slept between attempts only');
});

test('M1: verifyRoute exhaustion throws ROUTE_VERIFY_FAILED (retriable) at activate', async () => {
  await assert.rejects(
    () => verifyRoute({
      traefikHost: 'traefik',
      publicHost: 'api.example.com',
      path: '/healthz',
      successStatuses: [200],
      retries: 1,
      intervalSeconds: 1,
      timeoutSeconds: 1,
      fetchImpl: async () => ({ status: 503, body: { cancel: async () => {} } }),
      sleep: async () => {},
    }),
    (e) => e.code === 'ROUTE_VERIFY_FAILED' && e.step === 'activate' && e.retriable === true,
  );
});

test('M1: verifyRoute connect errors also exhaust to ROUTE_VERIFY_FAILED', async () => {
  await assert.rejects(
    () => verifyRoute({
      traefikHost: 'traefik',
      publicHost: 'api.example.com',
      path: '/healthz',
      successStatuses: [200],
      retries: 0,
      intervalSeconds: 1,
      timeoutSeconds: 1,
      fetchImpl: async () => { throw new TypeError('fetch failed'); },
      sleep: async () => {},
    }),
    (e) => e.code === 'ROUTE_VERIFY_FAILED' && e.step === 'activate',
  );
});

test('LOW: write/removeTraefikConfig reject non-UUID environment ids (no path escape)', async (t) => {
  const dir = await tempDir(t);
  for (const bad of ['../evil', '..\\evil', 'not-a-uuid', '0192f0c4', '']) {
    await assert.rejects(
      () => writeTraefikConfig(dir, bad, 'X\n'),
      (e) => e.code === 'TRAFFIC_SWITCH_FAILED' && e.step === 'activate',
      `write ${JSON.stringify(bad)} must be rejected`,
    );
    await assert.rejects(
      () => removeTraefikConfig(dir, bad),
      (e) => e.code === 'TRAFFIC_SWITCH_FAILED',
      `remove ${JSON.stringify(bad)} must be rejected`,
    );
  }
  assert.deepEqual(await fs.readdir(dir), [], 'nothing written for invalid ids');
  await assert.rejects(() => fs.stat(path.join(dir, '..', 'evil.yml')), /ENOENT/);
});

test('verifyRoute default transport sends Host on the wire (DF-034: undici fetch drops it)', async (t) => {
  // Regression: the previous default (global fetch) silently strips the
  // caller-supplied Host header, so Traefik's Host() rule never matched
  // and every live activation failed ROUTE_VERIFY_FAILED. Mock-based
  // tests above cannot see this; assert against a real local server.
  const seenHosts = [];
  const server = http.createServer((req, res) => {
    seenHosts.push(req.headers.host);
    res.writeHead(200);
    res.end('ok');
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  t.after(async () => {
    server.closeAllConnections?.();
    await new Promise((resolve) => server.close(resolve));
  });
  const { port } = server.address();
  const result = await verifyRoute({
    traefikHost: '127.0.0.1',
    traefikPort: port,
    publicHost: 'api.example.com',
    path: '/healthz',
    successStatuses: [200],
    retries: 0,
    intervalSeconds: 0,
    timeoutSeconds: 2,
  });
  assert.deepEqual(result, { attempts: 1, status: 200 });
  assert.deepEqual(seenHosts, ['api.example.com'], 'server must observe the explicit Host header, not 127.0.0.1:<port>');
});

test('verifyRoute default transport honors per-attempt timeout against a hanging server', async (t) => {
  // Wire-level: a server that never responds must exhaust to
  // ROUTE_VERIFY_FAILED via the internal abort timer (not hang).
  const server = http.createServer(() => {
    // Intentionally never respond.
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  t.after(async () => {
    server.closeAllConnections?.();
    await new Promise((resolve) => server.close(resolve));
  });
  const { port } = server.address();
  const started = Date.now();
  await assert.rejects(
    () => verifyRoute({
      traefikHost: '127.0.0.1',
      traefikPort: port,
      publicHost: 'api.example.com',
      path: '/healthz',
      successStatuses: [200],
      retries: 0,
      intervalSeconds: 0,
      timeoutSeconds: 0.3,
    }),
    (e) => e.code === 'ROUTE_VERIFY_FAILED' && e.step === 'activate',
  );
  assert.ok(Date.now() - started < 5000, 'timeout must bound the attempt');
});

test('verifyRoute caller abort -> CancelledError at activate', async () => {
  const controller = new AbortController();
  controller.abort();
  await assert.rejects(
    () => verifyRoute({
      traefikHost: 'traefik',
      publicHost: 'api.example.com',
      path: '/healthz',
      successStatuses: [200],
      retries: 2,
      intervalSeconds: 1,
      timeoutSeconds: 1,
      signal: controller.signal,
      fetchImpl: async () => { throw new Error('must not be called'); },
      sleep: async () => {},
    }),
    (e) => e.code === 'CANCELLED' && e.step === 'activate',
  );
});
