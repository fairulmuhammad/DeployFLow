<?php

declare(strict_types=1);

namespace App\Http\RouteBinding;

use App\Domain\Environments\Models\Environment;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Resolve an environment only inside organizations the current user belongs to.
 * Missing, malformed, and other-tenant ids all render as `404`, never `403`.
 */
final class EnvironmentRouteBinding
{
    public function register(): void
    {
        Route::bind('environment', function (string $id): Environment {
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

                $environment = Environment::query()->whereKey($id)->first();

                if ($environment !== null) {
                    return $environment;
                }
            }

            abort(404);
        });
    }
}
