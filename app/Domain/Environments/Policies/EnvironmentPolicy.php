<?php

declare(strict_types=1);

namespace App\Domain\Environments\Policies;

use App\Domain\Applications\Models\Application;
use App\Domain\Environments\Models\Environment;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Enums\RolePermission;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Organizations\Policies\OrganizationPolicy;

/**
 * Deny-by-default authorization for environment management.
 *
 * Portfolio roles: viewer reads, developer+ manages (docs/PRD.md §3).
 */
final class EnvironmentPolicy
{
    public function __construct(
        private readonly OrganizationPolicy $organizations,
    ) {}

    public function viewAny(?User $user, Application $application): bool
    {
        return $this->checkApplication($user, $application, RolePermission::ViewOrganization);
    }

    public function view(?User $user, Environment $environment): bool
    {
        $organization = $this->organizationFor($environment);

        return $organization !== null
            && $this->organizations->check($user, $organization, RolePermission::ViewOrganization);
    }

    public function create(?User $user, Application $application): bool
    {
        return $this->checkApplication($user, $application, RolePermission::ManageEnvironments);
    }

    public function update(?User $user, Environment $environment): bool
    {
        $organization = $this->organizationFor($environment);

        return $organization !== null
            && $this->organizations->check($user, $organization, RolePermission::ManageEnvironments);
    }

    private function checkApplication(?User $user, Application $application, RolePermission $permission): bool
    {
        $organization = $this->applicationOrganization($application);

        return $organization !== null
            && $this->organizations->check($user, $organization, $permission);
    }

    private function applicationOrganization(Application $application): ?Organization
    {
        /** @var Organization|null $organization */
        $organization = $application->organization()->first();

        return $organization;
    }

    private function organizationFor(Environment $environment): ?Organization
    {
        /** @var Organization|null $organization */
        $organization = $environment->organization()->first();

        return $organization;
    }
}
