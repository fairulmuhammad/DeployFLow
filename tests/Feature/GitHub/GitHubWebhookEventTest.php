<?php

declare(strict_types=1);

use App\Domain\GitHub\Models\GitHubWebhookEvent;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

it('persists webhook event payload metadata and timestamps', function (): void {
    $owner = User::factory()->create();
    $organization = Organization::factory()->ownedBy($owner)->create();
    useTenant($organization);

    $receivedAt = Carbon::parse('2026-12-10T12:00:00Z');
    $processedAt = Carbon::parse('2026-12-10T12:00:05Z');

    $event = GitHubWebhookEvent::query()->create([
        'delivery_id' => 'delivery-123',
        'event_type' => 'push',
        'action' => null,
        'organization_id' => $organization->getKey(),
        'installation_external_id' => 4242,
        'repository_external_id' => 9001,
        'payload' => ['repository' => ['id' => 9001], 'installation' => ['id' => 4242]],
        'payload_sha256' => hash('sha256', 'raw-body'),
        'status' => 'received',
        'received_at' => $receivedAt,
        'processed_at' => $processedAt,
    ]);

    $fresh = $event->fresh();

    expect($fresh)->not->toBeNull()
        ->and($fresh->payload['repository']['id'])->toBe(9001)
        ->and($fresh->payload['installation']['id'])->toBe(4242)
        ->and($fresh->installation_external_id)->toBe(4242)
        ->and($fresh->repository_external_id)->toBe(9001)
        ->and($fresh->received_at->toIso8601String())->toBe($receivedAt->toIso8601String())
        ->and($fresh->processed_at?->toIso8601String())->toBe($processedAt->toIso8601String());
});

it('can persist a signed event that cannot yet be mapped to a tenant', function (): void {
    $event = GitHubWebhookEvent::query()->create([
        'delivery_id' => 'delivery-unknown-installation',
        'event_type' => 'push',
        'organization_id' => null,
        'payload' => [],
        'payload_sha256' => hash('sha256', 'raw-body'),
        'status' => 'ignored',
        'received_at' => Carbon::now(),
    ]);

    expect($event->organization_id)->toBeNull()
        ->and($event->installation_external_id)->toBeNull()
        ->and($event->repository_external_id)->toBeNull();
});
