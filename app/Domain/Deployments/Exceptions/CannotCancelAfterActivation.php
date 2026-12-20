<?php

declare(strict_types=1);

namespace App\Domain\Deployments\Exceptions;

use RuntimeException;

/**
 * Traffic has already been switched; cancellation is no longer possible
 * (ADR-022, docs/ERROR-CODES.md CANNOT_CANCEL_AFTER_ACTIVATION).
 * Rendered centrally as 409.
 */
final class CannotCancelAfterActivation extends RuntimeException
{
    public const FAILURE_CODE = 'CANNOT_CANCEL_AFTER_ACTIVATION';

    public function __construct()
    {
        parent::__construct('This deployment has already been activated and cannot be cancelled. Use rollback instead.');
    }

    public function failureCode(): string
    {
        return self::FAILURE_CODE;
    }
}
