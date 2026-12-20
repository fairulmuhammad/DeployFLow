import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import {
  pushImage,
  pushAndComplete,
  resolveImageReference,
  parseOciTarIndexDigest,
  readLocalManifestDigest,
} from '../src/push.js';
import { PushError, CancelledError } from '../src/errors.js';
import { runJob } from '../src/runner.js';

const PASSWORD = 'registry-password-value';
const USERNAME = 'deployflow-worker';
const BASIC_AUTH = Buffer.from(`${USERNAME}:${PASSWORD}`, 'utf8').toString('base64');
const DIGEST_A = `sha256:${'a'.repeat(64)}`;
const DIGEST_B = `sha256:${'b'.repeat(64)}`;
const HOST = 'registry.local:5000';

function makeSpec(overrides = {}) {
  return {
    dockerfilePath: 'Dockerfile',
    context: '.',
    platform: 'linux/amd64',
    target: null,
    buildArgs: { NODE_ENV: 'production' },
    cache: null,
    limits: { cpu: 2, memoryMb: 2048, diskMb: 10240, timeoutSeconds: 1200 },
    ...overrides,
  };
}

function makeConfig(overrides = {}) {
  return {
    registryHost: HOST,
    registryScheme: 'http',
    registryUsername: USERNAME,
    registryPassword: PASSWORD,
    registryRepositoryPrefix: null,
    registryPushTimeoutMs: 600000,
    registryPushRetries: 3,
    buildkitHost: 'unix:///run/buildkit/buildkitd.sock',
    ...overrides,
  };
}

function makeImageRef(overrides = {}, config = makeConfig()) {
  return resolveImageReference({
    image: { registry: HOST, repository: 'acme/api', tag: 'df-test-1', ...overrides },
    config,
  });
}

/** Build a minimal ustar tar buffer from [{name, content}]. */
function makeTar(entries) {
  const blocks = [];
  for (const { name, content } of entries) {
    const data = Buffer.from(content, 'utf8');
    const header = Buffer.alloc(512, 0);
    header.write(name, 0, 100, 'utf8');
    header.write('0000644\0', 100, 8, 'utf8');
    header.write('0000000\0', 108, 8, 'utf8');
    header.write('0000000\0', 116, 8, 'utf8');
    header.write(data.length.toString(8).padStart(11, '0') + '\0', 124, 12, 'utf8');
    header.write('00000000000\0', 136, 12, 'utf8');
    header.write('        ', 148, 8, 'utf8');
    header.write('0', 156, 1, 'utf8');
    header.write('ustar\0', 257, 6, 'utf8');
    header.write('00', 263, 2, 'utf8');
    let sum = 0;
    for (const byte of header) sum += byte;
    header.write(sum.toString(8).padStart(6, '0') + '\0 ', 148, 8, 'utf8');
    blocks.push(header);
    blocks.push(data);
    const padding = (512 - (data.length % 512)) % 512;
    if (padding > 0) blocks.push(Buffer.alloc(padding, 0));
  }
  blocks.push(Buffer.alloc(1024, 0));
  return Buffer.concat(blocks);
}

const CONFIG_A = `sha256:${'c'.repeat(64)}`;
const CONFIG_B = `sha256:${'d'.repeat(64)}`;

/**
 * Tar whose index points at DIGEST_B as the manifest, with the manifest
 * blob present carrying the given config digest. The manifest digest in
 * the index deliberately differs from any registry digest used in tests:
 * local-vs-registry identity is the CONFIG digest, not the manifest
 * digest (OCI vs Docker media-type serialization, DF-019 E2E).
 */
function ociTarWithConfig(configDigest) {
  return makeTar([
    {
      name: 'index.json',
      content: JSON.stringify({
        schemaVersion: 2,
        mediaType: 'application/vnd.oci.image.index.v1+json',
        manifests: [{ mediaType: 'application/vnd.oci.image.manifest.v1+json', digest: DIGEST_B, size: 123 }],
      }),
    },
    {
      name: `blobs/sha256/${DIGEST_B.slice('sha256:'.length)}`,
      content: JSON.stringify({
        schemaVersion: 2,
        mediaType: 'application/vnd.oci.image.manifest.v1+json',
        config: { mediaType: 'application/vnd.oci.image.config.v1+json', digest: configDigest, size: 10 },
        layers: [],
      }),
    },
  ]);
}

function ociTarWithDigest(digest) {
  return makeTar([
    {
      name: 'index.json',
      content: JSON.stringify({
        schemaVersion: 2,
        mediaType: 'application/vnd.oci.image.index.v1+json',
        manifests: [{ mediaType: 'application/vnd.oci.image.manifest.v1+json', digest, size: 123 }],
      }),
    },
    { name: 'blobs/sha256/abc', content: '{}' },
  ]);
}

async function withWorkspace(fn) {
  const root = await fs.mkdtemp(path.join(os.tmpdir(), 'df-push-test-'));
  try {
    await fs.writeFile(path.join(root, 'Dockerfile'), 'FROM scratch\n');
    return await fn(root);
  } finally {
    await fs.rm(root, { recursive: true, force: true });
  }
}

function fakeFetch({ status = 200, digestHeader = DIGEST_A, body = '{}' } = {}) {
  const calls = [];
  const fetchImpl = async (url, init) => {
    calls.push({ url, init });
    const bytes = new TextEncoder().encode(body);
    return {
      status,
      ok: status >= 200 && status < 300,
      headers: {
        get: (name) => (name.toLowerCase() === 'docker-content-digest' ? digestHeader : null),
      },
      arrayBuffer: async () => bytes.buffer.slice(bytes.byteOffset, bytes.byteOffset + bytes.byteLength),
      text: async () => body,
    };
  };
  fetchImpl.calls = calls;
  return fetchImpl;
}

function okRun(calls, overrides = {}) {
  return async (options) => {
    calls.push(options);
    return {
      exitCode: 0, signal: null, stdout: '', stderr: '', timedOut: false, aborted: false,
      ...overrides,
    };
  };
}

