<?php

declare(strict_types=1);

namespace App\Domain\Secrets\Policies;

use App\Domain\Environments\Models\Environment;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Enums\RolePermission;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Organizations\Policies\OrganizationPolicy;
use App\Domain\Secrets\Models\EnvironmentVariable;

/**
 * Deny-by-default authorization for environment variables.
 *
 * Reading names follows docs/PRD.md §3 (`ReadSecretNames`: viewer+); writes
 * follow `WriteSecrets` (developer+). Values are never readable by any role.
 */
final class EnvironmentVariablePolicy
{
    public function __construct(
        private readonly OrganizationPolicy $organizations,
    ) {}

    public function viewAny(?User $user, Environment $environment): bool
    {
        return $this->check($user, $environment, RolePermission::ReadSecretNames);
    }

    public function view(?User $user, EnvironmentVariable $variable): bool
    {
        /** @var Environment|null $environment */
        $environment = $variable->environment()->first();

        return $environment !== null
            && $this->check($user, $environment, RolePermission::ReadSecretNames);
    }

    public function upsert(?User $user, Environment $environment): bool
    {
        return $this->check($user, $environment, RolePermission::WriteSecrets);
    }

    public function destroy(?User $user, Environment $environment): bool
    {
        return $this->check($user, $environment, RolePermission::WriteSecrets);
    }

    private function check(?User $user, Environment $environment, RolePermission $permission): bool
    {
        /** @var Organization|null $organization */
        $organization = $environment->organization()->first();

        return $organization !== null
            && $this->organizations->check($user, $organization, $permission);
    }
}
