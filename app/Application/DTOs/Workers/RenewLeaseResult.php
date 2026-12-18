<?php

declare(strict_types=1);

namespace App\Application\DTOs\Workers;

use App\Domain\Workers\Models\WorkerJob;
use Carbon\CarbonImmutable;

final readonly class RenewLeaseResult
{
    public function __construct(
        public WorkerJob $job,
        public CarbonImmutable $leaseExpiresAt,
        public bool $cancelRequested,
        public ?CarbonImmutable $cancelDeadline,
    ) {}
}
