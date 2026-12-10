<?php

declare(strict_types=1);

namespace App\Infrastructure\GitHub;

/**
 * Client for the GitHub App integration (ADR-005, DF-009).
 *
 * Installation tokens are short-lived, cached per installation, and never
 * exposed to the browser (docs/SECURITY.md §6).
 */
interface GitHubAppClient
{
    /**
     * Fetch the installation metadata for a GitHub installation ID.
     *
     * @return array{installation_id: int, account_login: string, account_type: string}|null
     */
    public function getInstallation(int $installationId): ?array;

    /**
     * List repositories accessible to the given installation.
     *
     * @return array<int, array{external_id: int, full_name: string, default_branch: string, is_private: bool, is_archived: bool}>
     */
    public function listRepositories(int $installationId): array;

    /**
     * Check whether a repository belongs to the given installation.
     */
    public function isRepositoryInstalled(int $installationId, int $repoExternalId): bool;

    /**
     * Generate a single-use, unguessable, HMAC-signed state token for the callback.
     */
    public function generateState(): string;

    /**
     * Verify session-bound `state` with constant-time comparisons + HMAC.
     */
    public function validateState(string $state, string $expected): bool;
}
