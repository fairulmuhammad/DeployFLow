<?php

declare(strict_types=1);

namespace App\Domain\Secrets\ValueObjects;

use Illuminate\Validation\ValidationException;

/**
 * Environment variable key rules from docs/DATA-MODEL.md §6.
 *
 * Keys are uppercase shell identifiers. Reserved runtime keys and dynamic
 * linker prefixes are rejected because overriding them breaks the container
 * runtime rather than configuring the application.
 */
final class EnvironmentVariableKey
{
    /** @var array<int, string> */
    private const RESERVED_KEYS = ['PATH', 'PORT', 'HOME', 'HOSTNAME'];

    /** @var array<int, string> */
    private const RESERVED_PREFIXES = ['LD_', 'DYLD_'];

    public static function validate(string $key, string $field = 'key'): string
    {
        if ($key === '' || strlen($key) > 255 || preg_match('/^[A-Z_][A-Z0-9_]*$/D', $key) !== 1) {
            throw ValidationException::withMessages([
                $field => ['The key must start with an uppercase letter or underscore and contain only uppercase letters, digits, and underscores.'],
            ]);
        }

        if (self::isReserved($key)) {
            throw ValidationException::withMessages([
                $field => ['The key is reserved by the container runtime.'],
            ]);
        }

        return $key;
    }

    public static function isReserved(string $key): bool
    {
        if (in_array($key, self::RESERVED_KEYS, true)) {
            return true;
        }

        foreach (self::RESERVED_PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
