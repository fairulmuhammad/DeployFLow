<?php

declare(strict_types=1);

namespace App\Domain\Applications\Exceptions;

use RuntimeException;

final class ApplicationArchived extends RuntimeException
{
    public const FAILURE_CODE = 'APPLICATION_ARCHIVED';

    public function __construct()
    {
        parent::__construct('Application is archived. Unarchive first.');
    }

    public function failureCode(): string
    {
        return self::FAILURE_CODE;
    }
}
