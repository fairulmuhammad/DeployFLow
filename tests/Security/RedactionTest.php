<?php

declare(strict_types=1);

use App\Infrastructure\Secrets\Redactor;

it('redacts exact values from the current environment', function (): void {
    $redactor = new Redactor;

    $text = 'connecting with password hunter2-value and retrying';

    expect($redactor->redact($text, ['hunter2-value']))
        ->toBe('connecting with password '.Redactor::MASK.' and retrying');
});

it('redacts overlapping exact values longest first', function (): void {
    $redacted = (new Redactor)->redact('value abcdef and abc', ['abc', 'abcdef']);

    expect($redacted)->toBe('value '.Redactor::MASK.' and '.Redactor::MASK);
});

it('redacts known token shapes', function (string $text, string $secret): void {
    $redacted = (new Redactor)->redact($text);

    expect($redacted)->toContain(Redactor::MASK)
        ->and($redacted)->not->toContain($secret);
})->with([
    'classic github token' => [
        'token ghp_abcdefghijklmnopqrstuvwxyz0123456789 in output',
        'ghp_abcdefghijklmnopqrstuvwxyz0123456789',
    ],
    'github oauth token' => [
        'token gho_abcdefghijklmnopqrstuvwxyz0123456789 in output',
        'gho_abcdefghijklmnopqrstuvwxyz0123456789',
    ],
    'github fine grained token' => [
        'token github_pat_11ABCDEFG0123456789_abcdefghijklmnopqrstuvwxyz in output',
        'github_pat_11ABCDEFG0123456789_abcdefghijklmnopqrstuvwxyz',
    ],
    'aws access key' => [
        'key AKIAIOSFODNN7EXAMPLE found',
        'AKIAIOSFODNN7EXAMPLE',
    ],
    'bearer token' => [
        'Authorization: Bearer abcdefghijklmnopqrstuvwxyz0123456789',
        'abcdefghijklmnopqrstuvwxyz0123456789',
    ],
    'jwt' => [
        'jwt eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.signature0123456789',
        'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.signature0123456789',
    ],
    'private key block' => [
        "-----BEGIN RSA PRIVATE KEY-----\nMIIEowIBAAKCAQEA\n-----END RSA PRIVATE KEY-----",
        'MIIEowIBAAKCAQEA',
    ],
    'labeled password' => [
        'password=correct-horse-battery-staple',
        'correct-horse-battery-staple',
    ],
    'labeled api key' => [
        'api_key: abcdef0123456789',
        'abcdef0123456789',
    ],
]);

it('redacts nested structured context', function (): void {
    $redactor = new Redactor;

    $context = [
        'message' => 'request failed with token ghp_abcdefghijklmnopqrstuvwxyz0123456789',
        'headers' => [
            'authorization' => 'Bearer abcdefghijklmnopqrstuvwxyz0123456789',
            'safe' => 'nothing here',
        ],
        'attempt' => 2,
    ];

    $redacted = $redactor->redactArray($context, ['nothing here']);

    expect($redacted['message'])->not->toContain('ghp_')
        ->and($redacted['headers']['authorization'])->not->toContain('abcdefghijklmnopqrstuvwxyz0123456789')
        ->and($redacted['headers']['safe'])->toBe(Redactor::MASK)
        ->and($redacted['attempt'])->toBe(2)
        ->and($redacted['message'])->toContain(Redactor::MASK);
});
