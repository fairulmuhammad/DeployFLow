<?php

declare(strict_types=1);

use App\Infrastructure\GitHub\GitHubAppClientAdapter;
use App\Infrastructure\GitHub\InstallationTokenProvider;
use Tests\TestCase;

uses(TestCase::class);

it('generates an unguessable hmac-signed session state and verifies it', function (): void {
    config(['app.key' => 'test-signing-key']);

    $adapter = new GitHubAppClientAdapter(new InstallationTokenProvider);
    $state = $adapter->generateState();

    [$nonce, $signature] = explode('.', $state, 2);

    expect(strlen($nonce))->toBe(64)
        ->and(strlen($signature))->toBe(64)
        ->and(ctype_xdigit($nonce))->toBeTrue()
        ->and(ctype_xdigit($signature))->toBeTrue()
        ->and($adapter->validateState($state, $state))->toBeTrue()
        ->and($adapter->validateState($state, 'other-session-state'))->toBeFalse();
});

it('rejects tampered state wrong key malformed state and wrong session value', function (): void {
    config(['app.key' => 'test-signing-key']);

    $adapter = new GitHubAppClientAdapter(new InstallationTokenProvider);
    $state = $adapter->generateState();

    [$nonce, $signature] = explode('.', $state, 2);
    $tamperedSignature = $signature === str_repeat('0', 64) ? str_repeat('1', 64) : str_repeat('0', 64);
    $tampered = $nonce.'.'.$tamperedSignature;

    expect($adapter->validateState($tampered, $tampered))->toBeFalse()
        ->and($adapter->validateState('malformed', 'malformed'))->toBeFalse()
        ->and($adapter->validateState($state.'x', $state.'x'))->toBeFalse();

    config(['app.key' => 'wrong-key']);
    expect($adapter->validateState($state, $state))->toBeFalse();
});

it('supports laravel base64 app keys', function (): void {
    config(['app.key' => 'base64:'.base64_encode('binary-signing-key')]);

    $adapter = new GitHubAppClientAdapter(new InstallationTokenProvider);
    $state = $adapter->generateState();

    expect($adapter->validateState($state, $state))->toBeTrue();
});
