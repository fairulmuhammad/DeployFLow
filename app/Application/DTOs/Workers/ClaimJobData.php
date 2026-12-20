<?php

declare(strict_types=1);

namespace App\Application\DTOs\Workers;

use App\Domain\Workers\Enums\WorkerJobType;

/**
 * Validated claim input (WORKER-CONTRACTS §4).
 */
final readonly class ClaimJobData
{
    /**
     * @param  array<int, WorkerJobType>  $types
     */
    public function __construct(
        public array $types,
        public int $capacity,
    ) {}
}
