<?php

declare(strict_types=1);

use App\Infrastructure\Registry\Exceptions\ImageReferenceInvalid;
use App\Infrastructure\Registry\Exceptions\RegistryAuthFailed;
use App\Infrastructure\Registry\Exceptions\RegistryNotAllowed;
use App\Infrastructure\Registry\Exceptions\RegistryUnavailable;
use App\Infrastructure\Registry\GhcrRegistry;
use App\Infrastructure\Registry\LocalRegistry;
use App\Infrastructure\Registry\RegistryReference;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

function registryTestDigest(string $char = 'a'): string
{
    return 'sha256:'.str_repeat($char, 64);
}

it('parses a digest-pinned image URI', function (): void {
    $digest = registryTestDigest();
    $parsed = RegistryReference::parse(
        'registry.local:5000/deployflow/app@'.$digest,
        ['registry.local:5000'],
    );

    expect($parsed->host)->toBe('registry.local:5000')
        ->and($parsed->repository)->toBe('deployflow/app')
        ->and($parsed->digest)->toBe($digest)
        ->and($parsed->tag)->toBeNull()
        ->and($parsed->reference())->toBe($digest);
});

it('parses the tag form', function (): void {
    $parsed = RegistryReference::parse('ghcr.io/owner/app:v1.2.3', ['ghcr.io']);

    expect($parsed->host)->toBe('ghcr.io')
        ->and($parsed->repository)->toBe('owner/app')
        ->and($parsed->digest)->toBeNull()
        ->and($parsed->tag)->toBe('v1.2.3')
        ->and($parsed->reference())->toBe('v1.2.3');
});

it('rejects malformed references', function (string $reference): void {
    expect(fn () => RegistryReference::parse($reference, ['registry.local:5000', 'ghcr.io']))
        ->toThrow(ImageReferenceInvalid::class);
})->with([
    'empty' => [''],
    'no repository' => ['registry.local:5000@'.registryTestDigest()],
    'uppercase repository' => ['registry.local:5000/DeployFlow/app@'.registryTestDigest()],
    'short digest' => ['registry.local:5000/deployflow/app@sha256:abc123'],
    'non-hex digest' => ['registry.local:5000/deployflow/app@sha256:'.str_repeat('g', 64)],
    'missing reference' => ['registry.local:5000/deployflow/app'],
    'whitespace' => ['registry.local:5000/deployflow/app@'.registryTestDigest().' '],
]);

it('rejects hosts outside the allow-list', function (): void {
    expect(fn () => RegistryReference::parse(
        'evil.example.com/deployflow/app@'.registryTestDigest(),
        ['registry.local:5000'],
    ))->toThrow(RegistryNotAllowed::class);
});

it('derives the local registry scheme from the host', function (string $host, string $scheme): void {
    expect(LocalRegistry::schemeForHost($host))->toBe($scheme);
})->with([
    'local host with port' => ['registry.local:5000', 'http'],
    'localhost with port' => ['localhost:5000', 'http'],
    'localhost' => ['localhost', 'http'],
    'dot-local' => ['registry.local', 'http'],
    'dot-test' => ['registry.test', 'http'],
    'dot-internal' => ['registry.internal', 'http'],
    'loopback ip literal' => ['127.0.0.1:5000', 'http'],
    'private ip' => ['10.0.0.5', 'http'],
    'private ip 172' => ['172.16.0.5', 'http'],
    'private ip 192' => ['192.168.1.5', 'http'],
    'ipv6 loopback' => ['[::1]:5000', 'http'],
    'port 5000 is not http' => ['registry.example.com:5000', 'https'],
    'port 80 is not http' => ['registry.example.com:80', 'https'],
    'public ip' => ['8.8.8.8', 'https'],
    'public host' => ['registry.example.com', 'https'],
    'public host other port' => ['registry.example.com:443', 'https'],
]);

it('uses the configured scheme when set', function (string $configuredScheme, string $host, string $expectedScheme): void {
    config([
        'deployflow.registry.allowed_hosts' => [$host],
        'deployflow.registry.scheme' => $configuredScheme,
    ]);

    Http::fake(fn (Request $request) => Http::response('{}', 200, [
        'Docker-Content-Digest' => registryTestDigest('b'),
    ]));

    (new LocalRegistry)->resolveDigest($host.'/owner/app@'.registryTestDigest());

    Http::assertSent(
        fn (Request $request): bool => str_starts_with($request->url(), $expectedScheme.'://'.$host.'/v2/owner/app/manifests/'),
    );
})->with([
    'https overrides local derivation' => ['https', 'registry.local:5000', 'https'],
    'http overrides public derivation' => ['http', 'registry.example.com', 'http'],
    'invalid scheme fails safe to https' => ['ftp', 'registry.local:5000', 'https'],
]);

it('maps a local registry redirect to unavailable', function (): void {
    config(['deployflow.registry.allowed_hosts' => ['registry.local:5000']]);

    Http::fake(fn (Request $request) => Http::response('', 302, ['Location' => 'https://registry.local:5000/elsewhere']));

    expect(fn () => (new LocalRegistry)->resolveDigest('registry.local:5000/deployflow/app@'.registryTestDigest()))
        ->toThrow(RegistryUnavailable::class);
});

