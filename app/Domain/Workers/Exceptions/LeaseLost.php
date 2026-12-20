<?php

declare(strict_types=1);

namespace App\Domain\Workers\Exceptions;

use RuntimeException;

/**
 * The worker no longer holds a live lease for the job (wrong worker, stale
 * token, or expired lease). Workers must stop and discard results
 * (WORKER-CONTRACTS §10, SEC-10/SEC-12).
 */
final class LeaseLost extends RuntimeException
{
    public const FAILURE_CODE = 'LEASE_LOST';

    public function __construct()
    {
        parent::__construct('The lease is no longer held. Stop work and discard results.');
    }

    public function failureCode(): string
    {
        return self::FAILURE_CODE;
    }
}
