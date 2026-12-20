<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Application\DTOs\Deployments\CreateDeploymentData;
use App\Domain\Applications\Models\Application;
use App\Domain\Deployments\Actions\CancelDeployment;
use App\Domain\Deployments\Actions\CreateDeployment;
use App\Domain\Deployments\Actions\GetDeployment;
use App\Domain\Deployments\Actions\ListDeployments;
use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Enums\DeploymentTrigger;
use App\Domain\Deployments\Exceptions\IdempotencyKeyMissing;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Environments\Models\Environment;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use App\Http\Requests\Deployments\ListDeploymentsRequest;
use App\Http\Requests\Deployments\StoreDeploymentRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Deployment history + manual trigger/cancel (docs/API.md §5, DF-026).
 *
 * Tenant isolation comes from the scoped route bindings
 * (ApplicationRouteBinding / EnvironmentRouteBinding /
 * DeploymentRouteBinding): other-tenant ids are 404 before this
 * controller runs. Every action is re-authorized through
 * DeploymentPolicy here (I-3). Rollback lands in DF-028.
 */
final class DeploymentController extends Controller
{
    public function __construct(
        private readonly ListDeployments $listDeployments,
        private readonly GetDeployment $getDeployment,
        private readonly CreateDeployment $createDeployment,
        private readonly CancelDeployment $cancelDeployment,
    ) {}

    public function index(ListDeploymentsRequest $request, Application $application): Response
    {
        $this->authorize('viewAny', [Deployment::class, $application]);

        /** @var array<string, mixed> $validated */
        $validated = $request->validated();

        $status = isset($validated['status'])
            ? DeploymentStatus::from((string) $validated['status'])
            : null;
        $environmentId = isset($validated['environment_id'])
            ? (string) $validated['environment_id']
            : null;

        $environments = [];

        foreach ($application->environments()->orderBy('name')->get() as $environment) {
            $environments[] = [
                'id' => (string) $environment->getKey(),
                'name' => $environment->name,
                'status' => $environment->status->value,
                'public_host' => $environment->public_host,
            ];
        }

        return Inertia::render('Deployments/Index', [
            'organization' => $this->organizationSummary($application, $request),
            'application' => [
                'id' => (string) $application->getKey(),
                'name' => $application->name,
                'slug' => $application->slug,
            ],
            'environments' => $environments,
            'deployments' => $this->listDeployments->execute($application, $status, $environmentId),
            'filters' => [
                'status' => $status?->value,
                'environment_id' => $environmentId,
            ],
        ]);
    }

    public function show(Request $request, Deployment $deployment): Response
    {
        $this->authorize('view', $deployment);

        /** @var User|null $user */
        $user = $request->user();

        $detail = $this->getDeployment->execute($deployment, $user);

        /** @var Organization $organization */
        $organization = $deployment->organization()->firstOrFail();

        return Inertia::render('Deployments/Show', [
            'organization' => $this->organizationSummaryForOrganization($organization, $request),
            ...$detail,
        ]);
    }

    /**
     * POST /environments/{environment}/deployments (202, API §5).
     *
     * Policy (developer+) is checked BEFORE the create action.
     * Idempotency-Key is REQUIRED (I-8): absent, empty/whitespace-only,
     * or >255 chars after trimming → 422 IDEMPOTENCY_KEY_MISSING
     * (DF-026 review M1); a usable key is always sent to the action.
     * commit_sha is required (see StoreDeploymentRequest); branch
     * defaults to the environment's branch.
     */
    public function store(StoreDeploymentRequest $request, Environment $environment): JsonResponse
    {
        $this->authorize('create', [Deployment::class, $environment]);

        /** @var array<string, mixed> $validated */
        $validated = $request->validated();

        /** @var User $user */
        $user = $request->user();

        $branch = isset($validated['branch']) && $validated['branch'] !== ''
            ? (string) $validated['branch']
            : $environment->branch;

        $idempotencyKey = trim((string) ($request->header('Idempotency-Key') ?? ''));

        if ($idempotencyKey === '' || strlen($idempotencyKey) > 255) {
            throw new IdempotencyKeyMissing;
        }

        $result = $this->createDeployment->execute(new CreateDeploymentData(
            organizationId: (string) $environment->organization_id,
            applicationId: (string) $environment->application_id,
            environmentId: (string) $environment->getKey(),
            commitSha: (string) $validated['commit_sha'],
            branch: $branch,
            triggerType: DeploymentTrigger::Manual,
            triggeredBy: (string) $user->getKey(),
            idempotencyKey: $idempotencyKey,
        ));

        $deployment = $result->deployment;

        $response = response()->json([
            'data' => [
                'id' => (string) $deployment->getKey(),
                'status' => $deployment->status->value,
                'commit_sha' => $deployment->commit_sha,
                'environment_id' => (string) $deployment->environment_id,
                'branch' => $deployment->branch,
            ],
            'meta' => ['request_id' => $request->headers->get('X-Request-Id')],
        ], 202);

        if ($result->replayed) {
            $response->headers->set('Idempotency-Replayed', 'true');
        }

        return $response;
    }

    /**
     * POST /deployments/{deployment}/cancel (202, API §5).
     *
     * Succeeded deployments throw CannotCancelAfterActivation (409,
     * rendered centrally); terminal failed/cancelled deployments are
     * returned unchanged by CancelDeployment and surface here as a
     * 202 with their current status.
     */
    public function cancel(Request $request, Deployment $deployment): JsonResponse
    {
        $this->authorize('cancel', $deployment);

        $result = $this->cancelDeployment->execute($deployment);

        return response()->json([
            'data' => [
                'status' => $result->status->value,
                'cancellation_requested_at' => $result->cancellation_requested_at?->toIso8601String(),
            ],
            'meta' => ['request_id' => $request->headers->get('X-Request-Id')],
        ], 202);
    }

    /**
     * @return array{id: string, name: string, slug: string, role: string|null}
     */
    private function organizationSummary(Application $application, Request $request): array
    {
        /** @var Organization $organization */
        $organization = $application->organization()->firstOrFail();

        return $this->organizationSummaryForOrganization($organization, $request);
    }

    /**
     * @return array{id: string, name: string, slug: string, role: string|null}
     */
    private function organizationSummaryForOrganization(Organization $organization, Request $request): array
    {
        return [
            'id' => (string) $organization->getKey(),
            'name' => $organization->name,
            'slug' => $organization->slug,
            'role' => $organization->roleForUser($request->user())?->value,
        ];
    }
}
