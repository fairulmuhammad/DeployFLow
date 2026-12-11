<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Infrastructure\GitHub\GitHubAppClient;

/**
 * Deterministic in-memory GitHub client for feature tests (DF-009).
 *
 * Never performs network I/O and never exposes a token. Installations and
 * repositories are configured per test.
 */
final class FakeGitHubAppClient implements GitHubAppClient
{
    /** @var array<int, array{installation_id: int, account_login: string, account_type: string}> */
    public array $installations = [];

    /** @var array<int, array<int, array{external_id: int, full_name: string, default_branch: string, is_private: bool, is_archived: bool}>> */
    public array $repositories = [];

    /** @var array<int, int> */
    public array $listRepositoriesCalls = [];

    public string $state = 'test-state';

    /**
     * @param  array{installation_id: int, account_login: string, account_type: string}  $installation
     */
    public function withInstallation(array $installation): self
    {
        $this->installations[$installation['installation_id']] = $installation;

        return $this;
    }

    /**
     * @param  array<int, array{external_id: int, full_name: string, default_branch: string, is_private: bool, is_archived: bool}>  $repositories
     */
    public function withRepositories(int $installationId, array $repositories): self
    {
        $this->repositories[$installationId] = $repositories;

        return $this;
    }

    /**
     * @return array{installation_id: int, account_login: string, account_type: string}|null
     */
    public function getInstallation(int $installationId): ?array
    {
        return $this->installations[$installationId] ?? null;
    }

    /**
     * @return array<int, array{external_id: int, full_name: string, default_branch: string, is_private: bool, is_archived: bool}>
     */
    public function listRepositories(int $installationId): array
    {
        $this->listRepositoriesCalls[] = $installationId;

        return $this->repositories[$installationId] ?? [];
    }

    public function isRepositoryInstalled(int $installationId, int $repoExternalId): bool
    {
        foreach ($this->repositories[$installationId] ?? [] as $repository) {
            if ($repository['external_id'] === $repoExternalId) {
                return true;
            }
        }

        return false;
    }

    public function generateState(): string
    {
        return $this->state;
    }

    public function validateState(string $state, string $expected): bool
    {
        return hash_equals($expected, $state);
    }
}
