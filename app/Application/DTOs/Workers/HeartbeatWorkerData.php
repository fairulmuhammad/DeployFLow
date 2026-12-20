<?php

declare(strict_types=1);

namespace App\Application\DTOs\Workers;

/**
 * Validated worker heartbeat input. Null means "field absent — leave the
 * stored registration value unchanged"; a present empty array clears it.
 */
final readonly class HeartbeatWorkerData
{
    /**
     * @param  array<string, mixed>|null  $capabilities
     * @param  array<string, string>|null  $labels
     */
    public function __construct(
        public ?string $version = null,
        public ?array $capabilities = null,
        public ?array $labels = null,
        public ?int $maxConcurrency = null,
    ) {}
}
