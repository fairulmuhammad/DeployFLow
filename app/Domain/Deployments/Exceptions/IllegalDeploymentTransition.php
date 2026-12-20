<?php

declare(strict_types=1);

namespace App\Domain\Deployments\Exceptions;

use RuntimeException;

/**
 * A deployment status change outside the allowed transition table
 * (STATE-MACHINES §1). Rendered centrally as 409 STATE_CONFLICT.
 */
final class IllegalDeploymentTransition extends RuntimeException
{
    public const FAILURE_CODE = 'STATE_CONFLICT';

    public function __construct(
        public readonly ?string $from,
        public readonly ?string $to,
        string $message = 'The requested deployment state transition is not allowed.',
    ) {
        parent::__construct($message);
    }

    public function failureCode(): string
    {
        return self::FAILURE_CODE;
    }
}
