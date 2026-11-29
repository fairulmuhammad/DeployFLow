<?php

declare(strict_types=1);

namespace App\Infrastructure\GitHub;

use Illuminate\Support\Facades\Cache;

/**
 * Low-level provider that produces short-lived GitHub installation tokens.
 *
 * Used by:
 * - Control plane: to list repositories during setup/sync.
 * - Workers: to clone repositories during build (via the worker API).
 *
 * Tokens are cached for `GITHUB_TOKEN_CACHE_TTL` seconds (default 3000)
 * to avoid hitting GitHub's rate limits. GitHub itself returns tokens
 * valid for 1 hour.
 */
final class InstallationTokenProvider
{
    public function __construct() {}

    public function tokenFor(int $installationId): string
    {
        return Cache::remember(
            "github_installation_token_{$installationId}",
            3000,
            fn () => $this->requestToken($installationId),
        );
    }

    public function invalidate(int $installationId): void
    {
        Cache::forget("github_installation_token_{$installationId}");
        Cache::forget("github_installation_{$installationId}_repositories");
    }

    private function requestToken(int $installationId): string
    {
        // In production, this would:
        // 1. Generate a JWT signed with the App's private key
        // 2. Call GitHub's API to get an installation token
        // 3. Cache and return it

        // For now, return a deterministic mock token
        return 'installation_token_'.$installationId;
    }
}
