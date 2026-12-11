<?php

declare(strict_types=1);

namespace App\Domain\Applications\Actions;

use App\Domain\Applications\Models\Application;
use App\Domain\GitHub\Actions\RepositoryAvailability;
use App\Domain\GitHub\Models\Repository;
use App\Domain\Organizations\Models\Organization;
use Illuminate\Database\Eloquent\Collection;

/**
 * Safe application list output for authorized organization members.
 */
final class ListApplications
{
    public function __construct(
        private readonly RepositoryAvailability $repositoryAvailability,
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function execute(Organization $organization): array
    {
        /** @var Collection<int, Application> $applications */
        $applications = Application::query()
            ->with('repository')
            ->withCount('environments')
            ->where('organization_id', $organization->getKey())
            ->orderBy('name')
            ->get();

        return $applications
            ->map(fn (Application $application): array => $this->summary($application))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(Application $application): array
    {
        $repository = $application->getRelation('repository');
        $repositorySummary = [];

        if ($repository instanceof Repository) {
            $availability = $this->repositoryAvailability->execute($repository);

            $repositorySummary = [
                'id' => (string) $repository->getKey(),
                'full_name' => (string) $repository->full_name,
                'default_branch' => (string) $repository->default_branch,
                'is_archived' => (bool) $repository->is_archived,
                'available' => $availability['available'],
                'failure_code' => $availability['failure_code'],
                'unavailable_reason' => $availability['unavailable_reason'],
            ];
        }

        return [
            'id' => (string) $application->getKey(),
            'organization_id' => (string) $application->organization_id,
            'repository_id' => (string) $application->repository_id,
            'name' => $application->name,
            'slug' => $application->slug,
            'description' => $application->description,
            'framework' => $application->framework,
            'build_configuration' => $application->build_configuration,
            'health_check_path' => $application->health_check_path,
            'health_check_port' => $application->health_check_port,
            'created_by' => (string) $application->created_by,
            'created_at' => $application->created_at?->toIso8601String(),
            'updated_at' => $application->updated_at?->toIso8601String(),
            'archived_at' => $application->archived_at?->toIso8601String(),
            'status' => $application->isArchived() ? 'archived' : 'active',
            'environments_count' => $this->environmentsCount($application),
            'repository' => $repositorySummary,
        ];
    }

    private function environmentsCount(Application $application): int
    {
        $count = $application->getAttribute('environments_count');

        return is_numeric($count) ? (int) $count : $application->environments()->count();
    }
}
