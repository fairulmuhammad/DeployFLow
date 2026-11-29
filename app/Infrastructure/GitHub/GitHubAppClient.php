<?php

declare(strict_types=1);

namespace App\Infrastructure\GitHub;

use App\Domain\GitHub\Models\GitHubInstallation;

interface GitHubAppClient
{
    /**
     * Resolve a GitHub installation ID from a raw installation token.
     *
     * @param  string  $rawToken  Raw bearer token from the GitHub App.
     * @return int|null Installation ID or null if not resolvable.
     */
    public function findInstallationIdByToken(string $rawToken): ?int;

    /**
     * List repositories accessible to the given installation.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listRepositories(int $installationId): array;

    /**
     * Check whether a repository belongs to the given installation.
     */
    public function isRepositoryInstalled(int $installationId, int $repoExternalId): bool;

    /**
     * Generate a signed state string for the GitHub OAuth callback.
     */
    public function generateState(): string;

    /**
     * Verify a signed state string.
     */
    public function validateState(string $state, string $signature): bool;

    public function installation(): GitHubInstallation;
}
