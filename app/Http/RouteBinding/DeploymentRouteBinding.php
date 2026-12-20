<?php

declare(strict_types=1);

namespace App\Http\RouteBinding;

use App\Domain\Deployments\Models\Deployment;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Resolve a deployment only inside organizations the current user belongs
 * to (mirrors ApplicationRouteBinding / EnvironmentRouteBinding).
 * Missing, malformed, and other-tenant ids all render as `404`, never
 * `403` (docs/API.md §5 route-binding rule).
 */
final class DeploymentRouteBinding
{
    public function register(): void
    {
        Route::bind('deployment', function (string $id): Deployment {
            if (! Str::isUuid($id)) {
                abort(404);
            }

            $user = request()->user();

            if (! $user instanceof User) {
                abort(404);
            }

            /** @var array<int, mixed> $organizationIds */
            $organizationIds = $user->organizations()->pluck('organizations.id')->all();

            if ($organizationIds === []) {
                abort(404);
            }

            $tenant = app(TenantContext::class);

            foreach ($organizationIds as $organizationId) {
                if (! is_string($organizationId) && ! is_int($organizationId)) {
                    continue;
                }

                $tenant->for((string) $organizationId);

                $deployment = Deployment::query()->whereKey($id)->first();

                if ($deployment !== null) {
                    return $deployment;
                }
            }

            abort(404);
        });
    }
}
