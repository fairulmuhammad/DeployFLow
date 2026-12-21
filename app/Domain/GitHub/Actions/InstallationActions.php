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
use App\Infrastructure\GitHub\InstallationTokenProvider;
use Illuminate\Support\Facades\DB;

/**
 * Installation + repository sync for the GitHub App (DF-009).
 */
final class InstallationActions
{
    public function __construct(
        private readonly AuditRecorder $audits,
        private readonly GitHubAppClient $github,
        private readonly InstallationTokenProvider $tokens,
    ) {}

    /**
     * Register an installation for an organization and sync its repositories.
     *
     * @throws \RuntimeException When GitHub does not return the installation.
     */
    public function install(
        Organization $organization,
        int $installationId,
    ): GitHubInstallation {
        $metadata = $this->github->getInstallation($installationId);

        if ($metadata === null) {
            throw new \RuntimeException('GitHub installation could not be resolved.');
        }

        $data = new InstallGitHubAppData(
            installationId: $metadata['installation_id'],
            accountLogin: $metadata['account_login'],
            accountType: $metadata['account_type'],
        );

        return $this->installWithData($organization, $data);
    }

    public function installWithData(
        Organization $organization,
        InstallGitHubAppData $data,
    ): GitHubInstallation {
        return DB::transaction(function () use ($organization, $data): GitHubInstallation {
            /** @var GitHubInstallation $installation */
            $installation = GitHubInstallation::query()->updateOrCreate(
                ['installation_id' => $data->installationId],
                [
                    'organization_id' => $organization->getKey(),
                    'account_login' => $data->accountLogin,
                    'account_type' => $data->accountType,
                    'status' => 'active',
                    'revoked_at' => null,
                    'suspended_at' => null,
                ],
            );

            $this->syncRepositories($installation);

            $this->audits->record(
                organization: $organization,
                actor: null,
                action: AuditAction::GitHubInstallationCreated,
                resourceType: 'github_installation',
                resourceId: (string) $installation->getKey(),
                metadata: [
                    'installation_id' => $data->installationId,
                    'account_login' => $data->accountLogin,
                ],
            );

            return $installation;
        });
    }

    /**
     * Re-fetch and persist the repositories granted to an installation.
     *
     * @return array<int, array<string, mixed>>
     */
    public function syncRepositories(GitHubInstallation $installation): array
    {
        $repos = $this->github->listRepositories((int) $installation->installation_id);

        foreach ($repos as $repo) {
            Repository::query()->updateOrCreate(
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

    /**
     * Mark an installation revoked and drop any cached credentials.
     *
     * The cache is cleared after the transaction commits so a failed update
     * never discards still-valid credentials.
     */
    public function revoke(GitHubInstallation $installation): void
    {
        DB::transaction(function () use ($installation): void {
            // DF-033 review: idempotent — a repeat revoke (new delivery,
            // processor retry) writes no second audit row.
            if ($installation->status === 'revoked') {
                return;
            }

            $installation->update([
                'status' => 'revoked',
                'revoked_at' => now(),
            ]);

            $this->audits->record(
                organization: $installation->organization()->firstOrFail(),
                actor: null,
                action: AuditAction::GitHubInstallationRevoked,
                resourceType: 'github_installation',
                resourceId: (string) $installation->getKey(),
                metadata: ['installation_id' => (int) $installation->installation_id],
            );
        });

        $this->tokens->invalidate((int) $installation->installation_id);
    }

    /**
     * Mark an installation suspended and drop any cached credentials.
     */
    public function suspend(GitHubInstallation $installation): void
    {
        DB::transaction(function () use ($installation): void {
            // DF-033 review: idempotent — repeats write no second row.
            if ($installation->status === 'suspended') {
                return;
            }

            $installation->update([
                'status' => 'suspended',
                'suspended_at' => now(),
            ]);

            // DF-033: suspend was the one unaudited installation transition.
            $this->audits->record(
                organization: $installation->organization()->firstOrFail(),
                actor: null,
                action: AuditAction::GitHubInstallationSuspended,
                resourceType: 'github_installation',
                resourceId: (string) $installation->getKey(),
                metadata: ['installation_id' => (int) $installation->installation_id],
            );
        });

        $this->tokens->invalidate((int) $installation->installation_id);
    }
}
