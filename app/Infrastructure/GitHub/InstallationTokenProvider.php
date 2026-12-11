<?php

declare(strict_types=1);

namespace App\Infrastructure\GitHub;

use App\Domain\GitHub\Exceptions\IntegrationNotConfigured;
use App\Domain\GitHub\Exceptions\RepositoryUnavailable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Produces short-lived GitHub App installation tokens (ADR-005).
 *
 * A JWT signed with the App private key is exchanged for an installation
 * token. Tokens are cached for `GITHUB_TOKEN_CACHE_TTL` seconds (default
 * 3000) to avoid GitHub rate limits. The private key and the returned token
 * never leave the server (I-4, docs/SECURITY.md §6).
 */
final class InstallationTokenProvider
{
    private string $appId;

    private string $privateKeyPath;

    private string $apiUrl;

    private int $tokenTtl;

    public function __construct()
    {
        $this->appId = (string) config('deployflow.github.app_id');
        $this->privateKeyPath = (string) config('deployflow.github.private_key_path', '/run/secrets/github_app.pem');
        $this->apiUrl = (string) config('deployflow.github.api_url', 'https://api.github.com');
        $this->tokenTtl = (int) config('deployflow.github.token_cache_ttl', 3000);
    }

    /**
     * Fail fast when the App id or the mounted private key is missing.
     *
     * @throws IntegrationNotConfigured
     */
    public function assertConfigured(): void
    {
        if ($this->appId === '' || ! is_readable($this->privateKeyPath)) {
            throw new IntegrationNotConfigured;
        }
    }

    public function tokenFor(int $installationId): string
    {
        return Cache::remember(
            "github_installation_token_{$installationId}",
            $this->tokenTtl,
            fn (): string => $this->requestToken($installationId),
        );
    }

    /**
     * Drop cached credentials for an installation (e.g. on revocation).
     */
    public function invalidate(int $installationId): void
    {
        Cache::forget("github_installation_token_{$installationId}");
        Cache::forget("github_installation_{$installationId}_repositories");
    }

    private function requestToken(int $installationId): string
    {
        $response = Http::withHeaders([
            'Accept' => 'application/vnd.github+json',
            'Authorization' => 'Bearer '.$this->appJwt(),
            'User-Agent' => 'DeployFlow/'.config('app.version', '1.0'),
        ])->post("{$this->apiUrl}/app/installations/{$installationId}/access_tokens");

        if ($response->failed()) {
            throw new RepositoryUnavailable('installation_token_failed');
        }

        return (string) $response->json('token');
    }

    /**
     * Build a short-lived RS256 JWT for app-level GitHub API endpoints.
     *
     * The signed JWT is server-side only and is never cached or returned (I-4).
     */
    public function appJwt(): string
    {
        $this->assertConfigured();

        $privateKey = @file_get_contents($this->privateKeyPath);

        if ($privateKey === false) {
            throw new IntegrationNotConfigured;
        }

        $now = time();
        $header = $this->base64Url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $payload = $this->base64Url((string) json_encode([
            'iat' => $now,
            'exp' => $now + 600,
            'iss' => $this->appId,
        ]));

        $signingInput = $header.'.'.$payload;
        $signature = '';

        if (openssl_sign($signingInput, $signature, $privateKey, OPENSSL_ALGO_SHA256) !== true) {
            throw new IntegrationNotConfigured;
        }

        return $signingInput.'.'.$this->base64Url($signature);
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
