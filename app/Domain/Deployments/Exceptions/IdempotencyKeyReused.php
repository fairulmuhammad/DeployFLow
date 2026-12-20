<?php

declare(strict_types=1);

namespace App\Domain\Deployments\Exceptions;

use RuntimeException;

/**
 * The Idempotency-Key was already used for this environment with a
 * different commit (STATE-MACHINES §9, docs/ERROR-CODES.md
 * IDEMPOTENCY_KEY_REUSED). Rendered centrally as 409.
 */
final class IdempotencyKeyReused extends RuntimeException
{
    public const FAILURE_CODE = 'IDEMPOTENCY_KEY_REUSED';

    public function __construct()
    {
        parent::__construct('This idempotency key was already used with a different request. Use a new key.');
    }

    public function failureCode(): string
    {
        return self::FAILURE_CODE;
    }
}