function expectPushError(code, retriable) {
  return (error) => {
    assert.ok(error instanceof PushError, `expected PushError, got ${error?.name}: ${error?.message}`);
    assert.equal(error.code, code);
    assert.equal(error.step, 'push');
    if (retriable !== undefined) assert.equal(error.retriable, retriable);
    assert.ok(!error.message.includes(PASSWORD));
    assert.ok(!error.message.includes(BASIC_AUTH));
    return true;
  };
}

test('resolveImageReference validates repository/tag and fails closed on registry mismatch', () => {
  const ref = makeImageRef();
  assert.deepEqual(ref, {
    host: HOST,
    pushHost: HOST,
    repository: 'acme/api',
    tag: 'df-test-1',
    taggedReference: `${HOST}/acme/api:df-test-1`,
  });

  // Push alias: canonical host stays for reporting/read-back, the
  // tagged push reference uses REGISTRY_PUSH_HOST (loopback alias).
  const aliased = resolveImageReference({
    image: { registry: HOST, repository: 'acme/api', tag: 'df-test-1' },
    config: { registryHost: HOST, registryPushHost: 'localhost:5000' },
  });
  assert.equal(aliased.host, HOST);
  assert.equal(aliased.pushHost, 'localhost:5000');
  assert.equal(aliased.taggedReference, 'localhost:5000/acme/api:df-test-1');

  // Registry mismatch -> non-retriable PUSH_FAILED (config mismatch).
  assert.throws(
    () => makeImageRef({ registry: 'other.example.com:5000' }),
    expectPushError('PUSH_FAILED', false),
  );
  // Uppercase / separator / @ / : / whitespace repositories.
  for (const repository of ['Acme/api', 'acme/API', '-acme/api', 'acme/api-', '/acme/api', 'acme/api/', 'acme//api', 'acme@api', 'acme:api', 'ac me/api', '']) {
    assert.throws(() => makeImageRef({ repository }), expectPushError('PUSH_FAILED', false), repository);
  }
  for (const tag of ['', '-bad', '.bad', 'bad tag', 'x'.repeat(129)]) {
    assert.throws(() => makeImageRef({ tag }), expectPushError('PUSH_FAILED', false), tag);
  }
  // Missing configured registry host fails closed too.
  assert.throws(
    () => resolveImageReference({ image: { registry: HOST, repository: 'a/b', tag: 't1' }, config: {} }),
    expectPushError('PUSH_FAILED', false),
  );
});

test('pushImage success: buildctl push args, docker config used then removed, digest read back, tar manifest matched', async () => {
  await withWorkspace(async (workspace) => {
    await fs.writeFile(path.join(workspace, 'image.oci.tar'), ociTarWithConfig(CONFIG_A));
    const calls = [];
    let capturedConfig = null;
    let capturedDir = null;
    const outputs = [];
    const run = async (options) => {
      calls.push(options);
      // Probe the docker config while the push is "running".
      const dir = options.env.DOCKER_CONFIG;
      assert.ok(dir, 'DOCKER_CONFIG must be passed via env');
      capturedDir = dir;
      capturedConfig = JSON.parse(await fs.readFile(path.join(dir, 'config.json'), 'utf8'));
      options.onOutput?.('stderr', `pushing with ${PASSWORD} and ${BASIC_AUTH}\n`);
      return { exitCode: 0, signal: null, stdout: '', stderr: '', timedOut: false, aborted: false };
    };
    // Registry manifest carries the SAME config digest as the tar's
    // manifest blob but a different manifest digest (DIGEST_A vs the
    // tar index's DIGEST_B) — success proves config-digest comparison.
    const fetchImpl = fakeFetch({
      digestHeader: DIGEST_A,
      body: JSON.stringify({ schemaVersion: 2, config: { digest: CONFIG_A }, layers: [] }),
    });

    const result = await pushImage({
      workspace,
      spec: makeSpec({ target: 'runtime', buildArgs: { ZED: 'last', ALPHA: 'first' } }),
      imageRef: makeImageRef(),
      config: makeConfig(),
      run,
      fetchImpl,
      sleep: async () => { throw new Error('sleep must not be called on success'); },
      onOutput: (stream, chunk) => outputs.push({ stream, chunk }),
    });

    assert.equal(result.imageDigest, DIGEST_A);
    assert.equal(result.imageUri, `${HOST}/acme/api@${DIGEST_A}`);
    assert.equal(result.manifestSha256, DIGEST_A);
    assert.equal(typeof result.durationMs, 'number');

    assert.equal(calls.length, 1);
    const call = calls[0];
    assert.equal(call.file, 'buildctl');
    assert.deepEqual(call.args.slice(0, 3), ['--addr', 'unix:///run/buildkit/buildkitd.sock', 'build']);
    assert.ok(call.args.includes(`type=image,name=${HOST}/acme/api:df-test-1,push=true`));
    assert.ok(call.args.includes('target=runtime'));
    const buildArgOpts = call.args.filter((arg) => arg.startsWith('build-arg:'));
    assert.deepEqual(buildArgOpts, ['build-arg:ALPHA=first', 'build-arg:ZED=last']);
    assert.equal(call.cwd, path.resolve(workspace));
    assert.equal(call.timeoutMs, 600000);
    // No credential in argv; docker config carried the basic auth instead.
    const argvText = call.args.join(' ');
    assert.ok(!argvText.includes(PASSWORD));
    assert.ok(!argvText.includes(BASIC_AUTH));
    // DOCKER_CONFIG is an mkdtemp dir OUTSIDE the workspace/context — a
    // context of `.` (workspace root) can never contain the credentials.
    const dockerConfigDir = call.env.DOCKER_CONFIG;
    assert.equal(dockerConfigDir, capturedDir);
    const resolvedWorkspace = path.resolve(workspace);
    assert.ok(dockerConfigDir !== resolvedWorkspace);
    assert.ok(!dockerConfigDir.startsWith(resolvedWorkspace + path.sep), 'DOCKER_CONFIG must not be under the workspace');
    assert.ok(path.basename(dockerConfigDir).startsWith('deployflow-docker-config-'));
    assert.deepEqual(capturedConfig, { auths: { [HOST]: { auth: BASIC_AUTH } } });
    // Docker config directory removed afterwards (every path).
    await assert.rejects(fs.stat(dockerConfigDir), /ENOENT/);
    // onOutput passthrough is redacted.
    assert.equal(outputs.length, 1);
    assert.ok(!outputs[0].chunk.includes(PASSWORD));
    assert.ok(!outputs[0].chunk.includes(BASIC_AUTH));

    // Read-back request shape.
    assert.equal(fetchImpl.calls.length, 1);
    assert.equal(fetchImpl.calls[0].url, `http://${HOST}/v2/acme/api/manifests/df-test-1`);
    assert.equal(fetchImpl.calls[0].init.method, 'GET');
    assert.match(fetchImpl.calls[0].init.headers.Accept, /oci\.image\.manifest\.v1\+json/);
    assert.match(fetchImpl.calls[0].init.headers.Accept, /docker\.distribution\.manifest\.v2\+json/);
    assert.match(fetchImpl.calls[0].init.headers.Accept, /docker\.distribution\.manifest\.list\.v2\+json/);
    assert.match(fetchImpl.calls[0].init.headers.Accept, /oci\.image\.index\.v1\+json/);
    assert.ok(fetchImpl.calls[0].init.signal, 'read-back fetch carries a timeout-combined signal');
    assert.equal(fetchImpl.calls[0].init.headers.Authorization, `Basic ${BASIC_AUTH}`);
  });
});

