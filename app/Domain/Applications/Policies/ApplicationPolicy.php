<?php

declare(strict_types=1);

namespace App\Domain\Applications\Policies;

use App\Domain\Applications\Models\Application;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Enums\MemberRole;
use App\Domain\Organizations\Enums\RolePermission;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Organizations\Policies\OrganizationPolicy;

/**
 * Deny-by-default authorization for application management.
 */
final class ApplicationPolicy
{
    public function __construct(
        private readonly OrganizationPolicy $organizations,
    ) {}

    public function viewAny(?User $user, Organization $organization): bool
    {
        return $this->organizations->check($user, $organization, RolePermission::ViewOrganization);
    }

    public function view(?User $user, Application $application): bool
    {
        $organization = $this->organizationFor($application);

        return $organization !== null
            && $this->organizations->check($user, $organization, RolePermission::ViewOrganization);
    }

    public function create(?User $user, Organization $organization): bool
    {
        return $this->organizations->check($user, $organization, RolePermission::ManageApplications);
    }

    public function update(?User $user, Application $application): bool
    {
        $organization = $this->organizationFor($application);

        return $organization !== null
            && $this->organizations->check($user, $organization, RolePermission::ManageApplications);
    }

    public function archive(?User $user, Application $application): bool
    {
        return $this->hasAdminRole($user, $this->organizationFor($application));
    }

    public function restore(?User $user, Application $application): bool
    {
        return $this->hasAdminRole($user, $this->organizationFor($application));
    }

    private function organizationFor(Application $application): ?Organization
    {
        /** @var Organization|null $organization */
        $organization = $application->organization()->first();

        return $organization;
    }

    private function hasAdminRole(?User $user, ?Organization $organization): bool
    {
        if ($user === null || $organization === null) {
            return false;
        }

        $member = $organization->members()
            ->where('user_id', $user->getKey())
            ->first();

        return in_array($member?->role, [MemberRole::Owner, MemberRole::Admin], true);
    }
}
