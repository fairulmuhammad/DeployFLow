<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\GitHub\Actions\ListRepositories;
use App\Domain\GitHub\Actions\SyncRepositories;
use App\Domain\GitHub\Models\Repository;
use App\Domain\Organizations\Models\Organization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

final class RepositoryController extends Controller
{
    public function __construct(
        private readonly ListRepositories $listRepositories,
        private readonly SyncRepositories $syncRepositories,
    ) {}

    public function index(Request $request, Organization $organization): Response
    {
        $this->ensureOrganizationMember($request, $organization);
        $this->authorize('viewAny', [Repository::class, $organization]);

        return Inertia::render('Repositories/Index', [
            'organization' => [
                'id' => (string) $organization->getKey(),
                'name' => $organization->name,
                'slug' => $organization->slug,
                'role' => $organization->roleForUser($request->user())?->value,
            ],
            'repositories' => $this->listRepositories->execute($organization),
            'can_sync' => Gate::forUser($request->user())->allows('sync', [Repository::class, $organization]),
        ]);
    }

    public function sync(Request $request, Organization $organization): RedirectResponse
    {
        $this->ensureOrganizationMember($request, $organization);
        $this->authorize('sync', [Repository::class, $organization]);

        /** @var array{github_installation_id?: string|null} $validated */
        $validated = $request->validate([
            'github_installation_id' => ['nullable', 'uuid'],
        ]);

        $githubInstallationId = $validated['github_installation_id'] ?? null;

        $this->syncRepositories->execute(
            $organization,
            is_string($githubInstallationId) ? $githubInstallationId : null,
        );

        return back()->with('status', 'Repositories synced.');
    }

    private function ensureOrganizationMember(Request $request, Organization $organization): void
    {
        $user = $request->user();

        if ($user === null) {
            return;
        }

        if ($user->organizations()->whereKey($organization->getKey())->exists()) {
            return;
        }

        $belongsToAnotherOrganization = $user->organizations()->exists();

        abort($belongsToAnotherOrganization ? 404 : 403);
    }
}
