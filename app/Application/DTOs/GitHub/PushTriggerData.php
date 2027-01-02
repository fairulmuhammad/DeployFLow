<?php

declare(strict_types=1);

namespace App\Application\DTOs\GitHub;

/**
 * Validated push identity produced by GitHubWebhookEventProcessor (DF-035)
 * and consumed by TriggerPushDeployments. Every field comes from the
 * persisted event row and validated payload: `branch` is the stripped
 * branch name and `commitSha` is a lowercase 40-char commit SHA.
 */
final readonly class PushTriggerData
{
    public function __construct(
        public string $eventId,
        public string $deliveryId,
        public string $organizationId,
        public string $repositoryId,
        public string $branch,
        public string $commitSha,
    ) {}
}