test('pushImage without registry credentials passes no DOCKER_CONFIG and no Authorization header', async () => {
  await withWorkspace(async (workspace) => {
    const calls = [];
    const fetchImpl = fakeFetch({});
    const result = await pushImage({
      workspace,
      spec: makeSpec(),
      imageRef: makeImageRef({}, makeConfig({ registryUsername: null, registryPassword: null })),
      config: makeConfig({ registryUsername: null, registryPassword: null }),
      run: okRun(calls),
      fetchImpl,
      sleep: async () => {},
    });
    assert.equal(result.imageDigest, DIGEST_A);
    assert.equal(result.manifestSha256, DIGEST_A);
    assert.equal(calls[0].env.DOCKER_CONFIG, undefined);
    assert.equal(fetchImpl.calls[0].init.headers.Authorization, undefined);
  });
});

test('pushImage digest falls back to sha256 of the manifest body when no digest header', async () => {
  await withWorkspace(async (workspace) => {
    const body = JSON.stringify({ schemaVersion: 2, manifests: [] });
    const expected = `sha256:${createHash('sha256').update(body, 'utf8').digest('hex')}`;
    await fs.writeFile(path.join(workspace, 'image.oci.tar'), ociTarWithDigest(expected));
    const result = await pushImage({
      workspace,
      spec: makeSpec(),
      imageRef: makeImageRef(),
      config: makeConfig(),
      run: okRun([]),
      fetchImpl: fakeFetch({ digestHeader: null, body }),
      sleep: async () => {},
    });
    assert.equal(result.imageDigest, expected);
    assert.equal(result.manifestSha256, expected);
  });
});

test('pushImage tar config digest mismatch vs registry -> DIGEST_MISMATCH, exactly one attempt', async () => {
  await withWorkspace(async (workspace) => {
    await fs.writeFile(path.join(workspace, 'image.oci.tar'), ociTarWithConfig(CONFIG_B));
    const calls = [];
    await assert.rejects(
      () => pushImage({
        workspace,
        spec: makeSpec(),
        imageRef: makeImageRef(),
        config: makeConfig(),
        run: okRun(calls),
        fetchImpl: fakeFetch({
          digestHeader: DIGEST_A,
          body: JSON.stringify({ schemaVersion: 2, config: { digest: CONFIG_A }, layers: [] }),
        }),
        sleep: async () => { throw new Error('no retry expected'); },
        retries: 3,
      }),
      expectPushError('DIGEST_MISMATCH', false),
    );
    assert.equal(calls.length, 1);
    // Docker config (outside the workspace) removed after failure too.
    await assert.rejects(fs.stat(calls[0].env.DOCKER_CONFIG), /ENOENT/);
  });
});

test('pushImage retries unavailable failures with backoff then succeeds (attempts = 3, delays captured)', async () => {
  await withWorkspace(async (workspace) => {
    const calls = [];
    const sleeps = [];
    let attempt = 0;
    const run = async (options) => {
      calls.push(options);
      attempt += 1;
      if (attempt < 3) {
        return {
          exitCode: 1, signal: null, stdout: '',
          stderr: 'dial tcp: connect: connection refused (ECONNREFUSED)',
          timedOut: false, aborted: false,
        };
      }
      return { exitCode: 0, signal: null, stdout: '', stderr: '', timedOut: false, aborted: false };
    };
    const result = await pushImage({
      workspace,
      spec: makeSpec(),
      imageRef: makeImageRef(),
      config: makeConfig(),
      run,
      fetchImpl: fakeFetch({}),
      sleep: async (ms) => { sleeps.push(ms); },
      retries: 3,
    });
    assert.equal(result.imageDigest, DIGEST_A);
    assert.equal(calls.length, 3);
    assert.deepEqual(sleeps, [5000, 15000]);
  });
});

test('pushImage exhausts retries: total attempts = 1 + retries, last PushError rethrown', async () => {
  await withWorkspace(async (workspace) => {
    const calls = [];
    const sleeps = [];
    const run = async (options) => {
      calls.push(options);
      return { exitCode: 1, signal: null, stdout: '', stderr: 'something broke', timedOut: false, aborted: false };
    };
    await assert.rejects(
      () => pushImage({
        workspace,
        spec: makeSpec(),
        imageRef: makeImageRef(),
        config: makeConfig(),
        run,
        fetchImpl: fakeFetch({}),
        sleep: async (ms) => { sleeps.push(ms); },
        retries: 2,
      }),
      expectPushError('PUSH_FAILED', true),
    );
    assert.equal(calls.length, 3);
    assert.deepEqual(sleeps, [5000, 15000]);
  });
});

