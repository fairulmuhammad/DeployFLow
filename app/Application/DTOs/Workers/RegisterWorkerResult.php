<?php

declare(strict_types=1);

namespace App\Application\DTOs\Workers;

use App\Domain\Workers\Models\Worker;
use Carbon\CarbonImmutable;

/**
 * Registration outcome. `plainSecret` is returned exactly once by the
 * registration endpoint and must never be logged or persisted in plaintext.
 */
final readonly class RegisterWorkerResult
{
    public function __construct(
        public Worker $worker,
        public string $plainSecret,
        public CarbonImmutable $expiresAt,
    ) {}
}
