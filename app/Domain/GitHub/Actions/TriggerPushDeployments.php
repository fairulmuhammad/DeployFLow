<?php

declare(strict_types=1);

namespace App\Domain\GitHub\Actions;

use App\Application\DTOs\Deployments\CreateDeploymentData;
use App\Application\DTOs\GitHub\PushDeploymentOutcome;
use App\Application\DTOs\GitHub\PushProcessingResult;
use App\Application\DTOs\GitHub\PushTriggerData;
use App\Domain\Applications\Exceptions\ApplicationArchived;
use App\Domain\Deployments\Actions\CreateDeployment;
use App\Domain\Deployments\Enums\DeploymentTrigger;
use App\Domain\Deployments\Exceptions\DeploymentAlreadyRunning;
use App\Domain\Deployments\Exceptions\IdempotencyKeyReused;
use App\Domain\Environments\Exceptions\EnvironmentDisabled;
use App\Domain\GitHub\Exceptions\RepositoryUnavailable;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Trigger auto-deployments for one validated push (DF-035, FR-009).
 *
 * Candidates are environments of the event's organization whose application
 * belongs to the same organization, points at the pushed repository, has
 * is_auto_deploy=true and matches the pushed branch (deterministic order by
 * application id, then environment id — this is also the global row-lock
 * order because CreateDeployment locks application before environment).
 * Disabled/archived/unavailable/busy candidates are NOT
 * pre-filtered: CreateDeployment's gate and per-environment locks are
 * authoritative. The four coded gate exceptions plus an idempotency-key
 * collision become per-environment skips so one blocked environment never
 * blocks a sibling; every other throwable bubbles so the caller's event
 * transaction rolls back and the queue retries.
 *
 * Each candidate is created with idempotency key
 * `webhook:<delivery_id>:<environment_id>` (<= 109 chars) inside the caller's
 * transaction; CreateDeployment's nested transaction is a savepoint, so a
 * skipped candidate's rollback never touches earlier candidates' work.
 */
final class TriggerPushDeployments
{
    public function __construct(
        private readonly CreateDeployment $createDeployment,
        private readonly TenantContext $tenant,
    ) {}

    public function execute(PushTriggerData $data): PushProcessingResult
    {
        $this->tenant->for($data->organizationId);

        $candidates = DB::table('environments')
            ->join('applications', function (JoinClause $join): void {
                $join->on('applications.id', '=', 'environments.application_id')
                    ->on('applications.organization_id', '=', 'environments.organization_id');
            })
            ->where('environments.organization_id', $data->organizationId)
            ->where('applications.organization_id', $data->organizationId)
            ->where('applications.repository_id', $data->repositoryId)
            ->where('environments.is_auto_deploy', true)
            ->where('environments.branch', $data->branch)
            ->orderBy('applications.id')
            ->orderBy('environments.id')
            ->get(['environments.id as environment_id', 'environments.application_id as application_id']);

        $outcomes = [];

        foreach ($candidates as $candidate) {
            $environmentId = (string) $candidate->environment_id;
            $applicationId = (string) $candidate->application_id;

            try {
                $result = $this->createDeployment->execute(new CreateDeploymentData(
                    organizationId: $data->organizationId,
                    applicationId: $applicationId,
                    environmentId: $environmentId,
                    commitSha: $data->commitSha,
                    branch: $data->branch,
                    triggerType: DeploymentTrigger::Webhook,
                    triggeredBy: null,
                    idempotencyKey: 'webhook:'.$data->deliveryId.':'.$environmentId,
                    sourceEventId: $data->eventId,
                    sourceEventDeliveryId: $data->deliveryId,
                ));

                $outcomes[] = PushDeploymentOutcome::deployed(
                    $applicationId,
                    $environmentId,
                    (string) $result->deployment->getKey(),
                    $result->replayed,
                );
            } catch (EnvironmentDisabled) {
                $outcomes[] = PushDeploymentOutcome::skipped(
                    $applicationId,
                    $environmentId,
                    EnvironmentDisabled::FAILURE_CODE,
                );
            } catch (ApplicationArchived) {
                $outcomes[] = PushDeploymentOutcome::skipped(
                    $applicationId,
                    $environmentId,
                    ApplicationArchived::FAILURE_CODE,
                );
            } catch (RepositoryUnavailable $exception) {
                $outcomes[] = PushDeploymentOutcome::skipped(
                    $applicationId,
                    $environmentId,
                    RepositoryUnavailable::FAILURE_CODE,
                    $exception->reason,
                );
            } catch (DeploymentAlreadyRunning $exception) {
                $outcomes[] = PushDeploymentOutcome::skipped(
                    $applicationId,
                    $environmentId,
                    DeploymentAlreadyRunning::FAILURE_CODE,
                    $exception->deploymentId,
                );
            } catch (IdempotencyKeyReused) {
                // A manual create can reuse the deterministic webhook key
                // namespace (`webhook:<delivery_id>:<environment_id>`). Fail
                // closed as a skip instead of retrying the whole event five
                // times with a permanently rejected key.
                $outcomes[] = PushDeploymentOutcome::skipped(
                    $applicationId,
                    $environmentId,
                    IdempotencyKeyReused::FAILURE_CODE,
                );
            }
        }

        return PushProcessingResult::processed($data, $outcomes);
    }
}