test('pushImage auth failure output -> REGISTRY_AUTH_FAILED, exactly 1 attempt, no sleep', async () => {
  await withWorkspace(async (workspace) => {
    const calls = [];
    let slept = false;
    const run = async (options) => {
      calls.push(options);
      return {
        exitCode: 1, signal: null, stdout: '',
        stderr: `denied: requested access to the resource is denied (401 unauthorized) for ${PASSWORD}`,
        timedOut: false, aborted: false,
      };
    };
    await assert.rejects(
      () => pushImage({
        workspace,
        spec: makeSpec(),
        imageRef: makeImageRef(),
        config: makeConfig(),
        run,
        fetchImpl: fakeFetch({}),
        sleep: async () => { slept = true; },
        retries: 3,
      }),
      expectPushError('REGISTRY_AUTH_FAILED', false),
    );
    assert.equal(calls.length, 1);
    assert.equal(slept, false);
  });
});

test('pushImage timeout (retries: 0) -> retriable PUSH_FAILED with a single attempt', async () => {
  await withWorkspace(async (workspace) => {
    const calls = [];
    const run = async (options) => {
      calls.push(options);
      return { exitCode: null, signal: 'SIGTERM', stdout: '', stderr: '', timedOut: true, aborted: false };
    };
    await assert.rejects(
      () => pushImage({
        workspace,
        spec: makeSpec(),
        imageRef: makeImageRef(),
        config: makeConfig(),
        run,
        fetchImpl: fakeFetch({}),
        sleep: async () => { throw new Error('no retry expected'); },
        retries: 0,
      }),
      expectPushError('PUSH_FAILED', true),
    );
    assert.equal(calls.length, 1);
    await assert.rejects(fs.stat(calls[0].env.DOCKER_CONFIG), /ENOENT/);
  });
});

test('pushImage spawn failure -> retriable PUSH_FAILED', async () => {
  await withWorkspace(async (workspace) => {
    const run = async () => {
      const error = new Error('spawn buildctl ENOENT');
      error.code = 'ENOENT';
      throw error;
    };
    await assert.rejects(
      () => pushImage({
        workspace,
        spec: makeSpec(),
        imageRef: makeImageRef(),
        config: makeConfig(),
        run,
        fetchImpl: fakeFetch({}),
        sleep: async () => {},
        retries: 0,
      }),
      expectPushError('PUSH_FAILED', true),
    );
  });
});

test('pushImage read-back 404 -> DIGEST_MISMATCH no retry; 401 -> REGISTRY_AUTH_FAILED no retry; 503 retries whole attempt', async () => {
  await withWorkspace(async (workspace) => {
    // 404: pushed but not readable.
    let calls = [];
    await assert.rejects(
      () => pushImage({
        workspace, spec: makeSpec(), imageRef: makeImageRef(), config: makeConfig(),
        run: okRun(calls), fetchImpl: fakeFetch({ status: 404, digestHeader: null }),
        sleep: async () => { throw new Error('no retry expected'); }, retries: 3,
      }),
      expectPushError('DIGEST_MISMATCH', false),
    );
    assert.equal(calls.length, 1);

    // 401 on read-back.
    calls = [];
    await assert.rejects(
      () => pushImage({
        workspace, spec: makeSpec(), imageRef: makeImageRef(), config: makeConfig(),
        run: okRun(calls), fetchImpl: fakeFetch({ status: 401, digestHeader: null }),
        sleep: async () => { throw new Error('no retry expected'); }, retries: 3,
      }),
      expectPushError('REGISTRY_AUTH_FAILED', false),
    );
    assert.equal(calls.length, 1);

    // 503 on read-back: retriable, whole push attempt repeated.
    calls = [];
    const sleeps = [];
    let fetchCount = 0;
    const flakyFetch = async (url, init) => {
      fetchCount += 1;
      if (fetchCount === 1) return fakeFetch({ status: 503, digestHeader: null })(url, init);
      return fakeFetch({})(url, init);
    };
    const result = await pushImage({
      workspace, spec: makeSpec(), imageRef: makeImageRef(), config: makeConfig(),
      run: okRun(calls), fetchImpl: flakyFetch,
      sleep: async (ms) => { sleeps.push(ms); }, retries: 2,
    });
    assert.equal(result.imageDigest, DIGEST_A);
    assert.equal(calls.length, 2);
    assert.deepEqual(sleeps, [5000]);
  });
});

test('pushImage cancel during push -> CancelledError pinned to push step', async () => {
  await withWorkspace(async (workspace) => {
    const controller = new AbortController();
    let capturedDir = null;
    const run = async (options) => {
      capturedDir = options.env.DOCKER_CONFIG;
      controller.abort();
      return { exitCode: null, signal: 'SIGTERM', stdout: '', stderr: '', timedOut: false, aborted: true };
    };
    await assert.rejects(
      () => pushImage({
        workspace, spec: makeSpec(), imageRef: makeImageRef(), config: makeConfig(),
        run, fetchImpl: fakeFetch({}), sleep: async () => {}, signal: controller.signal,
      }),
      (error) => {
        assert.ok(error instanceof CancelledError, `expected CancelledError, got ${error?.name}`);
        assert.equal(error.code, 'CANCELLED');
        assert.equal(error.step, 'push');
        return true;
      },
    );
    assert.ok(capturedDir);
    await assert.rejects(fs.stat(capturedDir), /ENOENT/);
  });
});

