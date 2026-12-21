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
use App\Http\Requests\Deployments\RollbackDeploymentRequest;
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
 * DeploymentPolicy here (I-3).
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
     * or >128 chars after trimming → 422 IDEMPOTENCY_KEY_MISSING
     * (DF-026 review M1; 128 matches the deployments.idempotency_key
     * column — DF-030); a usable key is always sent to the action.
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

        if ($idempotencyKey === '' || mb_strlen($idempotencyKey) > 128) {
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

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->cancelDeployment->execute($deployment, $actor, $request);

        return response()->json([
            'data' => [
                'status' => $result->status->value,
                'cancellation_requested_at' => $result->cancellation_requested_at?->toIso8601String(),
            ],
            'meta' => ['request_id' => $request->headers->get('X-Request-Id')],
        ], 202);
    }

    /**
     * POST /deployments/{deployment}/rollback (202, API §5, DF-028).
     *
     * Thin shell (DF-028 review): policy + DTO assembly + the create
     * action. Target resolution lives in CreateDeployment — the DTO
     * carries this deployment as the rollback SOURCE
     * (sourceDeploymentId) plus the optional pinned
     * targetReleaseId; an explicit cross-environment release id is a
     * 404 from the action's scoped lookup, and no available default
     * target is a 409 STATE_CONFLICT. Creates a NEW rollback
     * deployment (ADR-014) reusing the target release's stored digest
     * — never a rebuild (FT-16). The endpoint itself does not require
     * the source deployment to be terminal: rolling back from a
     * running deployment still hits the action's already-running
     * guard (409 DEPLOYMENT_ALREADY_RUNNING). Policy (developer+) is
     * checked BEFORE the create action. No Idempotency-Key is sent
     * by design (the action's guard covers double-submit).
     */
    public function rollback(RollbackDeploymentRequest $request, Deployment $deployment): JsonResponse
    {
        $this->authorize('rollback', $deployment);

        /** @var array<string, mixed> $validated */
        $validated = $request->validated();

        /** @var User $user */
        $user = $request->user();

        $releaseId = isset($validated['release_id']) && is_string($validated['release_id']) && $validated['release_id'] !== ''
            ? $validated['release_id']
            : null;

        /** @var Environment $environment */
        $environment = $deployment->environment()->firstOrFail();

        // CreateDeployment ignores commit_sha for rollbacks (forced
        // from the resolved target deployment); the source commit is
        // passed only to satisfy the DTO shape.
        $result = $this->createDeployment->execute(new CreateDeploymentData(
            organizationId: (string) $deployment->organization_id,
            applicationId: (string) $deployment->application_id,
            environmentId: (string) $deployment->environment_id,
            commitSha: $deployment->commit_sha,
            branch: $environment->branch,
            triggerType: DeploymentTrigger::Rollback,
            triggeredBy: (string) $user->getKey(),
            sourceDeploymentId: (string) $deployment->getKey(),
            targetReleaseId: $releaseId,
        ));

        $created = $result->deployment;

        return response()->json([
            'data' => [
                'id' => (string) $created->getKey(),
                'status' => $created->status->value,
                'rollback_of_deployment_id' => $created->rollback_of_deployment_id,
                'target_release_id' => $result->targetReleaseId,
                'environment_id' => (string) $created->environment_id,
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
