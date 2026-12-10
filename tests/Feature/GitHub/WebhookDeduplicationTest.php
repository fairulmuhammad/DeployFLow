<?php

declare(strict_types=1);

use App\Application\DTOs\GitHub\GitHubWebhookEventData;
use App\Domain\GitHub\Actions\RecordGitHubWebhookEvent;
use App\Infrastructure\Queue\OutboxRelay;
use App\Jobs\ProcessGithubWebhook;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('duplicate webhook delivery produces one event row and one ProcessGithubWebhook dispatch max', function (): void {
    Bus::fake();

    $event = new GitHubWebhookEventData(
        deliveryId: 'delivery-dedupe-1',
        eventType: 'push',
        action: null,
        installationExternalId: 4242,
        repositoryExternalId: 9001,
        payload: ['repository' => ['id' => 9001], 'installation' => ['id' => 4242]],
        payloadSha256: str_repeat('a', 64),
        receivedAt: Carbon::now(),
    );

    $recorder = new RecordGitHubWebhookEvent;

    expect($recorder->execute($event))->toBeTrue()
        ->and($recorder->execute($event))->toBeFalse();

    expect(DB::table('github_webhook_events')->where('delivery_id', 'delivery-dedupe-1')->count())->toBe(1)
        ->and(DB::table('github_webhook_events')->count())->toBe(1)
        ->and(DB::table('outbox_messages')->where('event_type', 'ProcessGithubWebhook')->count())->toBe(1);

    $relay = new OutboxRelay(app(Dispatcher::class));

    expect($relay->relayPending())->toBe(1)
        ->and($relay->relayPending())->toBe(0);

    Bus::assertDispatched(ProcessGithubWebhook::class, 1);
});
