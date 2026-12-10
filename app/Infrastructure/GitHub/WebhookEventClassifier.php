<?php

declare(strict_types=1);

namespace App\Infrastructure\GitHub;

use App\Application\DTOs\GitHub\GitHubWebhookEventData;
use Illuminate\Support\Carbon;
use JsonException;

/**
 * Classify supported GitHub events and normalize fields needed by processing.
 *
 * Unknown event types return null (accepted + ignored); malformed payloads for
 * supported events fail. Payload is untrusted data, never instructions.
 */
final class WebhookEventClassifier
{
    /** @var array<int, string> */
    public const array SUPPORTED_EVENTS = [
        'push',
        'installation',
        'installation_repositories',
        'repository',
    ];

    public const string PULL_REQUEST_EVENT = 'pull_request';

    public function supports(string $eventType): bool
    {
        return in_array($eventType, self::SUPPORTED_EVENTS, true);
    }

    /**
     * @throws JsonException
     */
    public function classify(
        string $rawBody,
        string $eventType,
        string $deliveryId,
        ?Carbon $receivedAt = null,
    ): ?GitHubWebhookEventData {
        if (! $this->supports($eventType)) {
            return null;
        }

        /** @var mixed $decodedRoot */
        $decodedRoot = json_decode($rawBody, false, 512, JSON_THROW_ON_ERROR);

        if (! $decodedRoot instanceof \stdClass) {
            throw new JsonException('GitHub webhook payload must be a JSON object.');
        }

        /** @var array<string, mixed> $payload */
        $payload = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);

        return new GitHubWebhookEventData(
            deliveryId: $deliveryId,
            eventType: $eventType,
            action: isset($payload['action']) && is_string($payload['action']) ? $payload['action'] : null,
            installationExternalId: $this->nestedPositiveInteger($payload, 'installation', 'id'),
            repositoryExternalId: $this->nestedPositiveInteger($payload, 'repository', 'id'),
            payload: $payload,
            payloadSha256: hash('sha256', $rawBody),
            receivedAt: $receivedAt ?? Carbon::now(),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function nestedPositiveInteger(array $payload, string $outerKey, string $innerKey): ?int
    {
        $outer = $payload[$outerKey] ?? null;

        if (! is_array($outer)) {
            return null;
        }

        $value = $outer[$innerKey] ?? null;

        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_string($value) && ctype_digit($value) && (int) $value > 0) {
            return (int) $value;
        }

        return null;
    }
}
