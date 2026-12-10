<?php

declare(strict_types=1);

use App\Infrastructure\GitHub\WebhookEventClassifier;
use Illuminate\Support\Carbon;

it('lists supported v1 events and ignores unknown events including pull request', function (): void {
    $classifier = new WebhookEventClassifier;

    expect(WebhookEventClassifier::SUPPORTED_EVENTS)->toBe([
        'push',
        'installation',
        'installation_repositories',
        'repository',
    ]);

    foreach (WebhookEventClassifier::SUPPORTED_EVENTS as $eventType) {
        expect($classifier->supports($eventType))->toBeTrue();
    }

    expect($classifier->supports('pull_request'))->toBeFalse()
        ->and($classifier->supports('ping'))->toBeFalse()
        ->and($classifier->supports(''))->toBeFalse()
        ->and($classifier->classify('not-json', 'pull_request', 'delivery-1'))->toBeNull();
});

it('normalizes push event metadata and sha256 over raw body', function (): void {
    $rawBody = '{"repository":{"id":9001,"full_name":"acme/api"},"installation":{"id":4242}}';
    $receivedAt = Carbon::parse('2026-12-10T12:00:00Z');

    $event = (new WebhookEventClassifier)->classify($rawBody, 'push', 'delivery-123', $receivedAt);

    expect($event)->not->toBeNull()
        ->and($event->deliveryId)->toBe('delivery-123')
        ->and($event->eventType)->toBe('push')
        ->and($event->action)->toBeNull()
        ->and($event->installationExternalId)->toBe(4242)
        ->and($event->repositoryExternalId)->toBe(9001)
        ->and($event->payload['repository']['full_name'])->toBe('acme/api')
        ->and($event->payloadSha256)->toBe(hash('sha256', $rawBody))
        ->and($event->receivedAt->toIso8601String())->toBe($receivedAt->toIso8601String());
});

it('normalizes repository and installation events', function (): void {
    $classifier = new WebhookEventClassifier;

    $repository = $classifier->classify(
        '{"action":"renamed","repository":{"id":"9001"},"installation":{"id":"4242"}}',
        'repository',
        'delivery-repo',
    );

    expect($repository)->not->toBeNull()
        ->and($repository->action)->toBe('renamed')
        ->and($repository->repositoryExternalId)->toBe(9001)
        ->and($repository->installationExternalId)->toBe(4242);

    $installation = $classifier->classify(
        '{"action":"created","installation":{"id":4242}}',
        'installation',
        'delivery-installation',
    );

    expect($installation)->not->toBeNull()
        ->and($installation->action)->toBe('created')
        ->and($installation->installationExternalId)->toBe(4242)
        ->and($installation->repositoryExternalId)->toBeNull();

    $installationRepositories = $classifier->classify(
        '{"action":"added","installation":{"id":4242},"repositories_added":[{"id":9001}]}',
        'installation_repositories',
        'delivery-installation-repositories',
    );

    expect($installationRepositories)->not->toBeNull()
        ->and($installationRepositories->action)->toBe('added')
        ->and($installationRepositories->installationExternalId)->toBe(4242)
        ->and($installationRepositories->repositoryExternalId)->toBeNull();
});

it('rejects malformed JSON and non-object payloads for supported events', function (): void {
    $classifier = new WebhookEventClassifier;

    expect(fn () => $classifier->classify('{', 'push', 'delivery-1'))->toThrow(JsonException::class)
        ->and(fn () => $classifier->classify('[]', 'push', 'delivery-1'))->toThrow(JsonException::class)
        ->and(fn () => $classifier->classify('"string"', 'push', 'delivery-1'))->toThrow(JsonException::class)
        ->and(fn () => $classifier->classify('null', 'push', 'delivery-1'))->toThrow(JsonException::class);
});
