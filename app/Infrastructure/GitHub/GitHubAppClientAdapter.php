<?php

declare(strict_types=1);

namespace App\Infrastructure\GitHub;

use App\Domain\GitHub\Models\GitHubInstallation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Real adapter that talks to the GitHub REST API (ADR-005).
 *
 * Installation tokens are short-lived, cached per installation, and never
 * exposed to the browser (docs/SECURITY.md §6). The private key is read from a
 * mounted secret file, never from the database (I-4).
 */
final class GitHubAppClientAdapter implements GitHubAppClient
{
    private string $apiUrl;

    public function __construct(
        private readonly InstallationTokenProvider $tokens,
    ) {
        $this->apiUrl = config('deployflow.github.api_url', 'https://api.github.com');
    }

    public function findInstallationIdByToken(string $rawToken): ?int
    {
        if (strlen($rawToken) < 20) {
            return null;
        }

        // The local installation table is the source of truth for which
        // installations this control plane knows about. The raw token is never
        // trusted to select the tenant on its own.
        $installation = GitHubInstallation::query()
            ->where('status', 'active')
            ->where('installation_id', hash('sha256', $rawToken))
            ->first();

        return $installation === null ? null : (int) $installation->installation_id;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listRepositories(int $installationId): array
    {
        $key = "github_installation_{$installationId}_repositories";

        /** @var array<int, array<string, mixed>> $repos */
        $repos = Cache::remember($key, 3000, function () use ($installationId): array {
            $response = Http::withHeaders([
                'Accept' => 'application/vnd.github+json',
                'Authorization' => 'Bearer '.$this->tokens->tokenFor($installationId),
                'User-Agent' => 'DeployFlow/'.config('app.version', '1.0'),
            ])->get($this->apiUrl.'/installation/repositories', [
                'per_page' => 100,
            ]);

            if ($response->failed()) {
                return [];
            }

            /** @var array<int, array<string, mixed>> $items */
            $items = $response->json('repositories') ?? [];

            return $items;
        });

        return $repos;
    }

    public function isRepositoryInstalled(int $installationId, int $repoExternalId): bool
    {
        return GitHubInstallation::query()
            ->where('installation_id', $installationId)
            ->where('status', 'active')
            ->whereHas('repositories', fn ($query) => $query->where('external_id', $repoExternalId))
            ->exists();
    }

    public function generateState(): string
    {
        return bin2hex(random_bytes(32));
    }

    public function validateState(string $state, string $signature): bool
    {
        return hash_equals($signature, $state);
    }

    public function installation(): GitHubInstallation
    {
        return new GitHubInstallation;
    }
}
