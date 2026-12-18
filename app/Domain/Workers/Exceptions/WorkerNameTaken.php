<?php

declare(strict_types=1);

namespace App\Domain\Workers\Exceptions;

use RuntimeException;

/**
 * Registration attempted with a name that already holds an active
 * credential, or with a different immutable type (WORKER-CONTRACTS §2).
 */
final class WorkerNameTaken extends RuntimeException
{
    public const FAILURE_CODE = 'WORKER_NAME_TAKEN';

    public function __construct(string $message = 'A worker with this name is already registered.')
    {
        parent::__construct($message);
    }

    public function failureCode(): string
    {
        return self::FAILURE_CODE;
    }
}
