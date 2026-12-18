<?php

declare(strict_types=1);

namespace App\Domain\Workers\Enums;

/**
 * Worker kind (WORKER-CONTRACTS §2). Immutable after registration.
 */
enum WorkerType: string
{
    case Build = 'build';
    case Deploy = 'deploy';
}
