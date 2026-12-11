<?php

declare(strict_types=1);

namespace App\Domain\GitHub\Actions;

use App\Application\DTOs\GitHub\RepositorySummary;
use App\Domain\GitHub\Models\GitHubInstallation;
use App\Domain\GitHub\Models\Repository;
use App\Domain\Organizations\Models\Organization;
use Illuminate\Database\Eloquent\Collection;

/**
 * List repositories known for an organization, including unavailable ones so
 * members can see revoked, suspended, missing, or archived repositories.
 */
final class ListRepositories
{
    public function __construct(
        private readonly RepositoryAvailability $availability,
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function execute(Organization $organization): array
    {
        /** @var Collection<int, Repository> $repositories */
        $repositories = Repository::query()
            ->with('installation')
            ->where('organization_id', $organization->getKey())
            ->orderBy('full_name')
            ->get();

        return $repositories
            ->map(fn (Repository $repository): array => $this->summary($repository)->toArray())
            ->values()
            ->all();
    }

    private function summary(Repository $repository): RepositorySummary
    {
        $relation = $repository->getRelation('installation');
        $installation = $relation instanceof GitHubInstallation ? $relation : null;
        $availability = $this->availability->execute($repository);

        return new RepositorySummary(
            id: (string) $repository->getKey(),
            externalId: (int) $repository->external_id,
            fullName: (string) $repository->full_name,
            defaultBranch: (string) $repository->default_branch,
            isPrivate: (bool) $repository->is_private,
            isArchived: (bool) $repository->is_archived,
            githubInstallationId: (string) $repository->github_installation_id,
            installationAccountLogin: (string) ($installation->account_login ?? ''),
            installationStatus: (string) ($installation->status ?? 'missing'),
            available: $availability['available'],
            failureCode: $availability['failure_code'],
            unavailableReason: $availability['unavailable_reason'],
        );
    }
}
