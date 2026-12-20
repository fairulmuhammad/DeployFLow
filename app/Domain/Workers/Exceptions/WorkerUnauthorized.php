<?php

declare(strict_types=1);

namespace App\Domain\Workers\Exceptions;

use RuntimeException;

/**
 * Any worker authentication failure (WORKER-CONTRACTS §3). The message is
 * deliberately generic: responses must not reveal which check failed.
 */
final class WorkerUnauthorized extends RuntimeException
{
    public const FAILURE_CODE = 'WORKER_UNAUTHORIZED';

    public function __construct()
    {
        parent::__construct('Worker authentication failed.');
    }

    public function failureCode(): string
    {
        return self::FAILURE_CODE;
    }
}
