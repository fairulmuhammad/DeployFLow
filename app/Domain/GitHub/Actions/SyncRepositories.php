<?php

declare(strict_types=1);

namespace App\Domain\GitHub\Actions;

use App\Domain\GitHub\Models\GitHubInstallation;
use App\Domain\Organizations\Models\Organization;
use App\Infrastructure\GitHub\InstallationTokenProvider;
use Illuminate\Database\Eloquent\Collection;

/**
 * Refresh repository metadata for active installations.
 *
 * Matching is always by numeric GitHub repository id scoped to installation;
 * safe renames update `full_name`, never identity. Cached installation token +
 * repository-list data is invalidated for every installation before syncing,
 * and cached repository data is invalidated again after active installations
 * sync.
 */
final class SyncRepositories
{
    public function __construct(
        private readonly InstallationActions $installationActions,
        private readonly InstallationTokenProvider $tokens,
        private readonly ListRepositories $listRepositories,
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function execute(Organization $organization, ?string $githubInstallationId = null): array
    {
        $query = GitHubInstallation::query()
            ->where('organization_id', $organization->getKey());

        if ($githubInstallationId !== null) {
            $query->whereKey($githubInstallationId);
        }

        /** @var Collection<int, GitHubInstallation> $installations */
        $installations = $query
            ->orderBy('created_at')
            ->get();

        foreach ($installations as $installation) {
            $this->tokens->invalidate((int) $installation->installation_id);
        }

        foreach ($installations as $installation) {
            if ($installation->status !== 'active') {
                continue;
            }

            $this->installationActions->syncRepositories($installation);
            $this->tokens->invalidate((int) $installation->installation_id);
        }

        return $this->listRepositories->execute($organization);
    }
}
