<?php

declare(strict_types=1);

namespace App\Application\DTOs\GitHub;

/**
 * Safe repository metadata exposed to organization members.
 *
 * Only fields needed for repository selection are included; no GitHub
 * credentials, installation tokens, private key material, or raw payloads.
 */
final readonly class RepositorySummary
{
    public function __construct(
        public string $id,
        public int $externalId,
        public string $fullName,
        public string $defaultBranch,
        public bool $isPrivate,
        public bool $isArchived,
        public string $githubInstallationId,
        public string $installationAccountLogin,
        public string $installationStatus,
        public bool $available,
        public ?string $failureCode,
        public ?string $unavailableReason,
    ) {}

    /**
     * @return array{
     *     id: string,
     *     external_id: int,
     *     full_name: string,
     *     default_branch: string,
     *     is_private: bool,
     *     is_archived: bool,
     *     github_installation_id: string,
     *     installation_account_login: string,
     *     installation_status: string,
     *     available: bool,
     *     failure_code: ?string,
     *     unavailable_reason: ?string
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'external_id' => $this->externalId,
            'full_name' => $this->fullName,
            'default_branch' => $this->defaultBranch,
            'is_private' => $this->isPrivate,
            'is_archived' => $this->isArchived,
            'github_installation_id' => $this->githubInstallationId,
            'installation_account_login' => $this->installationAccountLogin,
            'installation_status' => $this->installationStatus,
            'available' => $this->available,
            'failure_code' => $this->failureCode,
            'unavailable_reason' => $this->unavailableReason,
        ];
    }
}
