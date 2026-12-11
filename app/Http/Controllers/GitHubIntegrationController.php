<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\GitHub\Actions\InstallationActions;
use App\Domain\GitHub\Exceptions\IntegrationNotConfigured;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Tenancy\TenantContext;
use App\Infrastructure\GitHub\GitHubAppClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Redirect;

final class GitHubIntegrationController extends Controller
{
    public function __construct(
        private readonly InstallationActions $actions,
        private readonly GitHubAppClient $github,
    ) {}

    /**
     * Redirect to the GitHub App installation page with a single-use state.
     */
    public function install(Request $request, Organization $organization): RedirectResponse
    {
        $slug = trim((string) config('deployflow.github.slug', ''));

        if ($slug === '') {
            throw new IntegrationNotConfigured;
        }

        $state = $this->github->generateState();

        $request->session()->put('github_installation_state', $state);
        $request->session()->put('github_installation_organization', $organization->slug);

        $url = "https://github.com/apps/{$slug}/installations/new?".http_build_query([
            'state' => $state,
        ]);

        return Redirect::away($url);
    }

    /**
     * Handle the GitHub App installation callback.
     *
     * The `state` is an unguessable, HMAC-signed, single-use value kept
     * server-side in the session and compared with `hash_equals` before anything
     * is stored (docs/API.md §4). It is session-bound.
     */
    public function callback(Request $request): RedirectResponse
    {
        $storedState = $request->session()->pull('github_installation_state');
        $orgSlug = $request->session()->pull('github_installation_organization', '');

        if (! is_string($storedState) || ! $this->github->validateState((string) $request->query('state'), $storedState)) {
            return Redirect::route('organizations.index')
                ->with('error', 'Invalid or expired GitHub installation state');
        }

        $organization = Organization::query()->where('slug', $orgSlug)->first();

        if ($organization === null) {
            return Redirect::route('organizations.index')
                ->with('error', 'Organization context lost');
        }

        // The callback is not an organization route, so start the tenant
        // context explicitly before touching tenant-owned models (I-2), then
        // re-check the caller's current membership and permission (I-3).
        app(TenantContext::class)->for($organization->getKey());

        if (! Gate::forUser($request->user())->allows('update', $organization)) {
            return Redirect::route('organizations.index')
                ->with('error', 'Organization context lost');
        }

        $installationId = (int) $request->query('installation_id');

        if ($installationId <= 0) {
            return Redirect::route('organizations.show', ['organization' => $organization->slug])
                ->with('error', 'Missing GitHub installation id');
        }

        try {
            $installation = $this->actions->install($organization, $installationId);
        } catch (\RuntimeException) {
            return Redirect::route('organizations.show', ['organization' => $organization->slug])
                ->with('error', 'GitHub installation could not be verified');
        }

        $count = $installation->repositories()->count();

        return Redirect::route('organizations.show', ['organization' => $organization->slug])
            ->with('status', "GitHub App installed with {$count} repositories");
    }
}
