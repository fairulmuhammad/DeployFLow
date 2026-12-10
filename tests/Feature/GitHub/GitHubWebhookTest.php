<?php

declare(strict_types=1);

use App\Http\Controllers\GitHubWebhookController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/**
 * @param  array<string, string>  $extraServer
 */
function postGithubWebhook(string $rawBody, ?string $signature, array $extraServer = []): TestResponse
{
    return test()->call(
        'POST',
        '/webhooks/github',
        [],
        [],
        [],
        array_merge([
            'CONTENT_TYPE' => 'application/json',
            'CONTENT_LENGTH' => (string) strlen($rawBody),
            'HTTP_X_HUB_SIGNATURE_256' => $signature ?? '',
        ], $extraServer),
        $rawBody,
    );
}

function githubWebhookSignature(string $rawBody, string $secret = 'webhook-secret'): string
{
    return 'sha256='.hash_hmac('sha256', $rawBody, $secret);
}

it('accepts an authenticated raw body without requiring CSRF', function (): void {
    config(['deployflow.github.webhook_secret' => 'webhook-secret']);

    $rawBody = '{"zen":"Keep it logically awesome.","number":42}';
    $response = postGithubWebhook($rawBody, githubWebhookSignature($rawBody));

    $response->assertStatus(202)
        ->assertJsonStructure(['meta' => ['request_id']]);

    expect((string) $response->getContent())->not->toContain('Keep it logically awesome');
});

it('rejects an invalid webhook signature and creates no event row SEC-05', function (): void {
    config(['deployflow.github.webhook_secret' => 'webhook-secret']);

    $rawBody = '{"action":"created"}';
    $signature = githubWebhookSignature($rawBody);

    // Signature was created for the original raw bytes; changed bytes must fail.
    $response = postGithubWebhook($rawBody.' ', $signature);

    $response->assertStatus(401)
        ->assertJson([
            'error' => [
                'code' => 'SIGNATURE_INVALID',
                'message' => 'Webhook signature is invalid.',
            ],
        ]);

    expect(DB::table('github_webhook_events')->count())->toBe(0);
});

it('rejects a missing webhook signature and creates no event row', function (): void {
    config(['deployflow.github.webhook_secret' => 'webhook-secret']);

    $rawBody = '{"action":"created"}';
    $response = postGithubWebhook($rawBody, null);

    $response->assertStatus(401)
        ->assertJsonPath('error.code', 'SIGNATURE_INVALID');

    expect(DB::table('github_webhook_events')->count())->toBe(0);
});

it('rejects a body larger than 2 MiB before verification', function (): void {
    config(['deployflow.github.webhook_secret' => 'webhook-secret']);

    $rawBody = str_repeat('a', GitHubWebhookController::MAX_BODY_BYTES + 1);
    $response = postGithubWebhook($rawBody, githubWebhookSignature($rawBody));

    $response->assertStatus(413)
        ->assertJsonPath('error.code', 'PAYLOAD_TOO_LARGE');

    expect(DB::table('github_webhook_events')->count())->toBe(0);
});

it('rejects an oversized Content-Length before verification', function (): void {
    config(['deployflow.github.webhook_secret' => 'webhook-secret']);

    $rawBody = '{}';
    $response = postGithubWebhook($rawBody, githubWebhookSignature($rawBody), [
        'CONTENT_LENGTH' => (string) (GitHubWebhookController::MAX_BODY_BYTES + 1),
    ]);

    $response->assertStatus(413)
        ->assertJsonPath('error.code', 'PAYLOAD_TOO_LARGE');
});

it('accepts a body exactly 2 MiB when authenticated', function (): void {
    config(['deployflow.github.webhook_secret' => 'webhook-secret']);

    $rawBody = str_repeat('a', GitHubWebhookController::MAX_BODY_BYTES);
    $response = postGithubWebhook($rawBody, githubWebhookSignature($rawBody));

    $response->assertStatus(202);
});