test('tar reader: synthetic index.json digest extracted; garbage tar -> null', async () => {
  assert.equal(parseOciTarIndexDigest(ociTarWithDigest(DIGEST_B)), DIGEST_B);
  assert.equal(
    parseOciTarIndexDigest(makeTar([{ name: './index.json', content: JSON.stringify({ manifests: [{ digest: DIGEST_A }] }) }])),
    DIGEST_A,
  );
  assert.equal(parseOciTarIndexDigest(Buffer.from('not a tar at all')), null);
  assert.equal(parseOciTarIndexDigest(Buffer.alloc(0)), null);
  assert.equal(parseOciTarIndexDigest(makeTar([{ name: 'other.json', content: '{}' }])), null);

  await withWorkspace(async (workspace) => {
    const tarPath = path.join(workspace, 'image.oci.tar');
    await fs.writeFile(tarPath, 'garbage-not-a-tar');
    assert.equal(await readLocalManifestDigest(tarPath), null);
    assert.equal(await readLocalManifestDigest(path.join(workspace, 'missing.tar')), null);
    await fs.writeFile(tarPath, ociTarWithDigest(DIGEST_A));
    assert.equal(await readLocalManifestDigest(tarPath), DIGEST_A);
    // Truncated tar (header present, entry data cut short) -> null.
    await fs.writeFile(tarPath, ociTarWithDigest(DIGEST_A).subarray(0, 512 + 10));
    assert.equal(await readLocalManifestDigest(tarPath), null);
    // Index entry larger than the 1 MiB cap -> null (fd reader never reads it whole).
    const oversizedIndex = JSON.stringify({
      manifests: [{ digest: DIGEST_A }],
      pad: 'x'.repeat(1024 * 1024),
    });
    await fs.writeFile(tarPath, makeTar([{ name: 'index.json', content: oversizedIndex }]));
    assert.equal(await readLocalManifestDigest(tarPath), null);
    assert.equal(parseOciTarIndexDigest(makeTar([{ name: 'index.json', content: oversizedIndex }])), null);
  });
});

test('pushImage ignores a pre-planted <workspace>/.df-docker-config (credentials live in mkdtemp outside workspace)', async () => {
  await withWorkspace(async (workspace) => {
    const plantedDir = path.join(workspace, '.df-docker-config');
    await fs.mkdir(plantedDir, { recursive: true });
    const plantedContent = JSON.stringify({ auths: { [HOST]: { auth: 'planted-creds' } } });
    await fs.writeFile(path.join(plantedDir, 'config.json'), plantedContent);

    const calls = [];
    let capturedConfig = null;
    const run = async (options) => {
      calls.push(options);
      capturedConfig = JSON.parse(
        await fs.readFile(path.join(options.env.DOCKER_CONFIG, 'config.json'), 'utf8'),
      );
      return { exitCode: 0, signal: null, stdout: '', stderr: '', timedOut: false, aborted: false };
    };

    const result = await pushImage({
      workspace, spec: makeSpec(), imageRef: makeImageRef(), config: makeConfig(),
      run, fetchImpl: fakeFetch({}), sleep: async () => {},
    });

    assert.equal(result.imageDigest, DIGEST_A);
    const dockerConfigDir = calls[0].env.DOCKER_CONFIG;
    assert.notEqual(path.resolve(dockerConfigDir), path.resolve(plantedDir));
    assert.ok(!path.resolve(dockerConfigDir).startsWith(path.resolve(workspace) + path.sep));
    assert.ok(path.basename(dockerConfigDir).startsWith('deployflow-docker-config-'));
    // The config actually used carries OUR credentials, not the planted ones.
    assert.deepEqual(capturedConfig, { auths: { [HOST]: { auth: BASIC_AUTH } } });
    // Planted files untouched (and would be `COPY . .`-visible, hence never used).
    assert.equal(await fs.readFile(path.join(plantedDir, 'config.json'), 'utf8'), plantedContent);
    // Our mkdtemp dir removed afterwards.
    await assert.rejects(fs.stat(dockerConfigDir), /ENOENT/);
  });
});

test('read-back Bearer challenge (GHCR-style): token exchange then manifest retry with Bearer, not Basic', async () => {
  await withWorkspace(async (workspace) => {
    const calls = [];
    const headerMap = (entries) => ({
      get: (name) => {
        const found = entries[name.toLowerCase()];
        return found === undefined ? null : found;
      },
    });
    const fetchImpl = async (url, init) => {
      calls.push({ url, init });
      if (url.startsWith('https://auth.example.test/token')) {
        const body = JSON.stringify({ token: 'bearer-token-xyz' });
        const bytes = new TextEncoder().encode(body);
        return {
          status: 200,
          ok: true,
          headers: headerMap({ 'content-type': 'application/json' }),
          arrayBuffer: async () => bytes.buffer.slice(bytes.byteOffset, bytes.byteOffset + bytes.byteLength),
          text: async () => body,
        };
      }
      const isRetry = calls.filter((c) => c.url.includes('/v2/')).length > 1;
      if (!isRetry) {
        return {
          status: 401,
          ok: false,
          headers: headerMap({
            'www-authenticate': 'Bearer realm="https://auth.example.test/token",service="registry.example.test",scope="repository:acme/api:pull"',
          }),
        };
      }
      return {
        status: 200,
        ok: true,
        headers: headerMap({ 'docker-content-digest': DIGEST_A }),
      };
    };

    const result = await pushImage({
      workspace, spec: makeSpec(), imageRef: makeImageRef(), config: makeConfig(),
      run: okRun([]), fetchImpl, sleep: async () => {},
    });

    assert.equal(result.imageDigest, DIGEST_A);
    assert.equal(calls.length, 3);
    // 1. Manifest with Basic -> 401 challenge.
    assert.match(calls[0].url, /\/v2\/acme\/api\/manifests\/df-test-1$/);
    assert.equal(calls[0].init.headers.Authorization, `Basic ${BASIC_AUTH}`);
    // 2. Token endpoint: service/scope URL-encoded, Basic creds presented.
    const tokenUrl = new URL(calls[1].url);
    assert.equal(tokenUrl.origin + tokenUrl.pathname, 'https://auth.example.test/token');
    assert.equal(tokenUrl.searchParams.get('service'), 'registry.example.test');
    assert.equal(tokenUrl.searchParams.get('scope'), 'repository:acme/api:pull');
    assert.equal(calls[1].init.headers.Authorization, `Basic ${BASIC_AUTH}`);
    assert.ok(calls[1].init.signal, 'token fetch carries the read-back timeout signal');
    // 3. Manifest retry: Bearer instead of Basic.
    assert.equal(calls[2].init.headers.Authorization, 'Bearer bearer-token-xyz');
    assert.ok(!String(calls[2].init.headers.Authorization).startsWith('Basic'));
    assert.match(calls[2].init.headers.Accept, /manifest\.list\.v2\+json/);
  });
});

