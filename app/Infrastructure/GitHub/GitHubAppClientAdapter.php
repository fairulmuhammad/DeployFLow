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
        $this->apiUrl = (string) config('deployflow.github.api_url', 'https://api.github.com');
    }

    /**
     * @return array{installation_id: int, account_login: string, account_type: string}|null
     */
    public function getInstallation(int $installationId): ?array
    {
        $response = Http::withHeaders([
            'Accept' => 'application/vnd.github+json',
            // `/app/installations/{id}` requires app-level JWT auth, not an
            // installation token (which is only used for installation APIs).
            'Authorization' => 'Bearer '.$this->tokens->appJwt(),
            'User-Agent' => 'DeployFlow/'.config('app.version', '1.0'),
        ])->get($this->apiUrl."/app/installations/{$installationId}");

        if ($response->failed()) {
            return null;
        }

        /** @var array<string, mixed> $data */
        $data = $response->json();

        $account = is_array($data['account'] ?? null) ? $data['account'] : [];

        return [
            'installation_id' => (int) ($data['id'] ?? $installationId),
            'account_login' => (string) ($account['login'] ?? ''),
            'account_type' => (string) ($account['type'] ?? 'User'),
        ];
    }

    /**
     * @return array<int, array{external_id: int, full_name: string, default_branch: string, is_private: bool, is_archived: bool}>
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

        return array_map(static fn (array $repo): array => [
            'external_id' => (int) $repo['id'],
            'full_name' => (string) $repo['full_name'],
            'default_branch' => (string) ($repo['default_branch'] ?? 'main'),
            'is_private' => (bool) ($repo['private'] ?? true),
            'is_archived' => (bool) ($repo['archived'] ?? false),
        ], $repos);
    }

    public function isRepositoryInstalled(int $installationId, int $repoExternalId): bool
    {
        return GitHubInstallation::query()
            ->where('installation_id', $installationId)
            ->where('status', 'active')
            ->whereHas('repositories', fn ($query) => $query
                ->where('external_id', $repoExternalId)
                ->where('is_archived', false))
            ->exists();
    }

    public function generateState(): string
    {
        return bin2hex(random_bytes(32));
    }

    public function validateState(string $state, string $expected): bool
    {
        return hash_equals($expected, $state);
    }
}
