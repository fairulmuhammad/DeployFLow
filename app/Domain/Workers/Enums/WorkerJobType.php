<?php

declare(strict_types=1);

namespace App\Domain\Workers\Enums;

/**
 * Execution job kinds leased over the HTTP API (ADR-013).
 */
enum WorkerJobType: string
{
    case Build = 'build';
    case Deploy = 'deploy';
    case Rollback = 'rollback';

    /**
     * STATE-MACHINES §3: 3 attempts for build, 2 for deploy/rollback.
     */
    public function defaultMaxAttempts(): int
    {
        return $this === self::Build ? 3 : 2;
    }

    /**
     * Job types a worker of the given kind may claim (STATE-MACHINES §3:
     * type matches worker). Rollback jobs are deploy-agent work.
     *
     * @return array<int, self>
     */
    public static function forWorkerType(WorkerType $type): array
    {
        return match ($type) {
            WorkerType::Build => [self::Build],
            WorkerType::Deploy => [self::Deploy, self::Rollback],
        };
    }
}