test('read-back Bearer challenge with cleartext realm on https registry -> REGISTRY_AUTH_FAILED, token endpoint never called', async () => {
  await withWorkspace(async (workspace) => {
    const calls = [];
    const headerMap = (entries) => ({
      get: (name) => {
        const found = entries[name.toLowerCase()];
        return found === undefined ? null : found;
      },
    });
    const fetchImpl = async (url, init) => {
      calls.push({ url, init });
      return {
        status: 401,
        ok: false,
        headers: headerMap({
          'www-authenticate': 'Bearer realm="http://auth.example.test/token",service="registry.example.test",scope="repository:acme/api:pull"',
        }),
      };
    };

    await assert.rejects(
      pushImage({
        workspace, spec: makeSpec(), imageRef: makeImageRef(), config: makeConfig({ registryScheme: 'https' }),
        run: okRun([]), fetchImpl, sleep: async () => {}, retries: 3,
      }),
      (error) => error && error.code === 'REGISTRY_AUTH_FAILED' && error.retriable === false,
    );
    assert.equal(calls.length, 1, 'credentials must never be sent to a cleartext realm');
  });
});

test('read-back stalled fetch honors the timeout -> REGISTRY_UNAVAILABLE (retriable)', async () => {
  await withWorkspace(async (workspace) => {
    let sawSignal = false;
    const fetchImpl = async (_url, init) => new Promise((_resolve, reject) => {
      sawSignal = Boolean(init.signal);
      init.signal.addEventListener('abort', () => {
        const error = new Error('aborted');
        error.name = 'AbortError';
        reject(error);
      }, { once: true });
    });
    await assert.rejects(
      () => pushImage({
        workspace, spec: makeSpec(), imageRef: makeImageRef(), config: makeConfig(),
        run: okRun([]), fetchImpl, sleep: async () => {},
        retries: 0, readbackTimeoutMs: 10,
      }),
      expectPushError('REGISTRY_UNAVAILABLE', true),
    );
    assert.ok(sawSignal, 'fetch must receive a combined timeout signal');
  });
});

test('read-back oversized manifest body (streamed) -> REGISTRY_UNAVAILABLE, arrayBuffer never used', async () => {
  await withWorkspace(async (workspace) => {
    const fetchImpl = async () => ({
      status: 200,
      ok: true,
      headers: { get: () => null },
      body: {
        getReader: () => {
          let sent = false;
          return {
            read: async () => {
              if (sent) return { done: true, value: undefined };
              sent = true;
              return { done: false, value: new Uint8Array(1024 * 1024 + 1) };
            },
            cancel: async () => {},
          };
        },
      },
      arrayBuffer: async () => { throw new Error('must stream via getReader, not arrayBuffer'); },
      text: async () => { throw new Error('must stream via getReader, not text'); },
    });
    await assert.rejects(
      () => pushImage({
        workspace, spec: makeSpec(), imageRef: makeImageRef(), config: makeConfig(),
        run: okRun([]), fetchImpl, sleep: async () => {}, retries: 0,
      }),
      expectPushError('REGISTRY_UNAVAILABLE', true),
    );
  });
});

test('push failure classification: near-miss substrings do not misclassify', async () => {
  await withWorkspace(async (workspace) => {
    const cases = [
      { stderr: 'failed after 0.403s (1500ms)', code: 'PUSH_FAILED', retriable: true },
      { stderr: 'authentication failed for the registry', code: 'REGISTRY_AUTH_FAILED', retriable: false },
      { stderr: '503 Service Unavailable', code: 'REGISTRY_UNAVAILABLE', retriable: true },
    ];
    for (const { stderr, code, retriable } of cases) {
      const run = async () => ({
        exitCode: 1, signal: null, stdout: '', stderr, timedOut: false, aborted: false,
      });
      await assert.rejects(
        () => pushImage({
          workspace, spec: makeSpec(), imageRef: makeImageRef(), config: makeConfig(),
          run, fetchImpl: fakeFetch({}), sleep: async () => {}, retries: 0,
        }),
        expectPushError(code, retriable),
        stderr,
      );
    }
  });
});

test('pushAndComplete: push running -> succeeded -> complete payload shape', async () => {
  await withWorkspace(async (workspace) => {
    await fs.writeFile(path.join(workspace, 'image.oci.tar'), ociTarWithDigest(DIGEST_A));
    const events = [];
    const job = {
      job_id: '0192f100-0001-4001-8001-000000000001',
      lease_token: 'lease-token-1',
      image: { registry: HOST, repository: 'acme/api', tag: 'df-test-1' },
    };
    const client = {
      completeJob: async (jobId, payload) => { events.push({ type: 'complete', jobId, payload }); },
    };
    const reportStep = async (step, status, options = {}) => {
      events.push({ type: 'step', step, status, metadata: options.metadata ?? {} });
    };

    const result = await pushAndComplete({
      job,
      client,
      workspace,
      spec: makeSpec(),
      config: makeConfig(),
      run: okRun([]),
      fetchImpl: fakeFetch({}),
      sleep: async () => {},
      reportStep,
    });

    assert.equal(result.status, 'completed');
    assert.equal(result.image_digest, DIGEST_A);
    assert.deepEqual(events.map((e) => e.type), ['step', 'step', 'complete']);
    assert.deepEqual([events[0].step, events[0].status], ['push', 'running']);
    assert.deepEqual([events[1].step, events[1].status], ['push', 'succeeded']);
    assert.equal(events[1].metadata.image_digest, DIGEST_A);
    assert.equal(typeof events[1].metadata.duration_ms, 'number');
    assert.deepEqual(events[2].payload, {
      lease_token: 'lease-token-1',
      image_uri: `${HOST}/acme/api@${DIGEST_A}`,
      image_digest: DIGEST_A,
      manifest_sha256: DIGEST_A,
      steps: [
        { name: 'clone', status: 'succeeded' },
        { name: 'build', status: 'succeeded' },
        { name: 'push', status: 'succeeded' },
      ],
    });
  });
});

