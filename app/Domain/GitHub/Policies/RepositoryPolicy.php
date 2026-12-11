<?php

declare(strict_types=1);

namespace App\Domain\GitHub\Policies;

use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Enums\RolePermission;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Organizations\Policies\OrganizationPolicy;

/**
 * Authorization for repository listing and synchronization.
 *
 * Repository records are tenant-owned through their installation. Organization
 * scoped routes bind the organization; policies re-check current membership.
 */
final class RepositoryPolicy
{
    public function __construct(
        private readonly OrganizationPolicy $organizations,
    ) {}

    public function viewAny(?User $user, Organization $organization): bool
    {
        return $this->organizations->check($user, $organization, RolePermission::ViewOrganization);
    }

    public function sync(?User $user, Organization $organization): bool
    {
        return $this->organizations->check($user, $organization, RolePermission::UpdateOrganization);
    }
}
