<?php

declare(strict_types=1);

namespace App\Domain\GitHub\Actions;

use App\Application\DTOs\GitHub\InstallGitHubAppData;
use App\Domain\Audit\Enums\AuditAction;
use App\Domain\GitHub\Models\GitHubInstallation;
use App\Domain\GitHub\Models\Repository;
use App\Domain\Organizations\Models\Organization;
use App\Infrastructure\Audit\AuditRecorder;
use App\Infrastructure\GitHub\GitHubAppClient;
use Illuminate\Support\Facades\DB;

/**
 * Installation + repository sync for the GitHub App (DF-009).
 */
final class InstallationActions
{
    public function __construct(
        private readonly AuditRecorder $audits,
        private readonly GitHubAppClient $github,
    ) {}

    public function install(
        Organization $organization,
        InstallGitHubAppData $data,
    ): GitHubInstallation {
        return DB::transaction(function () use ($organization, $data): GitHubInstallation {
            $installation = GitHubInstallation::query()->create([
                'organization_id' => $organization->getKey(),
                'installation_id' => $data->installationId,
                'account_login' => $data->accountLogin,
                'account_type' => $data->accountType,
                'status' => 'active',
            ]);

            $this->audits->record(
                organization: $organization,
                actor: null,
                action: AuditAction::GitHubInstallationCreated,
                resourceType: 'github_installation',
                resourceId: (string) $installation->getKey(),
                metadata: ['installation_id' => $data->installationId, 'account_login' => $data->accountLogin],
            );

            $this->syncRepositories($installation);

            return $installation;
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function syncRepositories(GitHubInstallation $installation): array
    {
        $repos = $this->github->listRepositories((int) $installation->installation_id);

        foreach ($repos as $repo) {
            Repository::updateOrCreate(
                [
                    'github_installation_id' => $installation->getKey(),
                    'external_id' => $repo['external_id'],
                ],
                [
                    'organization_id' => $installation->organization_id,
                    'full_name' => $repo['full_name'],
                    'default_branch' => $repo['default_branch'],
                    'is_private' => $repo['is_private'],
                    'is_archived' => $repo['is_archived'],
                ],
            );
        }

        return $repos;
    }

    public function revoke(GitHubInstallation $installation): void
    {
        $installation->update([
            'status' => 'revoked',
            'revoked_at' => now(),
        ]);
    }

    public function suspend(GitHubInstallation $installation): void
    {
        $installation->update([
            'status' => 'suspended',
            'suspended_at' => now(),
        ]);
    }
}
