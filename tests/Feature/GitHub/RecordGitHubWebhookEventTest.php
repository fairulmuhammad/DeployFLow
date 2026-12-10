<?php

declare(strict_types=1);

use App\Application\DTOs\GitHub\GitHubWebhookEventData;
use App\Domain\GitHub\Actions\RecordGitHubWebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * @param  array<string, mixed>  $payload
 */
function makeGithubWebhookEventData(
    string $deliveryId = 'delivery-123',
    array $payload = ['repository' => ['id' => 9001], 'installation' => ['id' => 4242]],
    string $payloadSha256 = 'sha256-value',
): GitHubWebhookEventData {
    return new GitHubWebhookEventData(
        deliveryId: $deliveryId,
        eventType: 'push',
        action: null,
        installationExternalId: 4242,
        repositoryExternalId: 9001,
        payload: $payload,
        payloadSha256: $payloadSha256,
        receivedAt: Carbon::parse('2026-12-10T12:00:00Z'),
    );
}

it('persists a webhook event and pending ProcessGithubWebhook outbox row in one transaction', function (): void {
    $event = makeGithubWebhookEventData(payloadSha256: str_repeat('a', 64));

    expect((new RecordGitHubWebhookEvent)->execute($event))->toBeTrue();

    $row = DB::table('github_webhook_events')->where('delivery_id', 'delivery-123')->firstOrFail();

    expect($row->event_type)->toBe('push')
        ->and($row->organization_id)->toBeNull()
        ->and((int) $row->installation_external_id)->toBe(4242)
        ->and((int) $row->repository_external_id)->toBe(9001)
        ->and($row->payload_sha256)->toBe(str_repeat('a', 64))
        ->and($row->status)->toBe('received')
        ->and($row->processed_at)->toBeNull();

    $payload = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);

    expect($payload['repository']['id'])->toBe(9001)
        ->and($payload['installation']['id'])->toBe(4242);

    $outbox = DB::table('outbox_messages')->where('aggregate_id', $row->id)->firstOrFail();
    $outboxPayload = json_decode((string) $outbox->payload, true, 512, JSON_THROW_ON_ERROR);

    expect($outbox->aggregate_type)->toBe('github_webhook_event')
        ->and($outbox->event_type)->toBe(RecordGitHubWebhookEvent::PROCESS_EVENT_TYPE)
        ->and($outbox->event_type)->toBe('ProcessGithubWebhook')
        ->and($outbox->status)->toBe('pending')
        ->and((int) $outbox->attempts)->toBe(0)
        ->and($outboxPayload['event_id'])->toBe($row->id)
        ->and($outboxPayload['delivery_id'])->toBe('delivery-123')
        ->and($outboxPayload['event_type'])->toBe('push');
});

it('deduplicates X-GitHub-Delivery race-safe and never creates a second dispatch', function (): void {
    $recorder = new RecordGitHubWebhookEvent;

    $first = makeGithubWebhookEventData(payloadSha256: str_repeat('a', 64));
    $duplicate = makeGithubWebhookEventData(
        payload: ['changed' => true],
        payloadSha256: str_repeat('b', 64),
    );

    expect($recorder->execute($first))->toBeTrue()
        ->and($recorder->execute($duplicate))->toBeFalse();

    expect(DB::table('github_webhook_events')->where('delivery_id', 'delivery-123')->count())->toBe(1)
        ->and(DB::table('github_webhook_events')->where('delivery_id', 'delivery-123')->value('payload_sha256'))->toBe(str_repeat('a', 64))
        ->and(DB::table('outbox_messages')->count())->toBe(1);
});

it('rolls back event + outbox when the outer transaction fails', function (): void {
    $recorder = new RecordGitHubWebhookEvent;
    $event = makeGithubWebhookEventData();

    try {
        DB::transaction(function () use ($recorder, $event): void {
            expect($recorder->execute($event))->toBeTrue();

            throw new RuntimeException('force rollback');
        });
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('force rollback');
    }

    expect(DB::table('github_webhook_events')->count())->toBe(0)
        ->and(DB::table('outbox_messages')->count())->toBe(0);
});

it('does not insert event or outbox when duplicate delivery is retried after processing', function (): void {
    $recorder = new RecordGitHubWebhookEvent;
    $event = makeGithubWebhookEventData();

    expect($recorder->execute($event))->toBeTrue();

    DB::table('github_webhook_events')->where('delivery_id', 'delivery-123')->update([
        'status' => 'processed',
        'processed_at' => Carbon::now(),
    ]);

    expect($recorder->execute($event))->toBeFalse()
        ->and(DB::table('github_webhook_events')->count())->toBe(1)
        ->and(DB::table('github_webhook_events')->value('status'))->toBe('processed')
        ->and(DB::table('outbox_messages')->count())->toBe(1);
});
