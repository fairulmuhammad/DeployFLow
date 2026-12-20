<?php

declare(strict_types=1);

namespace App\Domain\Deployments\Exceptions;

use RuntimeException;

/**
 * A non-terminal deployment already exists for the environment
 * (STATE-MACHINES §1, docs/ERROR-CODES.md DEPLOYMENT_ALREADY_RUNNING).
 * Rendered centrally as 409.
 */
final class DeploymentAlreadyRunning extends RuntimeException
{
    public const FAILURE_CODE = 'DEPLOYMENT_ALREADY_RUNNING';

    public function __construct()
    {
        parent::__construct('A deployment is already running for this environment. Wait for it to finish or cancel it first.');
    }

    public function failureCode(): string
    {
        return self::FAILURE_CODE;
    }
}
