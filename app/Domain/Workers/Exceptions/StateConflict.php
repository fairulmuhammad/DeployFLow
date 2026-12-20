<?php

declare(strict_types=1);

namespace App\Domain\Workers\Exceptions;

use RuntimeException;

/**
 * A worker job or step report conflicts with the job's current lifecycle
 * state (out-of-order step, wrong attempt, unstarted job). Rendered centrally
 * as 409 STATE_CONFLICT.
 */
final class StateConflict extends RuntimeException
{
    public const FAILURE_CODE = 'STATE_CONFLICT';

    public function __construct(string $message = 'The job state does not allow this operation.')
    {
        parent::__construct($message);
    }

    public function failureCode(): string
    {
        return self::FAILURE_CODE;
    }
}
