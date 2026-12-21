<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Application\DTOs\Applications\CreateApplicationData;
use App\Application\DTOs\Applications\UpdateApplicationData;
use App\Domain\Applications\Actions\ArchiveApplication;
use App\Domain\Applications\Actions\CreateApplication;
use App\Domain\Applications\Actions\ListApplications;
use App\Domain\Applications\Actions\RestoreApplication;
use App\Domain\Applications\Actions\UpdateApplication;
use App\Domain\Applications\Models\Application;
use App\Domain\Environments\Actions\ListEnvironments;
use App\Domain\Environments\Models\Environment;
use App\Domain\GitHub\Actions\ListRepositories;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use App\Http\Requests\Applications\StoreApplicationRequest;
use App\Http\Requests\Applications\UpdateApplicationRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

final class ApplicationController extends Controller
{
    public function __construct(
        private readonly ListApplications $listApplications,
        private readonly ListEnvironments $listEnvironments,
        private readonly ListRepositories $listRepositories,
        private readonly CreateApplication $createApplication,
        private readonly UpdateApplication $updateApplication,
        private readonly ArchiveApplication $archiveApplication,
        private readonly RestoreApplication $restoreApplication,
    ) {}

    public function index(Request $request, Organization $organization): Response
    {
        $this->ensureOrganizationMember($request, $organization);
        $this->authorize('viewAny', [Application::class, $organization]);

        return Inertia::render('Applications/Index', [
            'organization' => $this->organizationSummary($organization, $request),
            'applications' => $this->listApplications->execute($organization),
            'repositories' => $this->listRepositories->execute($organization),
            'can_create' => Gate::forUser($request->user())->allows('create', [Application::class, $organization]),
        ]);
    }

    public function show(Request $request, Application $application): Response
    {
        $this->authorize('view', $application);

        $application->load('repository')->loadCount('environments');
        $organization = $this->organizationFor($application);
        $summary = $this->listApplications->summary($application);

        return Inertia::render('Applications/Show', [
            'organization' => $this->organizationSummary($organization, $request),
            'application' => $summary,
            'environments' => $this->listEnvironments->execute($application),
            'can_update' => Gate::forUser($request->user())->allows('update', $application),
            'can_archive' => Gate::forUser($request->user())->allows('archive', $application),
            'can_restore' => Gate::forUser($request->user())->allows('restore', $application),
            'can_manage_environments' => ! $application->isArchived()
                && Gate::forUser($request->user())->allows('create', [Environment::class, $application]),
        ]);
    }

    public function store(StoreApplicationRequest $request, Organization $organization): RedirectResponse
    {
        $this->ensureOrganizationMember($request, $organization);
        $this->authorize('create', [Application::class, $organization]);

        /** @var array<string, mixed> $validated */
        $validated = $request->validated();

        /** @var User $user */
        $user = $request->user();

        /** @var array<string, mixed> $buildConfiguration */
        $buildConfiguration = $request->input('build_configuration', []) ?? [];

        $application = $this->createApplication->execute(
            $organization,
            $user,
            new CreateApplicationData(
                repositoryId: (string) $validated['repository_id'],
                name: (string) $validated['name'],
                slug: isset($validated['slug']) ? (string) $validated['slug'] : null,
                description: isset($validated['description']) ? (string) $validated['description'] : null,
                framework: isset($validated['framework']) ? (string) $validated['framework'] : null,
                buildConfiguration: $buildConfiguration,
                healthCheckPath: (string) ($validated['health_check_path'] ?? '/health'),
                healthCheckPort: isset($validated['health_check_port']) ? (int) $validated['health_check_port'] : null,
            ),
            $request,
        );

        return redirect()
            ->route('applications.show', ['application' => $application->getKey()])
            ->with('status', 'Application created.');
    }

    public function update(UpdateApplicationRequest $request, Application $application): RedirectResponse
    {
        $this->authorize('update', $application);

        /** @var array<string, mixed> $validated */
        $validated = $request->validated();

        /** @var array<string, mixed> $currentBuildConfiguration */
        $currentBuildConfiguration = $application->build_configuration;

        /** @var array<string, mixed> $buildConfiguration */
        $buildConfiguration = $request->input('build_configuration')
            ?? ($validated['build_configuration'] ?? $currentBuildConfiguration);

        /** @var User $actor */
        $actor = $request->user();

        $this->updateApplication->execute(
            $application,
            new UpdateApplicationData(
                name: (string) ($validated['name'] ?? $application->name),
                slug: (string) ($validated['slug'] ?? $application->slug),
                description: array_key_exists('description', $validated)
                    ? (isset($validated['description']) ? (string) $validated['description'] : null)
                    : $application->description,
                framework: array_key_exists('framework', $validated)
                    ? (isset($validated['framework']) ? (string) $validated['framework'] : null)
                    : $application->framework,
                buildConfiguration: $buildConfiguration,
                healthCheckPath: (string) ($validated['health_check_path'] ?? $application->health_check_path),
                healthCheckPort: array_key_exists('health_check_port', $validated)
                    ? (isset($validated['health_check_port']) ? (int) $validated['health_check_port'] : null)
                    : $application->health_check_port,
            ),
            $actor,
            $request,
        );

        return back()->with('status', 'Application updated.');
    }

    public function archive(Request $request, Application $application): RedirectResponse
    {
        $this->authorize('archive', $application);

        /** @var User $actor */
        $actor = $request->user();

        $this->archiveApplication->execute($application, $actor, $request);

        return back()->with('status', 'Application archived.');
    }

    public function restore(Request $request, Application $application): RedirectResponse
    {
        $this->authorize('restore', $application);

        /** @var User $actor */
        $actor = $request->user();

        $this->restoreApplication->execute($application, $actor, $request);

        return back()->with('status', 'Application restored.');
    }

    /**
     * @return array{id: string, name: string, slug: string, role: string|null}
     */
    private function organizationSummary(Organization $organization, Request $request): array
    {
        return [
            'id' => (string) $organization->getKey(),
            'name' => $organization->name,
            'slug' => $organization->slug,
            'role' => $organization->roleForUser($request->user())?->value,
        ];
    }

    private function organizationFor(Application $application): Organization
    {
        /** @var Organization $organization */
        $organization = $application->organization()->firstOrFail();

        return $organization;
    }

    private function ensureOrganizationMember(Request $request, Organization $organization): void
    {
        /** @var User|null $user */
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
