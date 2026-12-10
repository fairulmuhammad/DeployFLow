<?php

declare(strict_types=1);

use App\Infrastructure\GitHub\WebhookVerifier;
use Tests\TestCase;

uses(TestCase::class);

it('accepts a valid sha256 signature over the exact raw body', function (): void {
    config(['deployflow.github.webhook_secret' => 'webhook-secret']);

    $rawBody = '{"action":"created","number":42}';
    $signature = 'sha256='.hash_hmac('sha256', $rawBody, 'webhook-secret');

    expect((new WebhookVerifier)->verify($rawBody, $signature))->toBeTrue();
});

it('rejects invalid missing malformed or stale signatures', function (): void {
    config(['deployflow.github.webhook_secret' => 'webhook-secret']);

    $rawBody = '{"action":"created"}';
    $validSignature = 'sha256='.hash_hmac('sha256', $rawBody, 'webhook-secret');
    $verifier = new WebhookVerifier;

    expect($verifier->verify($rawBody, null))->toBeFalse()
        ->and($verifier->verify($rawBody, ''))->toBeFalse()
        ->and($verifier->verify($rawBody, 'md5=anything'))->toBeFalse()
        ->and($verifier->verify($rawBody, 'sha256='.str_repeat('0', 64)))->toBeFalse()
        ->and($verifier->verify($rawBody, $validSignature))->toBeTrue()
        ->and($verifier->verify($rawBody.' ', $validSignature))->toBeFalse();
});

it('rejects verification when the app webhook secret is not configured', function (): void {
    config(['deployflow.github.webhook_secret' => '']);

    $rawBody = '{}';
    $signature = 'sha256='.hash_hmac('sha256', $rawBody, 'webhook-secret');

    expect((new WebhookVerifier)->verify($rawBody, $signature))->toBeFalse();
});