it('resolves a local registry digest from the Docker-Content-Digest header', function (): void {
    config(['deployflow.registry.allowed_hosts' => ['registry.local:5000']]);
    $digest = registryTestDigest('b');

    Http::fake(function (Request $request) use ($digest) {
        return Http::response('{}', 200, ['Docker-Content-Digest' => $digest]);
    });

    $resolved = (new LocalRegistry)->resolveDigest('registry.local:5000/deployflow/app@'.registryTestDigest());

    expect($resolved)->toBe($digest);

    Http::assertSent(function (Request $request): bool {
        return str_starts_with($request->url(), 'http://registry.local:5000/v2/deployflow/app/manifests/');
    });
});

it('falls back to hashing the local registry manifest body', function (): void {
    config(['deployflow.registry.allowed_hosts' => ['registry.local:5000']]);
    $body = '{"schemaVersion":2}';

    Http::fake(fn (Request $request) => Http::response($body, 200));

    $resolved = (new LocalRegistry)->resolveDigest('registry.local:5000/deployflow/app@'.registryTestDigest());

    expect($resolved)->toBe('sha256:'.hash('sha256', $body));
});

it('returns null when the local manifest does not exist', function (): void {
    config(['deployflow.registry.allowed_hosts' => ['registry.local:5000']]);

    Http::fake(fn (Request $request) => Http::response('not found', 404));

    expect((new LocalRegistry)->resolveDigest('registry.local:5000/deployflow/app@'.registryTestDigest()))
        ->toBeNull();
});

it('maps local registry 401 and 403 to an auth failure', function (int $status): void {
    config(['deployflow.registry.allowed_hosts' => ['registry.local:5000']]);

    Http::fake(fn (Request $request) => Http::response('denied', $status));

    expect(fn () => (new LocalRegistry)->resolveDigest('registry.local:5000/deployflow/app@'.registryTestDigest()))
        ->toThrow(RegistryAuthFailed::class);
})->with([401, 403]);

it('maps local registry 500 to unavailable', function (): void {
    config(['deployflow.registry.allowed_hosts' => ['registry.local:5000']]);

    Http::fake(fn (Request $request) => Http::response('boom', 500));

    expect(fn () => (new LocalRegistry)->resolveDigest('registry.local:5000/deployflow/app@'.registryTestDigest()))
        ->toThrow(RegistryUnavailable::class);
});

it('resolves a GHCR digest through the token flow', function (): void {
    config([
        'deployflow.registry.allowed_hosts' => ['ghcr.io'],
        'deployflow.registry.username' => 'deployflow',
        'deployflow.registry.password' => 'token-secret',
    ]);
    $digest = registryTestDigest('c');
    $requestedTokenUrl = null;

    Http::fake(function (Request $request) use ($digest, &$requestedTokenUrl) {
        if (str_contains($request->url(), 'ghcr.io/token')) {
            $requestedTokenUrl = $request->url();

            return Http::response(['token' => 'test-token'], 200);
        }

        expect($request->header('Authorization'))->toBe(['Bearer test-token']);

        return Http::response('{}', 200, ['Docker-Content-Digest' => $digest]);
    });

    $resolved = (new GhcrRegistry)->resolveDigest('ghcr.io/owner/app@'.registryTestDigest());

    expect($resolved)->toBe($digest)
        ->and($requestedTokenUrl)->not->toBeNull();

    // The token request must ask for the pull scope of this repository.
    parse_str((string) parse_url((string) $requestedTokenUrl, PHP_URL_QUERY), $query);

    expect($query['service'] ?? null)->toBe('ghcr.io')
        ->and($query['scope'] ?? null)->toBe('repository:owner/app:pull');
});

it('maps GHCR token failures by status', function (int $status, string $exception): void {
    config(['deployflow.registry.allowed_hosts' => ['ghcr.io']]);

    Http::fake(fn (Request $request) => Http::response('denied', $status));

    expect(fn () => (new GhcrRegistry)->resolveDigest('ghcr.io/owner/app@'.registryTestDigest()))
        ->toThrow($exception);
})->with([
    '401 is an auth failure' => [401, RegistryAuthFailed::class],
    '503 is unavailable' => [503, RegistryUnavailable::class],
    '302 redirect is unavailable' => [302, RegistryUnavailable::class],
]);

it('rejects a non-GHCR host in the GHCR gateway without any network call', function (): void {
    config(['deployflow.registry.allowed_hosts' => ['registry.local:5000', 'ghcr.io']]);

    Http::fake(fn (Request $request) => Http::response('{}', 200));

    expect(fn () => (new GhcrRegistry)->resolveDigest('registry.local:5000/acme/api@'.registryTestDigest()))
        ->toThrow(RegistryNotAllowed::class);

    Http::assertNothingSent();
});

it('returns null when the GHCR manifest does not exist', function (): void {
    config(['deployflow.registry.allowed_hosts' => ['ghcr.io']]);

    Http::fake(function (Request $request) {
        if (str_contains($request->url(), 'ghcr.io/token')) {
            return Http::response(['token' => 'test-token'], 200);
        }

        return Http::response('not found', 404);
    });

    expect((new GhcrRegistry)->resolveDigest('ghcr.io/owner/app@'.registryTestDigest()))->toBeNull();
});
