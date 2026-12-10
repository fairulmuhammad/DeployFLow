<?php

declare(strict_types=1);

namespace App\Application\DTOs\GitHub;

use Illuminate\Support\Carbon;

/**
 * Normalized, size-capped, HMAC-verified GitHub webhook event.
 *
 * @property array<string, mixed> $payload
 */
final readonly class GitHubWebhookEventData
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $deliveryId,
        public string $eventType,
        public ?string $action,
        public ?int $installationExternalId,
        public ?int $repositoryExternalId,
        public array $payload,
        public string $payloadSha256,
        public Carbon $receivedAt,
    ) {}
}
