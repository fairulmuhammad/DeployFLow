<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\GitHub\Models\GitHubInstallation;
use App\Domain\Organizations\Models\Organization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Str;

final class GitHubIntegrationController extends Controller
{
    public function __construct() {}

    /**
     * Initiate GitHub App installation flow.
     */
    public function install(Request $request, Organization $organization): RedirectResponse
    {
        // Generate a single-use state token bound to this session
        $state = Str::random(32);
        $request->session()->put('github_installation_state', $state);
        $request->session()->put('github_installation_organization', $organization->slug);

        // Build the GitHub OAuth URL
        $clientId = config('deployflow.github.client_id', '');
        $redirectUri = $request->getSchemeAndHttpHost().'/integrations/github/callback';

        $params = [
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'allow_signup' => 'true',
        ];

        $installationUrl = 'https://github.com/login/oauth/authorize?'.http_build_query($params);

        return Redirect::to($installationUrl);
    }

    /**
     * Handle GitHub App OAuth callback.
     */
    public function callback(Request $request): RedirectResponse
    {
        // Validate the state token
        $storedState = $request->session()->pull('github_installation_state');
        $orgSlug = $request->session()->pull('github_installation_organization', '');

        if (! $storedState || $storedState !== $request->query('state')) {
            return Redirect::back()
                ->with('error', 'Invalid or expired GitHub installation state');
        }

        // Extract installation data from the request
        $installationId = (int) $request->query('installation_id');

        // Look up the organization from the session
        if (! $orgSlug) {
            return Redirect::back()
                ->with('error', 'Organization context lost');
        }

        $organization = Organization::query()->where('slug', $orgSlug)->first();

        if (! $organization) {
            return Redirect::back()
                ->with('error', 'Organization not found');
        }

        // Validate installation exists and is active
        $installation = GitHubInstallation::query()
            ->where('organization_id', $organization->getKey())
            ->where('installation_id', $installationId)
            ->where('status', 'active')
            ->first();

        if (! $installation) {
            return Redirect::route('organizations.show', ['organization' => $organization->slug])
                ->with('error', 'GitHub installation not found or revoked');
        }

        // Sync repositories
        $count = count($installation->listRepositories());

        return Redirect::route('organizations.show', ['organization' => $organization->slug])
            ->with('status', "GitHub App installed with {$count} repositories");
    }
}
