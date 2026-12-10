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

it('reads event type delivery id and validates supported event payloads', function (): void {
    config(['deployflow.github.webhook_secret' => 'webhook-secret']);

    $rawBody = '{"action":"renamed","repository":{"id":9001},"installation":{"id":4242}}';
    $response = postGithubWebhook($rawBody, githubWebhookSignature($rawBody), [
        'HTTP_X_GITHUB_EVENT' => 'repository',
        'HTTP_X_GITHUB_DELIVERY' => 'delivery-123',
    ]);

    $response->assertStatus(202);
});

it('requires a delivery id for supported events', function (): void {
    config(['deployflow.github.webhook_secret' => 'webhook-secret']);

    $rawBody = '{"repository":{"id":9001}}';
    $response = postGithubWebhook($rawBody, githubWebhookSignature($rawBody), [
        'HTTP_X_GITHUB_EVENT' => 'push',
    ]);

    $response->assertStatus(422)
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');
});

it('rejects oversized delivery ids', function (): void {
    config(['deployflow.github.webhook_secret' => 'webhook-secret']);

    $rawBody = '{}';
    $response = postGithubWebhook($rawBody, githubWebhookSignature($rawBody), [
        'HTTP_X_GITHUB_EVENT' => 'push',
        'HTTP_X_GITHUB_DELIVERY' => str_repeat('d', 65),
    ]);

    $response->assertStatus(422)
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');
});

it('rejects malformed JSON for supported events', function (): void {
    config(['deployflow.github.webhook_secret' => 'webhook-secret']);

    $rawBody = '{"repository":';
    $response = postGithubWebhook($rawBody, githubWebhookSignature($rawBody), [
        'HTTP_X_GITHUB_EVENT' => 'push',
        'HTTP_X_GITHUB_DELIVERY' => 'delivery-123',
    ]);

    $response->assertStatus(422)
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');
});

it('accepts unknown event types without requiring payload or delivery processing', function (): void {
    config(['deployflow.github.webhook_secret' => 'webhook-secret']);

    $rawBody = 'not json';
    $response = postGithubWebhook($rawBody, githubWebhookSignature($rawBody), [
        'HTTP_X_GITHUB_EVENT' => 'pull_request',
    ]);

    $response->assertStatus(202);

    expect(DB::table('github_webhook_events')->count())->toBe(0)
        ->and(DB::table('outbox_messages')->count())->toBe(0);
});

it('deduplicates X-GitHub-Delivery with one event row and one dispatch SEC-06', function (): void {
    config(['deployflow.github.webhook_secret' => 'webhook-secret']);

    $rawBody = '{"repository":{"id":9001},"installation":{"id":4242}}';
    $server = [
        'HTTP_X_GITHUB_EVENT' => 'push',
        'HTTP_X_GITHUB_DELIVERY' => 'delivery-123',
    ];

    $first = postGithubWebhook($rawBody, githubWebhookSignature($rawBody), $server);
    $duplicate = postGithubWebhook($rawBody, githubWebhookSignature($rawBody), $server);

    $first->assertStatus(202);
    $duplicate->assertStatus(202);

    expect(DB::table('github_webhook_events')->where('delivery_id', 'delivery-123')->count())->toBe(1)
        ->and(DB::table('github_webhook_events')->count())->toBe(1)
        ->and(DB::table('outbox_messages')->count())->toBe(1);
});

it('accepts ping or other unknown event types with 202 no processing', function (): void {
    config(['deployflow.github.webhook_secret' => 'webhook-secret']);

    $rawBody = '{}';
    $response = postGithubWebhook($rawBody, githubWebhookSignature($rawBody), [
        'HTTP_X_GITHUB_EVENT' => 'ping',
    ]);

    $response->assertStatus(202);
});