test('pushAndComplete: flushLogs runs before push succeeded/complete and its failure never masks the outcome', async () => {
  for (const flushThrows of [false, true]) {
    await withWorkspace(async (workspace) => {
      await fs.writeFile(path.join(workspace, 'image.oci.tar'), ociTarWithDigest(DIGEST_A));
      const events = [];
      const job = {
        job_id: '0192f100-0001-4001-8001-000000000001',
        lease_token: 'lease-token-1',
        image: { registry: HOST, repository: 'acme/api', tag: 'df-test-1' },
      };
      const client = {
        completeJob: async () => { events.push('complete'); },
      };
      const reportStep = async (step, status) => { events.push(`step:${step}:${status}`); };

      const result = await pushAndComplete({
        job,
        client,
        workspace,
        spec: makeSpec(),
        config: makeConfig(),
        run: okRun([]),
        fetchImpl: fakeFetch({}),
        sleep: async () => {},
        reportStep,
        flushLogs: async () => {
          events.push('flushLogs');
          if (flushThrows) throw new Error('log upload exploded');
        },
      });

      assert.equal(result.status, 'completed');
      assert.deepEqual(events, [
        'step:push:running',
        'flushLogs',
        'step:push:succeeded',
        'complete',
      ]);
    });
  }
});

// ----- runner integration (real push.js flow with injected run/fetch) -----

const RUNNER_TOKEN = 'ghs_0123456789abcdef0123456789abcdef0123';

function makeRunnerJob(overrides = {}) {
  return {
    job_id: '0192f100-0001-4001-8001-000000000001',
    job_type: 'build',
    contract_version: 1,
    lease_token: '0192f1aa-0008-4008-8008-000000000008',
    attempt: 1,
    max_attempts: 3,
    source: {
      provider: 'github',
      installation_id: 12345678,
      repository: 'acme/api',
      commit_sha: '0123456789abcdef0123456789abcdef01234567',
      ref: 'refs/heads/main',
    },
    build: {
      dockerfile_path: 'Dockerfile',
      context: '.',
      target: null,
      platforms: ['linux/amd64'],
      build_args: { NODE_ENV: 'production' },
      cache: { enabled: true, scope: 'app-0192e000' },
    },
    image: { registry: HOST, repository: 'acme/api', tag: 'df-test-1' },
    limits: { cpu: 2, memory_mb: 2048, disk_mb: 10240, timeout_seconds: 1200 },
    ...overrides,
  };
}

function makeRunnerClient(overrides = {}) {
  const calls = { start: [], step: [], heartbeat: [], fail: [], complete: [], order: [] };
  return {
    calls,
    async startJob(jobId, leaseToken) {
      calls.start.push({ jobId, leaseToken });
      calls.order.push('start');
      return overrides.start ? overrides.start(jobId, leaseToken) : null;
    },
    async reportStep(jobId, payload) {
      calls.step.push({ jobId, payload });
      calls.order.push(`step:${payload.step}:${payload.status}`);
      return overrides.step ? overrides.step(payload, jobId) : null;
    },
    async heartbeatJob() { return { lease_expires_at: 'x', cancel_requested: false }; },
    async failJob(jobId, payload) {
      calls.fail.push({ jobId, payload });
      calls.order.push(`fail:${payload.step}:${payload.code}`);
      return null;
    },
    async completeJob(jobId, payload) {
      calls.complete.push({ jobId, payload });
      calls.order.push('complete');
      return overrides.complete ? overrides.complete(payload, jobId) : null;
    },
  };
}

function fakeTimers() {
  const timers = new Map();
  let nextId = 1;
  return {
    setInterval: (callback, ms) => { const id = nextId++; timers.set(id, { callback, ms }); return id; },
    clearInterval: (id) => { timers.delete(id); },
  };
}

function runnerDeps(overrides = {}) {
  return {
    tokenProvider: { getInstallationToken: async () => RUNNER_TOKEN },
    log: { debug() {}, info() {}, warn() {}, error() {}, child() { return this; } },
    createWorkspace: async (root) => {
      const ws = path.join(root, 'job-ws');
      await fs.mkdir(ws, { recursive: true });
      await fs.writeFile(path.join(ws, 'Dockerfile'), 'FROM scratch\n');
      return { path: ws, cleanup: () => fs.rm(ws, { recursive: true, force: true }) };
    },
    cloneAtCommit: async ({ source, workspace }) => ({
      commitSha: source.commit_sha, repository: source.repository, workspace,
    }),
    buildImage: async ({ workspace }) => {
      const outputPath = path.join(workspace, 'image.oci.tar');
      await fs.writeFile(outputPath, ociTarWithDigest(DIGEST_A));
      return { outputPath, durationMs: 5 };
    },
    ...fakeTimers(),
    ...overrides,
  };
}

async function withRunnerWorkspace(fn) {
  const root = await fs.mkdtemp(path.join(os.tmpdir(), 'df-push-runner-'));
  const config = {
    workspaceRoot: root,
    heartbeatIntervalMs: 30000,
    buildkitHost: 'unix:///run/buildkit/buildkitd.sock',
    workerSecret: 'dfw_worker_secret_value',
    registryHost: HOST,
    registryScheme: 'http',
    registryUsername: USERNAME,
    registryPassword: PASSWORD,
    registryPushTimeoutMs: 600000,
    registryPushRetries: 3,
  };
  try {
    return await fn({ root, config });
  } finally {
    await fs.rm(root, { recursive: true, force: true });
  }
}

