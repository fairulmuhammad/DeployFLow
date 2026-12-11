<?php

declare(strict_types=1);

namespace App\Domain\Environments\Actions;

use App\Domain\Applications\Models\Application;
use App\Domain\Environments\Models\Environment;
use Illuminate\Database\Eloquent\Collection;

/**
 * Safe environment list output for authorized organization members.
 */
final class ListEnvironments
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function execute(Application $application): array
    {
        /** @var Collection<int, Environment> $environments */
        $environments = Environment::query()
            ->where('application_id', $application->getKey())
            ->orderBy('name')
            ->get();

        return $environments
            ->map(fn (Environment $environment): array => $this->summary($environment))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(Environment $environment): array
    {
        return [
            'id' => (string) $environment->getKey(),
            'organization_id' => (string) $environment->organization_id,
            'application_id' => (string) $environment->application_id,
            'name' => $environment->name,
            'branch' => $environment->branch,
            'is_auto_deploy' => $environment->is_auto_deploy,
            'status' => $environment->status->value,
            'is_disabled' => $environment->isDisabled(),
            'deployment_strategy' => $environment->deployment_strategy->value,
            'health_check_path' => $environment->health_check_path,
            'health_check_port' => $environment->health_check_port,
            'public_host' => $environment->public_host,
            'created_at' => $environment->created_at?->toIso8601String(),
            'updated_at' => $environment->updated_at?->toIso8601String(),
        ];
    }
}
