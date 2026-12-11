<?php

declare(strict_types=1);

namespace App\Domain\Applications\ValueObjects;

use Illuminate\Validation\ValidationException;

final readonly class HealthCheckPath
{
    public static function validate(string $path): string
    {
        if ($path === '' || ! str_starts_with($path, '/')) {
            throw ValidationException::withMessages(['health_check_path' => ['The health check path must start with /.']]);
        }

        if (
            str_contains($path, "\0")
            || str_contains($path, '\\')
            || str_contains($path, '?')
            || str_contains($path, '#')
            || preg_match('/[\x00-\x1F\x7F\s]/', $path) === 1
            || in_array('..', explode('/', $path), true)
        ) {
            throw ValidationException::withMessages(['health_check_path' => ['The health check path must be a safe absolute URL path without traversal, query, fragment, whitespace, or control characters.']]);
        }

        return $path;
    }
}
