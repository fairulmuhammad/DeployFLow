<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Application\DTOs\Environments\CreateEnvironmentData;
use App\Application\DTOs\Environments\UpdateEnvironmentData;
use App\Domain\Applications\Actions\ListApplications;
use App\Domain\Applications\Models\Application;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Environments\Actions\CreateEnvironment;
use App\Domain\Environments\Actions\ListEnvironments;
use App\Domain\Environments\Actions\UpdateEnvironment;
use App\Domain\Environments\Models\Environment;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Secrets\Actions\ListEnvironmentVariables;
use App\Domain\Secrets\Models\EnvironmentVariable;
use App\Http\Requests\Environments\StoreEnvironmentRequest;
use App\Http\Requests\Environments\UpdateEnvironmentRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

final class EnvironmentController extends Controller
{
    public function __construct(
        private readonly ListEnvironments $listEnvironments,
        private readonly ListApplications $listApplications,
        private readonly ListEnvironmentVariables $listEnvironmentVariables,
        private readonly CreateEnvironment $createEnvironment,
        private readonly UpdateEnvironment $updateEnvironment,
    ) {}

    public function index(Request $request, Application $application): Response
    {
        $this->authorize('viewAny', [Environment::class, $application]);

        $application->load('repository')->loadCount('environments');

        return Inertia::render('Environments/Index', [
            'organization' => $this->organizationSummary($application, $request),
            'application' => $this->listApplications->summary($application),
            'environments' => $this->listEnvironments->execute($application),
            'can_manage' => ! $application->isArchived()
                && Gate::forUser($request->user())->allows('create', [Environment::class, $application]),
        ]);
    }

    public function store(StoreEnvironmentRequest $request, Application $application): RedirectResponse
    {
        $this->authorize('create', [Environment::class, $application]);

        /** @var array<string, mixed> $validated */
        $validated = $request->validated();

        /** @var User $actor */
        $actor = $request->user();

        $environment = $this->createEnvironment->execute(
            $application,
            new CreateEnvironmentData(
                name: (string) $validated['name'],
                branch: (string) $validated['branch'],
                isAutoDeploy: (bool) ($validated['is_auto_deploy'] ?? false),
                publicHost: isset($validated['public_host']) ? (string) $validated['public_host'] : null,
                healthCheckPath: isset($validated['health_check_path']) ? (string) $validated['health_check_path'] : null,
                healthCheckPort: isset($validated['health_check_port']) ? (int) $validated['health_check_port'] : null,
            ),
            $actor,
            $request,
        );

        return redirect()
            ->route('environments.show', ['environment' => $environment->getKey()])
            ->with('status', 'Environment created.');
    }

    public function show(Request $request, Environment $environment): Response
    {
        $this->authorize('view', $environment);

        /** @var Application $application */
        $application = $environment->application()->firstOrFail();
        $application->load('repository')->loadCount('environments');

        $canViewVariables = Gate::forUser($request->user())->allows(
            'viewAny',
            [EnvironmentVariable::class, $environment],
        );

        return Inertia::render('Environments/Show', [
            'organization' => $this->organizationSummary($application, $request),
            'application' => $this->listApplications->summary($application),
            'environment' => $this->listEnvironments->summary($environment),
            'variables' => $canViewVariables ? $this->listEnvironmentVariables->execute($environment) : [],
            'can_update' => Gate::forUser($request->user())->allows('update', $environment),
            'can_deploy' => Gate::forUser($request->user())->allows('create', [Deployment::class, $environment]),
            'can_manage_variables' => $canViewVariables
                && Gate::forUser($request->user())->allows('upsert', [EnvironmentVariable::class, $environment]),
        ]);
    }

    public function update(UpdateEnvironmentRequest $request, Environment $environment): RedirectResponse
    {
        $this->authorize('update', $environment);

        /** @var array<string, mixed> $validated */
        $validated = $request->validated();

        /** @var User $actor */
        $actor = $request->user();

        $this->updateEnvironment->execute(
            $environment,
            new UpdateEnvironmentData(
                name: (string) ($validated['name'] ?? $environment->name),
                branch: (string) ($validated['branch'] ?? $environment->branch),
                isAutoDeploy: array_key_exists('is_auto_deploy', $validated)
                    ? (bool) $validated['is_auto_deploy']
                    : $environment->is_auto_deploy,
                status: (string) ($validated['status'] ?? $environment->status->value),
                publicHost: array_key_exists('public_host', $validated)
                    ? ($validated['public_host'] === null ? null : (string) $validated['public_host'])
                    : $environment->public_host,
                healthCheckPath: array_key_exists('health_check_path', $validated)
                    ? ($validated['health_check_path'] === null ? null : (string) $validated['health_check_path'])
                    : $environment->health_check_path,
                healthCheckPort: array_key_exists('health_check_port', $validated)
                    ? ($validated['health_check_port'] === null ? null : (int) $validated['health_check_port'])
                    : $environment->health_check_port,
            ),
            $actor,
            $request,
        );

        return back()->with('status', 'Environment updated.');
    }

    /**
     * @return array{id: string, name: string, slug: string, role: string|null}
     */
    private function organizationSummary(Application $application, Request $request): array
    {
        /** @var Organization $organization */
        $organization = $application->organization()->firstOrFail();

        return [
            'id' => (string) $organization->getKey(),
            'name' => $organization->name,
            'slug' => $organization->slug,
            'role' => $organization->roleForUser($request->user())?->value,
        ];
    }
}
