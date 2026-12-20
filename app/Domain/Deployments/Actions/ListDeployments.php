<?php

declare(strict_types=1);

namespace App\Domain\Deployments\Actions;

use App\Domain\Applications\Models\Application;
use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Environments\Models\Environment;
use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Paginated deployment history for one application (docs/API.md §5,
 * DF-026). Page-based pagination (API §1: page-based for lists),
 * 20 per page, newest first with an id tiebreak for a stable order.
 *
 * The application must already be tenant-resolved by the caller
 * (scoped route binding); the tenant global scope plus the explicit
 * application_id predicate keep the query inside that tenant (I-2).
 * The optional environment filter is matched inside the application:
 * an id from another application/organization simply yields an empty
 * page.
 *
 * List rows stay light: no steps, no failure_reason (detail only),
 * no metadata. Eager loads are column-limited to id+name/display
 * fields so a page of 20 costs a constant number of queries.
 */
final class ListDeployments
{
    public const PER_PAGE = 20;

    /**
     * @return array{data: list<array<string, mixed>>, current_page: int, last_page: int, per_page: int, total: int}
     */
    public function execute(Application $application, ?DeploymentStatus $status, ?string $environmentId): array
    {
        $statusValue = $status?->value;

        $paginator = Deployment::query()
            ->with([
                'environment:id,name',
                'triggeredBy:id,name',
            ])
            ->where('application_id', $application->getKey())
            ->when($statusValue !== null, static fn (Builder $query): Builder => $query->where('status', $statusValue))
            ->when($environmentId !== null && $environmentId !== '', static fn (Builder $query): Builder => $query->where('environment_id', $environmentId))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        $data = [];

        foreach ($paginator->getCollection() as $deployment) {
            $data[] = $this->summary($deployment);
        }

        return [
            'data' => $data,
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(Deployment $deployment): array
    {
        /** @var Environment|null $environment */
        $environment = $deployment->getRelation('environment');
        /** @var User|null $actor */
        $actor = $deployment->getRelation('triggeredBy');

        return [
            'id' => (string) $deployment->getKey(),
            'status' => $deployment->status->value,
            'commit_sha' => $deployment->commit_sha,
            'branch' => $deployment->branch,
            'trigger_type' => $deployment->trigger_type->value,
            'image_digest' => $deployment->image_digest,
            'image_uri' => $deployment->image_uri,
            'environment' => $environment !== null ? [
                'id' => (string) $environment->getKey(),
                'name' => $environment->name,
            ] : null,
            'actor' => $actor !== null ? [
                'id' => (string) $actor->getKey(),
                'name' => $actor->name,
            ] : null,
            'failure_code' => $deployment->failure_code,
            'created_at' => $deployment->created_at?->toIso8601String(),
            'started_at' => $deployment->started_at?->toIso8601String(),
            'finished_at' => $deployment->finished_at?->toIso8601String(),
        ];
    }
}
