<?php

declare(strict_types=1);

namespace App\Application\DTOs\Workers;

use App\Domain\Workers\Enums\WorkerType;

/**
 * Validated worker registration input (WORKER-CONTRACTS §2).
 */
final readonly class RegisterWorkerData
{
    /**
     * @param  array<string, mixed>  $capabilities
     * @param  array<string, string>  $labels
     */
    public function __construct(
        public string $name,
        public WorkerType $type,
        public string $version,
        public array $capabilities = [],
        public array $labels = [],
        public int $maxConcurrency = 1,
    ) {}
}
