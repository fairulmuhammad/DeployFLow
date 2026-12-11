<?php

declare(strict_types=1);

namespace App\Domain\Environments\ValueObjects;

use Illuminate\Validation\ValidationException;

final readonly class EnvironmentName
{
    public const MAX_LENGTH = 40;

    public static function validate(string $name): string
    {
        $name = trim($name);

        if ($name === '') {
            throw ValidationException::withMessages(['name' => ['The name field is required.']]);
        }

        if (
            strlen($name) > self::MAX_LENGTH
            || preg_match('/^[a-z][a-z0-9-]*$/', $name) !== 1
        ) {
            throw ValidationException::withMessages([
                'name' => ['The name must start with a lowercase letter and contain only lowercase letters, numbers, and dashes.'],
            ]);
        }

        return $name;
    }
}
