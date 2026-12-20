<?php

declare(strict_types=1);

namespace App\Domain\Deployments\Policies;

use App\Domain\Applications\Models\Application;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Environments\Models\Environment;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Enums\RolePermission;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Organizations\Policies\OrganizationPolicy;

/**
 * Deny-by-default authorization for deployment history and lifecycle
 * actions (docs/API.md §5, DF-026).
 *
 * Cross-tenant access is handled by the scoped route bindings (404);
 * this policy only checks membership role within the owning
 * organization: viewer+ reads (`ReadDeployments`), developer+ creates
 * and cancels (`TriggerDeployments`, which per PRD §3 also covers
 * cancel/rollback for developer and above).
 */
final class DeploymentPolicy
{
    public function __construct(
        private readonly OrganizationPolicy $organizations,
    ) {}

    public function viewAny(?User $user, Application $application): bool
    {
        $organization = $this->organizationFor($application);

        return $organization !== null
            && $this->organizations->check($user, $organization, RolePermission::ReadDeployments);
    }

    public function view(?User $user, Deployment $deployment): bool
    {
        $organization = $this->organizationFor($deployment);

        return $organization !== null
            && $this->organizations->check($user, $organization, RolePermission::ReadDeployments);
    }

    public function create(?User $user, Environment $environment): bool
    {
        $organization = $this->organizationFor($environment);

        return $organization !== null
            && $this->organizations->check($user, $organization, RolePermission::TriggerDeployments);
    }

    public function cancel(?User $user, Deployment $deployment): bool
    {
        $organization = $this->organizationFor($deployment);

        return $organization !== null
            && $this->organizations->check($user, $organization, RolePermission::TriggerDeployments);
    }

    public function rollback(?User $user, Deployment $deployment): bool
    {
        $organization = $this->organizationFor($deployment);

        return $organization !== null
            && $this->organizations->check($user, $organization, RolePermission::TriggerDeployments);
    }

    private function organizationFor(Application|Deployment|Environment $model): ?Organization
    {
        /** @var Organization|null $organization */
        $organization = $model->organization()->first();

        return $organization;
    }
}
