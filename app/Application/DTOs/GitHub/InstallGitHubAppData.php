<?php

declare(strict_types=1);

namespace App\Application\DTOs\GitHub;

/**
 * Data required to register a GitHub App installation against an organization
 * (DF-009).
 */
final readonly class InstallGitHubAppData
{
    public function __construct(
        public int $installationId,
        public string $accountLogin,
        public string $accountType,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'installation_id' => $this->installationId,
            'account_login' => $this->accountLogin,
            'account_type' => $this->accountType,
        ];
    }
}
