<?php

declare(strict_types=1);

namespace App\Domain\Environments\ValueObjects;

use Illuminate\Validation\ValidationException;

final readonly class EnvironmentBranch
{
    public const MAX_LENGTH = 255;

    public static function validate(string $branch): string
    {
        $branch = trim($branch);

        if ($branch === '') {
            throw ValidationException::withMessages(['branch' => ['The branch field is required.']]);
        }

        // Store the short branch name only. The push webhook strips
        // `refs/heads/` before exact-matching environments. Accepting a
        // full ref here would persist a value that never matches a push
        // and would make the build payload builder emit a doubled ref
        // (`refs/heads/refs/heads/main`). Tags/pull refs are rejected too.
        if (str_starts_with($branch, 'refs/')) {
            throw ValidationException::withMessages(['branch' => ['Use the short branch name without the "refs/heads/" prefix (for example "main").']]);
        }

        if (strlen($branch) > self::MAX_LENGTH) {
            throw ValidationException::withMessages(['branch' => ['The branch may not be greater than 255 characters.']]);
        }

        if (
            str_starts_with($branch, '-')
            || str_starts_with($branch, '/')
            || str_ends_with($branch, '/')
            || str_ends_with($branch, '.lock')
            || str_contains($branch, '..')
            || str_contains($branch, '//')
            || preg_match('/[\x00-\x20\x7F~^:?*\[\\\\]/', $branch) === 1
        ) {
            throw ValidationException::withMessages([
                'branch' => ['The branch must be a valid git branch name without spaces, control characters, or ref syntax.'],
            ]);
        }

        foreach (explode('/', $branch) as $segment) {
            if ($segment === '' || str_starts_with($segment, '.')) {
                throw ValidationException::withMessages([
                    'branch' => ['The branch must be a valid git branch name without spaces, control characters, or ref syntax.'],
                ]);
            }
        }

        return $branch;
    }
}
