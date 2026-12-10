<?php

declare(strict_types=1);

use App\Application\DTOs\GitHub\GitHubWebhookEventData;
use App\Domain\GitHub\Actions\GitHubWebhookEventProcessor;
use App\Domain\GitHub\Actions\RecordGitHubWebhookEvent;
use App\Infrastructure\Queue\OutboxRelay;
use App\Jobs\ProcessGithubWebhook;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function makeProcessGithubWebhookEvent(string $deliveryId = 'delivery-123'): GitHubWebhookEventData
{
    return new GitHubWebhookEventData(
        deliveryId: $deliveryId,
        eventType: 'push',
        action: null,
        installationExternalId: 4242,
        repositoryExternalId: 9001,
        payload: ['repository' => ['id' => 9001], 'installation' => ['id' => 4242]],
        payloadSha256: str_repeat('a', 64),
        receivedAt: Carbon::now(),
    );
}

it('relays pending ProcessGithubWebhook outbox rows and marks dispatched', function (): void {
    Bus::fake();

    (new RecordGitHubWebhookEvent)->execute(makeProcessGithubWebhookEvent());

    $event = DB::table('github_webhook_events')->firstOrFail();
    $outbox = DB::table('outbox_messages')->firstOrFail();

    expect((new OutboxRelay(app(Dispatcher::class)))->relayPending())->toBe(1);

    Bus::assertDispatched(
        ProcessGithubWebhook::class,
        fn (ProcessGithubWebhook $job): bool => $job->eventId === $event->id
            && $job->outboxId === $outbox->id,
    );

    $updated = DB::table('outbox_messages')->where('id', $outbox->id)->firstOrFail();

    expect($updated->status)->toBe('dispatched')
        ->and($updated->dispatched_at)->not->toBeNull()
        ->and($updated->last_error)->toBeNull()
        ->and((int) $updated->attempts)->toBe(0);
});

it('does not relay duplicates or already dispatched failed or unavailable messages', function (): void {
    Bus::fake();

    (new RecordGitHubWebhookEvent)->execute(makeProcessGithubWebhookEvent());

    $relay = new OutboxRelay(app(Dispatcher::class));

    expect($relay->relayPending())->toBe(1)
        ->and($relay->relayPending())->toBe(0);

    Bus::assertDispatched(ProcessGithubWebhook::class, 1);

    DB::table('outbox_messages')->insert([
        'id' => (string) Str::uuid7(),
        'aggregate_type' => 'github_webhook_event',
        'aggregate_id' => (string) Str::uuid7(),
        'event_type' => 'ProcessGithubWebhook',
        'payload' => json_encode(['event_id' => (string) Str::uuid7()], JSON_THROW_ON_ERROR),
        'status' => 'failed',
        'attempts' => 1,
        'available_at' => Carbon::now()->subMinute(),
        'created_at' => Carbon::now(),
        'updated_at' => Carbon::now(),
    ]);

    expect($relay->relayPending())->toBe(0);
});

it('consumer is replay safe for terminal and unknown events', function (): void {
    $eventId = (string) Str::uuid7();
    $job = new ProcessGithubWebhook($eventId, (string) Str::uuid7());

    $job->handle(app(GitHubWebhookEventProcessor::class)); // unknown; no side effects

    DB::table('github_webhook_events')->insert([
        'id' => $eventId,
        'delivery_id' => 'delivery-consumer',
        'event_type' => 'push',
        'payload' => '{}',
        'payload_sha256' => str_repeat('a', 64),
        'status' => 'processed',
        'received_at' => Carbon::now(),
        'processed_at' => Carbon::now(),
    ]);

    $job->handle(app(GitHubWebhookEventProcessor::class)); // terminal replay; no side effects

    expect(DB::table('github_webhook_events')->where('id', $eventId)->value('status'))->toBe('processed')
        ->and(DB::table('github_webhook_events')->count())->toBe(1);
});

it('failed consumer marks event failed with sanitized error only', function (): void {
    $eventId = (string) Str::uuid7();

    DB::table('github_webhook_events')->insert([
        'id' => $eventId,
        'delivery_id' => 'delivery-failed',
        'event_type' => 'push',
        'payload' => json_encode(['secret' => 'do-not-log'], JSON_THROW_ON_ERROR),
        'payload_sha256' => str_repeat('a', 64),
        'status' => 'received',
        'received_at' => Carbon::now(),
    ]);

    (new ProcessGithubWebhook($eventId))->failed(new RuntimeException('raw payload secret=do-not-log signature=sha256=bad'));

    $event = DB::table('github_webhook_events')->where('id', $eventId)->firstOrFail();

    expect($event->status)->toBe('failed')
        ->and($event->processed_at)->not->toBeNull()
        ->and($event->error)->toBe('Processing failed: RuntimeException')
        ->and((string) $event->error)->not->toContain('do-not-log')
        ->and((string) $event->error)->not->toContain('signature')
        ->and((string) $event->error)->not->toContain('raw payload');
});
