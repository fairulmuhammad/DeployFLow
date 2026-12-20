<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Applications\Models\Application;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Environments\Models\Environment;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Starts the tenant context for the active organization.
 *
 * The `{organization:slug}` route parameter is already resolved to an
 * `Organization` model by `OrganizationRouteBinding`. This middleware exposes
 * it as `request.organization` and starts `TenantContext` so every tenant-owned
 * query in the request is constrained to it.
 *
 * Requests without an organization (the organization list, invitation
 * acceptance) clear the context first, so a previous request in the same
 * process cannot leak its tenant. Application routes retain the tenant selected
 * by `ApplicationRouteBinding`. Those paths either use the unscoped
 * `organizations` aggregate or establish the tenant explicitly once it is known.
 *
 * Downstream code (e.g., `EnsureRole`) still denies when the organization is
 * missing.
 */
final class ResolveOrganization
{
    public function __construct(
        private readonly TenantContext $tenant,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $organization = $request->route('organization');

        $application = $request->route('application');

        $environment = $request->route('environment');

        $deployment = $request->route('deployment');

        if ($organization instanceof Organization) {
            $request->attributes->set('organization', $organization);
            $this->tenant->for($organization->getKey());
        } elseif ($application instanceof Application) {
            $this->tenant->for((string) $application->organization_id);
        } elseif ($environment instanceof Environment) {
            $this->tenant->for((string) $environment->organization_id);
        } elseif ($deployment instanceof Deployment) {
            $this->tenant->for((string) $deployment->organization_id);
        } else {
            $this->tenant->clear();
        }

        return $next($request);
    }
}