test('runner integration: default push flow completes the job with digest payload', async () => {
  await withRunnerWorkspace(async ({ config }) => {
    const job = makeRunnerJob();
    const client = makeRunnerClient();
    const runCalls = [];
    const fetchImpl = fakeFetch({ digestHeader: DIGEST_A });

    const outcome = await runJob({
      job,
      client,
      config,
      deps: runnerDeps({
        run: okRun(runCalls),
        fetchImpl,
        sleep: async () => {},
      }),
    });

    assert.equal(outcome.status, 'completed');
    assert.equal(outcome.job_id, job.job_id);
    assert.equal(outcome.image_digest, DIGEST_A);
    assert.equal(client.calls.fail.length, 0);

    assert.deepEqual(client.calls.order, [
      'start',
      'step:clone:running',
      'step:clone:succeeded',
      'step:build:running',
      'step:build:succeeded',
      'step:push:running',
      'step:push:succeeded',
      'complete',
    ]);

    assert.equal(runCalls.length, 1);
    assert.ok(runCalls[0].args.includes(`type=image,name=${HOST}/acme/api:df-test-1,push=true`));
    assert.ok(!runCalls[0].args.join(' ').includes(PASSWORD));
    assert.ok(!runCalls[0].args.join(' ').includes(BASIC_AUTH));

    assert.equal(client.calls.complete.length, 1);
    assert.deepEqual(client.calls.complete[0].payload, {
      lease_token: job.lease_token,
      image_uri: `${HOST}/acme/api@${DIGEST_A}`,
      image_digest: DIGEST_A,
      manifest_sha256: DIGEST_A,
      steps: [
        { name: 'clone', status: 'succeeded' },
        { name: 'build', status: 'succeeded' },
        { name: 'push', status: 'succeeded' },
      ],
    });

    const pushSucceeded = client.calls.step.find(
      ({ payload }) => payload.step === 'push' && payload.status === 'succeeded',
    );
    assert.equal(pushSucceeded.payload.metadata.image_digest, DIGEST_A);
    assert.equal(typeof pushSucceeded.payload.metadata.duration_ms, 'number');
  });
});

test('runner integration: push auth failure -> /fail at push step, no complete', async () => {
  await withRunnerWorkspace(async ({ config }) => {
    const job = makeRunnerJob();
    const client = makeRunnerClient();
    const run = async (options) => {
      options.onOutput?.('stderr', `denied ${PASSWORD} unauthorized`);
      return {
        exitCode: 1, signal: null, stdout: '',
        stderr: `denied: 401 unauthorized (${PASSWORD})`,
        timedOut: false, aborted: false,
      };
    };

    const outcome = await runJob({
      job,
      client,
      config,
      deps: runnerDeps({ run, fetchImpl: fakeFetch({}), sleep: async () => {} }),
    });

    assert.equal(outcome.status, 'failed');
    assert.equal(outcome.failure.step, 'push');
    assert.equal(outcome.failure.code, 'REGISTRY_AUTH_FAILED');
    assert.equal(outcome.failure.retriable, false);
    assert.equal(client.calls.complete.length, 0);
    assert.equal(client.calls.fail.length, 1);
    assert.equal(client.calls.fail[0].payload.step, 'push');
    assert.equal(client.calls.fail[0].payload.code, 'REGISTRY_AUTH_FAILED');
    assert.ok(!client.calls.fail[0].payload.message.includes(PASSWORD));
    assert.ok(!client.calls.fail[0].payload.message.includes(BASIC_AUTH));

    const pushFailed = client.calls.step.find(
      ({ payload }) => payload.step === 'push' && payload.status === 'failed',
    );
    assert.ok(pushFailed);
    assert.equal(pushFailed.payload.error_code, 'REGISTRY_AUTH_FAILED');
  });
});

test('runner integration: late cancel during push is attributed to push', async () => {
  await withRunnerWorkspace(async ({ config }) => {
    const controller = new AbortController();
    const job = makeRunnerJob();
    const client = makeRunnerClient({
      step: (payload) => {
        if (payload.step === 'push' && payload.status === 'running') {
          controller.abort();
        }
        return null;
      },
    });
    let runCalled = false;

    const outcome = await runJob({
      job,
      client,
      config,
      signal: controller.signal,
      deps: runnerDeps({
        run: async () => {
          runCalled = true;
          return { exitCode: null, signal: null, stdout: '', stderr: '', timedOut: false, aborted: true };
        },
        fetchImpl: fakeFetch({}),
        sleep: async () => {},
      }),
    });

    assert.equal(outcome.status, 'cancelled');
    assert.equal(runCalled, false);
    assert.equal(client.calls.complete.length, 0);
    assert.equal(client.calls.fail.length, 1);
    assert.equal(client.calls.fail[0].payload.step, 'push');
    assert.equal(client.calls.fail[0].payload.code, 'CANCELLED');
    const pushFailed = client.calls.step.find(
      ({ payload }) => payload.step === 'push' && payload.status === 'failed',
    );
    assert.ok(pushFailed);
    assert.equal(pushFailed.payload.error_code, 'CANCELLED');
  });
});

test('runner integration: stubbed pushImage returning a digest completes the job', async () => {
  await withRunnerWorkspace(async ({ config }) => {
    const job = makeRunnerJob();
    const client = makeRunnerClient();
    let received = null;

    const outcome = await runJob({
      job,
      client,
      config,
      deps: runnerDeps({
        pushImage: async (context) => {
          received = context;
          await context.reportStep('push', 'running', { metadata: {} });
          await context.reportStep('push', 'succeeded', { metadata: { duration_ms: 1, image_digest: DIGEST_B } });
          await context.client.completeJob(context.job.job_id, {
            lease_token: context.job.lease_token,
            image_uri: `${HOST}/acme/api@${DIGEST_B}`,
            image_digest: DIGEST_B,
            steps: [
              { name: 'clone', status: 'succeeded' },
              { name: 'build', status: 'succeeded' },
              { name: 'push', status: 'succeeded' },
            ],
          });
          return { status: 'completed', image_digest: DIGEST_B };
        },
      }),
    });

    assert.equal(outcome.status, 'completed');
    assert.equal(outcome.image_digest, DIGEST_B);
    assert.ok(received);
    assert.equal(received.job.job_id, job.job_id);
    assert.equal(typeof received.reportStep, 'function');
    assert.ok(received.secrets.includes(PASSWORD), 'registry password joins runner secrets');
    assert.ok(received.secrets.includes(BASIC_AUTH), 'registry basic-auth blob joins runner secrets');
    assert.equal(client.calls.complete.length, 1);
    assert.equal(client.calls.fail.length, 0);
  });
});

test('runner requires completeJob for the default push flow', async () => {
  await withRunnerWorkspace(async ({ config }) => {
    const job = makeRunnerJob();
    const client = makeRunnerClient();
    delete client.completeJob;
    await assert.rejects(
      () => runJob({ job, client, config, deps: runnerDeps({}) }),
      (error) => error instanceof TypeError && error.message.includes('completeJob'),
    );
  });
});
