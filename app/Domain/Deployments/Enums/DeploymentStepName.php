<?php

declare(strict_types=1);

namespace App\Domain\Deployments\Enums;

/**
 * Deployment step names (DATA-MODEL §7). The build slice (DF-018) only seeds
 * and reports clone/build/push; the remaining names land with later tasks.
 */
enum DeploymentStepName: string
{
    case Clone = 'clone';
    case Build = 'build';
    case Push = 'push';
    case Pull = 'pull';
    case Deploy = 'deploy';
    case HealthCheck = 'health_check';
    case Activate = 'activate';
    case Rollback = 'rollback';

    /**
     * Ordered build-job steps (STATE-MACHINES §4).
     *
     * @return list<self>
     */
    public static function buildSequence(): array
    {
        return [self::Clone, self::Build, self::Push];
    }

    public function isBuildStep(): bool
    {
        return in_array($this, self::buildSequence(), true);
    }

    /**
     * Ordered deploy/rollback-job steps (STATE-MACHINES §4).
     *
     * @return list<self>
     */
    public static function deploySequence(): array
    {
        return [self::Pull, self::Deploy, self::HealthCheck, self::Activate];
    }

    public function isDeployStep(): bool
    {
        return in_array($this, self::deploySequence(), true);
    }

    /**
     * Steps seeded at deployment creation for a trigger type
     * (STATE-MACHINES §4).
     *
     * @return list<self>
     */
    public static function forTrigger(DeploymentTrigger $trigger): array
    {
        return match ($trigger) {
            DeploymentTrigger::Rollback => [self::Pull, self::Deploy, self::HealthCheck, self::Activate],
            default => [self::Clone, self::Build, self::Push, self::Pull, self::Deploy, self::HealthCheck, self::Activate],
        };
    }
}
